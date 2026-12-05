<?php

namespace App\Services\Qm;

use App\Support\Qm\Qm;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wachbuch core — the ONLY place that writes qm_wb_blaetter / qm_wb_eintraege.
 *
 * Rules (spec §10 Revisionssicherheit):
 *  - entries are append-only; a correction is a new entry of art
 *    'berichtigung' pointing to the corrected one (ref_id),
 *  - every sheet carries a hash chain: hash = sha256(vorgaenger | payload),
 *  - timestamps come from the server; offline entries keep the device time
 *    in erfasst_am and are flagged nachgereicht.
 */
class WachbuchService
{
    public const ARTEN = [
        'dienstbeginn' => 'Dienstbeginn', 'dienstende' => 'Dienstende', 'notiz' => 'Notiz',
        'vorkommnis' => 'Vorkommnis', 'alarm' => 'Alarm', 'besucher' => 'Besucher',
        'lieferung' => 'Lieferung / Fremdfirma', 'foto' => 'Foto',
        'uebergabe' => 'Übergabe', 'hinweis' => 'Hinweis', 'berichtigung' => 'Berichtigung',
        'teamliste' => 'Teamliste',
    ];

    /** Arten a guard may write by hand (the rest is automatic). */
    public const MANUELL = ['notiz', 'vorkommnis', 'alarm', 'besucher', 'lieferung', 'uebergabe', 'foto', 'hinweis', 'berichtigung'];

    public const FREIGABE_DURCH = ['objektleitung', 'auftraggeber', 'haustechnik', 'empfang', 'liste_kunde', 'ohne'];

    public static function aktiv(string $objId): bool
    {
        return Qm::ready() && Qm::boolSetting('modul_wachbuch') && (bool) Qm::objektEinstellung($objId)->wachbuch_aktiv;
    }

    public static function schreiberVerfuegbar(): bool
    {
        return Qm::memo('wb.schreiber', fn () => Schema::connection('tenant')->hasColumn('einsaetze', 'wachbuch_schreiber'));
    }

    public static function darfSchreiben(string $einsatzId, string $dienstNr, bool $lock = false): bool
    {
        if (!self::schreiberVerfuegbar()) return true;
        if ($einsatzId === '' || $dienstNr === '') return false;
        $q = Qm::t('einsaetze')->where('einsatz_id', $einsatzId);
        $writer = ($lock ? $q->lockForUpdate() : $q)->value('wachbuch_schreiber');
        return $writer === $dienstNr && self::schreiberKandidaten([$einsatzId])->where('em.dienst_nr', $dienstNr)->exists();
    }

    public static function schreiberKandidaten($einsatzIds)
    {
        return Qm::t('einsatz_mitarbeiter as em')->join('mitarbeiter as m', 'm.dienst_nr', '=', 'em.dienst_nr')
            ->whereIn('em.einsatz_id', $einsatzIds)->where('m.aktiv', 1);
    }

    public static function standardsVerfuegbar(): bool
    {
        return self::schreiberVerfuegbar() && Qm::memo('wb.zeitstandards', fn () =>
            Schema::connection('tenant')->hasColumn('qm_objekt_einstellungen', 'wb_standard_zeitfenster'));
    }

    public static function standardZeitfenster(?string $beginn, ?string $ende): ?string
    {
        $fenster = substr((string) $beginn, 0, 5) . '-' . substr((string) $ende, 0, 5);
        return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d-(?:[01]\d|2[0-3]):[0-5]\d\z/', $fenster) ? $fenster : null;
    }

    public static function standardZeitfensterEinstellungen(object $cfg): array
    {
        $regeln = json_decode((string) ($cfg->wb_standard_zeitfenster ?? ''), true);
        return is_array($regeln) ? $regeln : [];
    }

    public static function standardFuerSchicht(object $cfg, array $regeln, ?string $beginn, ?string $ende): ?string
    {
        $fenster = self::standardZeitfenster($beginn, $ende);
        // An explicit null disables a legacy default for this particular time slot.
        if ($fenster !== null && array_key_exists($fenster, $regeln)) return $regeln[$fenster];
        $von = substr((string) $beginn, 0, 5);
        if ($von >= '05:00' && $von < '12:00') return $cfg->wb_standard_frueh ?? null;
        if ($von >= '17:00' && $von < '22:00') return $cfg->wb_standard_abend ?? null;
        return null;
    }

