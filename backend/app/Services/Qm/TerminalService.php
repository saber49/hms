<?php

namespace App\Services\Qm;

use App\Models\Tenant;
use App\Services\TenantService;
use App\Support\Qm\Qm;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Objekt-Terminal (spec §5): Objekt-Kennung + 6-digit PIN opens ONLY the
 * Wachbuch of that one Objekt. Sessions end after N hours; every login is
 * logged; N wrong PINs lock the terminal and alert the Objektleitung.
 *
 * Tokens use the same central personal_access_tokens scheme as the worker
 * app and the portals (tokenable_type 'qm_terminal', id = session row).
 */
class TerminalService
{
    public const TOKEN_TYPE = 'qm_terminal';

    public static function kennungVorschlag(string $objId): string
    {
        $tenant = TenantService::current();
        $obj = Qm::t('objekte')->where('obj_id', $objId)->value('objektname') ?? $objId;
        $p = fn ($s, $n) => Str::of(Str::ascii((string) $s))->upper()->replaceMatches('/[^A-Z0-9]+/', '')->substr(0, $n)->value();
        $base = trim(($p($tenant->slug ?? 'CX', 4) ?: 'CX') . '-' . ($p($obj, 8) ?: 'OBJ'), '-');
        // The terminal login knows no tenant, so a Kennung must be unique on
        // the whole platform — otherwise a wrong PIN would count against a
        // terminal of another company.
        $vergeben = self::alleKennungen($base . '-');
        for ($i = 1; $i < 100; $i++) {
            $k = $base . '-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            if (!isset($vergeben[$k])) return $k;
        }
        return $base . '-' . Str::upper(Str::random(6));
    }

