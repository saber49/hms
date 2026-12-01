<?php

namespace App\Services\Qm;

use App\Support\Qm\Qm;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * One daily, append-only Objekt book, independent of employee attendance.
 * Several office-assigned team leaders may write into it — each with his own
 * credential (qm_terminal_zugaenge), never with a shared identity. Existing
 * shift sheets are never converted, reassigned or deleted.
 */
class ObjektbuchService
{
    public static function bereit(): bool
    {
        return Qm::memo('objektbuch.schema', fn () =>
            !array_diff(['betriebsart', 'leitung_dienst_nr', 'kontext_version', 'objektbuch_ab'], self::spalten())
            && Schema::connection('tenant')->hasTable('qm_terminal_zugaenge')
            && Schema::connection('tenant')->hasColumn('qm_wb_blaetter', 'objektbuch_tag')
            && Schema::connection('tenant')->hasIndex('qm_wb_blaetter', 'qm_objektbuch_tag_unique'));
    }

    private static function spalten(): array
    {
        return Qm::memo('objektbuch.spalten', fn () => Schema::connection('tenant')->getColumnListing('qm_terminals'));
    }

    public static function aktiv(string $objId): bool
    {
        // An incomplete schema must never silently restore personal writers.
        return in_array('betriebsart', self::spalten(), true) && Qm::memo('objektbuch.' . $objId, fn () =>
            Qm::t('qm_terminals')->where('obj_id', $objId)->value('betriebsart') === 'objektbuch');
    }