    /** Called in the attendance transaction, before inserting the first check-in. */
    public static function standardBeimCheckIn(string $einsatzId, string $objId): void
    {
        if (!self::schreiberVerfuegbar() || !self::aktiv($objId)) return;
        $cfg = Qm::objektEinstellung($objId);
        $regeln = self::standardZeitfensterEinstellungen($cfg);
        if (!array_filter($regeln) && empty($cfg->wb_standard_frueh) && empty($cfg->wb_standard_abend)) return;
        $shift = Qm::t('einsaetze')->where('einsatz_id', $einsatzId)->where('obj_id', $objId)->lockForUpdate()->first();
        if (!$shift || $shift->wachbuch_schreiber || $shift->pruefung !== 'geplant'
            || ($shift->hms_bestaetigt ?? null) === 'nein' || !empty($shift->bestell_storno_at)) return;
        $writer = self::standardFuerSchicht($cfg, $regeln, $shift->ist_start, $shift->ist_ende);
        if (!$writer || !self::schreiberKandidaten([$einsatzId])->where('em.dienst_nr', $writer)->exists()
            || Qm::t('zeiterfassung')->where('einsatz_id', $einsatzId)->lockForUpdate()->first(['id'])) return;
        // Pin the effective writer so changing an object default cannot revoke offline entries.
        Qm::t('einsaetze')->where('einsatz_id', $einsatzId)->update(['wachbuch_schreiber' => $writer]);
        Qm::log('wachbuch_schicht', $einsatzId, 'schreiber_standard', null, ['dienst_nr' => $writer]);
    }

    public static function teamListe(array $eintraege): ?array
    {
        foreach (array_reverse($eintraege) as $eintrag) {
            if ($eintrag['art'] === 'teamliste') return $eintrag['details']['team'] ?? [];
        }
        return null;
    }

    // ---------------------------------------------------------------
    // Sheets
    // ---------------------------------------------------------------

