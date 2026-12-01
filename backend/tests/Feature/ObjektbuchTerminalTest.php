<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Qm\Einstellungen\ZugaengeController;
use App\Http\Controllers\Api\Qm\Terminal\TerminalController;
use App\Http\Controllers\Api\Qm\WorkerApp\WaWachbuchController;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Services\Qm\ObjektbuchService;
use App\Services\Qm\WachbuchService;
use App\Services\TenantService;
use App\Support\BereichScope;
use App\Support\Qm\Qm;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ObjektbuchTerminalTest extends TestCase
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
        });
        foreach ([
            '2026_11_09_100000_qm_01_grundlagen.php', '2026_11_09_100100_qm_02_wachbuch.php',
            '2026_11_09_100200_qm_03_dienstanweisungen.php', '2026_11_09_100300_qm_04_terminal_pin.php',
            '2026_11_23_100000_qm_08_tagesberichte.php', '2026_12_01_010000_qm_objektbuch_terminal.php',
        ] as $file) (require database_path('migrations/tenant/' . $file))->up();
        Qm::t('kunden')->insert(['kunde_id' => 'K1', 'kundenname' => 'Kunde']);
        foreach (['OA', 'OB'] as $obj) {
            Qm::t('objekte')->insert(['obj_id' => $obj, 'kunden_id' => 'K1', 'objektname' => $obj]);
            Qm::t('qm_objekt_einstellungen')->insert(['obj_id' => $obj, 'wachbuch_aktiv' => true]);
        }
        foreach (['W1', 'W2'] as $worker) Qm::t('mitarbeiter')->insert(['dienst_nr' => $worker, 'vorname' => 'Leitung', 'name' => $worker]);
        Qm::t('qm_terminals')->insert(['obj_id' => 'OA', 'kennung' => 'OA-TEST', 'pin_hash' => Hash::make('123456'),
            'betriebsart' => 'objektbuch', 'leitung_dienst_nr' => 'W1', 'kontext_version' => 2, 'objektbuch_ab' => now()]);
        $this->neueSitzung();
        Qm::forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantService::reset();
        parent::tearDown();
    }

    private function neueSitzung(): void
    {
        Qm::t('qm_terminal_sitzungen')->insert(['terminal_id' => 1, 'token_hash' => hash('sha256', uniqid('', true)), 'laeuft_ab' => now()->addHours(12)]);
    }

    private function request(array $body = [], bool $terminal = true, string $method = 'POST', string $worker = 'W1'): Request
    {
        $r = Request::create('/api/qm-terminal/wachbuch', $method, $body);
        $r->attributes->set('worker_dienst_nr', $worker);
        if ($terminal) $r->attributes->add(['qm_objektbuch' => true, 'qm_terminal_obj' => 'OA',
            'qm_terminal' => Qm::t('qm_terminals')->first(),
            'qm_sitzung' => Qm::t('qm_terminal_sitzungen')->orderByDesc('id')->first()]);
        app()->instance('request', $r);
        return $r;
    }

    private function note(string $text = 'Objektnotiz', array $extra = []): array
    {
        return array_merge(['art' => 'notiz', 'text' => $text, 'client_uuid' => uniqid('note-', true),
            'objektbuch_datum' => Qm::wachbuchTag()], $extra);
    }

    private function expectHttp(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP ' . $status);
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }

    public function test_leader_writes_without_attendance_and_client_cannot_change_author_or_object(): void
    {
        $controller = new WaWachbuchController();
        $response = $controller->store($this->request($this->note('Gemeinsam', ['dienst_nr' => 'W2', 'obj_id' => 'OB', 'blatt_id' => 999])));
        $this->assertSame(200, $response->getStatusCode());
        $entry = Qm::t('qm_wb_eintraege')->first();
        $this->assertSame('OA', $entry->obj_id);
        $this->assertSame('W1', $entry->dienst_nr);
        $this->assertSame('Leitung W1', $entry->erfasst_von);
        $blatt = Qm::t('qm_wb_blaetter')->first();
        $this->assertNull($blatt->dienst_nr);
        $this->assertNull($blatt->einsatz_id);
        $this->assertSame(Qm::wachbuchTag(), $blatt->objektbuch_tag);
        $this->assertSame(0, Qm::t('zeiterfassung')->count());
        $status = (new TerminalController())->status($this->request([], true, 'GET'))->getData(true);
        $this->assertSame([], $status['geplant']);
        $this->assertNull($status['wachperson']);
        $this->assertSame('W1', $status['leitung']['dienst_nr']);
    }

    public function test_one_canonical_book_per_object_and_day_is_database_enforced(): void
    {
        $a = ObjektbuchService::blatt('OA', Qm::wachbuchTag());
        $b = ObjektbuchService::blatt('OA', Qm::wachbuchTag());
        $this->assertSame($a->id, $b->id);
        $this->assertSame($a->id, WachbuchService::bueroBlatt('OA', Qm::wachbuchTag())->id);
        try {
            Qm::t('qm_wb_blaetter')->insert(['obj_id' => 'OA', 'datum' => Qm::wachbuchTag(), 'objektbuch_tag' => Qm::wachbuchTag()]);
            $this->fail('Duplicate book must violate the unique index');
        } catch (QueryException $e) {
            $this->assertSame(1, Qm::t('qm_wb_blaetter')->count());
        }
    }

    public function test_partial_schema_fails_closed_and_migration_can_repair_a_missing_unique_index(): void
    {
        Schema::connection('tenant')->table('qm_wb_blaetter', fn (Blueprint $t) => $t->dropUnique('qm_objektbuch_tag_unique'));
        Qm::forget();
        $this->assertFalse(ObjektbuchService::bereit());
        $this->assertTrue(ObjektbuchService::aktiv('OA'));
        $this->expectHttp(409, fn () => ObjektbuchService::blatt('OA', Qm::wachbuchTag()));
        Qm::t('einsaetze')->insert(['einsatz_id' => 'E1', 'obj_id' => 'OA', 'datum' => Qm::heute()]);
        $this->assertNull(WachbuchService::blattFuerSchicht('E1', 'W2'));
        (require database_path('migrations/tenant/2026_12_01_010000_qm_objektbuch_terminal.php'))->up();
        Qm::forget();
        $this->assertTrue(ObjektbuchService::bereit());
    }

    public function test_employee_clock_in_hook_stops_personal_books_but_other_objects_keep_shift_mode(): void
    {
        foreach (['OA', 'OB'] as $obj) Qm::t('einsaetze')->insert(['einsatz_id' => $obj, 'obj_id' => $obj, 'datum' => Qm::heute()]);
        Qm::t('zeiterfassung')->insert(['einsatz_id' => 'OA', 'dienst_nr' => 'W2', 'status' => 'aktiv', 'clock_in' => now()]);
        $clock = (array) Qm::t('zeiterfassung')->first();
        WachbuchService::nachCheckIn('OA', 'W2', now(), now());
        $this->assertSame(0, Qm::t('qm_wb_blaetter')->count());
        $this->assertSame($clock, (array) Qm::t('zeiterfassung')->first());
        $this->assertNotNull(WachbuchService::blattFuerSchicht('OB', 'W2'));
        $data = (new WaWachbuchController())->show($this->request([], false, 'GET', 'W2'))->getData(true);
        $this->assertFalse($data['aktiv']);
        $this->assertStringContainsString('Teamleitung', $data['hinweis']);
        $response = (new WaWachbuchController())->store($this->request($this->note('Nicht erlaubt', ['einsatz_id' => 'OA']), false, 'POST', 'W2'));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(0, Qm::t('qm_wb_eintraege')->count());
    }

    public function test_cutover_preserves_signed_legacy_rows_and_leader_sees_one_combined_site_log(): void
    {
        $legacy = Qm::t('qm_wb_blaetter')->insertGetId(['obj_id' => 'OA', 'datum' => Qm::wachbuchTag(), 'dienst_nr' => 'W2',
            'einsatz_id' => 'OLD', 'gegengezeichnet_am' => now(), 'letzte_nr' => 0, 'letzter_hash' => null]);
        $snapshot = (array) Qm::t('qm_wb_blaetter')->find($legacy);
        (new WaWachbuchController())->store($this->request($this->note()));
        $data = (new WaWachbuchController())->show($this->request([], true, 'GET'))->getData(true);
        $this->assertTrue($data['objektbuch']);
        $this->assertTrue($data['schreibbar']);
        $this->assertCount(1, $data['eintraege']);
        $this->assertSame($snapshot, (array) Qm::t('qm_wb_blaetter')->find($legacy));
    }

    public function test_mode_and_leader_change_rotate_pin_end_sessions_and_partition_offline_evidence(): void
    {
        $controller = new WaWachbuchController();
        $oldRequest = $this->request($this->note());
        $oldOwner = Qm::offlineOwner('W1', 'OA', 2);
        $blatt = ObjektbuchService::blatt('OA', Qm::wachbuchTag());
        $pin = ObjektbuchService::modusSetzen(Qm::t('qm_terminals')->first(), 'objektbuch', 'W2', 2, null);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pin);
        $terminal = Qm::t('qm_terminals')->first();
        $this->assertTrue(Hash::check($pin, $terminal->pin_hash));
        $this->assertSame(3, $terminal->kontext_version);
        $this->assertNotNull(Qm::t('qm_terminal_sitzungen')->first()->ende);
        $this->expectHttp(409, fn () => $controller->store($oldRequest));
        $this->assertSame(0, Qm::t('qm_wb_eintraege')->count());
        $this->neueSitzung();
        $this->assertSame(200, $controller->store($this->request($this->note('Neue Leitung'), true, 'POST', 'W2'))->getStatusCode());
        $this->assertSame($blatt->id, Qm::t('qm_wb_eintraege')->first()->blatt_id);
        $this->assertNotSame($oldOwner, Qm::offlineOwner('W2', 'OA', 3));
        $this->assertNotSame($oldOwner, Qm::offlineOwner('W1', 'OA', 3));
        $this->assertNotSame($oldOwner, Qm::offlineOwner('W1', 'OA'));
        $this->assertNotSame($oldOwner, Qm::offlineOwner('W1', null));
        $this->expectHttp(409, fn () => ObjektbuchService::modusSetzen($terminal, 'schicht', null, 2, null));
        $this->assertStringNotContainsString($pin, (string) Qm::t('qm_verlauf')->first()->neu);
    }

    public function test_missing_book_day_and_legacy_shift_queue_are_never_silently_reassigned(): void
    {
        $controller = new WaWachbuchController();
        $this->expectHttp(409, fn () => $controller->store($this->request($this->note('Alt', ['einsatz_id' => 'OLD']))));
        $this->expectHttp(409, fn () => $controller->store($this->request($this->note('Ohne Datum', ['objektbuch_datum' => null]))));
        $this->assertSame(0, Qm::t('qm_wb_eintraege')->count());
    }

    public function test_retries_do_not_duplicate_entries_or_change_their_original_author(): void
    {
        $controller = new WaWachbuchController();
        $body = $this->note();
        $first = $controller->store($this->request($body))->getData(true)['eintrag'];
        $retry = $controller->store($this->request($body))->getData(true)['eintrag'];
        $this->assertSame($first['id'], $retry['id']);
        ObjektbuchService::modusSetzen(Qm::t('qm_terminals')->first(), 'objektbuch', 'W2', 2, null);
        $this->neueSitzung();
        $this->assertSame(409, $controller->store($this->request($body, true, 'POST', 'W2'))->getStatusCode());
        $this->assertSame(1, Qm::t('qm_wb_eintraege')->count());
        $this->assertSame('W1', Qm::t('qm_wb_eintraege')->first()->dienst_nr);
    }

    public function test_old_running_shift_can_finish_after_cutover_without_creating_another_book(): void
    {
        $id = Qm::t('qm_wb_blaetter')->insertGetId(['obj_id' => 'OA', 'datum' => Qm::wachbuchTag(), 'einsatz_id' => 'OLD', 'dienst_nr' => 'W2']);
        WachbuchService::nachCheckOut('OLD', 'W2', now());
        $this->assertNotNull(Qm::t('qm_wb_blaetter')->find($id)->geschlossen_am);
        $this->assertSame(1, Qm::t('qm_wb_blaetter')->count());
        $this->assertSame('dienstende', Qm::t('qm_wb_eintraege')->first()->art);
        $this->assertNull(WachbuchService::pruefeKette($id));
    }

    public function test_daily_rollover_read_only_history_and_bounded_offline_catchup(): void
    {
        $controller = new WaWachbuchController();
        $controller->store($this->request($this->note('Tag 1')));
        $oldDate = Qm::wachbuchTag();
        Carbon::setTestNow(Carbon::parse('2026-12-02 06:00:00', 'UTC'));
        $this->neueSitzung();
        $controller->store($this->request($this->note('Tag 2')));
        $this->assertSame(2, Qm::t('qm_wb_blaetter')->count());
        $data = $controller->show($this->request(['datum' => $oldDate], true, 'GET'))->getData(true);
        $this->assertFalse($data['schreibbar']);
        $this->assertSame(['Tag 1'], array_column($data['eintraege'], 'text'));
        $response = $controller->store($this->request($this->note('Offline Tag 1', ['objektbuch_datum' => $oldDate])));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['eintrag']['nachgereicht']);
        Carbon::setTestNow(Carbon::parse('2026-12-02 18:00:00', 'UTC'));
        $this->expectHttp(409, fn () => $controller->store($this->request($this->note('Zu spät', ['objektbuch_datum' => $oldDate]))));
        $this->assertSame(3, Qm::t('qm_wb_eintraege')->count());
    }

    public function test_signed_shared_book_rejects_further_entries_without_changing_hashes(): void
    {
        $controller = new WaWachbuchController();
        $controller->store($this->request($this->note('Original')));
        Qm::t('qm_wb_blaetter')->update(['gegengezeichnet_am' => now()]);
        $before = (array) Qm::t('qm_wb_eintraege')->first();
        $this->assertSame(409, $controller->store($this->request($this->note('Nicht mehr ändern')))->getStatusCode());
        $this->assertSame($before, (array) Qm::t('qm_wb_eintraege')->first());
        $this->assertNull(WachbuchService::pruefeKette((int) $before['blatt_id']));
    }

    public function test_pdf_is_full_site_day_not_personal_shift_and_ignores_foreign_object_parameters(): void
    {
        $controller = new WaWachbuchController();
        $controller->store($this->request($this->note('Nur OA')));
        $foreign = WachbuchService::bueroBlatt('OB', Qm::wachbuchTag());
        WachbuchService::append($foreign, ['art' => 'notiz', 'text' => 'OB SECRET'], ['quelle' => 'buero']);
        $renderer = Pdf::getFacadeRoot();
        Pdf::shouldReceive('loadView')->once()->withArgs(function ($view, $data) {
            $this->assertSame('OA', $data['objekt']->obj_id);
            $this->assertSame(['Nur OA'], $data['eintraege']->pluck('text')->all());
            $this->assertFalse($data['nurSchicht']);
            $this->assertSame('Objektwachbuch · Teamleitung', $data['blaetter']->first()->name);
            return true;
        })->andReturnUsing(fn ($view, $data) => $renderer->loadView($view, $data));
        $response = $controller->terminalPdf($this->request(['obj_id' => 'OB', 'blatt_id' => $foreign->id], true, 'GET'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_office_cannot_change_mode_without_confirmation_or_for_an_out_of_scope_object(): void
    {
        $u = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $u->id = 1;
        $request = $this->request(['betriebsart' => 'objektbuch', 'leitung_dienst_nr' => 'W2', 'kontext_version' => 2]);
        $request->setUserResolver(fn () => $u);
        $controller = new ZugaengeController();
        $this->assertSame(422, $controller->terminalModus($request, 'OA')->getStatusCode());
        $request->merge(['bestaetigt' => true]);
        $response = $controller->terminalModus($request, 'OA');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/^\d{6}$/', $response->getData(true)['pin']);
        $this->assertSame('W2', Qm::t('qm_terminals')->first()->leitung_dienst_nr);
        $restricted = new CentralUser(['tenant_id' => 1, 'name' => 'Objektleitung', 'role' => 'office', 'aktiv' => true,
            'permissions' => ['qm.objektleitung'], 'zugriff_modus' => 'auswahl', 'allowed_bereiche' => []]);
        $restricted->id = 2;
        $request->setUserResolver(fn () => $restricted);
        BereichScope::invalidateStaticCache();
        $this->assertSame(404, $controller->terminalModus($request, 'OB')->getStatusCode());
        $this->assertSame(3, Qm::t('qm_terminals')->first()->kontext_version);
    }
}
