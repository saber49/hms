<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Qm\Einstellungen\ZugaengeController;
use App\Http\Controllers\Api\Qm\Terminal\TerminalController;
use App\Http\Controllers\Api\Qm\Wachbuch\WachbuchblattController;
use App\Http\Controllers\Api\Qm\WorkerApp\WaWachbuchController;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Services\Qm\ObjektbuchService;
use App\Services\Qm\WachbuchService;
use App\Services\Qm\WachbuchTagesbericht;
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
use Illuminate\Support\Facades\Storage;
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
        $this->neueSitzung();
        Qm::forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantService::reset();
        parent::tearDown();
    }

    private function neueSitzung(string $dienstNr = 'W1'): void
    {
        Qm::t('qm_terminal_sitzungen')->insert(['terminal_id' => 1, 'token_hash' => hash('sha256', uniqid('', true)),
            'dienst_nr' => $dienstNr, 'laeuft_ab' => now()->addHours(12)]);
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

    public function test_leader_rotation_revocation_and_mode_flip_partition_access_and_offline_evidence(): void
    {
        $controller = new WaWachbuchController();
        $oldRequest = $this->request($this->note());
        $oldOwner = Qm::offlineOwner('W1', 'OA', 2);
        $blatt = ObjektbuchService::blatt('OA', Qm::wachbuchTag());
        $terminal = Qm::t('qm_terminals')->first();

        // Adding a second leader issues only HIS pin and ends nobody's session.
        $pin2 = ObjektbuchService::leitungZugang($terminal, 'W2', null);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pin2);
        $this->assertTrue(Hash::check($pin2, Qm::t('qm_terminal_zugaenge')->where('dienst_nr', 'W2')->first()->pin_hash));
        $this->assertSame(2, (int) Qm::t('qm_terminals')->first()->kontext_version);
        $this->assertNull(Qm::t('qm_terminal_sitzungen')->first()->ende);

        // Both leaders write into the SAME canonical book, each under his own name.
        $this->assertSame(200, $controller->store($this->request($this->note('Von W1')))->getStatusCode());
        $this->neueSitzung('W2');
        $this->assertSame(200, $controller->store($this->request($this->note('Von W2'), true, 'POST', 'W2'))->getStatusCode());
        $eintraege = Qm::t('qm_wb_eintraege')->orderBy('id')->get();
        $this->assertSame([$blatt->id, $blatt->id], $eintraege->pluck('blatt_id')->all());
        $this->assertSame(['W1', 'W2'], $eintraege->pluck('dienst_nr')->all());

        // Revoking W1 is surgical: his session dies, W2 keeps writing.
        ObjektbuchService::leitungEntfernen(Qm::t('qm_terminals')->first(), 'W1', null);
        $this->expectHttp(409, fn () => $controller->store($oldRequest));
        $this->assertSame(2, Qm::t('qm_wb_eintraege')->count());
        $this->assertSame(200, $controller->store($this->request($this->note('W2 weiter'), true, 'POST', 'W2'))->getStatusCode());

        // Offline partitions were always per writer — no queue crosses leaders.
        $this->assertNotSame($oldOwner, Qm::offlineOwner('W2', 'OA', 2));
        $this->assertNotSame($oldOwner, Qm::offlineOwner('W1', 'OA'));
        $this->assertNotSame($oldOwner, Qm::offlineOwner('W1', null));

        // Flipping to shift mode ends EVERY session and rotates the terminal pin.
        $pinSchicht = ObjektbuchService::modusSetzen(Qm::t('qm_terminals')->first(), 'schicht', null, 2, null);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pinSchicht);
        $terminal = Qm::t('qm_terminals')->first();
        $this->assertTrue(Hash::check($pinSchicht, $terminal->pin_hash));
        $this->assertSame(3, (int) $terminal->kontext_version);
        $this->assertSame(0, Qm::t('qm_terminal_sitzungen')->whereNull('ende')->count());

        // Back to objektbuch: the existing leader credentials are still valid.
        $pinBack = ObjektbuchService::modusSetzen($terminal, 'objektbuch', null, 3, null);
        $this->assertNull($pinBack);
        $this->assertSame(4, (int) Qm::t('qm_terminals')->first()->kontext_version);
        $this->expectHttp(409, fn () => ObjektbuchService::modusSetzen(Qm::t('qm_terminals')->first(), 'schicht', null, 2, null));
        $this->assertStringNotContainsString($pinSchicht, (string) Qm::t('qm_verlauf')->orderByDesc('id')->first()->neu);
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
        ObjektbuchService::leitungZugang(Qm::t('qm_terminals')->first(), 'W2', null);
        ObjektbuchService::leitungEntfernen(Qm::t('qm_terminals')->first(), 'W1', null);
        $this->neueSitzung('W2');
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
        Storage::fake('local');
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        imagedestroy($image);
        Storage::disk('local')->put('qm-test/foto.jpg', $jpeg);
        Qm::t('qm_wb_fotos')->insert([
            'eintrag_id' => Qm::t('qm_wb_eintraege')->where('text', 'Nur OA')->value('id'),
            'pfad' => 'qm-test/foto.jpg', 'aufgenommen_am' => now(),
        ]);
        Qm::t('einsaetze')->insert(['einsatz_id' => 'E-PDF', 'obj_id' => 'OA', 'datum' => Qm::wachbuchTag(),
            'ist_start' => '06:00', 'ist_ende' => '18:00']);
        Qm::t('zeiterfassung')->insert(['einsatz_id' => 'E-PDF', 'dienst_nr' => 'W1', 'status' => 'beendet',
            'clock_in' => '2026-12-01 05:00:00', 'clock_out' => '2026-12-01 17:00:00',
            'clock_in_real' => '2026-12-01 05:00:00', 'clock_out_real' => '2026-12-01 17:00:00']);
        $foreign = WachbuchService::bueroBlatt('OB', Qm::wachbuchTag());
        WachbuchService::append($foreign, ['art' => 'notiz', 'text' => 'OB SECRET'], ['quelle' => 'buero']);
        // Pre-cutover personal sheets stay part of the complete site-day report;
        // each row keeps its original writer instead of becoming a Teamleitung signature.
        $legacyId = Qm::t('qm_wb_blaetter')->insertGetId([
            'obj_id' => 'OA', 'datum' => Qm::wachbuchTag(), 'dienst_nr' => 'W001', 'einsatz_id' => 991,
            'geoeffnet_am' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Written before the cutover, i.e. inserted directly — the append path
        // itself now rightly refuses personal-sheet writes on an Objektbuch object.
        $legacyEntry = [
            'blatt_id' => $legacyId, 'obj_id' => 'OA', 'nr' => 1, 'art' => 'notiz', 'zeit' => now(),
            'erfasst_am' => now(), 'nachgereicht' => false, 'ort' => null, 'text' => 'LEGACY SHIFT',
            'details' => null, 'wichtig' => false, 'auto' => false, 'ref_id' => null,
            'quelle' => 'terminal', 'dienst_nr' => 'W001', 'user_id' => null,
            'erfasst_von' => 'Yosef Hussein', 'client_uuid' => null, 'vorgaenger_hash' => null, 'status' => null,
        ];
        $legacyEntry['hash'] = WachbuchService::hash($legacyEntry);
        Qm::t('qm_wb_eintraege')->insert($legacyEntry);
        Qm::t('qm_wb_blaetter')->where('id', $legacyId)->update(['letzte_nr' => 1, 'letzter_hash' => $legacyEntry['hash']]);
        $renderer = Pdf::getFacadeRoot();
        Pdf::shouldReceive('loadView')->once()->withArgs(function ($view, $data) {
            $this->assertSame('pdf.wachbuch-tagesbericht', $view);
            $this->assertSame('OA', $data['daten']['obj_id']);
            $this->assertFalse($data['kunde']);
            $this->assertNull($data['version']);
            $texts = collect($data['daten']['eintraege'])->pluck('text');
            $this->assertContains('Nur OA', $texts);
            $this->assertContains('LEGACY SHIFT', $texts);
            $this->assertNotContains('OB SECRET', $texts);
            $this->assertSame(['OA'], collect($data['daten']['eintraege'])->pluck('obj_id')->unique()->values()->all());
            $this->assertSame(['W1'], array_column($data['daten']['anwesenheit'], 'dienst_nr'));
            $this->assertCount(2, $data['daten']['blatt_hashes']);
            $this->assertNotEmpty($data['fotos']);
            $this->assertSame(0, $data['fotosNichtGezeigt']);
            $this->assertFalse(collect($data['daten']['pruefung'])->contains(fn ($issue) => str_contains($issue, 'Schichtblatt')));
            return true;
        })->andReturnUsing(fn ($view, $data) => $renderer->loadView($view, $data));
        $response = $controller->terminalPdf($this->request(['obj_id' => 'OB', 'blatt_id' => $foreign->id], true, 'GET'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('Entwurf.pdf', $response->headers->get('Content-Disposition'));

        Qm::t('qm_terminals')->update(['betriebsart' => 'schicht']);
        Qm::forget();
        $shiftDraft = WachbuchTagesbericht::entwurf('OA', Qm::wachbuchTag());
        $this->assertTrue(collect($shiftDraft['pruefung'])->contains(
            fn ($issue) => str_contains($issue, 'Schichtblatt #' . $legacyId . ' ist noch offen')
        ));
    }

    public function test_office_day_pdf_uses_tagesbericht_even_without_report_requirement(): void
    {
        Qm::t('objekte')->where('obj_id', 'OA')->update(['art' => 'Objektschutz/Werkschutz']);
        $controller = new WachbuchblattController();
        $u = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $u->id = 1;
        $request = $this->request([], false, 'GET');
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
        $request = $this->request(['ausnahme' => 'Erster leerer Bericht nach manueller Prüfung.'], false);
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
        $this->assertStringContainsString('keine Vorkommnisse', $snapshot['zusammenfassung']);
        $customer = WachbuchTagesbericht::kundenSicht($snapshot);
        $this->assertSame($snapshot['zusammenfassung'], $customer['zusammenfassung']);
    }

    public function test_office_cannot_change_mode_without_confirmation_or_for_an_out_of_scope_object(): void
    {
        $u = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $u->id = 1;
        $controller = new ZugaengeController();

        // Confirmation is mandatory — silently flipping a site's operating mode is impossible.
        $request = $this->request(['betriebsart' => 'schicht', 'kontext_version' => 2]);
        $request->setUserResolver(fn () => $u);
        $this->assertSame(422, $controller->terminalModus($request, 'OA')->getStatusCode());
        $this->assertSame('objektbuch', Qm::t('qm_terminals')->first()->betriebsart);

        // Confirmed flip to shift mode: fresh terminal PIN shown once, version rises.
        $request->merge(['bestaetigt' => true]);
        $response = $controller->terminalModus($request, 'OA');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/^\d{6}$/', $response->getData(true)['pin']);
        $this->assertSame(3, (int) Qm::t('qm_terminals')->first()->kontext_version);

        // An out-of-scope Objektleiter cannot touch another object's terminal at all.
        $restricted = new CentralUser(['tenant_id' => 1, 'name' => 'Objektleitung', 'role' => 'office', 'aktiv' => true,
            'permissions' => ['qm.objektleitung'], 'zugriff_modus' => 'auswahl', 'allowed_bereiche' => []]);
        $restricted->id = 2;
        $request->setUserResolver(fn () => $restricted);
        BereichScope::invalidateStaticCache();
        $this->assertSame(404, $controller->terminalModus($request, 'OB')->getStatusCode());
        $this->assertSame(404, $controller->leitungPin($this->request(['dienst_nr' => 'W1']), 'OB')->getStatusCode());
    }

    public function test_office_manages_multiple_leaders_per_site_with_scope_and_audit(): void
    {
        $u = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'role' => 'tenant_admin', 'is_owner' => true, 'aktiv' => true]);
        $u->id = 1;
        $controller = new ZugaengeController();
        $request = $this->request(['dienst_nr' => 'W2']);
        $request->setUserResolver(fn () => $u);

        // Add the night-shift leader: personal PIN once, listed with names.
        $response = $controller->leitungPin($request, 'OA');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/^\d{6}$/', $response->getData(true)['pin']);
        $listRequest = $this->request([], true, 'GET');
        $listRequest->setUserResolver(fn () => $u);
        $list = $controller->terminals($listRequest)->getData(true)['terminals'];
        $leitungen = collect($list)->firstWhere('obj_id', 'OA')['terminal']['leitungen'];
        $this->assertSame(['W1', 'W2'], collect($leitungen)->pluck('dienst_nr')->sort()->values()->all());
        $this->assertSame('Leitung W2', collect($leitungen)->firstWhere('dienst_nr', 'W2')['name']);

        // Unknown or out-of-scope workers cannot become leaders.
        $this->assertSame(404, $controller->leitungPin($this->request(['dienst_nr' => 'NOPE']), 'OA')->getStatusCode());

        // Revoking the night leader leaves the day leader active and is audited.
        $req = $this->request([]);
        $req->setUserResolver(fn () => $u);
        $this->assertSame(200, $controller->leitungEntfernen($req, 'OA', 'W2')->getStatusCode());
        $this->assertSame(0, (int) Qm::t('qm_terminal_zugaenge')->where('dienst_nr', 'W2')->first()->aktiv);
        $this->assertSame(1, (int) Qm::t('qm_terminal_zugaenge')->where('dienst_nr', 'W1')->first()->aktiv);
        $this->assertSame('leitung_entfernt', Qm::t('qm_verlauf')->orderByDesc('id')->first()->aktion);
    }

}