    /** Sheet of a worker's shift (created on first use). */
    public static function blattFuerSchicht(string $einsatzId, string $dienstNr): ?object
    {
        $e = Qm::t('einsaetze')->where('einsatz_id', $einsatzId)->first(['einsatz_id', 'obj_id', 'datum']);
        if (!$e || !$e->obj_id) return null;
        $b = Qm::t('qm_wb_blaetter')->where('einsatz_id', $einsatzId)->where('dienst_nr', $dienstNr)->first();
        if ($b) return $b;
        try {
            $id = Qm::t('qm_wb_blaetter')->insertGetId([
                'obj_id' => $e->obj_id, 'einsatz_id' => $einsatzId, 'dienst_nr' => $dienstNr,
                'datum' => substr((string) $e->datum, 0, 10), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $ex) {
            // parallel request created it (unique einsatz_id + dienst_nr)
            return Qm::t('qm_wb_blaetter')->where('einsatz_id', $einsatzId)->where('dienst_nr', $dienstNr)->first();
        }
        return Qm::t('qm_wb_blaetter')->find($id);
    }

    /** Office sheet of an Objekt and day (entries written without a shift). */
    public static function bueroBlatt(string $objId, string $datum): object
    {
        $b = Qm::t('qm_wb_blaetter')->where('obj_id', $objId)->where('datum', $datum)
            ->whereNull('einsatz_id')->whereNull('dienst_nr');
        if (Qm::memo('objektbuch.history', fn () => Schema::connection('tenant')->hasColumn('qm_wb_blaetter', 'objektbuch_tag'))) {
            $b->whereNull('objektbuch_tag');
        }
        $b = $b->orderByDesc('id')->first();
        if ($b && !$b->gegengezeichnet_am) return $b;
        // A countersigned sheet stays immutable. Amendments start a separate
        // office sheet, and a later report approval creates a new version.
        $id = Qm::t('qm_wb_blaetter')->insertGetId([
            'obj_id' => $objId, 'datum' => $datum, 'geoeffnet_am' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return Qm::t('qm_wb_blaetter')->find($id);
    }

    // ---------------------------------------------------------------
    // Append (hash chain)
    // ---------------------------------------------------------------

    /**
     * Append one entry. $e: art, text, ort, details[], wichtig, ref_id,
     * erfasst_am (device time, ISO), client_uuid. $ctx: quelle, dienst_nr,
     * user_id, erfasst_von, auto. Returns the stored row (idempotent on
     * client_uuid).
     */
    public static function append(object $blatt, array $e, array $ctx): object
    {
        if ($e['art'] === 'schluessel') throw new \DomainException('Schlüsselvorgänge werden nicht mehr erfasst.');
        if (!empty($e['client_uuid'])) {
            $dup = Qm::t('qm_wb_eintraege')->where('client_uuid', $e['client_uuid'])->first();
            if ($dup) {
                if ((int) $dup->blatt_id !== (int) $blatt->id || $dup->obj_id !== $blatt->obj_id) {
                    throw new \DomainException('Diese Offline-ID gehört zu einem anderen Wachbuchblatt.');
                }
                if (($ctx['quelle'] ?? 'app') === 'app'
                    && $dup->dienst_nr !== ($ctx['dienst_nr'] ?? null)) {
                    throw new \DomainException('Diese Offline-ID gehört zu einem anderen Verfasser.');
                }
                return $dup;
            }
        }

        $id = DB::connection('tenant')->transaction(function () use ($blatt, $e, $ctx) {
            if (empty($ctx['auto']) && ($ctx['quelle'] ?? 'app') === 'app'
                && !self::darfSchreiben((string) $blatt->einsatz_id, (string) ($ctx['dienst_nr'] ?? ''), true)) {
                throw new \DomainException('Nur die eingeteilte Person darf dieses Wachbuch führen.');
            }
            $b = Qm::t('qm_wb_blaetter')->where('id', $blatt->id)->lockForUpdate()->first();
            if (!$b || $b->obj_id !== $blatt->obj_id) throw new \DomainException('Wachbuchblatt nicht gefunden.');
            // Two retries may both miss the fast lookup before acquiring
            // this sheet lock. Re-check before assigning the next number.
            if (!empty($e['client_uuid'])) {
                $dup = Qm::t('qm_wb_eintraege')->where('client_uuid', $e['client_uuid'])->first();
                if ($dup) {
                    if ((int) $dup->blatt_id !== (int) $b->id || $dup->obj_id !== $b->obj_id
                        || (($ctx['quelle'] ?? 'app') === 'app' && $dup->dienst_nr !== ($ctx['dienst_nr'] ?? null))) {
                        throw new \DomainException('Diese Offline-ID gehört zu einem anderen Kontext.');
                    }
                    return $dup->id;
                }
            }
            // A countersignature freezes the sheet. Later office entries,
            // corrections, offline catch-ups and status edits must create a
            // NEW sheet/record elsewhere — never change what was signed.
            if ($b->gegengezeichnet_am) throw new \DomainException('Das Blatt ist bereits gegengezeichnet und darf nicht mehr geändert werden.');
            if (!empty($b->objektbuch_tag)) throw new \DomainException('Dieses historische Objektwachbuch ist schreibgeschützt.');
            if (empty($ctx['auto'])) {
                [$e, $error] = self::pruefeObjektEintrag($b, $e, true);
                if ($error) throw new \DomainException(collect($error)->flatten()->first());
            }
            $nr = (int) $b->letzte_nr + 1;
            // Whole seconds: MySQL TIMESTAMP rounds fractions, the hash must match the stored value.
            $now = Carbon::now()->startOfSecond();
            $erfasst = !empty($e['erfasst_am']) ? Carbon::parse($e['erfasst_am'])->utc() : null;
            // Device time more than 2 minutes in the past = recorded offline.
            $nachgereicht = (empty($ctx['auto']) && $erfasst && $erfasst->lt($now->copy()->subMinutes(2)))
                || (!empty($b->objektbuch_tag) && substr((string) $b->objektbuch_tag, 0, 10) < Qm::wachbuchTag());
            $row = [
                'blatt_id'     => $b->id,
                'obj_id'       => $b->obj_id,
                'nr'           => $nr,
                'art'          => $e['art'],
                'zeit'         => $now,
                'erfasst_am'   => $erfasst,
                'nachgereicht' => $nachgereicht,
                'ort'          => isset($e['ort']) ? mb_substr((string) $e['ort'], 0, 200) : null,
                'text'         => $e['text'] ?? null,
                'details'      => !empty($e['details']) ? json_encode($e['details'], JSON_UNESCAPED_UNICODE) : null,
                'wichtig'      => !empty($e['wichtig']) || in_array($e['art'], ['vorkommnis', 'alarm'], true),
                'auto'         => !empty($ctx['auto']),
                'ref_id'       => $e['ref_id'] ?? null,
                'quelle'       => $ctx['quelle'] ?? 'app',
                'dienst_nr'    => $ctx['dienst_nr'] ?? null,
                'user_id'      => $ctx['user_id'] ?? null,
                'erfasst_von'  => $ctx['erfasst_von'] ?? null,
                'client_uuid'  => $e['client_uuid'] ?? null,
                'vorgaenger_hash' => $b->letzter_hash,
                'status'       => in_array($e['art'], ['vorkommnis', 'alarm'], true) ? 'offen' : null,
            ];
            $row['hash'] = self::hash($row);
            $id = Qm::t('qm_wb_eintraege')->insertGetId($row);
            Qm::t('qm_wb_blaetter')->where('id', $b->id)->update([
                'letzte_nr' => $nr, 'letzter_hash' => $row['hash'], 'updated_at' => $now,
                'geoeffnet_am' => $b->geoeffnet_am ?? $now,
            ]);
            return $id;
        });

        $row = Qm::t('qm_wb_eintraege')->find($id);
        Qm::changed('wachbuch', (string) $row->obj_id);
        if (in_array($row->art, ['vorkommnis', 'alarm'], true)) {
            QmNotify::vorkommnis($row);
        }
        return $row;
    }

    /** Canonical payload hash — fields that must never change. */
    public static function hash(array $r): string
    {
        $int = fn ($v) => $v === null || $v === '' ? null : (int) $v;
        $str = fn ($v) => $v === null ? null : (string) $v;
        // MySQL re-formats JSON columns — hash a canonical (key-sorted) encoding.
        $canon = function ($v) use (&$canon) {
            if (!is_array($v)) return $v;
            if (!array_is_list($v)) ksort($v);
            return array_map($canon, $v);
        };
        $details = ($r['details'] ?? null) === null ? null : json_encode($canon(json_decode((string) $r['details'], true)), JSON_UNESCAPED_UNICODE);
        $payload = json_encode([
            (int) $r['nr'], (string) $r['art'], Carbon::parse($r['zeit'], 'UTC')->utc()->format('Y-m-d\TH:i:s\Z'),
            $str($r['ort'] ?? null), $str($r['text'] ?? null), $details, (bool) $r['wichtig'],
            $int($r['ref_id'] ?? null), $str($r['dienst_nr'] ?? null), $int($r['user_id'] ?? null), $str($r['erfasst_von'] ?? null),
        ], JSON_UNESCAPED_UNICODE);
        return hash('sha256', ($r['vorgaenger_hash'] ?? '') . '|' . $payload);
    }

    /**
     * Re-computes the chain of one sheet; returns the first broken nr or null.
     * Also catches removed entries: numbers must be gapless from 1 and the
     * last entry must match the sheet's letzte_nr / letzter_hash (a deleted
     * tail would otherwise leave a shorter but valid chain).
     */
    public static function pruefeKette(int $blattId, ?object $blatt = null): ?int
    {
        $prev = null;
        $nr = 0;
        foreach (Qm::t('qm_wb_eintraege')->where('blatt_id', $blattId)->orderBy('nr')->get() as $r) {
            $arr = (array) $r;
            if ((int) $r->nr !== ++$nr) return $nr;
            if (($r->vorgaenger_hash ?? null) !== $prev || self::hash($arr) !== $r->hash) return (int) $r->nr;
            $prev = $r->hash;
        }
        $blatt ??= Qm::t('qm_wb_blaetter')->find($blattId);
        if ($blatt && ((int) $blatt->letzte_nr !== $nr || ($blatt->letzter_hash ?? null) !== $prev)) return $nr + 1;
        return null;
    }

    /**
     * Verify one frozen chain position (nr + hash, e.g. the head an approved
     * Tagesbericht or an e-mailed export pinned) against the LIVE chain of
     * the sheet. The frozen position must still sit intact on the chain at
     * exactly its frozen nr; entries appended later are legitimate and end
     * in status 'ok_erweitert'. Any missing, reordered or altered entry at
     * or before the frozen point — or a broken live chain anywhere — is
     * 'manipuliert'. Returns ['status' => …, 'detail' => …]:
     *   ok            frozen position intact, chain tip unchanged since
     *   ok_erweitert  frozen position intact, entries appended afterwards
     *   manipuliert   frozen point altered/missing, or the chain is broken
     *   entfernt      the frozen entry itself is gone (or never existed)
     */
    public static function pruefeKettePunkt(int $blattId, int $frozenNr, ?string $frozenHash): array
    {
        $frozenNr = max(0, $frozenNr);
        $prev = null;
        $nr = 0;
        $count = 0;
        $brokenAt = null;
        $frozenFound = false;
        $frozenMatch = false;
        foreach (Qm::t('qm_wb_eintraege')->where('blatt_id', $blattId)->orderBy('nr')->get() as $r) {
            $count++;
            if ($brokenAt === null) {
                if ((int) $r->nr !== $nr + 1) {
                    $brokenAt = $nr + 1;
                } else {
                    $nr = (int) $r->nr;
                    if (($r->vorgaenger_hash ?? null) !== $prev || self::hash((array) $r) !== $r->hash) {
                        $brokenAt = (int) $r->nr;
                    }
                    $prev = $r->hash;
                }
            }
            if ((int) $r->nr === $frozenNr && $frozenNr > 0) {
                $frozenFound = true;
                // Position comparison is meaningful only up to an intact chain.
                $frozenMatch = $brokenAt === null && hash_equals((string) $frozenHash, (string) $r->hash);
            }
        }
        if ($frozenNr === 0) {
            // Nothing was frozen (sheet empty at freeze time): only the live
            // chain itself must be intact.
            return $brokenAt !== null
                ? ['status' => 'manipuliert', 'detail' => 'Prüfkette ab Eintrag #' . $brokenAt . ' verletzt.']
                : ['status' => $count > 0 ? 'ok_erweitert' : 'ok', 'detail' => 'Zum Festpunkt keine Einträge vorhanden.'];
        }
        if (!$frozenFound) {
            return ['status' => 'entfernt', 'detail' => 'Eintrag Nr. ' . $frozenNr . ' fehlt in der Kette (' . $count . ' Einträge vorhanden).'];
        }
        if (!$frozenMatch) {
            return ['status' => 'manipuliert', 'detail' => 'Hash des festgelegten Eintrags Nr. ' . $frozenNr . ' weicht ab.'];
        }
        if ($brokenAt !== null) {
            return ['status' => 'manipuliert', 'detail' => 'Festpunkt intakt, aber die Kette ist ab Eintrag #' . $brokenAt . ' verletzt.'];
        }
        if ($count > $frozenNr) {
            return ['status' => 'ok_erweitert', 'detail' => 'Festpunkt intakt; ' . ($count - $frozenNr) . ' Einträge kamen danach hinzu.'];
        }
        return ['status' => 'ok', 'detail' => 'Festpunkt und Kette intakt.'];
    }

    // ---------------------------------------------------------------
    // Check-in / check-out automation (hooked from WorkerAppZeitController)
    // ---------------------------------------------------------------

    public static function nachCheckIn(string $einsatzId, string $dienstNr, Carbon $counted, Carbon $real, string $quelle = 'app'): void
    {
        try {
            $e = Qm::t('einsaetze')->where('einsatz_id', $einsatzId)->first(['obj_id', 'datum', 'ist_start']);
            if (!$e || !self::aktiv((string) $e->obj_id)) return;
            $blatt = self::blattFuerSchicht($einsatzId, $dienstNr);
            if (!$blatt) return;
            $name = Qm::workerName($dienstNr);
            $plan = $e->ist_start ? substr((string) $e->ist_start, 0, 5) : null;
            $abw = null;
            if ($plan) {
                $planAt = Carbon::parse(substr((string) $e->datum, 0, 10) . ' ' . $plan, 'Europe/Berlin');
                $min = (int) round(($real->getTimestamp() - $planAt->getTimestamp()) / 60);
                $abw = $min;
            }
            $text = 'Dienstbeginn ' . $real->copy()->setTimezone('Europe/Berlin')->format('H:i')
                . ($plan ? ' (Plan ' . $plan . ($abw ? ', ' . ($abw > 0 ? '+' : '') . $abw . ' min' : '') . ')' : '');
            $ctx = ['quelle' => $quelle, 'dienst_nr' => $dienstNr, 'erfasst_von' => $name, 'auto' => true];
            self::append($blatt, ['art' => 'dienstbeginn', 'text' => $text, 'erfasst_am' => $real->toIso8601String(),
                'details' => ['plan' => $plan, 'abweichung_min' => $abw]], $ctx);

            // Handover note of the previous shift on this Objekt.
            $vorher = Qm::t('qm_wb_blaetter')->where('obj_id', $e->obj_id)->where('id', '!=', $blatt->id)
                ->whereNotNull('geschlossen_am')->whereNotNull('hinweis_nachfolger')
                ->where('geschlossen_am', '>=', now()->subHours(36))
                ->orderByDesc('geschlossen_am')->first();
            if ($vorher && trim((string) $vorher->hinweis_nachfolger) !== '') {
                self::append($blatt, [
                    'art' => 'uebergabe',
                    'text' => trim((string) $vorher->hinweis_nachfolger),
                    'details' => ['von' => Qm::workerName($vorher->dienst_nr), 'blatt_id' => (int) $vorher->id],
                ], $ctx);
            }
        } catch (\Throwable $ex) {
            report($ex); // the clock-in itself must never fail because of the Wachbuch
        }
    }

    public static function nachCheckOut(string $einsatzId, string $dienstNr, Carbon $real, ?string $uebergabe = null, string $quelle = 'app'): void
    {
        try {
            $blatt = Qm::t('qm_wb_blaetter')->where('einsatz_id', $einsatzId)->where('dienst_nr', $dienstNr)->first();
            if (!$blatt || $blatt->geschlossen_am) return;
            $ctx = ['quelle' => $quelle, 'dienst_nr' => $dienstNr, 'erfasst_von' => Qm::workerName($dienstNr), 'auto' => true];
            $uebergabe = self::darfSchreiben($einsatzId, $dienstNr) ? trim((string) $uebergabe) : '';
            if ($uebergabe !== '') {
                self::append($blatt, ['art' => 'uebergabe', 'text' => mb_substr($uebergabe, 0, 2000), 'details' => ['an' => 'folgeschicht']], $ctx);
            }
            $details = $quelle === 'system' && self::uebergabeVorDienstendeFehlt($einsatzId, $dienstNr, (string) $blatt->obj_id)
                ? ['uebergabe_fehlt' => true] : [];
            self::append($blatt, ['art' => 'dienstende', 'text' => 'Dienstende ' . $real->copy()->setTimezone('Europe/Berlin')->format('H:i'),
                'details' => $details, 'erfasst_am' => $real->toIso8601String()], $ctx);
            Qm::t('qm_wb_blaetter')->where('id', $blatt->id)->update([
                'geschlossen_am' => now(), 'hinweis_nachfolger' => $uebergabe !== '' ? mb_substr($uebergabe, 0, 2000) : null,
                'updated_at' => now(),
            ]);
            Qm::changed('wachbuch', (string) $blatt->obj_id);
        } catch (\Throwable $ex) {
            report($ex);
        }
    }

    public static function uebergabeVorDienstendeFehlt(string $einsatzId, string $dienstNr, string $objId): bool
    {
        if (!self::aktiv($objId) || !Qm::objektEinstellung($objId)->uebergabe_checkliste) return false;
        if (!self::darfSchreiben($einsatzId, $dienstNr)) return false;
        $blatt = Qm::t('qm_wb_blaetter')->where('obj_id', $objId)
            ->where('einsatz_id', $einsatzId)->where('dienst_nr', $dienstNr)->value('id');
        if (!$blatt) return true;
        return !collect(self::eintraege([(int) $blatt]))->contains(function ($e) use ($dienstNr) {
            $d = $e['details'];
            return $e['art'] === 'uebergabe' && $e['dienst_nr'] === $dienstNr && !$e['auto'] && !$e['berichtigt_durch']
                && ($d['vorgang'] ?? null) === 'uebergeben'
                && is_bool($d['funk_ok'] ?? null) && is_bool($d['objekt_ok'] ?? null);
        });
    }

    // ---------------------------------------------------------------
    // Reading
    // ---------------------------------------------------------------

    /** Apply the public-facing entry filter to a query using the w alias. */
    public static function sichtbareEintraege($query)
    {
        return $query->where('w.art', '!=', 'schluessel')->whereNotExists(function ($q) {
            $q->selectRaw('1')->from('qm_wb_eintraege as retired')->whereColumn('retired.id', 'w.ref_id')
                ->where('retired.art', 'schluessel');
        });
    }

    /** Entries of the given sheets, oldest first, with photos and corrections resolved. */
    public static function eintraege(array $blattIds): array
    {
        if (!$blattIds) return [];
        $rows = self::sichtbareEintraege(Qm::t('qm_wb_eintraege as w'))->whereIn('w.blatt_id', $blattIds)
            ->orderBy('w.zeit')->orderBy('w.nr')->get();
        $fotos = Qm::t('qm_wb_fotos')->whereIn('eintrag_id', $rows->pluck('id'))->get()->groupBy('eintrag_id');
        $berichtigt = $rows->where('art', 'berichtigung')->pluck('id', 'ref_id');
        return $rows->map(fn ($r) => self::format($r, $fotos[$r->id] ?? collect(), $berichtigt[$r->id] ?? null))->values()->all();
    }

    public static function format(object $r, $fotos = null, $berichtigtDurch = null): array
    {
        $details = json_decode($r->details ?? 'null', true) ?: [];
        if ($r->art === 'uebergabe') unset($details['schluessel_ok']);
        return [
            'id' => (int) $r->id, 'blatt_id' => (int) $r->blatt_id, 'obj_id' => $r->obj_id, 'nr' => (int) $r->nr, 'art' => $r->art,
            'art_label' => self::ARTEN[$r->art] ?? $r->art,
            'zeit' => Carbon::parse($r->zeit)->toIso8601String(),
            'erfasst_am' => $r->erfasst_am ? Carbon::parse($r->erfasst_am)->toIso8601String() : null,
            'nachgereicht' => (bool) $r->nachgereicht,
            'ort' => $r->ort, 'text' => $r->text, 'details' => $details ?: (object) [],
            'wichtig' => (bool) $r->wichtig, 'auto' => (bool) $r->auto, 'ref_id' => $r->ref_id ? (int) $r->ref_id : null,
            'berichtigt_durch' => $berichtigtDurch ? (int) $berichtigtDurch : null,
            'quelle' => $r->quelle, 'dienst_nr' => $r->dienst_nr, 'erfasst_von' => $r->erfasst_von,
            'status' => $r->status,
            'fotos' => collect($fotos ?? [])->map(fn ($f) => [
                'id' => (int) $f->id, 'aufgenommen_am' => $f->aufgenommen_am,
                'lat' => $f->lat, 'lng' => $f->lng, 'genauigkeit_m' => $f->genauigkeit_m,
                'entfernung_objekt_m' => $f->entfernung_objekt_m, 'nicht_am_objekt' => (bool) $f->nicht_am_objekt,
            ])->values()->all(),
        ];
    }

    /**
     * Validate a manual entry (worker app or office). Returns [data, errors].
     */
    public static function pruefeEintrag(array $in): array
    {
        [$d, $err] = Qm::pruefe($in, [
            'art'         => 'required|in:' . implode(',', self::MANUELL),
            'text'        => 'nullable|string|max:4000',
            'ort'         => 'nullable|string|max:200',
            'wichtig'     => 'nullable|boolean',
            'ref_id'      => 'nullable|integer|required_if:art,berichtigung',
            'details'     => 'nullable|array',
            'erfasst_am'  => 'nullable|date',
            'client_uuid' => 'nullable|string|max:64',
        ]);
        if ($err) return [null, $err];
        $det = is_array($d['details'] ?? null) ? $d['details'] : [];
        $s = fn ($k, $n = 200) => isset($det[$k]) && is_scalar($det[$k]) ? mb_substr(trim((string) $det[$k]), 0, $n) : null;
        $b = fn ($k) => isset($det[$k]) && $det[$k] !== '' ? filter_var($det[$k], FILTER_VALIDATE_BOOLEAN) : null;
        $clean = match ($d['art']) {
            'besucher'   => ['name' => $s('name'), 'firma' => $s('firma'), 'ziel' => $s('ziel'), 'kennzeichen' => $s('kennzeichen', 20),
                             'vorgang' => ($det['vorgang'] ?? null) === 'abmeldung' ? 'abmeldung' : 'anmeldung',
                             'anmeldung_id' => filter_var($det['anmeldung_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
                             'angemeldet' => $b('angemeldet'), 'ausweis_geprueft' => $b('ausweis_geprueft'),
                             'ausnahme_grund' => $s('ausnahme_grund', 500), 'gegangen' => $s('gegangen', 5)],
            'lieferung'  => ['firma' => $s('firma'), 'person' => $s('person'), 'kennzeichen' => $s('kennzeichen', 20), 'zweck' => $s('zweck'),
                             'freigabe_durch' => in_array($det['freigabe_durch'] ?? null, self::FREIGABE_DURCH, true) ? $det['freigabe_durch'] : null,
                             'freigabe_name' => $s('freigabe_name'), 'freigabe_bestaetigt' => $b('freigabe_bestaetigt'),
                             'ausweis_geprueft' => $b('ausweis_geprueft')],
            'uebergabe' => ['vorgang' => in_array($det['vorgang'] ?? null, ['uebergeben', 'uebernommen'], true) ? $det['vorgang'] : null,
                            'referenz_id' => filter_var($det['referenz_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
                            'funk_ok' => $b('funk_ok'), 'objekt_ok' => $b('objekt_ok')],
            'vorkommnis', 'alarm' => ['massnahmen' => $s('massnahmen', 2000), 'benachrichtigt' => collect(is_array($det['benachrichtigt'] ?? null) ? $det['benachrichtigt'] : [])
                             ->take(10)->map(fn ($x) => ['stelle' => mb_substr((string) ($x['stelle'] ?? ''), 0, 80), 'zeit' => preg_match('/^\d{2}:\d{2}$/', (string) ($x['zeit'] ?? '')) ? $x['zeit'] : null])
                             ->filter(fn ($x) => $x['stelle'] !== '')->values()->all()],
            default      => [],
        };
        $clean = array_filter($clean, fn ($v) => $v !== null && $v !== '' && $v !== []);
        $e = [];
        if ($d['art'] === 'besucher' && ($clean['vorgang'] ?? null) === 'abmeldung') {
            if (empty($clean['anmeldung_id'])) $e['details.anmeldung_id'][] = 'Bitte die ursprüngliche Anmeldung auswählen.';
        } elseif ($d['art'] === 'besucher') {
            if (empty($clean['ziel'])) $e['details.ziel'][] = 'Ziel / Ansprechpartner ist Pflicht.';
            if (empty($clean['name'])) $e['details.name'][] = 'Name ist Pflicht.';
        }
        if ($d['art'] === 'lieferung' && empty($clean['firma'])) $e['details.firma'][] = 'Firma ist Pflicht.';
        if (in_array($d['art'], ['notiz', 'vorkommnis', 'alarm', 'hinweis', 'berichtigung'], true) && trim((string) ($d['text'] ?? '')) === '') {
            $e['text'][] = 'Text ist Pflicht.';
        }
        if ($e) return [null, $e];
        $d['details'] = $clean;
        return [$d, []];
    }

    /** Validate object-specific evidence and references; call again under the sheet lock before writing. */
    public static function pruefeObjektEintrag(object $blatt, array $d, bool $lock = false): array
    {
        if (!empty($d['client_uuid'])) {
            $duplicate = Qm::t('qm_wb_eintraege')->where('client_uuid', $d['client_uuid'])->first();
            if ($duplicate) {
                return [(array) $d, (int) $duplicate->blatt_id === (int) $blatt->id && $duplicate->obj_id === $blatt->obj_id
                    ? [] : ['client_uuid' => ['Diese Offline-ID gehört zu einem anderen Wachbuchblatt.']]];
            }
        }
        $cfg = Qm::objektEinstellung((string) $blatt->obj_id);
        $det = (array) ($d['details'] ?? []);
        $err = [];
        if ($d['art'] === 'besucher') {
            if (($det['vorgang'] ?? '') === 'abmeldung') {
                $q = Qm::t('qm_wb_eintraege')->where('id', (int) ($det['anmeldung_id'] ?? 0))
                    ->where('obj_id', $blatt->obj_id)->where('art', 'besucher');
                $ursprung = ($lock ? $q->lockForUpdate() : $q)->first();
                $old = $ursprung ? json_decode((string) $ursprung->details, true) : [];
                if (!$ursprung || ($old['vorgang'] ?? 'anmeldung') !== 'anmeldung') {
                    $err['details.anmeldung_id'][] = 'Besucheranmeldung nicht gefunden.';
                } elseif (Qm::t('qm_wb_eintraege')->where('obj_id', $blatt->obj_id)->where('art', 'besucher')
                    ->where('details->vorgang', 'abmeldung')->where('details->anmeldung_id', (int) $ursprung->id)->exists()) {
                    $err['details.anmeldung_id'][] = 'Besucher wurde bereits abgemeldet.';
                } else {
                    $det['name'] = $old['name'] ?? null;
                    $det['ziel'] = $old['ziel'] ?? null;
                    $d['text'] = 'Besucher abgemeldet: ' . ($det['name'] ?: '#' . $ursprung->id);
                }
            } elseif ($cfg->besucher_ausweis_pflicht && ($det['ausweis_geprueft'] ?? null) !== true) {
                $err['details.ausweis_geprueft'][] = 'Ausweis muss geprüft werden.';
            }
            if (($det['vorgang'] ?? '') !== 'abmeldung' && $cfg->bericht_pflicht && ($det['angemeldet'] ?? null) !== true) {
                $err['details.angemeldet'][] = 'Besucher muss ausdrücklich angemeldet werden.';
            }
            if (($det['vorgang'] ?? '') !== 'abmeldung' && $cfg->besuchszeit_ende) {
                $event = Carbon::parse($d['erfasst_am'] ?? now())->setTimezone('Europe/Berlin');
                $tag = !empty($blatt->einsatz_id)
                    ? ($event->format('H:i') < Qm::tagBeginn() ? $event->copy()->subDay() : $event)->toDateString()
                    : substr((string) $blatt->datum, 0, 10);
                $beg = Carbon::parse($tag . ' ' . Qm::tagBeginn(), 'Europe/Berlin');
                $grenze = Carbon::parse($tag . ' ' . $cfg->besuchszeit_ende, 'Europe/Berlin');
                if ($grenze->lte($beg)) $grenze->addDay();
                if ($event->gte($grenze) && $event->lt($beg->addDay()) && empty($det['ausnahme_grund'])) {
                    $err['details.ausnahme_grund'][] = 'Besuch nach Ende der Besuchszeit: Ausnahme begründen.';
                }
            }
        }
        if ($d['art'] === 'lieferung' && $cfg->lieferung_freigabe_pflicht
            && (empty($det['freigabe_bestaetigt']) || empty($det['freigabe_name']) || ($det['freigabe_durch'] ?? 'ohne') === 'ohne')) {
            $err['details.freigabe'][] = 'Freigabe durch eine benannte Stelle bestätigen.';
        }
        if ($d['art'] === 'uebergabe' && $cfg->uebergabe_checkliste) {
            if (!in_array($det['vorgang'] ?? null, ['uebergeben', 'uebernommen'], true)) {
                $err['details.vorgang'][] = 'Übergabe oder Übernahme auswählen.';
            }
            foreach (['funk_ok', 'objekt_ok'] as $field) {
                if (!array_key_exists($field, $det) || !is_bool($det[$field])) $err['details.' . $field][] = 'Prüfung dokumentieren.';
            }
            if (($det['vorgang'] ?? null) === 'uebernommen') {
                $q = Qm::t('qm_wb_eintraege')->where('id', (int) ($det['referenz_id'] ?? 0))
                    ->where('obj_id', $blatt->obj_id)->where('art', 'uebergabe');
                $vorher = ($lock ? $q->lockForUpdate() : $q)->first();
                $v = $vorher ? json_decode((string) $vorher->details, true) : [];
                if (!$vorher || ($v['vorgang'] ?? null) !== 'uebergeben'
                    || ($vorher->dienst_nr ?? null) === ($blatt->dienst_nr ?? null)) {
                    $err['details.referenz_id'][] = 'Übergabe einer anderen Wachperson dieses Objekts auswählen.';
                } elseif (Qm::t('qm_wb_eintraege')->where('obj_id', $blatt->obj_id)->where('art', 'uebergabe')
                    ->where('details->vorgang', 'uebernommen')->where('details->referenz_id', (int) $vorher->id)->exists()) {
                    $err['details.referenz_id'][] = 'Übergabe wurde bereits übernommen.';
                }
            }
        }
        $d['details'] = $det;
        return [$d, $err];
    }

    /** A correction must point to an entry of the same Objekt that is not a correction itself. */
    public static function berichtigungOk(object $blatt, ?int $refId): bool
    {
        if (!$refId) return true;
        $ref = Qm::t('qm_wb_eintraege')->find($refId);
        return $ref && $ref->obj_id === $blatt->obj_id && !in_array($ref->art, ['berichtigung', 'schluessel', 'teamliste'], true);
    }
}
