<?php

namespace App\Http\Controllers\Api\Qm\Einstellungen;

use App\Http\Controllers\Api\Qm\Concerns\QmGuards;
use App\Http\Controllers\Controller;
use App\Services\TenantService;
use App\Support\Qm\Qm;
use App\Support\Qm\QmRechte;
use App\Support\TenantProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * QM-Einstellungen (spec §6.9): every setting phrased as a question with a
 * simple choice, saved at once and logged. Only the QMB may change them.
 */
class EinstellungenController extends Controller
{
    use QmGuards;

    /** Allowed values per setting (simple choices instead of free numbers). */
    private const WERTE = [
        'modul_wachbuch'       => ['0', '1'],
        'modul_qm'             => ['0', '1'],
        'portal_qm'            => ['0', '1'],
        'portal_dienstanweisungen' => ['0', '1'],
        'portal_reklamationen'  => ['0', '1'],
        'portal_fotos'          => ['0', '1'],
        'tag_beginn'           => ['00:00', '05:00', '06:00', '07:00'],
        'da_freigabe_pflicht'  => ['0', '1'],
        'da_pruefung_monate'   => ['6', '12', '24'],
        'rek_bestaetigung_std' => ['4', '8', '24', '48'],
        'rek_frist_gering'     => ['7', '14', '30'],
        'rek_frist_mittel'     => ['3', '5', '7', '14'],
        'rek_frist_hoch'       => ['1', '2', '3', '5'],
        'rek_frist_kritisch'   => ['1', '2'],
        'mn_wirksam_tage'      => ['14', '30', '60', '90'],
        'mn_max_verlaengerung' => ['1', '2', '3'],
    ];

    /** GET /api/qm/einstellungen */
    public function show(Request $request)
    {
        if ($e = $this->nichtBereit()) return $e;
        $tenant = TenantService::current();
        return response()->json([
            'werte' => array_intersect_key(Qm::settings(), self::WERTE + ['absender_email' => 1])
                + ['objektbuch_label' => trim((string) data_get($tenant?->settings, 'objektbuch_label', ''))],
            'objektbuch_standard' => TenantProfile::defaultObjektbuchLabel($tenant),
            'auswahl' => self::WERTE,
            'rechte' => QmRechte::tabelle(),
            'rollen' => QmRechte::ROLLEN_LABEL,
            'darf_aendern' => QmRechte::darf($request->user(), 'einstellungen'),
            'verlauf' => Qm::t('qm_verlauf')->where('tabelle', 'einstellungen')->orderByDesc('id')->limit(50)
                ->get(['datensatz_id', 'alt', 'neu', 'benutzer_name', 'zeit']),
        ]);
    }

    /** PUT /api/qm/einstellungen {key: value, …} */
    public function update(Request $request)
    {
        $u = $request->user();
        if ($e = $this->nichtBereit() ?? $this->rechtOderFehler($u, 'einstellungen')) return $e;
        $errors = [];
        $werte = [];
        foreach ($request->all() as $k => $v) {
            if (!isset(self::WERTE[$k]) && !in_array($k, ['absender_email', 'objektbuch_label'], true)) continue;
            if (!is_scalar($v) && $v !== null) { $errors[$k][] = 'Ungültiger Wert.'; continue; }
            if ($k === 'absender_email') {
                $v = trim((string) $v);
                if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) { $errors[$k][] = 'Ungültige E-Mail-Adresse.'; continue; }
            } elseif ($k === 'objektbuch_label') {
                $v = trim((string) $v);
                if (mb_strlen($v) > 30) { $errors[$k][] = 'Höchstens 30 Zeichen.'; continue; }
            } else {
                $v = is_bool($v) ? ($v ? '1' : '0') : (string) $v;
                if (!in_array($v, self::WERTE[$k], true)) { $errors[$k][] = 'Ungültiger Wert.'; continue; }
            }
            $werte[$k] = $v;
        }
        if ($errors) return Qm::fehler($errors);

        DB::connection('tenant')->transaction(function () use ($werte, $u) {
            if (isset($werte['modul_qm'])
                && !Qm::t('qm_einstellungen')->where('schluessel', 'portal_qm')->exists()) {
                // Freeze the legacy portal value before changing the old combined switch.
                Qm::t('qm_einstellungen')->insert([
                    'schluessel' => 'portal_qm', 'wert' => (string) Qm::setting('portal_qm'),
                    'updated_by' => $u->id, 'updated_at' => now(),
                ]);
                Qm::forget();
            }
            // Apply the portal default before settings that inherit it.
            foreach (array_intersect_key($werte, ['portal_qm' => true]) + $werte as $k => $v) {
                if ($k !== 'objektbuch_label') Qm::setSetting($k, $v, $u);
            }
            if (isset($werte['objektbuch_label'])) $this->objektbuchLabel($werte['objektbuch_label'], $u);
        });
        Qm::changed('einstellungen');
        return $this->show($request);
    }

    /** Name of the shift log (Wachbuch / Objektbuch / …) — tenant-wide, empty = industry default. */
    private function objektbuchLabel(string $neu, $u): void
    {
        $tenant = TenantService::assertActive();
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $alt = trim((string) ($settings['objektbuch_label'] ?? ''));
        if ($alt === $neu) return;
        if ($neu === '') unset($settings['objektbuch_label']); else $settings['objektbuch_label'] = $neu;
        Qm::log('einstellungen', 'objektbuch_label', 'geaendert', ['wert' => $alt], ['wert' => $neu], $u);
        $tenant->settings = $settings;
        $tenant->save();
    }

    /** PUT /api/qm/einstellungen/rechte {aktion: [rollen]} */
    public function rechte(Request $request)
    {
        $u = $request->user();
        if ($e = $this->nichtBereit() ?? $this->rechtOderFehler($u, 'einstellungen')) return $e;
        $neu = [];
        foreach (QmRechte::STANDARD as $k => [$_, $std]) {
            $in = $request->input($k);
            $neu[$k] = is_array($in) ? array_values(array_intersect(array_keys(QmRechte::ROLLEN), $in)) : QmRechte::tabelle()[$k]['rollen'];
            // The QMB keeps every right — an action without any role would be dead for everyone.
            if (!in_array('qmb', $neu[$k], true)) array_unshift($neu[$k], 'qmb');
        }
        $neu['einstellungen'] = ['qmb'];
        Qm::setSetting('rechte', json_encode($neu), $u);
        Qm::changed('einstellungen');
        return $this->show($request);
    }
}
