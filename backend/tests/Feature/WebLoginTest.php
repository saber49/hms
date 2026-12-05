<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\TenantService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WebLoginTest extends TestCase
{
    private const LOGIN = '/api/web-login';
    private const PASSWORD = ' existing-pass ';
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'database.default' => 'mysql',
        ]);
        foreach (['mysql', 'tenant'] as $connection) {
            config(["database.connections.$connection" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($connection);
        }
        $central = Schema::connection('mysql');
        $central->create('tenants', function (Blueprint $t) {
            $t->id();
            foreach (['name', 'slug', 'database'] as $field) $t->string($field);
            $t->boolean('aktiv')->default(true);
        });
        (require database_path('migrations/2024_01_01_000002_create_central_users_table.php'))->up();
        $central->table('central_users', function (Blueprint $t) {
            $t->integer('tenant_id');
            $t->boolean('must_change_password')->default(false);
            $t->string('role')->default('user');
        });
        $password = Hash::make(self::PASSWORD);
        foreach (['alpha', 'bravo'] as $slug) $this->addTenant($slug, $password);
        DB::connection('mysql')->table('central_users')->insert([
            'tenant_id' => 1, 'name' => 'office', 'email' => 'office@example.test', 'password' => $password,
            'email_verified_at' => now(), 'must_change_password' => true,
        ]);
    }

    protected function tearDown(): void
    {
        TenantService::reset();
        foreach ($this->files as $file) unlink($file);
        parent::tearDown();
    }

    public function test_the_same_form_dispatches_each_existing_account_to_its_portal(): void
    {
        foreach ([
            ['office', 'office', '/change-password.php'],
            ['office@example.test', 'office', '/change-password.php'],
            ['worker@example.test', 'worker', '/worker/'],
            ['client', 'customer', '/alpha/kunden_portal.php'],
            ['partner', 'subcontractor', '/alpha/nu_portal.php'],
        ] as [$identifier, $portal, $redirect]) {
            $this->signIn($identifier)->assertOk()->assertJsonPath('portal', $portal)->assertJsonPath('redirect', $redirect)
                ->assertJsonStructure(['token'])->assertHeader('cache-control', 'no-store, private');
            $this->assertNull(TenantService::current());
        }
        $this->assertDatabaseCount('personal_access_tokens', 5);
    }

    public function test_an_ambiguous_login_never_checks_any_password_or_issues_a_token_until_scoped(): void
    {
        $this->inTenant('bravo', fn ($conn) => $conn->table('mitarbeiter')
            ->where('id', 1)->update(['email' => 'worker@example.test', 'password_hash' => Hash::make('different-password')]));
        $this->inTenant('alpha', fn ($conn) => $conn->table('kunden_portal_zugaenge')->where('id', 1)
            ->update(['username' => 'worker@example.test']));
        $this->signIn('worker@example.test')->assertConflict()->assertJsonPath('code', 'login_scope_required')
            ->assertJsonMissingPath('token')->assertJsonMissingPath('tenants');
        $this->signIn('worker@example.test', 'wrong-password', ['portal' => 'worker'])->assertConflict();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame(0, $this->inTenant('alpha', fn ($conn) => (int) $conn->table('kunden_portal_zugaenge')->value('fehlversuche')));

        $this->signIn('worker@example.test', self::PASSWORD, ['portal' => 'worker', 'tenant_slug' => 'bravo'])->assertUnauthorized();
        $worker = $this->signIn('worker@example.test', 'different-password', ['portal' => 'worker', 'tenant_slug' => 'bravo'])
            ->assertOk()->assertJsonPath('user.dienst_nr', 'BRAVO-1')->json('token');
        $this->getJson('/api/worker-app/qm/wachbuch', ['Authorization' => 'Bearer ' . $worker])
            ->assertForbidden()->assertJsonPath('must_change_password', true);
        $this->getJson('/api/kunden-portal/me', ['Authorization' => 'Bearer ' . $worker])->assertUnauthorized();
        $this->signIn('worker@example.test', self::PASSWORD, ['portal' => 'customer'])->assertOk()->assertJsonPath('portal', 'customer');
        $this->signIn('worker@example.test', self::PASSWORD)->assertTooManyRequests();
        $this->travel(61)->seconds();
        $this->signIn('worker@example.test', self::PASSWORD, ['tenant_slug' => 'no-company'])->assertUnauthorized();
        $this->travelBack();
    }

    public function test_customer_lockout_and_forced_password_change_remain_enforced(): void
    {
        $this->inTenant('alpha', fn ($conn) => $conn->table('kunden_portal_zugaenge')->update([
            'fehlversuche' => 3, 'passwort_aendern' => 1,
        ]));
        $this->signIn('client', 'incorrect')->assertUnauthorized();
        $this->assertSame(4, $this->inTenant('alpha', fn ($conn) => (int) $conn->table('kunden_portal_zugaenge')->value('fehlversuche')));
        $token = $this->signIn('client')->assertOk()->assertJsonPath('passwort_aendern', true)->json('token');
        $this->getJson('/api/kunden-portal/einsaetze', ['Authorization' => 'Bearer ' . $token])->assertForbidden();
        $this->assertSame(0, $this->inTenant('alpha', fn ($conn) => (int) $conn->table('kunden_portal_zugaenge')->value('fehlversuche')));
        $this->inTenant('alpha', fn ($conn) => $conn->table('kunden_portal_zugaenge')->update(['gesperrt_seit' => now()]));
        $this->signIn('client')->assertStatus(423)->assertJsonMissingPath('token');
    }

    public function test_disabled_accounts_and_native_login_keep_their_existing_rules(): void
    {
        $this->postJson('/api/worker-app/auth/login', ['email' => 'worker@example.test', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('user.dienst_nr', 'ALPHA-1');
        $this->inTenant('alpha', fn ($conn) => $conn->table('mitarbeiter')->update(['app_zugang' => false]));
        $this->signIn('worker@example.test')->assertUnauthorized();
        $this->inTenant('alpha', fn ($conn) => $conn->table('nachunternehmer')->update(['portal_aktiv' => false]));
        $this->signIn('partner')->assertUnauthorized();
        DB::connection('mysql')->table('tenants')->where('slug', 'alpha')->update(['aktiv' => false]);
        $this->signIn('client')->assertUnauthorized();
        $this->signIn('office')->assertUnauthorized();
    }

    private function signIn(string $identifier, string $password = self::PASSWORD, array $scope = [])
    {
        return $this->postJson(self::LOGIN, $scope + ['login' => $identifier, 'password' => $password]);
    }

    private function inTenant(string $slug, callable $action): mixed
    {
        TenantService::switchToTenant(Tenant::where('slug', $slug)->firstOrFail());
        try {
            return $action(DB::connection('tenant'));
        } finally {
            TenantService::reset();
        }
    }

    private function addTenant(string $slug, string $password): void
    {
        $file = tempnam(sys_get_temp_dir(), 'web-login-test-');
        $this->files[] = $file;
        DB::connection('mysql')->table('tenants')->insert(['slug' => $slug, 'name' => ucfirst($slug), 'database' => $file]);
        $this->inTenant($slug, function ($db) use ($slug, $password) {
            $schema = Schema::connection('tenant');
            $schema->create('mitarbeiter', function (Blueprint $t) {
                $t->id();
                foreach (['dienst_nr', 'vorname', 'name', 'email', 'password_hash'] as $field) $t->string($field);
                foreach (['bereich', 'foto'] as $field) $t->string($field)->nullable();
                foreach (['aktiv', 'app_zugang', 'must_change_password'] as $field) $t->boolean($field)->default(true);
            });
            $db->table('mitarbeiter')->insert([
                'dienst_nr' => strtoupper($slug) . '-1', 'vorname' => 'Test', 'name' => 'Worker',
                'email' => ($slug === 'alpha' ? 'worker' : 'other') . '@example.test', 'password_hash' => $password,
            ]);
            if ($slug === 'bravo') return; // A tenant can have only worker accounts configured.
            $schema->create('kunden', fn (Blueprint $t) => [$t->string('kunde_id'), $t->boolean('aktiv')]);
            $schema->create('kunden_portal_zugaenge', function (Blueprint $t) {
                $t->id();
                foreach (['kunde_id', 'username', 'password'] as $field) $t->string($field);
                $t->boolean('aktiv');
                $t->boolean('passwort_aendern')->default(false);
                $t->integer('fehlversuche')->default(0);
                $t->timestamp('gesperrt_seit')->nullable();
                $t->timestamp('last_login_at')->nullable();
            });
            $schema->create('nachunternehmer', function (Blueprint $t) {
                $t->id();
                foreach (['nu_id', 'firmenname', 'portal_username', 'portal_password'] as $field) $t->string($field);
                $t->boolean('portal_aktiv');
            });
            $db->table('kunden')->insert(['kunde_id' => 'C1', 'aktiv' => true]);
            $db->table('kunden_portal_zugaenge')->insert([
                'kunde_id' => 'C1', 'aktiv' => true, 'username' => 'client', 'password' => $password,
            ]);
            $db->table('nachunternehmer')->insert([
                'nu_id' => 'NU1', 'firmenname' => 'Test NU', 'portal_username' => 'partner',
                'portal_password' => $password, 'portal_aktiv' => true,
            ]);
        });
    }
}
