<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTenantBoundary;
use App\Http\Middleware\QmTerminalAuth;
use App\Models\Tenant;
use App\Services\TenantService;
use App\Services\Qm\TerminalService;
use App\Http\Controllers\Api\Qm\WorkerApp\WaDienstanweisungController;
use App\Support\Qm\Qm;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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
            $schema->create('qm_terminals', function (Blueprint $t) {
                $t->id();
                $t->string('obj_id');
                $t->boolean('aktiv')->default(true);
                $t->timestamp('gesperrt_seit')->nullable();
                $t->string('betriebsart')->default('schicht');
                $t->string('leitung_dienst_nr')->nullable();
                $t->integer('kontext_version')->default(1);
                $t->string('kennung')->default('');
                $t->string('pin_hash')->nullable();
                $t->integer('fehlversuche')->default(0);
                $t->timestamp('letzte_anmeldung')->nullable();
                $t->timestamps();
            });
            $schema->create('qm_terminal_sitzungen', function (Blueprint $t) {
                $t->id();
                $t->integer('terminal_id');
                $t->string('token_hash');
                $t->string('dienst_nr')->nullable();
                $t->timestamp('wachperson_seit')->nullable();
                $t->timestamp('laeuft_ab');
                $t->timestamp('ende')->nullable();
                $t->timestamp('start')->nullable();
                $t->string('geraet')->nullable();
                $t->string('ip')->nullable();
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
            $schema->create('qm_terminal_zugaenge', function (Blueprint $t) {
                $t->id();
                $t->integer('terminal_id');
                $t->string('dienst_nr');
                $t->string('pin_hash')->nullable();
                $t->boolean('aktiv')->default(true);
                $t->integer('created_by')->nullable();
                $t->timestamps();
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

    private function callTerminal(string $token, ?string $worker = 'W1', ?callable $action = null, string $mode = 'wachperson')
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
        }, $mode);
    }

    private function objektbuch(string $name = 'A'): void
    {
        TenantService::switchToTenant($this->tenants[$name]);
        Qm::t('qm_terminals')->update(['betriebsart' => 'objektbuch', 'leitung_dienst_nr' => 'W1', 'kontext_version' => 2]);
        Qm::t('qm_terminal_zugaenge')->updateOrInsert(['terminal_id' => 1, 'dienst_nr' => 'W1'],
            ['pin_hash' => Hash::make('345678'), 'aktiv' => 1, 'created_at' => now(), 'updated_at' => now()]);
        Qm::t('qm_mitarbeiter_pins')->update(['gesperrt' => true, 'start_pin' => true]);
        DB::connection('mysql')->table('personal_access_tokens')->where('token', hash('sha256', "token-$name"))
            ->update(['abilities' => json_encode(['qm-terminal', 'tenant_id' => $this->tenants[$name]->id,
                'betriebsart' => 'objektbuch', 'kontext_version' => 2])]);
        TenantService::reset();
    }

    public function test_objektbuch_auth_uses_only_assigned_active_leader_without_personal_pin_or_schedule(): void
    {
        $this->objektbuch();
        $response = $this->callTerminal('token-A', 'W1', null, 'schreiber');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['tenant' => 'A', 'object' => 'O1', 'worker' => 'W1'], $response->getData(true));
        $this->assertSame(200, $this->callTerminal('token-B')->getStatusCode(), 'Other tenants keep the old guard flow');
        $this->assertNull(TenantService::current());
    }

    public function test_objektbuch_credentials_cannot_clock_in_switch_guards_or_forge_a_writer(): void
    {
        $this->objektbuch();
        $this->assertSame(403, $this->callTerminal('token-A')->getStatusCode());
        $this->assertSame(409, $this->callTerminal('token-A', 'W2', null, 'schreiber')->getStatusCode());
        $this->assertSame(409, $this->callTerminal('token-A', null, null, 'schreiber')->getStatusCode());
    }

    public function test_changed_mode_version_and_inactive_leader_invalidate_objektbuch_sessions(): void
    {
        $this->objektbuch();
        TenantService::switchToTenant($this->tenants['A']);
        Qm::t('qm_terminals')->update(['kontext_version' => 3]);
        TenantService::reset();
        $this->assertSame(401, $this->callTerminal('token-A', 'W1', null, 'schreiber')->getStatusCode());
        $this->objektbuch();
        TenantService::switchToTenant($this->tenants['A']);
        Qm::t('mitarbeiter')->update(['aktiv' => false]);
        TenantService::reset();
        $this->assertSame(401, $this->callTerminal('token-A', 'W1', null, 'schreiber')->getStatusCode());
        $this->assertNull(TenantService::current());
    }

    private function loginEinrichten(): void
    {
        $this->objektbuch();
        TenantService::switchToTenant($this->tenants['A']);
        (require database_path('migrations/tenant/2026_11_09_100000_qm_01_grundlagen.php'))->up();
        Qm::t('qm_terminals')->update(['kennung' => 'LEAD-A', 'pin_hash' => Hash::make('999999')]);
        TenantService::reset();
    }

    public function test_real_leader_login_issues_scoped_token_and_leader_pin_rotation_revokes_it(): void
    {
        $this->loginEinrichten();
        [$login, $error] = TerminalService::login('LEAD-A', '345678', null, null);
        $this->assertNull($error);
        $this->assertSame(200, $this->callTerminal($login['token'], 'W1', null, 'schreiber')->getStatusCode());
        TenantService::switchToTenant($this->tenants['A']);
        $terminal = Qm::t('qm_terminals')->first();
        $pin = \App\Services\Qm\ObjektbuchService::leitungZugang($terminal, 'W1', null);
        TenantService::reset();
        $this->assertSame(401, $this->callTerminal($login['token'], 'W1', null, 'schreiber')->getStatusCode());
        [$old, $error] = TerminalService::login('LEAD-A', '345678', null, null);
        $this->assertNull($old);
        $this->assertSame(401, $error[1]);
        [$next, $error] = TerminalService::login('LEAD-A', $pin, null, null);
        $this->assertNull($error);
        $this->assertSame(200, $this->callTerminal($next['token'], 'W1', null, 'schreiber')->getStatusCode());
    }

    public function test_two_leaders_have_independent_credentials_and_revocation_is_surgical(): void
    {
        $this->loginEinrichten();
        TenantService::switchToTenant($this->tenants['A']);
        Qm::t('mitarbeiter')->insert(['dienst_nr' => 'W2']);
        $terminal = Qm::t('qm_terminals')->first();
        $pin2 = \App\Services\Qm\ObjektbuchService::leitungZugang($terminal, 'W2', null);
        TenantService::reset();
        // Both leaders log in with their own PINs; each session carries its own writer.
        [$login1] = TerminalService::login('LEAD-A', '345678', null, null);
        [$login2] = TerminalService::login('LEAD-A', $pin2, null, null);
        $this->assertSame('W1', $this->callTerminal($login1['token'], 'W1', null, 'schreiber')->getData(true)['worker']);
        $this->assertSame('W2', $this->callTerminal($login2['token'], 'W2', null, 'schreiber')->getData(true)['worker']);
        // Leader tokens are not interchangeable.
        $this->assertSame(409, $this->callTerminal($login1['token'], 'W2', null, 'schreiber')->getStatusCode());
        // Revoking W1 ends only his session — W2 keeps writing in the same book.
        TenantService::switchToTenant($this->tenants['A']);
        \App\Services\Qm\ObjektbuchService::leitungEntfernen(Qm::t('qm_terminals')->first(), 'W1', null);
        TenantService::reset();
        $this->assertSame(401, $this->callTerminal($login1['token'], 'W1', null, 'schreiber')->getStatusCode());
        $this->assertSame(200, $this->callTerminal($login2['token'], 'W2', null, 'schreiber')->getStatusCode());
        // The legacy terminal PIN never grants objektbuch access.
        [$none, $error] = TerminalService::login('LEAD-A', '999999', null, null);
        $this->assertNull($none);
        $this->assertSame(401, $error[1]);
    }

    public function test_pin_rotated_during_discovery_cannot_issue_a_fresh_valid_session(): void
    {
        $this->loginEinrichten();
        $hasher = Hash::getFacadeRoot();
        $newHash = $hasher->make('654321');
        $checks = 0;
        Hash::shouldReceive('check')->twice()->andReturnUsing(function ($pin, $hash) use ($hasher, $newHash, &$checks) {
            if (++$checks === 1) {
                TenantService::switchToTenant($this->tenants['A']);
                Qm::t('qm_terminal_zugaenge')->update(['pin_hash' => $newHash]);
            }
            return $hasher->check($pin, $hash);
        });
        [$login, $error] = TerminalService::login('LEAD-A', '345678', null, null);
        $this->assertNull($login);
        $this->assertSame(401, $error[1]);
        TenantService::switchToTenant($this->tenants['A']);
        $this->assertSame(1, Qm::t('qm_terminal_sitzungen')->count());
    }

    public function test_leader_can_read_only_assigned_site_instructions_without_a_schedule_and_links_revoke(): void
    {
        $this->loginEinrichten();
        TenantService::switchToTenant($this->tenants['A']);
        Schema::connection('tenant')->create('objekte', function (Blueprint $t) {
            $t->string('obj_id');
            foreach (['objektname', 'art', 'adresse', 'plz', 'stadt'] as $field) $t->string($field)->default('');
        });
        (require database_path('migrations/tenant/2026_11_09_100200_qm_03_dienstanweisungen.php'))->up();
        foreach (['O1', 'O2'] as $object) {
            Qm::t('objekte')->insert(['obj_id' => $object, 'objektname' => $object]);
            Qm::t('qm_dienstanweisungen')->insert(['obj_id' => $object, 'version' => 1, 'status' => 'freigegeben',
                'gueltig_ab' => Qm::heute(), 'kurz' => '[]', 'pdf_pfad' => 'da/test.pdf', 'token' => str_repeat($object, 24)]);
        }
        TenantService::reset();
        $controller = new WaDienstanweisungController();
        $data = $this->callTerminal('token-A', 'W1', fn ($r) => $controller->index($r), 'schreiber')->getData(true);
        $this->assertSame(['O1'], array_column($data['dienstanweisungen'], 'obj_id'));
        $link = $this->callTerminal('token-A', 'W1', fn ($r) => $controller->link($r, 1), 'schreiber')->getData(true)['url'];
        $this->assertStringContainsString('terminal=1', $link);
        $this->assertStringContainsString('v=2', $link);
        Storage::fake('local');
        Storage::disk('local')->put('da/test.pdf', '%PDF-1.7 Test');
        $request = Request::create($link);
        app()->instance('request', $request);
        $this->assertSame(200, $controller->signiert($request, $this->tenants['A']->id, 1, 'W1')->getStatusCode());
        Qm::t('qm_terminals')->update(['kontext_version' => 3]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $controller->signiert($request, $this->tenants['A']->id, 1, 'W1');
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
