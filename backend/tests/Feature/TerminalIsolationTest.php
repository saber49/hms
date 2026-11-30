<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTenantBoundary;
use App\Http\Middleware\QmTerminalAuth;
use App\Models\Tenant;
use App\Services\TenantService;
use App\Support\Qm\Qm;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TerminalIsolationTest extends TestCase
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
        });
        foreach (['A', 'B'] as $name) {
            $file = tempnam(sys_get_temp_dir(), 'qm-isolation-');
            $this->files[] = $file;
            $tenant = Tenant::create(['name' => $name, 'slug' => strtolower($name), 'database' => $file, 'aktiv' => true]);
            $this->tenants[$name] = $tenant;
            TenantService::switchToTenant($tenant);
            $schema = Schema::connection('tenant');
            $schema->create('qm_terminals', function (Blueprint $t) {
                $t->id();
                $t->string('obj_id');
                $t->boolean('aktiv')->default(true);
                $t->timestamp('gesperrt_seit')->nullable();
            });
            $schema->create('qm_terminal_sitzungen', function (Blueprint $t) {
                $t->id();
                $t->integer('terminal_id');
                $t->string('token_hash');
                $t->string('dienst_nr')->nullable();
                $t->timestamp('wachperson_seit')->nullable();
                $t->timestamp('laeuft_ab');
                $t->timestamp('ende')->nullable();
            });
            $schema->create('mitarbeiter', function (Blueprint $t) {
                $t->id();
                $t->string('dienst_nr');
                $t->boolean('aktiv')->default(true);
            });
            $schema->create('qm_mitarbeiter_pins', function (Blueprint $t) {
                $t->id();
                $t->string('dienst_nr');
                $t->boolean('gesperrt')->default(false);
                $t->boolean('start_pin')->default(false);
            });
            // Deliberately collide every local ID, Objekt and worker number.
            Qm::t('qm_terminals')->insert(['id' => 1, 'obj_id' => 'O1']);
            Qm::t('qm_terminal_sitzungen')->insert([
                'id' => 1, 'terminal_id' => 1, 'token_hash' => hash('sha256', "token-$name"),
                'dienst_nr' => 'W1', 'laeuft_ab' => now()->addHour(),
            ]);
            Qm::t('mitarbeiter')->insert(['id' => 1, 'dienst_nr' => 'W1']);
            Qm::t('qm_mitarbeiter_pins')->insert(['dienst_nr' => 'W1']);
            DB::connection('mysql')->table('personal_access_tokens')->insert([
                'tokenable_type' => 'qm_terminal', 'tokenable_id' => 1, 'token' => hash('sha256', "token-$name"),
                'abilities' => json_encode(['qm-terminal', 'tenant_id' => $tenant->id]), 'expires_at' => now()->addHour(),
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

    private function callTerminal(string $token, ?string $worker = 'W1', ?callable $action = null)
    {
        $request = Request::create('/api/qm-terminal/wachbuch', 'GET');
        $request->headers->set('Authorization', 'Bearer ' . $token);
        if ($worker !== null) $request->headers->set('X-QM-Wachperson', $worker);
        app()->instance('request', $request);
        return (new QmTerminalAuth())->handle($request, function ($request) use ($action) {
            return (new EnsureTenantBoundary())->handle($request, $action ?? function ($request) {
                return response()->json([
                    'tenant' => TenantService::assertActive()->name,
                    'object' => $request->attributes->get('qm_terminal_obj'),
                    'worker' => $request->attributes->get('worker_dienst_nr'),
                ]);
            });
        }, 'wachperson');
    }

    public function test_alternating_tenants_with_colliding_ids_stay_isolated_in_one_process(): void
    {
        foreach (['A', 'B', 'A', 'B'] as $name) {
            $response = $this->callTerminal("token-$name");
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(['tenant' => $name, 'object' => 'O1', 'worker' => 'W1'], $response->getData(true));
            $this->assertNull(TenantService::current());
            $this->assertNull(config('database.connections.tenant.database'));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_token_cannot_be_rebound_to_colliding_session_in_another_tenant(): void
    {
        DB::connection('mysql')->table('personal_access_tokens')->where('token', hash('sha256', 'token-A'))->update([
            'abilities' => json_encode(['qm-terminal', 'tenant_id' => $this->tenants['B']->id]),
        ]);
        $this->assertSame(401, $this->callTerminal('token-A')->getStatusCode());
        $this->assertNull(TenantService::current());
    }

    public function test_guard_change_or_missing_guard_header_is_rejected_before_controller(): void
    {
        foreach ([null, 'W2'] as $worker) {
            $called = false;
            $response = $this->callTerminal('token-A', $worker, function () use (&$called) {
                $called = true;
                return response()->json([]);
            });
            $this->assertSame(409, $response->getStatusCode());
            $this->assertFalse($called);
            $this->assertNull(TenantService::current());
        }
    }

    public function test_invalid_token_clears_preexisting_tenant_state(): void
    {
        TenantService::switchToTenant($this->tenants['B']);
        $this->assertSame(401, $this->callTerminal('invalid-token')->getStatusCode());
        $this->assertNull(TenantService::current());
    }

    public function test_exception_cannot_leave_tenant_state_for_next_request(): void
    {
        try {
            $this->callTerminal('token-A', 'W1', fn () => throw new \RuntimeException('test exception'));
            $this->fail('Expected controller exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('test exception', $e->getMessage());
        }
        $this->assertNull(TenantService::current());
        $this->assertSame('B', $this->callTerminal('token-B')->getData(true)['tenant']);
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
        Qm::t('qm_terminals')->get();
    }

    public function test_offline_namespace_is_stable_but_separates_tenants_guards_objects_and_app(): void
    {
        TenantService::switchToTenant($this->tenants['A']);
        $owner = Qm::offlineOwner('W1', 'O1');
        $this->assertSame($owner, Qm::offlineOwner('W1', 'O1'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $owner);
        $this->assertNotSame($owner, Qm::offlineOwner('W2', 'O1'));
        $this->assertNotSame($owner, Qm::offlineOwner('W1', 'O2'));
        $this->assertNotSame($owner, Qm::offlineOwner('W1', null));
        TenantService::switchToTenant($this->tenants['B']);
        $this->assertNotSame($owner, Qm::offlineOwner('W1', 'O1'));
    }

    public function test_pdf_rate_limits_are_not_shared_by_tenants_behind_one_ip(): void
    {
        $limiter = RateLimiter::limiter('qm-pdf');
        $keys = [];
        foreach ($this->tenants as $name => $tenant) {
            $request = Request::create('/api/qm-terminal/wachbuch/pdf', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.1']);
            $request->attributes->set('tenant_id', $tenant->id);
            $request->headers->set('Authorization', 'Bearer token-' . $name);
            $limit = $limiter($request);
            $this->assertSame(10, $limit->maxAttempts);
            $keys[] = $limit->key;
        }
        $this->assertNotSame($keys[0], $keys[1]);
    }
}