    /** Kennungen with this prefix in every tenant database: [kennung => true]. */
    private static function alleKennungen(string $prefix): array
    {
        $current = TenantService::current();
        $out = [];
        try {
            foreach (Tenant::where('aktiv', true)->get() as $tenant) {
                try {
                    TenantService::switchToTenant($tenant);
                    Qm::forget();
                    if (!Schema::connection('tenant')->hasTable('qm_terminals')) continue;
                    foreach (Qm::t('qm_terminals')->where('kennung', 'like', $prefix . '%')->pluck('kennung') as $k) {
                        $out[$k] = true;
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        } finally {
            $current ? TenantService::switchToTenant($current) : TenantService::reset();
            Qm::forget();
        }
        return $out;
    }

    /** Create the terminal or issue a new PIN. Returns [terminal, plainPin]. */
    public static function neuePin(string $objId, $u, ?string $kennung = null): array
    {
        $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $t = Qm::t('qm_terminals')->where('obj_id', $objId)->first();
        if ($t) {
            Qm::t('qm_terminals')->where('id', $t->id)->update([
                'pin_hash' => Hash::make($pin), 'fehlversuche' => 0, 'gesperrt_seit' => null, 'aktiv' => 1, 'updated_at' => now(),
            ]);
            self::sitzungenBeenden((int) $t->id);
        } else {
            Qm::t('qm_terminals')->insert([
                'obj_id' => $objId, 'kennung' => $kennung ?: self::kennungVorschlag($objId), 'pin_hash' => Hash::make($pin),
                'aktiv' => 1, 'created_by' => $u->id ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $t = Qm::t('qm_terminals')->where('obj_id', $objId)->first();
        Qm::log('terminal', $t->id, 'neue_pin', null, null, $u);
        return [$t, $pin];
    }

    public static function setAktiv(object $t, bool $aktiv, $u): void
    {
        Qm::t('qm_terminals')->where('id', $t->id)->update(['aktiv' => $aktiv ? 1 : 0, 'updated_at' => now()]
            + ($aktiv ? ['gesperrt_seit' => null, 'fehlversuche' => 0] : []));
        if (!$aktiv) self::sitzungenBeenden((int) $t->id);
        Qm::log('terminal', $t->id, $aktiv ? 'entsperrt' : 'gesperrt', null, null, $u);
    }

    public static function sitzungenBeenden(int $terminalId): void
    {
        $ids = Qm::t('qm_terminal_sitzungen')->where('terminal_id', $terminalId)->whereNull('ende')->pluck('id');
        if ($ids->isEmpty()) return;
        Qm::t('qm_terminal_sitzungen')->whereIn('id', $ids)->update(['ende' => now()]);
        DB::connection('mysql')->table('personal_access_tokens')->where('tokenable_type', self::TOKEN_TYPE)
            ->where('abilities', 'like', '%"tenant_id":' . (TenantService::current()->id ?? 0) . '}')
            ->whereIn('tokenable_id', $ids)->delete();
    }

    /** @return array{0: ?array, 1: ?array} [[token, objekt], [error, status]] */
    public static function login(string $kennung, string $pin, ?string $geraet, ?string $ip): array
    {
        $kennung = Str::upper(trim($kennung));
        // 1) every terminal with this Kennung (normally exactly one on the platform)
        $kandidaten = [];
        foreach (Tenant::where('aktiv', true)->get() as $tenant) {
            try {
                TenantService::switchToTenant($tenant);
                if (!Schema::connection('tenant')->hasTable('qm_terminals')) continue;
                $t = Qm::t('qm_terminals')->where('kennung', $kennung)->first();
                if ($t && $t->pin_hash) $kandidaten[] = [$tenant, $t];
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if (count($kandidaten) > 1) {
            TenantService::reset(); Qm::forget();
            return [null, ['Diese Objekt-Kennung ist mehreren Firmen zugeordnet. Bitte das Büro um eine neue Kennung bitten.', 409]];
        }
        // 2) check the PIN; a failure is only counted when the Kennung belongs
        //    to ONE company — never against another tenant's terminal.
        $treffer = null;
        $gesperrt = false;
        $falsch = [];
        foreach ($kandidaten as [$tenant, $t]) {
            if (!$t->aktiv || $t->gesperrt_seit) { $gesperrt = true; continue; }
            // Leader credentials live in the candidate's OWN tenant database —
            // after the discovery loop the connection still points at the last
            // tenant scanned, so rebind explicitly before reading them.
            TenantService::switchToTenant($tenant);
            Qm::forget();
            if (self::pinTreffer($t, $pin)[0]) { $treffer = [$tenant, $t]; break; }
            $falsch[] = [$tenant, $t];
        }
        if (!$treffer && count($kandidaten) === 1 && $falsch) {
            TenantService::switchToTenant($falsch[0][0]);
            self::fehlversuch($falsch[0][1]);
            TenantService::reset(); Qm::forget();
        }
        if (!$treffer) {
            TenantService::reset(); Qm::forget();
            return [null, $gesperrt
                ? ['Dieser Terminal-Zugang ist gesperrt. Die Objektleitung kann ihn entsperren.', 423]
                : ['Objekt-Kennung oder PIN falsch.', 401]];
        }

        [$tenant, $t] = $treffer;
        TenantService::switchToTenant($tenant);
        try {
            return DB::connection('tenant')->transaction(function () use ($tenant, $t, $pin, $geraet, $ip) {
                // Discovery may overlap a PIN reset or leader reassignment.
                // Re-check under the same row lock used by office changes.
                $t = Qm::t('qm_terminals')->where('id', $t->id)->lockForUpdate()->first();
                if (!$t || !$t->aktiv || $t->gesperrt_seit) {
                    return [null, ['Objekt-Kennung oder PIN nicht mehr gültig. Bitte erneut anmelden.', 401]];
                }
                if (!in_array($t->betriebsart ?? 'schicht', ['schicht', 'objektbuch'], true)) {
                    return [null, ['Ungültige Terminal-Betriebsart. Bitte das Büro kontaktieren.', 403]];
                }
                [$passt, $leitungDn] = self::pinTreffer($t, $pin);
                if (!$passt) {
                    return [null, ['Objekt-Kennung oder PIN nicht mehr gültig. Bitte erneut anmelden.', 401]];
                }
                if ($leitungDn !== null
                    && !Qm::t('mitarbeiter')->where('dienst_nr', $leitungDn)->where('aktiv', 1)->exists()) {
                    return [null, ['Diese Teamleitung ist nicht mehr aktiv. Bitte das Büro kontaktieren.', 403]];
                }
                $plain = bin2hex(random_bytes(32));
                $sitzungStd = Qm::intSetting('terminal_sitzung_std', 12);
                $sitzungStd = in_array($sitzungStd, [8, 12, 24], true) ? $sitzungStd : 12;
                $sid = Qm::t('qm_terminal_sitzungen')->insertGetId([
                    'terminal_id' => $t->id, 'token_hash' => hash('sha256', $plain), 'start' => now(),
                    'laeuft_ab' => now()->addHours($sitzungStd), 'dienst_nr' => $leitungDn,
                    'geraet' => $geraet ? mb_substr($geraet, 0, 255) : null, 'ip' => $ip,
                ]);
                DB::connection('mysql')->table('personal_access_tokens')->insert([
                    'tokenable_type' => self::TOKEN_TYPE, 'tokenable_id' => $sid, 'name' => 'qm-terminal',
                    'token' => hash('sha256', $plain), 'abilities' => json_encode(['qm-terminal', 'tenant_id' => $tenant->id,
                        'betriebsart' => $t->betriebsart ?? 'schicht', 'kontext_version' => (int) ($t->kontext_version ?? 1)]),
                    'expires_at' => now()->addHours($sitzungStd),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                Qm::t('qm_terminals')->where('id', $t->id)->update(['fehlversuche' => 0, 'letzte_anmeldung' => now()]);
                Qm::log('terminal', $t->id, 'anmeldung', null, ['geraet' => $geraet, 'ip' => $ip, 'dienst_nr' => $leitungDn]);
                return [['token' => $plain, 'tenant_slug' => $tenant->slug], null];
            });
        } finally {
            TenantService::reset();
            Qm::forget();
        }
    }

    /**
     * Does the PIN open this terminal, and for whom? Objektbuch terminals
     * accept ONLY personal leader credentials (qm_terminal_zugaenge) — the
     * legacy terminal PIN never writes under an unknown identity. Shift
     * terminals use their own shared PIN as before.
     *
     * @return array{0: bool, 1: ?string} [matched, leader dienst_nr or null]
     */
    private static function pinTreffer(object $t, string $pin): array
    {
        if (($t->betriebsart ?? 'schicht') === 'objektbuch') {
            if (!Schema::connection('tenant')->hasTable('qm_terminal_zugaenge')) return [false, null];
            foreach (Qm::t('qm_terminal_zugaenge')->where('terminal_id', $t->id)->where('aktiv', 1)->get() as $z) {
                if ($z->pin_hash && Hash::check($pin, $z->pin_hash)) return [true, (string) $z->dienst_nr];
            }
            return [false, null];
        }
        return [$t->pin_hash && Hash::check($pin, $t->pin_hash), null];
    }

    private static function fehlversuch(object $t): void
    {
        $n = (int) $t->fehlversuche + 1;
        $max = max(1, Qm::intSetting('terminal_max_fehl', 5));
        $upd = ['fehlversuche' => $n, 'updated_at' => now()];
        if ($n >= $max) {
            $upd['gesperrt_seit'] = now();
            Qm::log('terminal', $t->id, 'gesperrt', null, ['fehlversuche' => $n]);
            $obj = Qm::t('objekte')->where('obj_id', $t->obj_id)->value('objektname') ?? $t->obj_id;
            $empf = QmNotify::objektleitung($t->obj_id);
            $titel = 'Terminal gesperrt: ' . $obj;
            $text = "Nach $n falschen PINs wurde der Terminal-Zugang {$t->kennung} gesperrt. Entsperren unter Einstellungen › Qualität › Objekt-Terminals.";
            QmNotify::users($empf, 'terminal.locked', $titel, $text, '#einstellungen?tab=qualitaet&sub=terminals', 'terminal', $t->id);
            $mails = \App\Models\CentralUser::whereIn('id', $empf)->pluck('email')->all();
            QmNotify::mail($mails, 'terminal.locked', $titel, $text, 'user', implode(',', $empf), 'terminal', $t->id);
        }
        Qm::t('qm_terminals')->where('id', $t->id)->update($upd);
    }

    /** Minutes a night shift stays selectable after its planned end (late check-out). */
    public const NACHLAUF_MIN = 180;

    /**
     * Workers planned for the Objekt now (the "Wer bist du?" list): today's
     * shifts PLUS yesterday's shifts that are still running — a night shift
     * (22:00–06:00) keeps its guard on the list after midnight, and so does
     * anybody who is still clocked in.
     */
    public static function heuteGeplant(string $objId)
    {
        return self::geplantJetzt([$objId]);
    }

    /** Same for many objects (Leitstand); rows carry obj_id + datum. */
    public static function geplantJetzt(array $objIds)
    {
        if (!$objIds) return collect();
        $heute = Qm::heute();
        $gestern = Carbon::parse($heute)->subDay()->toDateString();
        $now = Carbon::now('Europe/Berlin');
        $rows = Qm::t('einsatz_mitarbeiter as em')
            ->join('einsaetze as e', 'e.einsatz_id', '=', 'em.einsatz_id')
            ->join('mitarbeiter as m', 'm.dienst_nr', '=', 'em.dienst_nr')
            ->whereIn('e.obj_id', $objIds)->whereIn('e.datum', [$gestern, $heute])->where('e.pruefung', 'geplant')->where('m.aktiv', 1)
            ->orderBy('e.datum')->orderBy('e.ist_start')->orderBy('m.vorname')
            ->get(['e.obj_id', 'e.datum', 'em.dienst_nr', 'm.vorname', 'm.name', 'e.einsatz_id', 'e.ist_start', 'e.ist_ende']);
        $alt = $rows->filter(fn ($r) => substr((string) $r->datum, 0, 10) === $gestern);
        if ($alt->isEmpty()) return $rows->values();
        $laufend = Qm::t('zeiterfassung')->whereIn('einsatz_id', $alt->pluck('einsatz_id')->unique())->whereIn('status', ['aktiv', 'pause'])
            ->get(['einsatz_id', 'dienst_nr'])->mapWithKeys(fn ($z) => [$z->einsatz_id . '|' . $z->dienst_nr => true]);
        return $rows->filter(function ($r) use ($gestern, $now, $laufend) {
            if (substr((string) $r->datum, 0, 10) !== $gestern) return true;
            if (isset($laufend[$r->einsatz_id . '|' . $r->dienst_nr])) return true;
            $von = substr((string) $r->ist_start, 0, 5);
            $bis = substr((string) $r->ist_ende, 0, 5);
            if ($von === '' || $bis === '' || $bis > $von) return false;      // ended yesterday
            // overnight: the planned end lies on today's date
            return $now->lte(Carbon::parse($now->toDateString() . ' ' . $bis, 'Europe/Berlin')->addMinutes(self::NACHLAUF_MIN));
        })->values();
    }
}
