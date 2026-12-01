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
 * Existing shift sheets are never converted, reassigned or deleted.
 */
class ObjektbuchService
{
    public static function bereit(): bool
    {
        return Qm::memo('objektbuch.schema', fn () =>
            !array_diff(['betriebsart', 'leitung_dienst_nr', 'kontext_version', 'objektbuch_ab'], self::spalten())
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

    /** Serialize a write against office reassignment, mode changes and logout. */
    public static function sperreKontext(Request $request): void
    {
        if (!$request->attributes->get('qm_objektbuch')) return;
        $expected = $request->attributes->get('qm_terminal');
        $terminal = Qm::t('qm_terminals')->where('id', $expected->id)->lockForUpdate()->first();
        $session = $request->attributes->get('qm_sitzung');
        $validSession = Qm::t('qm_terminal_sitzungen')->where('id', $session->id)->where('terminal_id', $expected->id)
            ->whereNull('ende')->where('laeuft_ab', '>', now())->exists();
        abort_unless($validSession && $terminal && $terminal->aktiv && !$terminal->gesperrt_seit
            && $terminal->betriebsart === 'objektbuch'
            && (int) $terminal->kontext_version === (int) $expected->kontext_version
            && (string) $terminal->leitung_dienst_nr === (string) $request->attributes->get('worker_dienst_nr')
            && Qm::t('mitarbeiter')->where('dienst_nr', $terminal->leitung_dienst_nr)->where('aktiv', 1)->exists(),
            409, 'Der Terminal-Zugang wurde geändert. Bitte neu anmelden.');
    }

    public static function modusSetzen(object $terminal, string $modus, ?string $leitung, int $version, $user): ?string
    {
        abort_unless(in_array($modus, ['schicht', 'objektbuch'], true) && ($modus !== 'objektbuch' || $leitung), 422);
        $pin = DB::connection('tenant')->transaction(function () use ($terminal, $modus, $leitung, $version, $user) {
            $t = Qm::t('qm_terminals')->where('id', $terminal->id)->lockForUpdate()->first();
            abort_unless((int) $t->kontext_version === $version, 409, 'Die Einstellungen wurden geändert. Bitte neu laden.');
            $leitung = $modus === 'objektbuch' ? $leitung : null;
            if ($t->betriebsart === $modus && $t->leitung_dienst_nr === $leitung) return null;
            if ($leitung) abort_unless(Qm::t('mitarbeiter')->where('dienst_nr', $leitung)->where('aktiv', 1)->exists(), 422);
            $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $update = ['betriebsart' => $modus, 'leitung_dienst_nr' => $leitung,
                'kontext_version' => $version + 1, 'updated_at' => now(),
                'pin_hash' => Hash::make($pin), 'fehlversuche' => 0, 'gesperrt_seit' => null];
            if ($modus === 'objektbuch' && !$t->objektbuch_ab) $update['objektbuch_ab'] = now();
            Qm::t('qm_terminals')->where('id', $t->id)->update($update);
            // Mark sessions ended in the same tenant transaction. Even a
            // central token-cleanup failure cannot keep an old session valid.
            Qm::t('qm_terminal_sitzungen')->where('terminal_id', $t->id)->whereNull('ende')->update(['ende' => now()]);
            Qm::log('terminal', $t->id, 'betriebsart', [
                'betriebsart' => $t->betriebsart, 'leitung_dienst_nr' => $t->leitung_dienst_nr,
            ], array_intersect_key($update, array_flip(['betriebsart', 'leitung_dienst_nr', 'kontext_version', 'objektbuch_ab'])), $user);
            return $pin;
        });
        Qm::forget();
        Qm::changed('terminals', (string) $terminal->obj_id);
        return $pin;
    }
}