    public static function datum($value = null): string
    {
        $value = $value ?? Qm::wachbuchTag();
        abort_unless(is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value), 422, 'Ungültiger Buchtag.');
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value, 'Europe/Berlin');
        } catch (\Throwable $e) {
            abort(422, 'Ungültiger Buchtag.');
        }
        abort_unless($date && $date->format('Y-m-d') === $value && $value <= Qm::wachbuchTag(), 422, 'Ungültiger Buchtag.');
        return $value;
    }

    public static function blatt(string $objId, string $datum): object
    {
        abort_unless(self::bereit() && self::aktiv($objId) && WachbuchService::aktiv($objId), 409, 'Objektwachbuch ist nicht aktiv oder noch nicht eingerichtet.');
        $find = fn () => Qm::t('qm_wb_blaetter')->where('obj_id', $objId)->where('objektbuch_tag', $datum)->first();
        if ($blatt = $find()) return $blatt;
        try {
            $id = Qm::t('qm_wb_blaetter')->insertGetId([
                'obj_id' => $objId, 'datum' => $datum, 'objektbuch_tag' => $datum,
                'geoeffnet_am' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            if ($blatt = $find()) return $blatt;
            throw $e;
        }
        return Qm::t('qm_wb_blaetter')->find($id);
    }

    public static function ziel(Request $request, ?string $datum = null): object
    {
        abort_unless($request->attributes->get('qm_objektbuch'), 403);
        abort_if($request->filled('einsatz_id'), 409, 'Schicht-Einträge dürfen nicht in das Objektwachbuch umgebucht werden.');
        abort_unless($datum !== null || $request->filled('objektbuch_datum'), 409, 'Der bestätigte Buchtag fehlt. Bitte Ansicht neu laden.');
        $datum = self::datum($datum ?? $request->input('objektbuch_datum'));
        abort_unless($datum === Qm::wachbuchTag() || Carbon::parse($datum . ' ' . Qm::tagBeginn(), 'Europe/Berlin')
            ->addDay()->addHours(12)->gte(now()), 409, 'Die Nachreichfrist dieses Buchtags ist abgelaufen.');
        $obj = (string) $request->attributes->get('qm_terminal_obj');
        if ($datum !== Qm::wachbuchTag()) {
            $blatt = Qm::t('qm_wb_blaetter')->where('obj_id', $obj)->where('objektbuch_tag', $datum)->first();
            abort_unless($blatt, 409, 'Ein historisches Buch darf nicht nachträglich angelegt werden.');
            return $blatt;
        }
        return self::blatt($obj, $datum);
    }

    /** Active leader credential of a terminal, or null. */
    public static function zugang(int $terminalId, ?string $dienstNr): ?object
    {
        if (!$dienstNr || !Schema::connection('tenant')->hasTable('qm_terminal_zugaenge')) return null;
        return Qm::t('qm_terminal_zugaenge')->where('terminal_id', $terminalId)
            ->where('dienst_nr', $dienstNr)->where('aktiv', 1)->first();
    }

    /** Serialize a write against office reassignment, mode changes and logout. */
    public static function sperreKontext(Request $request): void
    {
        if (!$request->attributes->get('qm_objektbuch')) return;
        $expected = $request->attributes->get('qm_terminal');
        $terminal = Qm::t('qm_terminals')->where('id', $expected->id)->lockForUpdate()->first();
        $session = $request->attributes->get('qm_sitzung');
        $dn = (string) $request->attributes->get('worker_dienst_nr');
        $validSession = Qm::t('qm_terminal_sitzungen')->where('id', $session->id)->where('terminal_id', $expected->id)
            ->where('dienst_nr', $dn)->whereNull('ende')->where('laeuft_ab', '>', now())->exists();
        $zugang = self::zugang((int) $expected->id, $dn);
        abort_unless($validSession && $zugang && $terminal && $terminal->aktiv && !$terminal->gesperrt_seit
            && $terminal->betriebsart === 'objektbuch'
            && (int) $terminal->kontext_version === (int) $expected->kontext_version
            && Qm::t('mitarbeiter')->where('dienst_nr', $dn)->where('aktiv', 1)->exists(),
            409, 'Der Terminal-Zugang wurde geändert. Bitte neu anmelden.');
    }

    /**
     * Switch the operating mode. Objektbuch requires at least one active leader
     * credential — $leitung may name the initial one (a fresh PIN is issued for
     * him only if he has no active credential yet). Returning to shift mode
     * rotates the terminal PIN. Either way every existing session ends and the
     * context version rises; leader PINs themselves stay valid.
     */
    public static function modusSetzen(object $terminal, string $modus, ?string $leitung, int $version, $user): ?string
    {
        abort_unless(in_array($modus, ['schicht', 'objektbuch'], true), 422);
        $pin = DB::connection('tenant')->transaction(function () use ($terminal, $modus, $leitung, $version, $user) {
            $t = Qm::t('qm_terminals')->where('id', $terminal->id)->lockForUpdate()->first();
            abort_unless((int) $t->kontext_version === $version, 409, 'Die Einstellungen wurden geändert. Bitte neu laden.');
            $pin = null;
            if ($modus === 'objektbuch') {
                $hatZugang = Qm::t('qm_terminal_zugaenge')->where('terminal_id', $t->id)->where('aktiv', 1)->exists();
                if ($leitung && !self::zugang((int) $t->id, $leitung)) {
                    abort_unless(Qm::t('mitarbeiter')->where('dienst_nr', $leitung)->where('aktiv', 1)->exists(), 422);
                    $pin = self::zugangAnlegen((int) $t->id, $leitung, $user);
                    $hatZugang = true;
                }
                abort_unless($hatZugang, 422, 'Bitte zuerst mindestens eine Teamleitung mit eigenem Zugang zuweisen.');
            }
            if ($t->betriebsart === $modus) {
                // No mode change: an added initial leader gets his PIN, but
                // nobody's session ends and no credential rotates.
                return $pin;
            }
            $pinSchicht = null;
            $update = ['betriebsart' => $modus, 'kontext_version' => $version + 1, 'updated_at' => now(),
                'fehlversuche' => 0, 'gesperrt_seit' => null];
            if ($modus === 'objektbuch') {
                if (!$t->objektbuch_ab) $update['objektbuch_ab'] = now();
                $update['leitung_dienst_nr'] = null; // legacy single-leader field — zugaenge are authoritative now
            } else {
                // Shift mode uses the terminal PIN again: rotate it, because the
                // old one may have been copied into a leader credential.
                $pinSchicht = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $update['pin_hash'] = Hash::make($pinSchicht);
            }
            Qm::t('qm_terminals')->where('id', $t->id)->update($update);
            // Mark sessions ended in the same tenant transaction. Even a
            // central token-cleanup failure cannot keep an old session valid.
            Qm::t('qm_terminal_sitzungen')->where('terminal_id', $t->id)->whereNull('ende')->update(['ende' => now()]);
            Qm::log('terminal', $t->id, 'betriebsart', ['betriebsart' => $t->betriebsart],
                array_intersect_key($update, array_flip(['betriebsart', 'kontext_version', 'objektbuch_ab'])), $user);
            return $pin ?? $pinSchicht;
        });
        Qm::forget();
        Qm::changed('terminals', (string) $terminal->obj_id);
        return $pin;
    }

    /** Create or reactivate a leader credential with a fresh PIN. Caller holds the terminal lock. */
    private static function zugangAnlegen(int $terminalId, string $dienstNr, $user): string
    {
        $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $data = ['pin_hash' => Hash::make($pin), 'aktiv' => 1, 'updated_at' => now()];
        $row = Qm::t('qm_terminal_zugaenge')->where('terminal_id', $terminalId)->where('dienst_nr', $dienstNr)->first();
        if ($row) {
            Qm::t('qm_terminal_zugaenge')->where('id', $row->id)->update($data);
        } else {
            Qm::t('qm_terminal_zugaenge')->insert($data + [
                'terminal_id' => $terminalId, 'dienst_nr' => $dienstNr,
                'created_by' => $user->id ?? null, 'created_at' => now(),
            ]);
        }
        return $pin;
    }

    /**
     * Add a team leader or issue him a new PIN. Only HIS sessions end — the
     * other leaders keep working. Returns the plain PIN exactly once.
     */
    public static function leitungZugang(object $terminal, string $dienstNr, $user): string
    {
        abort_unless(Qm::t('mitarbeiter')->where('dienst_nr', $dienstNr)->where('aktiv', 1)->exists(), 422);
        $pin = DB::connection('tenant')->transaction(function () use ($terminal, $dienstNr, $user) {
            Qm::t('qm_terminals')->where('id', $terminal->id)->lockForUpdate()->first();
            $pin = self::zugangAnlegen((int) $terminal->id, $dienstNr, $user);
            self::sitzungenBeendenFuer((int) $terminal->id, $dienstNr);
            Qm::log('terminal', $terminal->id, 'leitung_pin', null, ['dienst_nr' => $dienstNr], $user);
            return $pin;
        });
        Qm::changed('terminals', (string) $terminal->obj_id);
        return $pin;
    }

    /** Revoke one leader: credential inactive, only his sessions end. Book and other leaders untouched. */
    public static function leitungEntfernen(object $terminal, string $dienstNr, $user): void
    {
        DB::connection('tenant')->transaction(function () use ($terminal, $dienstNr, $user) {
            Qm::t('qm_terminals')->where('id', $terminal->id)->lockForUpdate()->first();
            $z = Qm::t('qm_terminal_zugaenge')->where('terminal_id', $terminal->id)->where('dienst_nr', $dienstNr)->first();
            abort_unless($z, 404);
            Qm::t('qm_terminal_zugaenge')->where('id', $z->id)->update(['aktiv' => 0, 'updated_at' => now()]);
            self::sitzungenBeendenFuer((int) $terminal->id, $dienstNr);
            Qm::log('terminal', $terminal->id, 'leitung_entfernt', null, ['dienst_nr' => $dienstNr], $user);
        });
        Qm::changed('terminals', (string) $terminal->obj_id);
    }

    /** End only the sessions of one writer on this terminal (tenant rows first). */
    public static function sitzungenBeendenFuer(int $terminalId, string $dienstNr): void
    {
        $ids = Qm::t('qm_terminal_sitzungen')->where('terminal_id', $terminalId)
            ->where('dienst_nr', $dienstNr)->whereNull('ende')->pluck('id');
        if ($ids->isEmpty()) return;
        Qm::t('qm_terminal_sitzungen')->whereIn('id', $ids)->update(['ende' => now()]);
        // Central tokens are shared across tenants, so session ids can collide.
        // Decode abilities instead of a fragile substring match on the tenant id.
        $tenantId = \App\Services\TenantService::current()->id ?? 0;
        $tokens = DB::connection('mysql')->table('personal_access_tokens')
            ->where('tokenable_type', TerminalService::TOKEN_TYPE)->whereIn('tokenable_id', $ids)->get();
        foreach ($tokens as $tok) {
            $ab = json_decode((string) $tok->abilities, true);
            if ((int) ($ab['tenant_id'] ?? 0) === (int) $tenantId) {
                DB::connection('mysql')->table('personal_access_tokens')->where('id', $tok->id)->delete();
            }
        }
    }

    /** Active leader credentials of a terminal with worker names for the office UI. */
    public static function zugaenge(int $terminalId)
    {
        if (!Schema::connection('tenant')->hasTable('qm_terminal_zugaenge')) return collect();
        return Qm::t('qm_terminal_zugaenge as z')
            ->leftJoin('mitarbeiter as m', 'm.dienst_nr', '=', 'z.dienst_nr')
            ->where('z.terminal_id', $terminalId)
            ->orderBy('m.vorname')->orderBy('m.name')
            ->get(['z.id', 'z.dienst_nr', 'z.aktiv', 'm.vorname', 'm.name', 'm.aktiv as worker_aktiv'])
            ->map(fn ($z) => [
                'dienst_nr' => $z->dienst_nr,
                'name' => trim(($z->vorname ?? '') . ' ' . ($z->name ?? '')) ?: $z->dienst_nr,
                'aktiv' => (bool) $z->aktiv, 'worker_aktiv' => (bool) $z->worker_aktiv,
            ]);
    }
}
