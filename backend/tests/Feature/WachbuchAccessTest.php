<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTenantBoundary;
use App\Models\Tenant;
use App\Services\TenantService;
use App\Support\Qm\Qm;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class WachbuchAccessTest extends TestCase
{
    private array $files = [];
    private array $tenants = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'mysql', 'app.key' => 'base64:' . base64_encode(str_repeat('q', 32))]);
        foreach (['mysql', 'tenant'] as $name) {
            config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($name);
        }
        Schema::connection('mysql')->create('tenants', function (Blueprint $t) {
            $t->id();
            foreach (['name', 'slug', 'database'] as $field) $t->string($field);
            $t->boolean('aktiv')->default(true);
            $t->timestamps();
        });
        Schema::connection('mysql')->create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('tokenable_type');
            $t->integer('tokenable_id');
            $t->string('token');
            $t->text('abilities');
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->string('name')->default('');
            $t->timestamps();
        });
        foreach (['A', 'B'] as $name) {
            $file = tempnam(sys_get_temp_dir(), 'qm-isolation-');
            $this->files[] = $file;
            $tenant = Tenant::create(['name' => $name, 'slug' => strtolower($name), 'database' => $file, 'aktiv' => true]);
            $this->tenants[$name] = $tenant;
            TenantService::switchToTenant($tenant);
            $schema = Schema::connection('tenant');
            $schema->create('mitarbeiter', function (Blueprint $t) {
                $t->id();
                $t->string('dienst_nr');
                $t->boolean('aktiv')->default(true);
                $t->boolean('app_zugang')->default(true);
            });
            $schema->create('qm_objekt_einstellungen', fn (Blueprint $t) => $t->id());
            $schema->create('zeiterfassung', function (Blueprint $t) {
                $t->string('einsatz_id');
                $t->string('dienst_nr');
                $t->string('status');
                $t->timestamp('clock_in');
            });
            $schema->create('einsaetze', function (Blueprint $t) {
                $t->string('einsatz_id');
                $t->string('obj_id');
                $t->date('datum')->nullable();
                $t->string('ist_start');
                $t->string('ist_ende');
            });
            $schema->create('objekte', function (Blueprint $t) {
                $t->string('obj_id');
                $t->string('objektname');
            });
            Qm::t('mitarbeiter')->insert(['id' => 1, 'dienst_nr' => 'W1']);
            DB::connection('mysql')->table('personal_access_tokens')->insert([
                'tokenable_type' => 'qm_terminal', 'tokenable_id' => 1, 'token' => hash('sha256', "token-$name"),
                'abilities' => json_encode(['qm-terminal', 'tenant_id' => $tenant->id]), 'expires_at' => now()->addHour(),
            ]);
            DB::connection('mysql')->table('personal_access_tokens')->insert([
                'tokenable_type' => 'worker', 'tokenable_id' => 1, 'token' => hash('sha256', "worker-$name"),
                'abilities' => json_encode(['tenant_id' => $tenant->id]), 'expires_at' => now()->addHour(),
            ]);
        }
        TenantService::reset();
    }

    protected function tearDown(): void
    {
        TenantService::reset();
        foreach ($this->files as $file) {
            if (is_file($file)) unlink($file);
        }
        parent::tearDown();
    }

    public function test_terminal_and_pin_routes_are_gone_and_terminal_tokens_cannot_enter_worker_flow(): void
    {
        $this->postJson('/api/qm-terminal/login')->assertNotFound();
        $this->getJson('/api/qm-terminal/wachbuch', ['Authorization' => 'Bearer token-A'])->assertNotFound();
        $this->getJson('/api/qm/terminals')->assertNotFound();
        $this->getJson('/api/qm/pins')->assertNotFound();
        $this->postJson('/api/worker-app/qm/pin')->assertNotFound();
        $this->getJson('/api/worker-app/qm/wachbuch', ['Authorization' => 'Bearer token-A'])->assertUnauthorized();
        $oldLink = URL::temporarySignedRoute('qm.da.pdf', now()->addMinutes(10), ['t' => $this->tenants['A']->id, 'da' => 1, 'dn' => 'W1', 'q' => 'terminal']);
        $this->getJson($oldLink)->assertNotFound();
    }

    public function test_worker_route_keeps_companies_with_the_same_worker_id_separate(): void
    {
        $owners = [];
        foreach (['A', 'B', 'A'] as $name) {
            $owner = $this->getJson('/api/worker-app/qm/wachbuch', ['Authorization' => "Bearer worker-$name"])
                ->assertOk()->assertJsonPath('aktiv', false)->json('offline_owner');
            if (isset($owners[$name])) $this->assertSame($owners[$name], $owner);
            $owners[$name] = $owner;
        }
        $this->assertNotSame($owners['A'], $owners['B']);
    }

    public function test_boundary_rejects_missing_identity_and_mismatched_database_configuration(): void
    {
        foreach (['missing', 'wrong-id', 'wrong-db'] as $case) {
            TenantService::switchToTenant($this->tenants['A']);
            $request = Request::create('/api/qm/test');
            if ($case !== 'missing') $request->attributes->set('tenant_id', $this->tenants[$case === 'wrong-id' ? 'B' : 'A']->id);
            if ($case === 'wrong-db') config(['database.connections.tenant.database' => $this->tenants['B']->database]);
            $response = (new EnsureTenantBoundary())->handle($request, fn () => response()->json(['leak' => true]));
            $this->assertSame(500, $response->getStatusCode());
            $this->assertNull(TenantService::current());
        }
    }

    public function test_qm_queries_fail_closed_without_active_tenant(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tenant context is not active');
        Qm::t('mitarbeiter')->get();
    }

    public function test_offline_namespace_preserves_existing_workers_and_separates_accounts(): void
    {
        TenantService::switchToTenant($this->tenants['A']);
        $owner = Qm::offlineOwner('W1');
        $this->assertSame(hash_hmac('sha256', json_encode(['qm-offline-v1', $this->tenants['A']->id, 'W1', null]), config('app.key')), $owner);
        $this->assertNotSame($owner, Qm::offlineOwner('W2'));
        TenantService::switchToTenant($this->tenants['B']);
        $this->assertNotSame($owner, Qm::offlineOwner('W1'));
    }
}
