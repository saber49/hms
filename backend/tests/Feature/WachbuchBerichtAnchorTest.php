<?php

namespace Tests\Feature;

use App\Models\CentralUser;
use App\Models\Tenant;
use App\Services\Qm\WachbuchService;
use App\Services\Qm\WachbuchTagesbericht;
use App\Services\TenantService;
use App\Support\BereichScope;
use App\Support\Qm\Qm;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * External anchor of the Wachbuch hash chain: an approved Tagesbericht
 * freezes the chain heads (blatt_hashes) and the snapshot checksum, and
 * WachbuchTagesbericht::verifiziere must still prove them against the live
 * database — even when an attacker with write access recomputes the chain.
 */
class WachbuchBerichtAnchorTest extends TestCase
{
    private const DATUM = '2026-11-29';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'UTC'));
        config(['database.default' => 'mysql', 'app.key' => 'base64:' . base64_encode(str_repeat('o', 32))]);
        foreach (['mysql', 'tenant'] as $name) {
            config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($name);
        }
        $tenant = new Tenant(['name' => 'Anchor Test', 'slug' => 'anchor', 'database' => ':memory:', 'aktiv' => true]);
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
            '2026_11_23_100000_qm_08_tagesberichte.php',
        ] as $file) (require database_path('migrations/tenant/' . $file))->up();
        Qm::t('kunden')->insert(['kunde_id' => 'K1', 'kundenname' => 'Kunde']);
        Qm::t('objekte')->insert(['obj_id' => 'OA', 'kunden_id' => 'K1', 'objektname' => 'Objekt A']);
        Qm::t('qm_objekt_einstellungen')->insert(['obj_id' => 'OA', 'wachbuch_aktiv' => true,
            'bericht_pflicht' => true, 'bericht_ab' => '2026-11-01']);
        Qm::forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantService::reset();
        parent::tearDown();
    }

    /** Direct-insert a chain entry exactly the way WachbuchService::append writes it. */
    private function insertEntry(int $blattId, int $nr, string $text, ?string $vorgaenger): array
    {
        $zeit = Carbon::parse(self::DATUM . ' 20:00:00', 'Europe/Berlin')->addMinutes($nr * 30)->utc();
        $entry = [
            'blatt_id' => $blattId, 'obj_id' => 'OA', 'nr' => $nr, 'art' => 'notiz', 'zeit' => $zeit,
            'erfasst_am' => $zeit, 'nachgereicht' => false, 'ort' => null, 'text' => $text,
            'details' => null, 'wichtig' => false, 'auto' => false, 'ref_id' => null,
            'quelle' => 'buero', 'dienst_nr' => null, 'user_id' => 1,
            'erfasst_von' => 'Büro', 'client_uuid' => null, 'vorgaenger_hash' => $vorgaenger, 'status' => null,
        ];
        $entry['hash'] = WachbuchService::hash($entry);
        $entry['id'] = Qm::t('qm_wb_eintraege')->insertGetId(collect($entry)->except('id')->all());
        Qm::t('qm_wb_blaetter')->where('id', $blattId)->update(['letzte_nr' => $nr, 'letzter_hash' => $entry['hash']]);
        return $entry;
    }

    /** Sheet with three chained entries + approved report. Returns [blattId, entries, reportRow]. */
    private function approvedReport(): array
    {
        $blattId = Qm::t('qm_wb_blaetter')->insertGetId([
            'obj_id' => 'OA', 'datum' => self::DATUM, 'dienst_nr' => null, 'einsatz_id' => null,
            'geoeffnet_am' => Carbon::parse(self::DATUM . ' 19:00:00', 'Europe/Berlin')->utc(),
            'geschlossen_am' => Carbon::parse(self::DATUM . ' 23:00:00', 'Europe/Berlin')->utc(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $entries = [];
        $prev = null;
        foreach (['Runde begonnen', 'Tor 2 kontrolliert', 'Runde beendet'] as $i => $text) {
            $entries[] = $this->insertEntry($blattId, $i + 1, $text, $prev);
            $prev = end($entries)['hash'];
        }
        $user = new CentralUser(['tenant_id' => 1, 'name' => 'Büro', 'full_name' => 'Büro', 'email' => 'b@x.de']);
        $user->id = 1;
        $row = WachbuchTagesbericht::freigeben('OA', self::DATUM, $user, 'Freigabe nach manueller Prüfung im Test.');
        return [$blattId, $entries, $row];
    }

    public function test_snapshot_freezes_chain_heads_and_customer_view_exposes_them(): void
    {
        [$blattId, $entries] = $this->approvedReport();
        $row = WachbuchTagesbericht::letzter('OA', self::DATUM);
        $snapshot = WachbuchTagesbericht::snapshot($row);
        $frozen = collect($snapshot['blatt_hashes'])->firstWhere('id', $blattId);
        $this->assertNotNull($frozen, 'chain heads must be part of the frozen snapshot');
        $this->assertSame(3, (int) $frozen['letzte_nr']);
        $this->assertSame($entries[2]['hash'], $frozen['letzter_hash']);
        // The customer projection must carry the anchor — it is the verification
        // means of the external recipient, not an internal secret.
        $customer = WachbuchTagesbericht::kundenSicht($snapshot);
        $this->assertArrayHasKey('blatt_hashes', $customer);
        $this->assertSame($frozen['letzter_hash'], collect($customer['blatt_hashes'])->firstWhere('id', $blattId)['letzter_hash']);
    }

    public function test_night_shift_events_follow_the_operational_boundary_without_moving_the_sheet(): void
    {
        $datum = self::DATUM;
        [, $boundary] = WachbuchTagesbericht::grenzen($datum);
        Qm::t('einsaetze')->insert(['einsatz_id' => 'NIGHT', 'obj_id' => 'OA', 'datum' => $datum]);
        $sheet = WachbuchService::blattFuerSchicht('NIGHT', 'W1');
        $ctx = ['quelle' => 'app', 'dienst_nr' => 'W1'];
        Carbon::setTestNow($boundary->subSecond()->utc());
        $before = WachbuchService::append($sheet, ['art' => 'notiz', 'text' => 'Vor Tageswechsel'], $ctx);
        Carbon::setTestNow($boundary->utc());
        $after = WachbuchService::append($sheet, ['art' => 'notiz', 'text' => 'Nach Tageswechsel'], $ctx);
        Carbon::setTestNow($boundary->addHours(2)->utc());
        $offline = WachbuchService::append($sheet, ['art' => 'notiz', 'text' => 'Offline vor Tageswechsel',
            'erfasst_am' => $boundary->subMinute()->toIso8601String()], $ctx);
        Qm::t('qm_wb_blaetter')->where('id', $sheet->id)->update(['geschlossen_am' => now()]);

        $old = WachbuchTagesbericht::entwurf('OA', $datum);
        $new = WachbuchTagesbericht::entwurf('OA', $boundary->toDateString());
        $this->assertSame([$before->id, $offline->id], array_column($old['eintraege'], 'id'));
        $this->assertSame([$after->id], array_column($new['eintraege'], 'id'));
        $this->assertSame((int) $sheet->id, $new['blatt_hashes'][0]['id']);

        $office = WachbuchService::bueroBlatt('OA', $datum);
        $fix = WachbuchService::append($office, ['art' => 'berichtigung', 'ref_id' => $after->id, 'text' => 'Korrigiert'], ['quelle' => 'buero']);
        $new = WachbuchTagesbericht::entwurf('OA', $boundary->toDateString());
        $this->assertSame([$fix->id], array_column($new['eintraege'], 'id'));
        $this->assertNull(WachbuchService::pruefeKette((int) $sheet->id));
    }

    public function test_verification_passes_for_intact_report(): void
    {
        [$blattId] = $this->approvedReport();
        $res = WachbuchTagesbericht::verifiziere(WachbuchTagesbericht::letzter('OA', self::DATUM));
        $this->assertTrue($res['pruefsumme_ok']);
        $this->assertTrue($res['ok']);
        $this->assertSame('ok', collect($res['blaetter'])->firstWhere('id', $blattId)['status']);
    }

    public function test_verification_detects_naive_tampering(): void
    {
        [$blattId, $entries] = $this->approvedReport();
        // Naive attack: rewrite the text of a frozen entry without touching hashes.
        Qm::t('qm_wb_eintraege')->where('id', $entries[1]['id'])->update(['text' => 'nichts vorgefallen']);
        $res = WachbuchTagesbericht::verifiziere(WachbuchTagesbericht::letzter('OA', self::DATUM));
        $this->assertFalse($res['ok']);
        $this->assertSame('manipuliert', collect($res['blaetter'])->firstWhere('id', $blattId)['status']);
    }

    public function test_verification_detects_full_chain_recompute_attack(): void
    {
        [$blattId, $entries] = $this->approvedReport();
        // Sophisticated attack: rewrite entry 2 AND recompute the whole chain
        // including the sheet head — pruefeKette() alone cannot catch this,
        // only the externally anchored frozen head can.
        $rows = Qm::t('qm_wb_eintraege')->where('blatt_id', $blattId)->orderBy('nr')->get();
        $prev = null;
        foreach ($rows as $r) {
            $arr = (array) $r;
            if ((int) $r->nr === 2) $arr['text'] = 'nichts vorgefallen';
            $arr['vorgaenger_hash'] = $prev;
            $arr['hash'] = WachbuchService::hash($arr);
            Qm::t('qm_wb_eintraege')->where('id', $r->id)->update([
                'text' => $arr['text'], 'vorgaenger_hash' => $arr['vorgaenger_hash'], 'hash' => $arr['hash'],
            ]);
            $prev = $arr['hash'];
        }
        Qm::t('qm_wb_blaetter')->where('id', $blattId)->update(['letzter_hash' => $prev]);
        // Sanity: the live chain itself now looks perfectly valid.
        $this->assertNull(WachbuchService::pruefeKette($blattId));
        // …but the frozen anchor still exposes the rewrite.
        $res = WachbuchTagesbericht::verifiziere(WachbuchTagesbericht::letzter('OA', self::DATUM));
        $this->assertFalse($res['ok']);
        $blatt = collect($res['blaetter'])->firstWhere('id', $blattId);
        $this->assertSame('manipuliert', $blatt['status']);
        $this->assertStringContainsString('Nr. 3', $blatt['detail']);
    }

    public function test_verification_detects_deleted_tail(): void
    {
        [$blattId, $entries] = $this->approvedReport();
        Qm::t('qm_wb_eintraege')->where('id', $entries[2]['id'])->delete();
        Qm::t('qm_wb_blaetter')->where('id', $blattId)->update(['letzte_nr' => 2, 'letzter_hash' => $entries[1]['hash']]);
        $res = WachbuchTagesbericht::verifiziere(WachbuchTagesbericht::letzter('OA', self::DATUM));
        $this->assertFalse($res['ok']);
        $this->assertSame('entfernt', collect($res['blaetter'])->firstWhere('id', $blattId)['status']);
    }

    public function test_verification_accepts_legitimate_later_extension(): void
    {
        [$blattId, $entries] = $this->approvedReport();
        // Entries appended AFTER the freeze (e.g. a late correction chain) must
        // not invalidate the report — the frozen prefix is what matters.
        $this->insertEntry($blattId, 4, 'Nachträgliche Ergänzung', $entries[2]['hash']);
        $res = WachbuchTagesbericht::verifiziere(WachbuchTagesbericht::letzter('OA', self::DATUM));
        $this->assertTrue($res['ok']);
        $this->assertSame('ok_erweitert', collect($res['blaetter'])->firstWhere('id', $blattId)['status']);
    }

    public function test_verification_detects_tampered_snapshot(): void
    {
        $this->approvedReport();
        $row = WachbuchTagesbericht::letzter('OA', self::DATUM);
        // Direct DB manipulation of the frozen snapshot itself.
        Qm::t('qm_wb_berichte')->where('id', $row->id)->update(['daten' => str_replace('Runde begonnen', 'nichts vorgefallen', (string) $row->daten)]);
        $res = WachbuchTagesbericht::verifiziere(Qm::t('qm_wb_berichte')->find($row->id));
        $this->assertFalse($res['pruefsumme_ok']);
        $this->assertFalse($res['ok']);
    }
}
