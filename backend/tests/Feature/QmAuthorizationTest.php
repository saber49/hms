<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Qm\Einstellungen\EinstellungenController;
use App\Http\Controllers\Api\Qm\KundenPortal\ZugangController;
use App\Http\Controllers\Api\Qm\Massnahme\MassnahmeController;
use App\Http\Controllers\Api\Qm\WorkerApp\WaWachbuchController;
use App\Models\CentralUser;
use App\Services\Qm\WachbuchService;
use App\Support\BereichScope;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Regression tests for the QM/Wachbuch scope fixes: portal-access password
 * resets, Maßnahme source scoping and Wachbuch photo windows. Everything
 * runs against isolated in-memory SQLite databases — no live credentials.
 */
class QmAuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['mysql', 'tenant'] as $connection) {
            config(["database.connections.$connection" => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ]]);
            DB::purge($connection);
        }
        config(['database.default' => 'mysql', 'app.key' => 'base64:' . base64_encode(str_repeat('a', 32))]);
        // Services assert an active tenant; bind a fake one BEFORE the
        // in-memory tables are created (switching purges the connection).
        $tenant = new \App\Models\Tenant(['name' => 'Audit', 'slug' => 'audit', 'database' => ':memory:', 'aktiv' => true]);
        $tenant->id = 1;
        \App\Services\TenantService::switchToTenant($tenant);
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
            $table->timestamps();
        });
        Schema::connection('mysql')->create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('tokenable_type')->default('');
            $table->integer('tokenable_id')->default(0);
            $table->text('abilities')->nullable();
        });

        $t = Schema::connection('tenant');
        $t->create('kunden', function (Blueprint $table) {
            $table->string('kunde_id')->primary();
            $table->string('kundenname')->default('');
            $table->boolean('aktiv')->default(true);
            $table->string('bereich')->nullable();
        });
        $t->create('objekte', function (Blueprint $table) {
            $table->string('obj_id')->primary();
            $table->string('kunden_id')->default('');
            $table->string('objektname')->default('');
            $table->string('art')->nullable();
            $table->boolean('aktiv')->default(true);
            $table->string('bereich')->nullable();
        });
        $t->create('artikel', function (Blueprint $table) {
            $table->id();
            $table->string('obj_id')->nullable();
            $table->string('bereich')->nullable();
        });
        $t->create('mitarbeiter', function (Blueprint $table) {
            $table->id();
            $table->string('dienst_nr')->default('');
            $table->string('vorname')->default('');
            $table->string('name')->default('');
        });
        $t->create('qm_objekt_einstellungen', function (Blueprint $table) {
            $table->id();
            $table->string('obj_id');
            $table->integer('objektleiter_id')->nullable();
            $table->boolean('wachbuch_aktiv')->default(false);
        });
        $t->create('qm_einstellungen', function (Blueprint $table) {
            $table->string('schluessel');
            $table->text('wert')->nullable();
            $table->integer('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
        $t->create('qm_verlauf', function (Blueprint $table) {
            $table->id();
            foreach (['tabelle', 'datensatz_id', 'aktion', 'alt', 'neu', 'text', 'benutzer_name'] as $column) {
                $table->text($column)->nullable();
            }
            $table->integer('benutzer_id')->nullable();
            $table->timestamp('zeit')->nullable();
        });
        $t->create('kunden_portal_zugaenge', function (Blueprint $table) {
            $table->id();
            $table->string('kunde_id');
            $table->text('objekte')->nullable();
            foreach (['name', 'username', 'email'] as $column) $table->string($column)->nullable();
            $table->string('password')->nullable();
            $table->boolean('passwort_aendern')->default(false);
            $table->boolean('aktiv')->default(true);
            $table->integer('fehlversuche')->default(0);
            $table->timestamp('gesperrt_seit')->nullable();
            $table->timestamps();
        });
        $t->create('qm_reklamationen', function (Blueprint $table) {
            $table->id();
            $table->string('obj_id')->nullable();
            $table->string('nr')->default('');
            $table->text('text')->nullable();
        });
        $t->create('qm_massnahmen', function (Blueprint $table) {
            $table->id();
            foreach (['obj_id', 'quelle_typ', 'quelle_id', 'nr', 'titel', 'art', 'status'] as $column) {
                $table->string($column)->nullable();
            }
            $table->integer('folge_id')->nullable();
            $table->integer('verantwortlich_id')->nullable();
            $table->string('frist')->nullable();
            $table->integer('frist_verlaengert')->default(0);
            $table->string('wirksam_pruefung_am')->nullable();
            $table->boolean('im_kundenportal')->default(false);
            foreach (['ursache', 'text', 'nachweis', 'wirksamkeit_text'] as $column) $table->text($column)->nullable();
            foreach (['erledigt_am', 'wirksamkeit_am'] as $column) $table->timestamp($column)->nullable();
            foreach (['erledigt_von', 'wirksamkeit_von'] as $column) $table->integer($column)->nullable();
            $table->timestamp('created_at')->nullable();
        });
        $t->create('qm_wb_blaetter', function (Blueprint $table) {
            $table->id();
            $table->string('obj_id');
            $table->string('dienst_nr')->nullable();
            $table->string('einsatz_id')->nullable();
            $table->timestamp('geschlossen_am')->nullable();
            $table->timestamp('gegengezeichnet_am')->nullable();
        });
        $t->create('qm_wb_eintraege', function (Blueprint $table) {
            $table->id();
            $table->string('obj_id');
            $table->integer('blatt_id');
            $table->integer('nr')->default(1);
            $table->string('art')->default('notiz');
            $table->text('text')->nullable();
            $table->timestamp('zeit')->nullable();
        });
        $t->create('qm_wb_fotos', function (Blueprint $table) {
            $table->id();
            $table->integer('eintrag_id');
            $table->string('pfad')->default('');
            $table->timestamp('aufgenommen_am')->nullable();
            $table->double('lat')->nullable();
            $table->double('lng')->nullable();
            $table->integer('genauigkeit_m')->nullable();
            $table->integer('entfernung_objekt_m')->nullable();
            $table->boolean('nicht_am_objekt')->default(false);
            $table->string('quelle')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        $t->create('zeiterfassung', function (Blueprint $table) {
            $table->id();
            $table->string('einsatz_id');
            $table->string('dienst_nr');
            $table->string('status')->default('aktiv');
            $table->timestamp('clock_in')->nullable();
        });
        $t->create('einsaetze', function (Blueprint $table) {
            $table->string('einsatz_id')->primary();
            $table->string('obj_id');
            $table->date('datum')->nullable();
            $table->string('ist_start')->nullable();
            $table->string('ist_ende')->nullable();
        });

        DB::connection('tenant')->table('kunden')->insert(['kunde_id' => 'K1', 'kundenname' => 'Audit Kunde']);
        foreach (['OA', 'OB'] as $obj) {
            DB::connection('tenant')->table('objekte')->insert(['obj_id' => $obj, 'kunden_id' => 'K1', 'objektname' => 'Objekt ' . $obj]);
            DB::connection('tenant')->table('qm_objekt_einstellungen')->insert(['obj_id' => $obj, 'objektleiter_id' => null, 'wachbuch_aktiv' => 1]);
        }
        DB::connection('tenant')->table('qm_einstellungen')->insert([
            'schluessel' => 'rechte',
            'wert' => json_encode(['kundenzugaenge' => ['qmb', 'buero', 'objektleiter']]),
        ]);
        DB::connection('tenant')->table('mitarbeiter')->insert(['dienst_nr' => 'W1', 'vorname' => 'Test', 'name' => 'Wache']);
    }

    private function user(array $attributes = []): CentralUser
    {
        static $sequence = 0;
        $name = 'qm_audit_' . ++$sequence;
        $rollen = $attributes['qm_rollen'] ?? null;
        unset($attributes['qm_rollen']); // not fillable — assigned explicitly below
        $user = CentralUser::create(array_replace([
            'tenant_id' => 1, 'name' => $name, 'email' => "$name@example.invalid",
            'full_name' => $name, 'role' => 'user', 'ui_role' => 'custom',
            'permissions' => [], 'aktiv' => true, 'is_owner' => false,
            'zugriff_modus' => 'alle',
        ], $attributes));
        if ($rollen !== null) {
            $user->qm_rollen = json_encode($rollen);
            $user->save();
            $user->refresh();
        }
        return $user;
    }

    private function objektleiter(): CentralUser
    {
        $user = $this->user(['qm_rollen' => ['qm.objektleitung']]);
        DB::connection('tenant')->table('qm_objekt_einstellungen')->where('obj_id', 'OA')->update(['objektleiter_id' => $user->id]);
        return $user;
    }

    private function requestFor(?CentralUser $user, array $attributes = []): Request
    {
        $request = Request::create('/api/qm/test', 'POST');
        $request->attributes->add($attributes);
        // Binding 'request' in the container resets its user resolver
        // (framework rebinding listener) — the resolver comes afterwards.
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $user);
        return $request;
    }

    private function zugang(array $objekte = ['OA', 'OB']): int
    {
        return (int) DB::connection('tenant')->table('kunden_portal_zugaenge')->insertGetId([
            'kunde_id' => 'K1', 'objekte' => json_encode($objekte), 'name' => 'Kunde',
            'username' => 'zugang' . bin2hex(random_bytes(3)), 'password' => Hash::make('alt-geheim'),
        ]);
    }

    public function test_objektleiter_cannot_reset_password_of_access_covering_foreign_objects(): void
    {
        $leiter = $this->objektleiter();
        $id = $this->zugang(['OA', 'OB']);
        $response = (new ZugangController())->aktion($this->requestFor($leiter), $id, 'passwort');
        $this->assertSame(403, $response->getStatusCode());
        $row = DB::connection('tenant')->table('kunden_portal_zugaenge')->find($id);
        $this->assertTrue(Hash::check('alt-geheim', $row->password), 'password must stay untouched');
    }

    public function test_objektleiter_can_reset_password_of_access_fully_in_scope(): void
    {
        $leiter = $this->objektleiter();
        $id = $this->zugang(['OA']);
        $response = (new ZugangController())->aktion($this->requestFor($leiter), $id, 'passwort');
        $this->assertSame(200, $response->getStatusCode());
        $row = DB::connection('tenant')->table('kunden_portal_zugaenge')->find($id);
        $this->assertFalse(Hash::check('alt-geheim', $row->password));
    }

    public function test_objektleiter_cannot_unlock_access_covering_foreign_objects(): void
    {
        $leiter = $this->objektleiter();
        $id = $this->zugang(['OA', 'OB']);
        DB::connection('tenant')->table('kunden_portal_zugaenge')->where('id', $id)->update(['fehlversuche' => 5, 'gesperrt_seit' => now()]);
        $response = (new ZugangController())->aktion($this->requestFor($leiter), $id, 'entsperren');
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(5, (int) DB::connection('tenant')->table('kunden_portal_zugaenge')->find($id)->fehlversuche);
    }

    public function test_qmb_can_reset_password_of_shared_access(): void
    {
        $qmb = $this->user(['qm_rollen' => ['qm.qmb']]);
        $id = $this->zugang(['OA', 'OB']);
        $response = (new ZugangController())->aktion($this->requestFor($qmb), $id, 'passwort');
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_settings_batch_with_invalid_values_leaves_settings_and_history_unchanged(): void
    {
        $qmb = $this->user(['qm_rollen' => ['qm.qmb']]);
        $request = $this->requestFor($qmb);
        $request->merge([
            'modul_qm' => false,
            'absender_email' => 'qm@example.invalid',
            'tag_beginn' => '12:00',
            'objektbuch_label' => ['not a string'],
        ]);

        $response = (new EinstellungenController())->update($request);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['tag_beginn', 'objektbuch_label'], array_keys($response->getData(true)['errors']));
        $this->assertSame(['rechte'], DB::connection('tenant')->table('qm_einstellungen')->pluck('schluessel')->all());
        $this->assertSame(0, DB::connection('tenant')->table('qm_verlauf')->count());
    }

    public function test_settings_batch_saves_valid_values_without_changing_the_legacy_portal_default(): void
    {
        $qmb = $this->user(['qm_rollen' => ['qm.qmb']]);
        $request = $this->requestFor($qmb);
        $request->merge(['modul_qm' => false, 'absender_email' => ' qm@example.invalid ', 'tag_beginn' => '05:00']);

        $response = (new EinstellungenController())->update($request);

        $this->assertSame(200, $response->getStatusCode());
        $werte = $response->getData(true)['werte'];
        $this->assertSame('0', $werte['modul_qm']);
        $this->assertSame('1', $werte['portal_qm']);
        $this->assertSame('qm@example.invalid', $werte['absender_email']);
        $this->assertSame('05:00', $werte['tag_beginn']);
        $this->assertEqualsCanonicalizing(['modul_qm', 'absender_email', 'tag_beginn'],
            DB::connection('tenant')->table('qm_verlauf')->pluck('datensatz_id')->all());
    }

    public function test_massnahme_detail_strips_source_text_of_foreign_object(): void
    {
        $leiter = $this->objektleiter();
        DB::connection('tenant')->table('qm_reklamationen')->insert([
            'id' => 5, 'obj_id' => 'OB', 'nr' => 'R-5', 'text' => 'GEHEIM-TEXT-FREMDES-OBJEKT',
        ]);
        DB::connection('tenant')->table('qm_massnahmen')->insert([
            'id' => 7, 'obj_id' => 'OA', 'quelle_typ' => 'reklamation', 'quelle_id' => '5',
            'nr' => 'M-7', 'titel' => 'Eigene Maßnahme', 'art' => 'korrektur', 'status' => 'offen',
        ]);
        $response = (new MassnahmeController())->show($this->requestFor($leiter), 7);
        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame('R-5', $data['quelle']['nr'] ?? null);
        $this->assertArrayNotHasKey('text', (array) $data['quelle']);
        $encoded = json_encode($data);
        $this->assertStringNotContainsString('GEHEIM-TEXT-FREMDES-OBJEKT', $encoded);
    }

    public function test_massnahme_detail_shows_source_in_own_scope(): void
    {
        $leiter = $this->objektleiter();
        DB::connection('tenant')->table('qm_reklamationen')->insert([
            'id' => 6, 'obj_id' => 'OA', 'nr' => 'R-6', 'text' => 'Eigene Reklamation',
        ]);
        DB::connection('tenant')->table('qm_massnahmen')->insert([
            'id' => 8, 'obj_id' => 'OA', 'quelle_typ' => 'reklamation', 'quelle_id' => '6',
            'nr' => 'M-8', 'titel' => 'Eigene Maßnahme', 'art' => 'korrektur', 'status' => 'offen',
        ]);
        $response = (new MassnahmeController())->show($this->requestFor($leiter), 8);
        $data = $response->getData(true);
        $this->assertSame('Eigene Reklamation', $data['quelle']['text'] ?? null);
    }

    private function blatt(string $obj, ?string $geschlossenVorStunden = null): int
    {
        return (int) DB::connection('tenant')->table('qm_wb_blaetter')->insertGetId([
            'obj_id' => $obj, 'dienst_nr' => 'W1', 'einsatz_id' => 'E-' . $obj . bin2hex(random_bytes(2)),
            'geschlossen_am' => $geschlossenVorStunden === null ? null : now()->subHours((float) $geschlossenVorStunden),
        ]);
    }

    public function test_photo_upload_rejected_for_sheet_closed_beyond_offline_window(): void
    {
        $blattId = $this->blatt('OA', 48);
        $eintragId = (int) DB::connection('tenant')->table('qm_wb_eintraege')->insertGetId([
            'obj_id' => 'OA', 'blatt_id' => $blattId, 'art' => 'foto', 'zeit' => now(),
        ]);
        $request = $this->requestFor(null, ['worker_dienst_nr' => 'W1']);
        $response = (new WaWachbuchController())->foto($request, $eintragId);
        $this->assertSame(409, $response->getStatusCode());
    }

    public function test_photo_upload_within_offline_window_passes_scope_checks(): void
    {
        Storage::fake('local');
        $blattId = $this->blatt('OA', 1);
        $eintragId = (int) DB::connection('tenant')->table('qm_wb_eintraege')->insertGetId([
            'obj_id' => 'OA', 'blatt_id' => $blattId, 'art' => 'foto', 'zeit' => now(),
        ]);
        $image = imagecreatetruecolor(8, 8);
        $path = tempnam(sys_get_temp_dir(), 'jpg') . '.jpg';
        imagejpeg($image, $path);
        $request = $this->requestFor(null, ['worker_dienst_nr' => 'W1']);
        $request->files->set('foto', new UploadedFile($path, 'beweis.jpg', 'image/jpeg', UPLOAD_ERR_OK, true));
        $response = (new WaWachbuchController())->foto($request, $eintragId);
        @unlink($path);
        // Scope checks pass; any later failure would be validation/storage, not the window guard.
        $this->assertNotSame(409, $response->getStatusCode());
    }

    public function test_photo_upload_does_not_accept_another_workers_sheet(): void
    {
        $blattId = $this->blatt('OA', 1);
        $eintragId = (int) DB::connection('tenant')->table('qm_wb_eintraege')->insertGetId([
            'obj_id' => 'OA', 'blatt_id' => $blattId, 'art' => 'foto', 'zeit' => now(),
        ]);
        $request = $this->requestFor(null, ['worker_dienst_nr' => 'W2']);
        $this->assertSame(404, (new WaWachbuchController())->foto($request, $eintragId)->getStatusCode());
    }
}
