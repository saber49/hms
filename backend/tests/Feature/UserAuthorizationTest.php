<?php

namespace Tests\Feature;

use App\Http\Middleware\DenyDemoWrites;
use App\Http\Middleware\EnsureActiveSubscription;
use App\Http\Middleware\EnsureTenantBoundary;
use App\Http\Middleware\ResolveTenant;
use App\Models\CentralUser;
use App\Models\TenantRole;
use App\Support\BereichScope;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserAuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // No migrations, live credentials or existing databases are used.
        foreach (['mysql', 'tenant'] as $connection) {
            config(["database.connections.$connection" => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ]]);
            DB::purge($connection);
        }
        config(['database.default' => 'mysql', 'app.key' => 'base64:' . base64_encode(str_repeat('a', 32))]);
        BereichScope::invalidateStaticCache();
        DB::connection('tenant')->getPdo()->sqliteCreateCollation('utf8mb4_unicode_ci', 'strcasecmp');

        Schema::connection('mysql')->create('central_users', function (Blueprint $table) {
            $table->id();
            $table->integer('tenant_id');
            foreach (['name', 'email', 'full_name', 'role', 'ui_role', 'password'] as $column) {
                $table->string($column)->default('');
            }
            foreach (['permissions', 'allowed_bereiche', 'qm_rollen'] as $column) $table->text($column)->nullable();
            $table->string('zugriff_modus')->nullable();
            $table->boolean('aktiv')->default(true);
            $table->boolean('is_owner')->default(false);
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('last_login')->nullable();
            $table->timestamps();
        });
        Schema::connection('mysql')->create('tenant_roles', function (Blueprint $table) {
            $table->id();
            $table->integer('tenant_id');
            $table->string('slug');
            $table->string('label');
            $table->text('permissions');
            $table->timestamps();
        });
        Schema::connection('mysql')->create('user_audit_log', function (Blueprint $table) {
            $table->id();
            foreach (['tenant_id', 'actor_id', 'target_id'] as $column) $table->integer($column)->nullable();
            foreach (['actor_email', 'target_username', 'action', 'before', 'after', 'ip', 'user_agent'] as $column) {
                $table->text($column)->nullable();
            }
            $table->timestamp('created_at')->nullable();
        });
        Schema::connection('tenant')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('password_hash')->default('');
            $table->string('full_name')->default('');
            $table->string('role')->default('viewer');
            $table->boolean('aktiv')->default(true);
            $table->timestamp('created_at')->nullable();
        });
        Schema::connection('tenant')->create('bereiche_katalog', function (Blueprint $table) {
            $table->id();
            $table->integer('parent_id')->nullable();
            $table->string('name');
            $table->boolean('aktiv')->default(true);
            $table->integer('sortierung')->default(0);
        });
        DB::connection('tenant')->table('bereiche_katalog')->insert([['name' => 'Alpha'], ['name' => 'Beta']]);

        // Keep the real API routes, authentication and permission middleware.
        // Tenant provisioning/subscriptions are outside this authorization test.
        $this->withoutMiddleware([
            ResolveTenant::class, EnsureTenantBoundary::class,
            EnsureActiveSubscription::class, DenyDemoWrites::class, ThrottleRequests::class,
        ]);
    }

    private function user(array $attributes = []): CentralUser
    {
        static $sequence = 0;
        $name = 'audit_' . ++$sequence;
        $user = CentralUser::create(array_replace([
            'tenant_id' => 1, 'name' => $name, 'email' => "$name@example.invalid",
            'full_name' => $name, 'role' => 'user', 'ui_role' => 'custom',
            'permissions' => ['dashboard.view'], 'aktiv' => true,
            'is_owner' => false, 'zugriff_modus' => 'alle', 'email_verified_at' => now(),
        ], $attributes));
        DB::connection('tenant')->table('users')->insert(['username' => $user->name]);
        return $user;
    }

    private function manager(array $attributes = []): CentralUser
    {
        return $this->user(array_replace([
            'ui_role' => 'manager', 'permissions' => ['users.manage', 'dashboard.view'],
        ], $attributes));
    }

    private function role(string $slug, array $permissions, int $tenantId = 1): TenantRole
    {
        return TenantRole::create([
            'tenant_id' => $tenantId, 'slug' => $slug, 'label' => $slug, 'permissions' => $permissions,
        ]);
    }

    private function newUserPayload(array $attributes = []): array
    {
        return array_replace([
            'username' => 'new_audit', 'email' => 'new@example.invalid', 'full_name' => 'New Audit',
            'password' => 'test-password', 'role' => 'viewer', 'permissions' => ['dashboard.view'],
            'send_welcome_email' => false,
        ], $attributes);
    }

    public function test_view_only_users_can_read_but_all_management_writes_are_denied(): void
    {
        $reader = $this->user(['permissions' => ['users.view']]);
        $target = $this->user(['ui_role' => 'viewer']);
        Sanctum::actingAs($reader);

        $this->getJson('/api/users')->assertOk()->assertJsonFragment(['id' => $target->id, 'manageable' => false]);
        $this->getJson("/api/users/{$target->id}")->assertOk()->assertJsonPath('manageable', false);
        $this->postJson('/api/users', $this->newUserPayload())->assertForbidden();
        $this->putJson("/api/users/{$target->id}", ['full_name' => 'Changed'])->assertForbidden();
        $this->deleteJson("/api/users/{$target->id}")->assertForbidden();
        $this->postJson('/api/roles', ['label' => 'New', 'permissions' => ['users.view']])->assertForbidden();
    }

    public function test_legacy_manage_permission_still_grants_read_access(): void
    {
        $manager = $this->manager();
        $this->assertTrue($manager->hasPermission('users.view'));
        Sanctum::actingAs($manager);
        $this->getJson('/api/users')->assertOk();
    }

    public function test_explicit_empty_permissions_never_restore_a_preset(): void
    {
        foreach (['manager', 'viewer'] as $role) {
            $user = $this->user(['ui_role' => $role, 'permissions' => []]);
            $this->assertSame([], $user->getEffectivePermissions());
            Sanctum::actingAs($user);
            $this->getJson('/api/users')->assertForbidden();
        }
    }

    public function test_permission_memo_is_invalidated_on_assignment_and_inactive_owners_have_no_permissions(): void
    {
        $user = $this->manager();
        $this->assertTrue($user->hasPermission('users.manage'));
        $user->permissions = [];
        $this->assertSame([], $user->getEffectivePermissions());
        $owner = $this->user(['is_owner' => true, 'aktiv' => false]);
        $this->assertSame([], $owner->getEffectivePermissions());
    }

    public function test_a_missing_custom_role_fails_closed_instead_of_using_stale_personal_permissions(): void
    {
        $user = $this->user(['ui_role' => 'missing', 'permissions' => ['users.manage']]);
        $this->assertSame([], $user->getEffectivePermissions());
    }

    public function test_manager_cannot_promote_a_lower_account_or_create_a_peer(): void
    {
        $manager = $this->manager();
        $target = $this->user(['ui_role' => 'viewer']);
        Sanctum::actingAs($manager);
        $this->putJson("/api/users/{$target->id}", ['role' => 'admin'])->assertForbidden();
        $this->postJson('/api/users', $this->newUserPayload(['role' => 'manager']))->assertForbidden();
        $this->assertSame('user', $target->fresh()->role);
    }

    public function test_personal_permissions_and_role_permissions_cannot_exceed_the_actors_access(): void
    {
        $target = $this->user(['ui_role' => 'viewer']);
        $role = $this->role('lower_role', ['dashboard.view']);
        Sanctum::actingAs($this->manager());
        $this->putJson("/api/users/{$target->id}", ['permissions' => ['controlling.export']])->assertForbidden();
        $this->postJson('/api/users', $this->newUserPayload(['permissions' => ['controlling.export']]))->assertForbidden();
        $this->postJson('/api/roles', ['label' => 'Export', 'permissions' => ['controlling.export']])->assertForbidden();
        $this->putJson("/api/roles/{$role->id}", ['permissions' => ['controlling.export']])->assertForbidden();
    }

    public function test_a_manager_cannot_assign_an_existing_more_powerful_custom_role(): void
    {
        $role = $this->role('powerful', ['controlling.export']);
        $target = $this->user(['ui_role' => 'viewer']);
        Sanctum::actingAs($this->manager());
        $this->putJson("/api/users/{$target->id}", ['role' => $role->slug])->assertForbidden();
        $this->postJson('/api/users', $this->newUserPayload(['role' => $role->slug]))->assertForbidden();
    }

    public function test_a_restricted_manager_cannot_expand_or_clear_another_users_scope(): void
    {
        $manager = $this->manager(['allowed_bereiche' => ['Alpha'], 'zugriff_modus' => 'bereiche']);
        $target = $this->user(['ui_role' => 'viewer', 'allowed_bereiche' => ['Alpha'], 'zugriff_modus' => 'bereiche']);
        Sanctum::actingAs($manager);
        $this->putJson("/api/users/{$target->id}", ['allowed_bereiche' => ['Beta']])->assertForbidden();
        $this->putJson("/api/users/{$target->id}", ['allowed_bereiche' => []])->assertForbidden();
        $this->postJson('/api/users', $this->newUserPayload())->assertForbidden();
        $this->putJson("/api/users/{$target->id}", ['full_name' => 'Allowed'])->assertOk();
        $this->postJson('/api/users', $this->newUserPayload(['allowed_bereiche' => ['Alpha']]))->assertCreated();
    }

    public function test_password_reset_and_reactivation_cannot_take_over_a_more_powerful_account(): void
    {
        $target = $this->user(['ui_role' => 'viewer', 'permissions' => ['controlling.export'], 'aktiv' => false]);
        Sanctum::actingAs($this->manager());
        $this->putJson("/api/users/{$target->id}", ['password' => 'new-password'])->assertForbidden();
        $this->putJson("/api/users/{$target->id}", ['aktiv' => 1])->assertForbidden();
    }

    public function test_an_actor_cannot_edit_or_delete_their_own_shared_role(): void
    {
        $role = $this->role('own_role', ['users.manage', 'dashboard.view']);
        Sanctum::actingAs($this->user(['ui_role' => $role->slug, 'permissions' => null]));
        $this->putJson("/api/roles/{$role->id}", ['permissions' => ['users.manage', 'controlling.export']])->assertForbidden();
        $this->deleteJson("/api/roles/{$role->id}")->assertForbidden();
        $this->assertSame(['users.manage', 'dashboard.view'], $role->fresh()->permissions);
    }

    public function test_a_shared_role_with_a_peer_holder_is_protected_even_if_its_permissions_are_small(): void
    {
        $role = $this->role('shared', ['dashboard.view']);
        $this->user(['ui_role' => $role->slug, 'permissions' => null]);
        Sanctum::actingAs($this->user(['permissions' => ['users.manage', 'dashboard.view']]));
        $this->putJson("/api/roles/{$role->id}", ['label' => 'Renamed'])->assertForbidden();
        $this->deleteJson("/api/roles/{$role->id}")->assertForbidden();
    }

    public function test_owner_changes_to_roles_propagate_and_role_deletion_preserves_existing_access(): void
    {
        $role = $this->role('staff', ['dashboard.view']);
        $holder = $this->user(['ui_role' => $role->slug, 'permissions' => null]);
        Sanctum::actingAs($this->user(['is_owner' => true, 'role' => 'tenant_admin', 'ui_role' => 'owner']));
        $this->putJson("/api/roles/{$role->id}", ['permissions' => ['dashboard.view', 'controlling.view']])->assertOk();
        $this->assertTrue($holder->fresh()->hasPermission('controlling.view'));
        $this->deleteJson("/api/roles/{$role->id}")->assertOk();
        $this->assertTrue($holder->fresh()->hasPermission('controlling.view'));
    }

    public function test_only_owner_can_promote_an_administrator_and_qm_grants_stay_separate(): void
    {
        $target = $this->user(['ui_role' => 'viewer']);
        $owner = $this->user(['is_owner' => true, 'role' => 'tenant_admin', 'ui_role' => 'owner']);
        Sanctum::actingAs($owner);
        $this->putJson("/api/users/{$target->id}", ['role' => 'admin'])->assertOk();
        $admin = $target->fresh();
        $this->assertTrue($admin->hasPermission('users.manage'));
        $this->assertFalse($admin->hasPermission('qm.qmb'));
        $this->assertFalse($admin->isOwner());
        Sanctum::actingAs($admin);
        $this->putJson("/api/users/{$owner->id}", ['password' => 'new-password'])->assertForbidden();
        $this->deleteJson("/api/users/{$owner->id}")->assertForbidden();
    }

    public function test_scope_only_changes_record_old_and_new_scope_and_access_mode(): void
    {
        $target = $this->user(['ui_role' => 'viewer', 'allowed_bereiche' => ['Alpha'], 'zugriff_modus' => 'bereiche']);
        Sanctum::actingAs($this->user(['is_owner' => true, 'role' => 'tenant_admin', 'ui_role' => 'owner']));
        $this->putJson("/api/users/{$target->id}", ['allowed_bereiche' => []])->assertOk();
        $audit = DB::connection('mysql')->table('user_audit_log')->where('target_id', $target->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame(['Alpha'], json_decode($audit->before, true)['allowed_bereiche']);
        $this->assertSame([], json_decode($audit->after, true)['allowed_bereiche']);
        $this->assertSame('bereiche', json_decode($audit->before, true)['zugriff_modus']);
        $this->assertSame('alle', json_decode($audit->after, true)['zugriff_modus']);
    }

    public function test_other_tenants_users_and_roles_are_not_addressable(): void
    {
        $target = $this->user(['tenant_id' => 2]);
        $role = $this->role('foreign', ['dashboard.view'], 2);
        Sanctum::actingAs($this->user(['is_owner' => true, 'role' => 'tenant_admin', 'ui_role' => 'owner']));
        $this->getJson("/api/users/{$target->id}")->assertNotFound();
        $this->putJson("/api/users/{$target->id}", ['role' => 'admin'])->assertNotFound();
        $this->putJson("/api/roles/{$role->id}", ['permissions' => ['users.manage']])->assertNotFound();
        $this->deleteJson("/api/roles/{$role->id}")->assertNotFound();
    }
}
