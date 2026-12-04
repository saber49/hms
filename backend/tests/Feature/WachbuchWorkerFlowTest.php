<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Qm\Wachbuch\WachbuchblattController;
use App\Http\Controllers\Api\Qm\WorkerApp\WaWachbuchController;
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
            $t->boolean('aktiv')->default(true);
        });
        $s->create('einsaetze', function (Blueprint $t) {
            $t->string('einsatz_id')->primary();
            $t->string('obj_id');
            $t->date('datum');
            $t->string('ist_start')->nullable();
            $t->string('ist_ende')->nullable();
        });
        $s->create('einsatz_mitarbeiter', function (Blueprint $t) {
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

    private function workerRequest(array $body = [], string $method = 'POST'): Request
    {
        $request = Request::create('/api/worker-app/qm/wachbuch', $method, $body);
        $request->attributes->set('worker_dienst_nr', 'W2');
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
}
