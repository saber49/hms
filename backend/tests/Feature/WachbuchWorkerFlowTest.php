<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Qm\Objekte\ObjektController;
use App\Http\Controllers\Api\Qm\Wachbuch\LeitstandController;
use App\Http\Controllers\Api\Qm\Wachbuch\WachbuchblattController;
use App\Http\Controllers\Api\Qm\WorkerApp\WaDienstanweisungController;
use App\Http\Controllers\Api\Qm\WorkerApp\WaWachbuchController;
use App\Http\Controllers\Api\WorkerAppZeitController;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Services\Qm\WachbuchService;
use App\Services\Qm\WachbuchTagesbericht;
use App\Services\TenantService;
use App\Support\BereichScope;
use App\Support\Qm\Qm;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class WachbuchWorkerFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'UTC'));
        config(['database.default' => 'mysql', 'app.key' => 'base64:' . base64_encode(str_repeat('o', 32))]);
        foreach (['mysql', 'tenant'] as $name) {
            config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($name);
        }
        $tenant = new Tenant(['name' => 'Objektbuch Test', 'slug' => 'objektbuch', 'database' => ':memory:', 'aktiv' => true]);
        $tenant->id = 1;
        TenantService::switchToTenant($tenant);
        BereichScope::invalidateStaticCache();
        Schema::connection('mysql')->create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('tokenable_type');
            $t->integer('tokenable_id');
            $t->string('token')->default('');
            $t->text('abilities')->nullable();
            $t->timestamp('expires_at')->nullable();
        });
        Schema::connection('mysql')->create('central_users', function (Blueprint $t) {
            $t->id();
            $t->integer('tenant_id');
            foreach (['name', 'full_name', 'email'] as $field) $t->string($field)->default('');
            $t->boolean('aktiv')->default(true);
        });
        $s = Schema::connection('tenant');
        $s->create('kunden', function (Blueprint $t) {
            $t->string('kunde_id')->primary();
            $t->string('kundenname');
        });
        $s->create('objekte', function (Blueprint $t) {
            $t->string('obj_id')->primary();
            $t->string('kunden_id');
            $t->string('objektname');
            $t->string('art')->nullable();
            $t->boolean('aktiv')->default(true);
            foreach (['adresse', 'plz', 'stadt', 'ansprechpartner', 'kontakt_telefon'] as $field) $t->string($field)->nullable();
        });
        $s->create('mitarbeiter', function (Blueprint $t) {
            $t->id();
            $t->string('dienst_nr')->unique();
            $t->string('vorname');
            $t->string('name');
            $t->string('foto')->nullable();
            $t->boolean('aktiv')->default(true);
        });
        $s->create('einsaetze', function (Blueprint $t) {
            $t->string('einsatz_id')->primary();
            $t->string('obj_id');
            $t->date('datum');
            $t->string('ist_start')->nullable();
            $t->string('ist_ende')->nullable();
            $t->string('pruefung')->nullable();
            $t->string('hms_bestaetigt')->nullable();
            $t->timestamp('bestell_storno_at')->nullable();
            $t->integer('pause_minuten')->default(0);
            $t->integer('gesetzl_pause')->default(0);
        });
        $s->create('einsatz_mitarbeiter', function (Blueprint $t) {
            $t->id();
            $t->string('einsatz_id');
            $t->string('dienst_nr');
        });
        $s->create('zeiterfassung', function (Blueprint $t) {
            $t->id();
            $t->string('einsatz_id');
            $t->string('dienst_nr');
            $t->string('status');
            $t->timestamp('clock_in')->nullable();
            $t->timestamp('clock_out')->nullable();
            $t->timestamp('clock_in_real')->nullable();
            $t->timestamp('clock_out_real')->nullable();
            $t->string('geo_in')->nullable();
            $t->string('geo_out')->nullable();
            $t->text('notiz')->nullable();
            $t->integer('pause_total')->default(0);
        });
        foreach ([
            '2026_11_09_100000_qm_01_grundlagen.php', '2026_11_09_100100_qm_02_wachbuch.php',
            '2026_11_09_100200_qm_03_dienstanweisungen.php', '2026_11_09_100300_qm_04_terminal_pin.php',
            '2026_11_23_100000_qm_08_tagesberichte.php', '2026_12_01_010000_qm_objektbuch_terminal.php',
            '2026_12_02_010000_qm_terminal_leitungen.php',
        ] as $file) (require database_path('migrations/tenant/' . $file))->up();
        Qm::t('kunden')->insert(['kunde_id' => 'K1', 'kundenname' => 'Kunde']);
        foreach (['OA', 'OB'] as $obj) {
            Qm::t('objekte')->insert(['obj_id' => $obj, 'kunden_id' => 'K1', 'objektname' => $obj]);
            Qm::t('qm_objekt_einstellungen')->insert(['obj_id' => $obj, 'wachbuch_aktiv' => true]);
        }
        foreach (['W1', 'W2'] as $worker) Qm::t('mitarbeiter')->insert(['dienst_nr' => $worker, 'vorname' => 'Leitung', 'name' => $worker]);
        Qm::t('qm_terminals')->insert(['obj_id' => 'OA', 'kennung' => 'OA-TEST', 'pin_hash' => Hash::make('123456'),
            'betriebsart' => 'objektbuch', 'leitung_dienst_nr' => 'W1', 'kontext_version' => 2, 'objektbuch_ab' => now()]);
        Qm::t('qm_terminal_zugaenge')->insert(['terminal_id' => 1, 'dienst_nr' => 'W1', 'pin_hash' => Hash::make('123456'), 'aktiv' => 1]);
        Qm::t('qm_terminal_sitzungen')->insert(['terminal_id' => 1, 'token_hash' => hash('sha256', 'old-session'),
            'dienst_nr' => 'W1', 'laeuft_ab' => now()->addHours(12)]);
        Qm::forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantService::reset();
        parent::tearDown();
    }

    private function workerRequest(array $body = [], string $method = 'POST', string $worker = 'W2'): Request
    {
        $request = Request::create('/api/worker-app/qm/wachbuch', $method, $body);
        $request->attributes->set('worker_dienst_nr', $worker);
        app()->instance('request', $request);
        return $request;
    }

    public function test_worker_uses_own_shift_at_former_terminal_site_and_office_keeps_history(): void
    {
        $day = Qm::wachbuchTag();
        $legacy = Qm::t('qm_wb_blaetter')->insertGetId(['obj_id' => 'OA', 'datum' => $day]);
        $oldEntry = WachbuchService::append(Qm::t('qm_wb_blaetter')->find($legacy), ['art' => 'notiz', 'text' => 'Historischer Eintrag'],
            ['quelle' => 'terminal', 'dienst_nr' => 'W1', 'erfasst_von' => 'Leitung W1']);
        Qm::t('qm_wb_blaetter')->where('id', $legacy)->update(['objektbuch_tag' => $day, 'gegengezeichnet_am' => now()]);
        $snapshot = (array) Qm::t('qm_wb_blaetter')->find($legacy);
        Qm::t('einsaetze')->insert(['einsatz_id' => 'OA-SHIFT', 'obj_id' => 'OA', 'datum' => $day]);
        $worker = new WaWachbuchController();
        $this->assertFalse($worker->show($this->workerRequest([], 'GET'))->getData(true)['aktiv']);
        Qm::t('zeiterfassung')->insert(['einsatz_id' => 'OA-SHIFT', 'dienst_nr' => 'W2', 'status' => 'aktiv', 'clock_in' => now()]);
        WachbuchService::nachCheckIn('OA-SHIFT', 'W2', now(), now());
        $data = $worker->show($this->workerRequest([], 'GET'))->getData(true);
        $this->assertTrue($data['schreibbar']);
        $this->assertSame('OA', $data['schicht']['obj_id']);
        $this->assertSame(['dienstbeginn'], array_column($data['eintraege'], 'art'));

        $body = ['art' => 'notiz', 'text' => 'Kontrollgang abgeschlossen', 'einsatz_id' => 'OA-SHIFT'];
        $this->assertSame(409, $worker->store($this->workerRequest($body + ['objektbuch_datum' => $day]))->getStatusCode());
        $saved = $worker->store($this->workerRequest($body + ['dienst_nr' => 'W1', 'obj_id' => 'OB']))->getData(true)['eintrag'];
        $this->assertSame('W2', $saved['dienst_nr']);
        $this->assertSame('OA', $saved['obj_id']);
        $this->assertSame('app', $saved['quelle']);

        $office = WachbuchService::bueroBlatt('OA', $day);
        $this->assertNotEquals($legacy, $office->id);
        $this->assertSame($snapshot, (array) Qm::t('qm_wb_blaetter')->find($legacy));
        $draft = WachbuchTagesbericht::entwurf('OA', $day);
        $this->assertContains($legacy, array_column($draft['blatt_hashes'], 'id'));
        $this->assertContains($oldEntry->id, array_column($draft['eintraege'], 'id'));
        $this->assertContains($saved['id'], array_column($draft['eintraege'], 'id'));
    }

    public function test_migration_backfills_single_leader_credential_and_open_sessions(): void
    {
        // Simulate the pre-migration state: single-leader fields, no zugang rows.
        Qm::t('qm_terminal_zugaenge')->delete();
        Qm::t('qm_terminal_sitzungen')->update(['dienst_nr' => null]);
        $pinHash = Qm::t('qm_terminals')->first()->pin_hash;
        (require database_path('migrations/tenant/2026_12_02_010000_qm_terminal_leitungen.php'))->up();
        $zugang = Qm::t('qm_terminal_zugaenge')->where('terminal_id', 1)->where('dienst_nr', 'W1')->first();
        $this->assertNotNull($zugang);
        $this->assertTrue((bool) $zugang->aktiv);
        // The copied hash means an already issued PIN keeps working.
        $this->assertTrue(Hash::check('123456', $zugang->pin_hash));
        $this->assertSame($pinHash, $zugang->pin_hash);
        $this->assertSame('W1', Qm::t('qm_terminal_sitzungen')->first()->dienst_nr);
    }

    public function test_office_day_identifies_sheets_for_the_same_shift_without_grouping_office_records(): void
    {
        $day = Qm::wachbuchTag();
        Qm::t('einsaetze')->insert([
            'einsatz_id' => 'OA-SHIFT', 'obj_id' => 'OA', 'datum' => $day,
            'ist_start' => '06:00:00', 'ist_ende' => '14:00:00',
        ]);
        WachbuchService::blattFuerSchicht('OA-SHIFT', 'W1');
        WachbuchService::blattFuerSchicht('OA-SHIFT', 'W2');
        WachbuchService::bueroBlatt('OA', $day);
        $u = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $request = $this->workerRequest([], 'GET');
        $request->setUserResolver(fn () => $u);

        $payload = (new WachbuchblattController())->tag($request, 'OA', $day)->getData(true);
        $sheets = collect($payload['blaetter'])->keyBy('dienst_nr');
        $this->assertSame('OA-SHIFT', $sheets['W1']['einsatz_id']);
        $this->assertSame('OA-SHIFT', $sheets['W2']['einsatz_id']);
        $this->assertSame('06:00', $sheets['W1']['plan_von']);
        $this->assertSame('14:00', $sheets['W2']['plan_bis']);
        $this->assertNull($sheets['']['einsatz_id']);
    }

    public function test_only_assigned_worker_writes_and_next_writer_reads_completed_shifts_from_same_site_and_day(): void
    {
        (require database_path('migrations/tenant/2026_12_04_010000_add_wachbuch_schreiber_to_einsaetze.php'))->up();
        $day = Qm::wachbuchTag();
        $oldDay = Carbon::parse($day)->subDay()->toDateString();
        $office = new WachbuchblattController();
        $worker = new WaWachbuchController();
        $u = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $u->id = 1;
        $officeRequest = function (array $body = [], string $method = 'GET') use ($u) {
            $r = $this->workerRequest($body, $method);
            $r->setUserResolver(fn () => $u);
            return $r;
        };
        foreach ([
            ['FIRST', 'OA', $day, '06:00', '08:00', null],
            ['NEXT', 'OA', $day, '08:00', '14:00', null],
            ['OTHER', 'OB', $day, '06:00', '08:00', 'W1'],
            ['OLD', 'OA', $oldDay, '06:00', '08:00', 'W1'],
        ] as [$id, $obj, $date, $start, $end, $writer]) {
            Qm::t('einsaetze')->insert(['einsatz_id' => $id, 'obj_id' => $obj, 'datum' => $date, 'pruefung' => 'geplant',
                'ist_start' => $start, 'ist_ende' => $end, 'wachbuch_schreiber' => $writer]);
        }
        foreach ([['FIRST', 'W1'], ['NEXT', 'W1'], ['NEXT', 'W2'], ['OTHER', 'W1'], ['OLD', 'W1']] as [$id, $dn]) {
            Qm::t('einsatz_mitarbeiter')->insert(['einsatz_id' => $id, 'dienst_nr' => $dn]);
        }
        $days = $office->tage($officeRequest(['monat' => substr($day, 0, 7)]), 'OA')->getData(true)['tage'];
        $this->assertSame('geplant', $days[0]['status']);
        $this->assertCount(2, $office->tag($officeRequest(), 'OA', $day)->getData(true)['schichten']);
        $this->assertSame(404, $office->schreiber($officeRequest(['dienst_nr' => 'W1'], 'PUT'), 'OB', 'FIRST')->getStatusCode());
        $this->assertSame(422, $office->schreiber($officeRequest(['dienst_nr' => 'W2'], 'PUT'), 'OA', 'FIRST')->getStatusCode());
        $this->assertSame(200, $office->schreiber($officeRequest(['dienst_nr' => 'W1'], 'PUT'), 'OA', 'FIRST')->getStatusCode());
        $this->assertSame(200, $office->schreiber($officeRequest(['dienst_nr' => 'W2'], 'PUT'), 'OA', 'NEXT')->getStatusCode());

        foreach (['FIRST', 'OTHER', 'OLD'] as $id) {
            $sheet = WachbuchService::blattFuerSchicht($id, 'W1');
            WachbuchService::append($sheet, ['art' => 'notiz', 'text' => $id . ' note'], ['quelle' => 'app', 'dienst_nr' => 'W1']);
            Qm::t('qm_wb_blaetter')->where('id', $sheet->id)->update([
                'geoeffnet_am' => now()->subHours(3), 'geschlossen_am' => now()->subHours(2),
            ]);
        }
        foreach (['W1', 'W2'] as $dn) {
            Qm::t('zeiterfassung')->insert(['einsatz_id' => 'NEXT', 'dienst_nr' => $dn, 'status' => 'aktiv', 'clock_in' => now()]);
        }
        $denied = $worker->show($this->workerRequest([], 'GET', 'W1'))->getData(true);
        $this->assertFalse($denied['aktiv']);
        $this->assertArrayNotHasKey('vorherige_eintraege', $denied);
        $this->assertSame(403, $worker->store($this->workerRequest(['art' => 'notiz', 'text' => 'Denied'], 'POST', 'W1'))->getStatusCode());
        $data = $worker->show($this->workerRequest([], 'GET'))->getData(true);
        $this->assertTrue($data['schreibbar']);
        $this->assertSame(['FIRST note'], array_column($data['vorherige_eintraege'], 'text'));

        $team = ['einsatz_id' => 'NEXT', 'team' => ['On-site One', 'On-site Two']];
        $this->assertSame(403, $worker->teamSpeichern($this->workerRequest($team, 'PUT', 'W1'))->getStatusCode());
        $this->assertSame(200, $worker->teamSpeichern($this->workerRequest($team, 'PUT'))->getStatusCode());
        $this->assertSame($team['team'], $worker->show($this->workerRequest([], 'GET'))->getData(true)['team']);
        $this->assertSame($team['team'], collect($office->tag($officeRequest(), 'OA', $day)->getData(true)['schichten'])
            ->firstWhere('einsatz_id', 'NEXT')['team']);
        $this->assertSame(2, Qm::t('zeiterfassung')->where('einsatz_id', 'NEXT')->count());
        $this->assertSame(2, Qm::t('einsatz_mitarbeiter')->where('einsatz_id', 'NEXT')->count());
        $this->assertSame(200, $office->schreiber($officeRequest(['dienst_nr' => 'W1'], 'PUT'), 'OA', 'NEXT')->getStatusCode());
        $this->assertTrue($worker->show($this->workerRequest([], 'GET', 'W1'))->getData(true)['aktiv']);
        $this->assertFalse($worker->show($this->workerRequest([], 'GET', 'W2'))->getData(true)['aktiv']);
        $this->assertSame(200, $office->schreiber($officeRequest(['dienst_nr' => 'W2'], 'PUT'), 'OA', 'NEXT')->getStatusCode());
        Qm::t('einsatz_mitarbeiter')->where('einsatz_id', 'NEXT')->where('dienst_nr', 'W2')->delete();
        $this->assertFalse($worker->show($this->workerRequest([], 'GET'))->getData(true)['aktiv']);
    }

    public function test_calendar_uses_staffed_plans_and_keeps_unstaffed_history_readable(): void
    {
        $request = $this->workerRequest(['monat' => '2027-03'], 'GET');
        $user = new CentralUser(['tenant_id' => 1, 'name' => 'QMB', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $user->id = 1;
        $request->setUserResolver(fn () => $user);
        $office = new WachbuchblattController();
        $schema = Schema::connection('tenant');
        $schema->create('nu_schicht_positionen', function (Blueprint $t) {
            $t->id();
            $t->string('einsatz_id');
        });
        $schema->create('nu_portal_mitarbeiter', function (Blueprint $t) {
            $t->id();
            $t->string('vorname');
            $t->string('name');
            $t->string('foto')->nullable();
        });
        $schema->create('nu_position_zuweisungen', function (Blueprint $t) {
            $t->integer('position_id');
            $t->integer('nu_mitarbeiter_id');
        });

        Qm::t('mitarbeiter')->where('dienst_nr', 'W1')->update(['foto' => '/uploads/w1.jpg']);
        foreach ([
            ['STAFFED', 'OA', '2027-03-01', 'geplant', 'ausstehend', null],
            ['EMPTY', 'OA', '2027-03-02', null, 'ausstehend', null],
            ['CANCELLED', 'OA', '2027-03-03', null, 'ausstehend', now()],
            ['OTHER', 'OB', '2027-03-04', 'geplant', null, null],
            ['PENDING', 'OA', '2027-03-05', null, 'ausstehend', null],
            ['NU', 'OA', '2027-03-06', 'geplant', null, null],
            ['REJECTED', 'OA', '2027-03-08', 'geplant', 'nein', null],
        ] as [$id, $obj, $date, $status, $approval, $cancelled]) {
            Qm::t('einsaetze')->insert(['einsatz_id' => $id, 'obj_id' => $obj, 'datum' => $date,
                'pruefung' => $status, 'hms_bestaetigt' => $approval, 'bestell_storno_at' => $cancelled]);
        }
        foreach (['STAFFED', 'CANCELLED', 'OTHER', 'PENDING', 'REJECTED'] as $id) {
            Qm::t('einsatz_mitarbeiter')->insert(['einsatz_id' => $id, 'dienst_nr' => 'W1']);
        }
        Qm::t('nu_schicht_positionen')->insert(['id' => 1, 'einsatz_id' => 'NU']);
        Qm::t('nu_portal_mitarbeiter')->insert(['id' => 1, 'vorname' => 'Externe', 'name' => 'Wache', 'foto' => '/uploads/nu.jpg']);
        Qm::t('nu_position_zuweisungen')->insert(['position_id' => 1, 'nu_mitarbeiter_id' => 1]);
        Qm::t('qm_wb_blaetter')->insert(['obj_id' => 'OA', 'datum' => '2027-03-07']);

        $days = array_column($office->tage($request, 'OA')->getData(true)['tage'], 'team_geplant', 'datum');
        $this->assertSame(['2027-03-07' => false, '2027-03-06' => true, '2027-03-05' => true, '2027-03-01' => true], $days);
        $this->assertSame(4, (int) $office->objekt($request, 'OA')->getData(true)['monate'][0]['tage']);
        $staff = $office->tag($request, 'OA', '2027-03-01')->getData(true)['schichten'][0]['geplantes_team'][0];
        $this->assertSame(['Leitung W1', '/uploads/w1.jpg', true], [$staff['name'], $staff['foto'], $staff['auswaehlbar']]);
        $external = $office->tag($request, 'OA', '2027-03-06')->getData(true)['schichten'][0]['geplantes_team'][0];
        $this->assertSame(['Externe Wache', '/uploads/nu.jpg', false], [$external['name'], $external['foto'], $external['auswaehlbar']]);

        (require database_path('migrations/tenant/2026_12_04_010000_add_wachbuch_schreiber_to_einsaetze.php'))->up();
        Qm::forget();
        $pendingDay = $office->tag($request, 'OA', '2027-03-05')->getData(true);
        $this->assertTrue($pendingDay['darf_schreiber_waehlen']);
        $this->assertSame(['W1'], array_column($pendingDay['schichten'][0]['geplantes_team'], 'dienst_nr'));
        $request->merge(['dienst_nr' => 'W1']);
        $this->assertSame(409, $office->schreiber($request, 'OA', 'CANCELLED')->getStatusCode());
        $this->assertSame(409, $office->schreiber($request, 'OA', 'REJECTED')->getStatusCode());
        $this->assertSame(200, $office->schreiber($request, 'OA', 'PENDING')->getStatusCode());
        $pending = Qm::t('einsaetze')->where('einsatz_id', 'PENDING')->first();
        $this->assertSame('W1', $pending->wachbuch_schreiber);
        $this->assertSame('ausstehend', $pending->hms_bestaetigt);
        $this->assertNull($pending->pruefung);
        $this->assertFalse((new WaWachbuchController())->show($this->workerRequest([], 'GET', 'W1'))->getData(true)['aktiv']);
    }

    public function test_activating_an_object_in_qm_lists_it_in_leitstand_without_a_shift(): void
    {
        $request = $this->workerRequest(['wachbuch_aktiv' => true], 'PUT');
        $user = new CentralUser(['tenant_id' => 1, 'name' => 'QMB', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $user->id = 1;
        $request->setUserResolver(fn () => $user);
        Qm::t('qm_objekt_einstellungen')->where('obj_id', 'OA')->update(['wachbuch_aktiv' => false]);
        $leitstand = new LeitstandController();
        $this->assertNotContains('OA', array_column($leitstand->index($request)->getData(true)['objekte'], 'obj_id'));
        $this->assertSame(200, (new ObjektController())->einstellung($request, 'OA')->getStatusCode());
        $this->assertContains('OA', array_column($leitstand->index($request)->getData(true)['objekte'], 'obj_id'));
    }

    public function test_default_writers_apply_at_first_check_in_without_changing_active_or_manual_assignments(): void
    {
        foreach ([
            '2026_12_04_010000_add_wachbuch_schreiber_to_einsaetze.php',
            '2026_12_05_030000_add_wachbuch_standards_to_qm_objekt_einstellungen.php',
            '2026_12_05_040000_add_wachbuch_zeitstandards_to_qm_objekt_einstellungen.php',
        ] as $file) (require database_path('migrations/tenant/' . $file))->up();
        config(['services.worker_geo.enforce' => false]);
        $day = Qm::wachbuchTag();
        foreach ([
            ['EARLY', 'OA', '05:00', '17:00', null, ['W1', 'W2']],
            ['LATE', 'OA', '17:00', '05:00', null, ['W1', 'W2']],
            ['MANUAL', 'OA', '05:00', '17:00', 'W2', ['W1', 'W2']],
            ['ABSENT', 'OA', '05:00', '17:00', null, ['W2']],
            ['NOON', 'OA', '12:00', '22:00', null, ['W1', 'W2']],
            ['NEXT_NOON', 'OA', '12:00', '22:00', null, ['W1', 'W2']],
            ['OTHER_END', 'OA', '12:00', '21:00', null, ['W1', 'W2']],
            ['NIGHT', 'OA', '23:00', '07:00', null, ['W1']],
            ['ANOTHER', 'OB', '05:00', '17:00', null, ['W1', 'W2']],
            ['STARTED', 'OA', '05:00', '17:00', null, ['W1', 'W2']],
        ] as [$id, $obj, $start, $end, $writer, $team]) {
            Qm::t('einsaetze')->insert(['einsatz_id' => $id, 'obj_id' => $obj,
                'datum' => $id === 'NEXT_NOON' ? Carbon::parse($day)->addDay()->toDateString() : $day, 'pruefung' => 'geplant',
                'ist_start' => $start, 'ist_ende' => $end, 'wachbuch_schreiber' => $writer]);
            foreach ($team as $dn) Qm::t('einsatz_mitarbeiter')->insert(['einsatz_id' => $id, 'dienst_nr' => $dn]);
        }
        Qm::t('zeiterfassung')->insert(['einsatz_id' => 'STARTED', 'dienst_nr' => 'W1', 'status' => 'beendet', 'clock_in' => now()->subHours(2)]);
        $office = new WachbuchblattController();
        $user = new CentralUser(['tenant_id' => 1, 'name' => 'QMB', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $user->id = 1;
        $req = function (array $body = []) use ($user) {
            $r = $this->workerRequest($body, $body ? 'PUT' : 'GET');
            $r->setUserResolver(fn () => $user);
            return $r;
        };
        Qm::t('qm_objekt_einstellungen')->where('obj_id', 'OA')->update(['wb_standard_frueh' => 'W1', 'wb_standard_abend' => 'W1']);
        $this->assertSame(422, $office->standardSchreiber($req(['standards' => ['12:00-22:00' => 'W2', '23:00-07:00' => 'W2']]), 'OA', $day)->getStatusCode());
        $this->assertNull(Qm::objektEinstellung('OA')->wb_standard_zeitfenster);
        $this->assertSame(422, $office->standardSchreiber($req(['standards' => ['03:00-05:00' => 'W1']]), 'OA', $day)->getStatusCode());
        $this->assertSame(200, $office->standardSchreiber($req(['standards' => [
            '12:00-22:00' => 'W2', '17:00-05:00' => 'W2', '23:00-07:00' => 'W1',
        ]]), 'OA', $day)->getStatusCode());

        $view = collect($office->tag($req(), 'OA', $day)->getData(true)['schichten'])->keyBy('einsatz_id');
        $this->assertSame('W1', $view['EARLY']['standard_vorgesehen']);
        $this->assertSame('W2', $view['LATE']['standard_vorgesehen']);
        $this->assertSame('12:00-22:00', $view['NOON']['standard_zeitfenster']);
        $this->assertSame('W2', $view['NOON']['standard_vorgesehen']);
        $this->assertSame('W1', $view['NIGHT']['standard_vorgesehen']);
        foreach (['MANUAL', 'ABSENT', 'OTHER_END', 'STARTED'] as $id) {
            $this->assertNull($view[$id]['standard_vorgesehen']);
        }
        foreach (['LATE', 'MANUAL', 'ABSENT', 'NEXT_NOON', 'OTHER_END', 'NIGHT', 'STARTED', 'ANOTHER'] as $id) {
            $obj = $id === 'ANOTHER' ? 'OB' : 'OA';
            DB::connection('tenant')->transaction(fn () => WachbuchService::standardBeimCheckIn($id, $obj));
        }
        $this->assertSame(['LATE' => 'W2', 'MANUAL' => 'W2', 'NEXT_NOON' => 'W2', 'NIGHT' => 'W1'], Qm::t('einsaetze')->whereNotNull('wachbuch_schreiber')
            ->orderBy('einsatz_id')->pluck('wachbuch_schreiber', 'einsatz_id')->all());

        $zeit = new WorkerAppZeitController();
        $this->assertSame(200, $zeit->clockIn($this->workerRequest(['einsatz_id' => 'EARLY']))->getStatusCode());
        $this->assertSame(200, $zeit->clockIn($this->workerRequest(['einsatz_id' => 'EARLY'], 'POST', 'W1'))->getStatusCode());
        $worker = new WaWachbuchController();
        $this->assertTrue($worker->show($this->workerRequest([], 'GET', 'W1'))->getData(true)['aktiv']);
        $this->assertFalse($worker->show($this->workerRequest([], 'GET', 'W2'))->getData(true)['aktiv']);

        $this->assertSame(200, $office->standardSchreiber($req(['standards' => ['05:00-17:00' => null, '17:00-05:00' => 'W1']]), 'OA', $day)->getStatusCode());
        $cfg = Qm::objektEinstellung('OA');
        $rules = WachbuchService::standardZeitfensterEinstellungen($cfg);
        $this->assertNull(WachbuchService::standardFuerSchicht($cfg, $rules, '05:00:00', '17:00:00'));
        $this->assertSame('W1', WachbuchService::standardFuerSchicht($cfg, $rules, '06:00', '18:00'));
        $this->assertTrue(WachbuchService::darfSchreiben('EARLY', 'W1'));
        $this->assertFalse(WachbuchService::darfSchreiben('EARLY', 'W2'));
        $this->assertSame('W2', Qm::t('einsaetze')->where('einsatz_id', 'LATE')->value('wachbuch_schreiber'));
    }

    public function test_office_day_pdf_uses_tagesbericht_even_without_report_requirement(): void
    {
        Qm::t('objekte')->where('obj_id', 'OA')->update(['art' => 'Objektschutz/Werkschutz']);
        $controller = new WachbuchblattController();
        $u = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $u->id = 1;
        $request = $this->workerRequest([], 'GET');
        $request->setUserResolver(fn () => $u);

        $renderer = Pdf::getFacadeRoot();
        Pdf::shouldReceive('loadView')->once()->withArgs(function ($view, $data) {
            $this->assertSame('pdf.wachbuch-tagesbericht', $view);
            $this->assertSame('OA', $data['daten']['obj_id']);
            $this->assertSame('Objektschutz/Werkschutz', $data['daten']['leistung']);
            $this->assertNull($data['version']);
            $this->assertIsString($data['zusammenfassung']);
            $this->assertStringContainsString('Vorkommnisse', $data['zusammenfassung']);
            return true;
        })->andReturnUsing(fn ($view, $data) => $renderer->loadView($view, $data));

        $this->assertSame(422, $controller->pdf($request, 'OA', '2026-99-99')->getStatusCode());
        $response = $controller->pdf($request, 'OA', Qm::wachbuchTag());
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('Entwurf.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_report_release_is_server_enforced_and_freezes_the_summary(): void
    {
        $u = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $u->id = 1;
        $controller = new WachbuchblattController();
        $request = $this->workerRequest(['ausnahme' => 'Erster leerer Bericht nach manueller Prüfung.']);
        $request->setUserResolver(fn () => $u);
        $datum = '2026-11-29';

        Qm::t('qm_objekt_einstellungen')->where('obj_id', 'OA')->update(['bericht_pflicht' => 1, 'bericht_ab' => '2026-11-30']);
        Qm::forget();
        $blocked = $controller->berichtFreigeben($request, 'OA', $datum);
        $this->assertSame(409, $blocked->getStatusCode());
        $this->assertSame(422, $controller->berichtFreigeben($request, 'OA', '2026-99-99')->getStatusCode());
        $this->assertNull(WachbuchTagesbericht::letzter('OA', $datum));
        try {
            WachbuchTagesbericht::freigeben('OA', $datum, $u, 'Direkter Service-Aufruf muss ebenfalls blockiert werden.');
            $this->fail('Direct service release must enforce the activation day');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('nicht aktiviert', $e->getMessage());
        }

        Qm::t('qm_objekt_einstellungen')->where('obj_id', 'OA')->update(['bericht_ab' => '2026-11-29']);
        Qm::forget();
        $response = $controller->berichtFreigeben($request, 'OA', $datum);
        $this->assertSame(200, $response->getStatusCode());
        $row = WachbuchTagesbericht::letzter('OA', $datum);
        $this->assertNotNull($row);
        $this->assertSame(hash('sha256', (string) $row->daten), $row->pruefsumme);
        $snapshot = WachbuchTagesbericht::snapshot($row);
        $this->assertArrayHasKey('zusammenfassung', $snapshot);
        $this->assertArrayNotHasKey('schluessel', $snapshot);
        $this->assertStringNotContainsString('Schlüssel', implode(' ', $snapshot['pruefung']));
        $this->assertStringContainsString('keine Vorkommnisse', $snapshot['zusammenfassung']);
        $customer = WachbuchTagesbericht::kundenSicht($snapshot);
        $this->assertSame($snapshot['zusammenfassung'], $customer['zusammenfassung']);
    }

    public function test_retired_key_entries_are_rejected_and_hidden_from_archived_report_views(): void
    {
        [, $errors] = WachbuchService::pruefeEintrag(['art' => 'schluessel', 'text' => 'K1']);
        $this->assertArrayHasKey('art', $errors);

        $archive = [
            'schluessel' => [['kennung' => 'K1']],
            'zusammenfassung' => 'Schlüssel vollständig.',
            'pruefung' => ['Schlüsselbestand fehlt.', 'Besucherabmeldung fehlt.'],
            'eintraege' => [
                ['id' => 1, 'art' => 'schluessel'],
                ['id' => 2, 'art' => 'berichtigung', 'ref_id' => 1],
                ['id' => 3, 'art' => 'notiz'],
            ],
        ];
        $view = WachbuchTagesbericht::ohneSchluessel($archive);
        $this->assertSame([3], array_column($view['eintraege'], 'id'));
        $this->assertSame(['Besucherabmeldung fehlt.'], $view['pruefung']);
        $this->assertStringNotContainsString('Schlüssel', $view['zusammenfassung']);
        $this->assertArrayHasKey('schluessel', $archive);
    }

    public function test_confirmation_only_unlocks_after_the_workers_pdf_get_succeeds(): void
    {
        Storage::fake('local');
        $day = Qm::heute();
        Qm::t('einsaetze')->insert(['einsatz_id' => 'OA-SHIFT', 'obj_id' => 'OA', 'datum' => $day]);
        foreach (['W1', 'W2'] as $dn) Qm::t('einsatz_mitarbeiter')->insert(['einsatz_id' => 'OA-SHIFT', 'dienst_nr' => $dn]);
        $id = Qm::t('qm_dienstanweisungen')->insertGetId(['obj_id' => 'OA', 'version' => 1, 'status' => 'freigegeben',
            'gueltig_ab' => $day, 'kurz' => '[]', 'pdf_pfad' => 'test.pdf', 'token' => str_repeat('d', 48)]);
        $controller = new WaDienstanweisungController();
        $linkRequest = $this->workerRequest([], 'GET');
        $linkRequest->attributes->set('tenant_id', 1);
        $this->assertSame(200, $controller->link($linkRequest, $id)->getStatusCode());
        try {
            $controller->pdf($this->workerRequest([], 'GET'), $id);
            $this->fail('Missing PDF did not return 404');
        } catch (NotFoundHttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        Storage::disk('local')->put('test.pdf', "%PDF-1.7\n");
        $this->assertSame(200, $controller->pdf($this->workerRequest([], 'HEAD'), $id)->getStatusCode());
        $this->assertTrue($controller->bestaetigen($this->workerRequest(), $id)->getData(true)['pdf_noetig']);
        $this->assertSame(0, Qm::t('qm_da_bestaetigungen')->count());

        $this->assertSame('application/pdf', $controller->pdf($this->workerRequest([], 'GET'), $id)->headers->get('Content-Type'));
        $this->assertNotNull($controller->index($this->workerRequest([], 'GET'))->getData(true)['dienstanweisungen'][0]['pdf_geoeffnet_am']);
        $this->assertSame(422, $controller->bestaetigen($this->workerRequest([], 'POST', 'W1'), $id)->getStatusCode());
        $this->assertSame(200, $controller->bestaetigen($this->workerRequest(), $id)->getStatusCode());
        $field = Qm::t('qm_da_bestaetigungen')->where('dienst_nr', 'W2');
        $confirmed = $field->value('bestaetigt_am');
        $this->assertNotNull($confirmed);
        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(200, $controller->bestaetigen($this->workerRequest(), $id)->getStatusCode());
        $this->assertSame($confirmed, $field->value('bestaetigt_am'));
    }

    public function test_attendance_requires_instruction_even_without_client_flag_and_handover_before_manual_checkout(): void
    {
        config(['services.worker_geo.enforce' => false]);
        $day = Qm::wachbuchTag();
        Qm::t('einsaetze')->insert(['einsatz_id' => 'OA-SHIFT', 'obj_id' => 'OA', 'datum' => $day,
            'pruefung' => 'geplant', 'ist_start' => '10:00', 'ist_ende' => '18:00']);
        Qm::t('einsatz_mitarbeiter')->insert(['einsatz_id' => 'OA-SHIFT', 'dienst_nr' => 'W2']);
        Qm::t('qm_dienstanweisungen')->insert(['obj_id' => 'OA', 'version' => 1, 'status' => 'freigegeben',
            'gueltig_ab' => $day, 'kurz' => '[]', 'pdf_pfad' => 'test.pdf', 'token' => str_repeat('d', 48)]);
        Qm::t('qm_objekt_einstellungen')->where('obj_id', 'OA')->update(['uebergabe_checkliste' => true]);
        Qm::forget();

        $zeit = new WorkerAppZeitController();
        $in = $zeit->clockIn($this->workerRequest(['einsatz_id' => 'OA-SHIFT']));
        $this->assertSame(409, $in->getStatusCode());
        $this->assertSame('OA', $in->getData(true)['da_sperre']['obj_id']);
        $this->assertSame(0, Qm::t('zeiterfassung')->count());

        Qm::t('zeiterfassung')->insert(['einsatz_id' => 'OA-SHIFT', 'dienst_nr' => 'W2', 'status' => 'aktiv', 'clock_in' => now()]);
        $sheet = WachbuchService::blattFuerSchicht('OA-SHIFT', 'W2');
        $out = $zeit->clockOut($this->workerRequest(['uebergabe' => 'Nur ein Text']));
        $this->assertSame(409, $out->getStatusCode());
        $this->assertTrue($out->getData(true)['uebergabe_fehlt']);
        $this->assertSame('aktiv', Qm::t('zeiterfassung')->value('status'));
        WachbuchService::append($sheet, ['art' => 'uebergabe', 'details' => [
            'vorgang' => 'uebergeben', 'funk_ok' => false, 'objekt_ok' => true,
        ]], ['quelle' => 'app', 'dienst_nr' => 'W2']);
        $out = $zeit->clockOut($this->workerRequest());
        $this->assertSame(200, $out->getStatusCode());
        $this->assertTrue($out->getData(true)['success']);
        $this->assertSame('beendet', Qm::t('zeiterfassung')->value('status'));
        $this->assertNotNull(Qm::t('qm_wb_blaetter')->where('id', $sheet->id)->value('geschlossen_am'));
    }

    public function test_office_counts_exclude_hidden_key_entries_and_their_corrections(): void
    {
        $day = Qm::wachbuchTag();
        $sheet = WachbuchService::bueroBlatt('OA', $day);
        $note = WachbuchService::append($sheet, ['art' => 'notiz', 'text' => 'Visible'], ['quelle' => 'buero']);
        $key = Qm::t('qm_wb_eintraege')->insertGetId(['obj_id' => 'OA', 'blatt_id' => $sheet->id, 'nr' => 2,
            'art' => 'schluessel', 'hash' => str_repeat('a', 64)]);
        Qm::t('qm_wb_eintraege')->insert(['obj_id' => 'OA', 'blatt_id' => $sheet->id, 'nr' => 3,
            'art' => 'berichtigung', 'ref_id' => $key, 'hash' => str_repeat('b', 64)]);
        Qm::t('qm_wb_fotos')->insert(['eintrag_id' => $key, 'pfad' => 'hidden.jpg']);

        $user = new CentralUser(['tenant_id' => 1, 'name' => 'Office', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $user->id = 1;
        $request = $this->workerRequest(['monat' => substr($day, 0, 7)], 'GET');
        $request->setUserResolver(fn () => $user);
        $controller = new WachbuchblattController();
        $this->assertSame(1, (int) $controller->objekt($request, 'OA')->getData(true)['monate'][0]['eintraege']);
        $counts = $controller->tage($request, 'OA')->getData(true)['tage'][0];
        $this->assertSame(1, $counts['eintraege']);
        $this->assertSame(0, $counts['fotos']);
        $this->assertSame([$note->id], array_column($controller->tag($request, 'OA', $day)->getData(true)['eintraege'], 'id'));
    }

    public function test_automatic_shift_end_records_the_missing_checklist_instead_of_blocking(): void
    {
        $day = Qm::wachbuchTag();
        Qm::t('einsaetze')->insert(['einsatz_id' => 'OA-SHIFT', 'obj_id' => 'OA', 'datum' => $day]);
        Qm::t('qm_objekt_einstellungen')->where('obj_id', 'OA')->update(['uebergabe_checkliste' => true]);
        Qm::forget();
        $sheet = WachbuchService::blattFuerSchicht('OA-SHIFT', 'W2');
        WachbuchService::nachCheckOut('OA-SHIFT', 'W2', now()->subMinutes(5), null, 'system');

        $this->assertNotNull(Qm::t('qm_wb_blaetter')->where('id', $sheet->id)->value('geschlossen_am'));
        $entry = WachbuchService::eintraege([$sheet->id])[0];
        $this->assertTrue($entry['details']['uebergabe_fehlt']);
        $this->assertFalse($entry['nachgereicht']);
        $this->assertContains('Automatisches Dienstende ohne dokumentierte Übergabe-Checkliste.',
            WachbuchTagesbericht::entwurf('OA', $day)['pruefung']);
    }
}
