<?php

namespace App\Http\Controllers\Api\Qm\Wachbuch;

use App\Http\Controllers\Api\Qm\Concerns\QmGuards;
use App\Http\Controllers\Controller;
use App\Services\Qm\DienstanweisungService;
use App\Services\Qm\WachbuchService;
use App\Services\Qm\WachbuchTagesbericht;
use App\Services\Qm\WachbuchTagesberichtPdf;
use App\Support\BereichScope;
use App\Support\Qm\Qm;
use App\Support\Qm\QmRechte;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Wachbuch › Wachbuchblätter (spec §6.11): per Objekt, grouped by month and
 * day (newest first); a day expands to its full log (all sheets of that day).
 * Office may add entries and corrections, countersign, close incidents.
 */
class WachbuchblattController extends Controller
{
    use QmGuards;

    /** GET /api/qm/wachbuch/objekte/{objId} — Steckbrief + months with counts. */
    public function objekt(Request $request, string $objId)
    {
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($request->user(), $objId)) return $e;
        $o = Qm::t('objekte as o')->leftJoin('kunden as k', 'k.kunde_id', '=', 'o.kunden_id')
            ->where('o.obj_id', $objId)->first(['o.obj_id', 'o.objektname', 'o.adresse', 'o.plz', 'o.stadt', 'o.ansprechpartner', 'o.kontakt_telefon', 'k.kundenname']);
        $cfg = Qm::objektEinstellung($objId);
        $da = DienstanweisungService::aktuelle($objId);
        $monate = Qm::t('qm_wb_blaetter as b')->leftJoin('qm_wb_eintraege as w', function ($join) {
            WachbuchService::sichtbareEintraege($join->on('w.blatt_id', '=', 'b.id'))->where('w.art', '!=', 'teamliste');
        })
            ->where('b.obj_id', $objId)
            ->selectRaw("SUBSTR(b.datum, 1, 7) AS monat, COUNT(DISTINCT b.datum) AS tage, COUNT(w.id) AS eintraege,
                SUM(w.art IN ('vorkommnis','alarm')) AS vorkommnisse")
            ->groupBy('monat')->orderByDesc('monat')->limit(36)->get()->keyBy('monat');
        if (WachbuchService::aktiv($objId)) {
            $plantage = $this->besetzteSchichten($request->user(), $objId)->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('qm_wb_blaetter as b')->whereColumn('b.obj_id', 'e.obj_id')->whereColumn('b.datum', 'e.datum');
            })->distinct()->pluck('e.datum');
            foreach ($plantage->countBy(fn ($datum) => substr($datum, 0, 7)) as $monat => $anzahl) {
                $m = $monate[$monat] ?? (object) ['monat' => $monat, 'tage' => 0, 'eintraege' => 0, 'vorkommnisse' => 0];
                $m->tage += $anzahl;
                $monate[$monat] = $m;
            }
        }
        return response()->json([
            'objekt' => $o, 'einstellung' => $cfg,
            'objektleiter' => $cfg->objektleiter_id ? (Qm::userNames()[(int) $cfg->objektleiter_id] ?? null) : null,
            'dienstanweisung' => $da ? DienstanweisungService::format($da) : null,
            'monate' => $monate->sortKeysDesc()->take(36)->values(),
        ]);
    }

    /** GET /api/qm/wachbuch/objekte/{objId}/tage?monat=YYYY-MM — one row per day. */
    public function tage(Request $request, string $objId)
    {
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($request->user(), $objId)) return $e;
        $monat = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('monat')) ? $request->query('monat') : Carbon::now('Europe/Berlin')->format('Y-m');
        $von = $monat . '-01';
        $bis = Carbon::parse($von)->endOfMonth()->toDateString();

        $blaetter = Qm::t('qm_wb_blaetter')->where('obj_id', $objId)->whereBetween('datum', [$von, $bis])->get();
        $zahlen = WachbuchService::sichtbareEintraege(Qm::t('qm_wb_eintraege as w'))->where('w.art', '!=', 'teamliste')->whereIn('w.blatt_id', $blaetter->pluck('id'))
            ->leftJoin('qm_wb_fotos as f', 'f.eintrag_id', '=', 'w.id')
            ->selectRaw("w.blatt_id, COUNT(DISTINCT w.id) AS n, COUNT(f.id) AS fotos,
                COUNT(DISTINCT CASE WHEN w.art IN ('vorkommnis','alarm') THEN w.id END) AS vk")
            ->groupBy('w.blatt_id')->get()->keyBy('blatt_id');
        $namen = Qm::t('mitarbeiter')->whereIn('dienst_nr', $blaetter->pluck('dienst_nr')->filter()->unique())
            ->get(['dienst_nr', 'vorname', 'name'])->mapWithKeys(fn ($m) => [$m->dienst_nr => trim($m->vorname . ' ' . $m->name)]);

        $tage = $blaetter->groupBy(fn ($b) => substr((string) $b->datum, 0, 10))->map(function ($bl, $datum) use ($zahlen, $namen) {
            $schicht = $bl->whereNotNull('einsatz_id');
            $status = $schicht->contains(fn ($b) => !$b->geschlossen_am) ? 'laeuft'
                : ($bl->every(fn ($b) => $b->gegengezeichnet_am) ? 'gegengezeichnet' : 'abgeschlossen');
            return [
                'datum' => $datum,
                'wachpersonen' => $schicht->pluck('dienst_nr')->map(fn ($d) => $namen[$d] ?? $d)->unique()->values(),
                'eintraege' => $bl->sum(fn ($b) => (int) ($zahlen[$b->id]->n ?? 0)),
                'fotos' => $bl->sum(fn ($b) => (int) ($zahlen[$b->id]->fotos ?? 0)),
                'vorkommnisse' => $bl->sum(fn ($b) => (int) ($zahlen[$b->id]->vk ?? 0)),
                'status' => $status,
            ];
        });
        $plantage = WachbuchService::aktiv($objId)
            ? $this->besetzteSchichten($request->user(), $objId)->whereBetween('e.datum', [$von, $bis])->distinct()->pluck('e.datum') : collect();
        foreach ($plantage as $datum) {
            if (!isset($tage[$datum])) $tage[$datum] = [
                'datum' => $datum, 'wachpersonen' => [], 'eintraege' => 0, 'fotos' => 0, 'vorkommnisse' => 0, 'status' => 'geplant',
            ];
        }
        $besetzt = $plantage->flip();
        return response()->json(['monat' => $monat, 'tage' => $tage->sortKeysDesc()->values()->map(fn ($tag) =>
            $tag + ['team_geplant' => $besetzt->has($tag['datum'])])]);
    }

    private function nuPlanVerfuegbar(): bool
    {
        return Qm::memo('wb.nu_plan', function () {
            $schema = Schema::connection('tenant');
            return $schema->hasTable('nu_schicht_positionen') && $schema->hasTable('nu_position_zuweisungen')
                && $schema->hasTable('nu_portal_mitarbeiter');
        });
    }

    private function schichtenFuerWachbuch(string $objId)
    {
        $q = Qm::t('einsaetze as e')->where('e.obj_id', $objId)
            ->where(fn ($s) => $s->where('e.pruefung', 'geplant')->orWhere('e.hms_bestaetigt', 'ausstehend'))
            ->where(fn ($s) => $s->whereNull('e.hms_bestaetigt')->orWhere('e.hms_bestaetigt', '!=', 'nein'));
        if (Qm::memo('wb.plan_storno', fn () => Schema::connection('tenant')->hasColumn('einsaetze', 'bestell_storno_at'))) {
            $q->whereNull('e.bestell_storno_at');
        }
        return $q;
    }

    private function besetzteSchichten($u, string $objId)
    {
        return BereichScope::applyBuilder($u, $this->schichtenFuerWachbuch($objId), BereichScope::derivedExprSub('e'))
            ->where(function ($q) {
                $q->whereExists(fn ($p) => $p->selectRaw('1')->from('einsatz_mitarbeiter as em')
                    ->join('mitarbeiter as m', 'm.dienst_nr', '=', 'em.dienst_nr')->whereColumn('em.einsatz_id', 'e.einsatz_id'));
                if ($this->nuPlanVerfuegbar()) {
                    $q->orWhereExists(fn ($p) => $p->selectRaw('1')->from('nu_schicht_positionen as nsp')
                        ->join('nu_position_zuweisungen as npz', 'npz.position_id', '=', 'nsp.id')
                        ->join('nu_portal_mitarbeiter as npm', 'npm.id', '=', 'npz.nu_mitarbeiter_id')
                        ->whereColumn('nsp.einsatz_id', 'e.einsatz_id'));
                }
            });
    }

    private function geplanteTeams($einsatzIds)
    {
        if ($einsatzIds->isEmpty()) return collect();
        $team = Qm::t('einsatz_mitarbeiter as em')->join('mitarbeiter as m', 'm.dienst_nr', '=', 'em.dienst_nr')
            ->whereIn('em.einsatz_id', $einsatzIds)->get(['em.einsatz_id', 'm.dienst_nr', 'm.vorname', 'm.name', 'm.foto', 'm.aktiv'])
            ->map(fn ($m) => [
                'einsatz_id' => $m->einsatz_id, 'dienst_nr' => $m->dienst_nr,
                'name' => trim($m->vorname . ' ' . $m->name) ?: $m->dienst_nr,
                'foto' => $m->foto, 'auswaehlbar' => (bool) $m->aktiv,
            ]);
        if ($this->nuPlanVerfuegbar()) {
            $nu = Qm::t('nu_schicht_positionen as nsp')->join('nu_position_zuweisungen as npz', 'npz.position_id', '=', 'nsp.id')
                ->join('nu_portal_mitarbeiter as npm', 'npm.id', '=', 'npz.nu_mitarbeiter_id')
                ->whereIn('nsp.einsatz_id', $einsatzIds)->distinct()->get(['nsp.einsatz_id', 'npm.id', 'npm.vorname', 'npm.name', 'npm.foto']);
            $team = $team->concat($nu->map(fn ($m) => [
                'einsatz_id' => $m->einsatz_id, 'dienst_nr' => null,
                'name' => trim($m->vorname . ' ' . $m->name),
                'foto' => $m->foto, 'auswaehlbar' => false, 'nachunternehmer' => true,
            ]));
        }
        return $team->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->groupBy('einsatz_id');
    }

    /** GET /api/qm/wachbuch/objekte/{objId}/tag/{datum} — complete log of one day. */
    public function tag(Request $request, string $objId, string $datum)
    {
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($request->user(), $objId)) return $e;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum)) return response()->json(['error' => 'Ungültiges Datum'], 422);
        $blaetter = Qm::t('qm_wb_blaetter')->where('obj_id', $objId)->where('datum', $datum)->orderBy('geoeffnet_am')->get();
        $mitSchreiber = WachbuchService::schreiberVerfuegbar();
        $aktiv = WachbuchService::aktiv($objId);
        $besetzt = $aktiv ? $this->besetzteSchichten($request->user(), $objId)->where('e.datum', $datum)->pluck('e.einsatz_id') : collect();
        $einsaetze = Qm::t('einsaetze')->where('obj_id', $objId)->where(function ($q) use ($blaetter, $besetzt) {
            $q->whereIn('einsatz_id', $blaetter->pluck('einsatz_id')->filter()->merge($besetzt)->unique());
        })->orderBy('ist_start')->orderBy('einsatz_id')->get()->keyBy('einsatz_id');
        $eintraege = WachbuchService::eintraege($blaetter->pluck('id')->all());
        $geplanteTeams = $this->geplanteTeams($besetzt);
        $cfg = $aktiv && $mitSchreiber ? Qm::objektEinstellung($objId) : null;
        $regeln = $cfg ? WachbuchService::standardZeitfensterEinstellungen($cfg) : [];
        $darfStandardAendern = $cfg && WachbuchService::standardsVerfuegbar() && QmRechte::darf($request->user(), 'wachbuch_gegenzeichnen');
        $gestartet = (array_filter($regeln) || !empty($cfg->wb_standard_frueh) || !empty($cfg->wb_standard_abend)) && $besetzt->isNotEmpty()
            ? Qm::t('zeiterfassung')->whereIn('einsatz_id', $besetzt)->distinct()->pluck('einsatz_id')->flip() : collect();
        $schichtProBlatt = $blaetter->pluck('einsatz_id', 'id');
        $teamProSchicht = collect($eintraege)->where('art', 'teamliste')->groupBy(fn ($e) => $schichtProBlatt->get($e['blatt_id']));
        $zeitProPerson = $this->dienstzeiten($blaetter);
        $users = Qm::userNames();
        // Countersignatures withdrawn by a later entry (see WachbuchService::append).
        $aufgehoben = Qm::t('qm_verlauf')->where('tabelle', 'wachbuch_blatt')->where('aktion', 'gegenzeichnung_aufgehoben')
            ->whereIn('datensatz_id', $blaetter->pluck('id')->map(fn ($i) => (string) $i))->orderBy('id')->pluck('zeit', 'datensatz_id');
        return response()->json([
            'datum' => $datum,
            'schichten' => $einsaetze->values()->map(function ($s) use ($geplanteTeams, $teamProSchicht, $cfg, $regeln, $darfStandardAendern, $gestartet, $datum) {
                $team = $geplanteTeams->get($s->einsatz_id, collect())->values();
                $fenster = $team->isEmpty() ? null : WachbuchService::standardZeitfenster($s->ist_start, $s->ist_ende);
                $standard = $cfg && $team->isNotEmpty() ? WachbuchService::standardFuerSchicht($cfg, $regeln, $s->ist_start, $s->ist_ende) : null;
                $vorschlag = $standard && empty($s->wachbuch_schreiber) && !$gestartet->has($s->einsatz_id)
                    && $datum >= Qm::wachbuchTag() && $team->contains(fn ($m) => $m['auswaehlbar'] && $m['dienst_nr'] === $standard);
                return [
                    'einsatz_id' => $s->einsatz_id, 'plan_von' => substr((string) $s->ist_start, 0, 5),
                    'plan_bis' => substr((string) $s->ist_ende, 0, 5),
                    'schreiber' => $s->wachbuch_schreiber ?? null, 'standard_zeitfenster' => $fenster,
                    'standard_schreiber' => $darfStandardAendern && $fenster && $standard !== null
                        ? ['dienst_nr' => $standard, 'name' => Qm::workerName($standard) ?: $standard] : null,
                    'standard_vorgesehen' => $vorschlag ? $standard : null,
                    'team' => WachbuchService::teamListe($teamProSchicht->get($s->einsatz_id, collect())->all()),
                    'geplantes_team' => $team,
                ];
            }),
            'darf_standard_aendern' => $darfStandardAendern,
            'darf_schreiber_waehlen' => $mitSchreiber && $datum >= Qm::wachbuchTag()
                && $aktiv && QmRechte::darf($request->user(), 'wachbuch_gegenzeichnen'),
            'blaetter' => $blaetter->map(function ($b) use ($einsaetze, $zeitProPerson, $users, $aufgehoben) {
                $zeit = $zeitProPerson->get($b->id);
                return [
                    'id' => (int) $b->id, 'dienst_nr' => $b->dienst_nr, 'einsatz_id' => $b->einsatz_id,
                    'name' => !empty($b->objektbuch_tag) ? 'Objektwachbuch · Teamleitung' : ($b->dienst_nr ? Qm::workerName($b->dienst_nr) : 'Büro'),
                    'plan_von' => isset($einsaetze[$b->einsatz_id]) ? substr((string) $einsaetze[$b->einsatz_id]->ist_start, 0, 5) : null,
                    'plan_bis' => isset($einsaetze[$b->einsatz_id]) ? substr((string) $einsaetze[$b->einsatz_id]->ist_ende, 0, 5) : null,
                    'geoeffnet_am' => $b->geoeffnet_am, 'geschlossen_am' => $b->geschlossen_am,
                    'dienstbeginn_am' => ($zeit->clock_in_real ?? null) ?: ($zeit->clock_in ?? null),
                    'dienstende_am' => ($zeit->clock_out_real ?? null) ?: ($zeit->clock_out ?? null),
                    'hinweis_nachfolger' => $b->hinweis_nachfolger,
                    'gegengezeichnet_am' => $b->gegengezeichnet_am,
                    'gegengezeichnet_von' => $b->gegengezeichnet_von ? ($users[(int) $b->gegengezeichnet_von] ?? null) : null,
                    'gegenzeichnung_aufgehoben_am' => $b->gegengezeichnet_am ? null : ($aufgehoben[(string) $b->id] ?? null),
                    'kette_ok' => WachbuchService::pruefeKette((int) $b->id, $b) === null,
                    // The office sheet of a day stays open until the Wachbuch day is over.
                    'laeuft' => $b->einsatz_id ? !$b->geschlossen_am : substr((string) $b->datum, 0, 10) >= Qm::wachbuchTag(),
                ];
            })->values(),
            'fotopflicht' => (bool) Qm::objektEinstellung($objId)->fotopflicht,
            'eintraege' => array_values(array_filter($eintraege, fn ($e) => $e['art'] !== 'teamliste')),
        ]);
    }

    private function dienstzeiten($blaetter)
    {
        $blattIds = $blaetter->whereNotNull('einsatz_id')->pluck('id');
        if ($blattIds->isEmpty()) return collect();
        $spalten = ['b.id as blatt_id', 'z.clock_in', 'z.clock_out'];
        foreach (['clock_in_real', 'clock_out_real'] as $spalte) {
            if (Qm::memo('wb.zeit.' . $spalte, fn () => Schema::connection('tenant')->hasColumn('zeiterfassung', $spalte))) {
                $spalten[] = 'z.' . $spalte;
            }
        }
        return Qm::t('zeiterfassung as z')->join('qm_wb_blaetter as b', function ($join) {
            $join->on('b.einsatz_id', '=', 'z.einsatz_id')->on('b.dienst_nr', '=', 'z.dienst_nr');
        })->whereIn('b.id', $blattIds)->get($spalten)->keyBy('blatt_id');
    }

    public function schreiber(Request $request, string $objId, string $einsatzId)
    {
        $u = $request->user();
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($u, $objId) ?? $this->rechtOderFehler($u, 'wachbuch_gegenzeichnen')) return $e;
        [$d, $err] = Qm::pruefe($request->all(), ['dienst_nr' => 'required|string|max:10']);
        if ($err) return Qm::fehler($err);
        if (!WachbuchService::schreiberVerfuegbar() || !WachbuchService::aktiv($objId)) {
            return response()->json(['error' => 'Die Schreibberechtigung ist für dieses Wachbuch nicht verfügbar.'], 409);
        }
        return DB::connection('tenant')->transaction(function () use ($objId, $einsatzId, $d, $u) {
            $s = Qm::t('einsaetze')->where('obj_id', $objId)->where('einsatz_id', $einsatzId)->lockForUpdate()->first();
            if (!$s || !BereichScope::allowsEinsatz($u, $einsatzId)) return response()->json(['error' => 'Schicht nicht gefunden.'], 404);
            if ($s->datum < Qm::wachbuchTag()) return response()->json(['error' => 'Vergangene Schichten können nicht neu zugeteilt werden.'], 409);
            if (!$this->schichtenFuerWachbuch($objId)->where('e.einsatz_id', $einsatzId)->exists()) {
                return response()->json(['error' => 'Für diese Schicht kann kein Wachbuch zugeteilt werden.'], 409);
            }
            $dienstNr = $d['dienst_nr'];
            $kandidat = WachbuchService::schreiberKandidaten([$einsatzId])->where('em.dienst_nr', $dienstNr)->exists();
            if (!$kandidat) return Qm::fehler(['dienst_nr' => ['Bitte eine aktive, dieser Schicht zugewiesene Person auswählen.']]);
            if ($s->wachbuch_schreiber !== $dienstNr) {
                Qm::t('einsaetze')->where('obj_id', $objId)->where('einsatz_id', $einsatzId)->update(['wachbuch_schreiber' => $dienstNr]);
                Qm::log('wachbuch_schicht', $einsatzId, 'schreiber', ['dienst_nr' => $s->wachbuch_schreiber], ['dienst_nr' => $dienstNr], $u);
                DB::connection('tenant')->afterCommit(fn () => Qm::changed('wachbuch', $objId));
            }
            return response()->json(['success' => true]);
        });
    }

    public function standardSchreiber(Request $request, string $objId, string $datum)
    {
        $u = $request->user();
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($u, $objId) ?? $this->rechtOderFehler($u, 'wachbuch_gegenzeichnen')) return $e;
        if (!$this->datumGueltig($datum)) return response()->json(['error' => 'Ungültiges Datum'], 422);
        if (!WachbuchService::standardsVerfuegbar() || !WachbuchService::aktiv($objId)) {
            return response()->json(['error' => 'Standards sind für dieses Wachbuch nicht verfügbar.'], 409);
        }
        [$d, $err] = Qm::pruefe($request->all(), [
            'standards' => 'required|array|max:100', 'standards.*' => 'nullable|string|max:10',
        ]);
        if ($err) return Qm::fehler($err);

        return DB::connection('tenant')->transaction(function () use ($u, $objId, $datum, $d) {
            $cfg = Qm::t('qm_objekt_einstellungen')->where('obj_id', $objId)->lockForUpdate()->first();
            if (!$cfg || !$cfg->wachbuch_aktiv) return response()->json(['error' => 'Wachbuch ist nicht aktiv.'], 409);
            $shifts = $this->besetzteSchichten($u, $objId)->where('e.datum', $datum)
                ->get(['e.einsatz_id', 'e.ist_start', 'e.ist_ende'])
                ->groupBy(fn ($s) => WachbuchService::standardZeitfenster($s->ist_start, $s->ist_ende));
            $old = $rules = WachbuchService::standardZeitfensterEinstellungen($cfg);
            $errors = [];
            foreach ($d['standards'] as $fenster => $value) {
                $dn = $value === '' ? null : $value;
                $shift = $shifts->get($fenster)?->first();
                if ($fenster === '' || !$shift) {
                    $errors["standards.$fenster"][] = 'Dieses Zeitfenster hat am gewählten Tag kein zugewiesenes Team.';
                    continue;
                }
                if ($dn === WachbuchService::standardFuerSchicht($cfg, $old, $shift->ist_start, $shift->ist_ende)) continue;
                if ($dn !== null && !WachbuchService::schreiberKandidaten($shifts[$fenster]->pluck('einsatz_id'))
                    ->where('em.dienst_nr', $dn)->exists()) {
                    $errors["standards.$fenster"][] = 'Bitte eine aktive Person aus dem geplanten Team dieses Zeitfensters wählen.';
                    continue;
                }
                $rules[$fenster] = $dn;
            }
            if ($errors) return Qm::fehler($errors);
            if ($rules !== $old) {
                Qm::t('qm_objekt_einstellungen')->where('id', $cfg->id)->update([
                    'wb_standard_zeitfenster' => json_encode($rules, JSON_THROW_ON_ERROR),
                    'updated_by' => $u->id, 'updated_at' => now(),
                ]);
                Qm::log('objekt_einstellung', $objId, 'wachbuch_standard', $old, $rules, $u);
                DB::connection('tenant')->afterCommit(fn () => Qm::changed('wachbuch', $objId));
            }
            return response()->json(['success' => true]);
        });
    }

    private function datumGueltig(string $datum): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum)) return false;
        [$y, $m, $d] = array_map('intval', explode('-', $datum));
        return checkdate($m, $d, $y);
    }

    /** GET /api/qm/wachbuch/objekte/{objId}/tag/{datum}/pdf — office day report. */
    public function pdf(Request $request, string $objId, string $datum)
    {
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($request->user(), $objId)) return $e;
        if (!$this->datumGueltig($datum)) return response()->json(['error' => 'Ungültiges Datum'], 422);
        return WachbuchTagesberichtPdf::download($objId, $datum, false, WachbuchTagesbericht::letzter($objId, $datum));
    }

    /** GET /api/qm/wachbuch/objekte/{objId}/tag/{datum}/bericht */
    public function bericht(Request $request, string $objId, string $datum)
    {
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($request->user(), $objId)) return $e;
        try {
            $daten = WachbuchTagesbericht::entwurf($objId, $datum);
            $last = WachbuchTagesbericht::letzter($objId, $datum);
            return response()->json([
                'entwurf' => $daten,
                'freigegeben' => $last ? [
                    'version' => $last->version, 'am' => $last->freigegeben_am,
                    'pruefsumme' => $last->pruefsumme, 'daten' => WachbuchTagesbericht::snapshot($last),
                ] : null,
                'darf_freigeben' => QmRechte::darf($request->user(), 'wachbuch_gegenzeichnen'),
            ]);
        } catch (\InvalidArgumentException $ex) {
            return response()->json(['error' => $ex->getMessage()], 422);
        } catch (\DomainException $ex) {
            return response()->json(['error' => $ex->getMessage()], 409);
        }
    }

    /** POST /api/qm/wachbuch/objekte/{objId}/tag/{datum}/bericht/freigeben */
    public function berichtFreigeben(Request $request, string $objId, string $datum)
    {
        $u = $request->user();
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($u, $objId) ?? $this->rechtOderFehler($u, 'wachbuch_gegenzeichnen')) return $e;
        [$d, $err] = Qm::pruefe($request->all(), ['ausnahme' => 'nullable|string|max:2000']);
        if ($err) return Qm::fehler($err);
        if (!$this->datumGueltig($datum)) return response()->json(['error' => 'Ungültiges Datum'], 422);
        if (!WachbuchTagesbericht::aktivFuerTag(Qm::objektEinstellung($objId), $datum)) {
            return response()->json(['error' => 'Die Tagesbericht-Freigabe ist für dieses Objekt an diesem Tag nicht aktiviert.'], 409);
        }
        try {
            $row = WachbuchTagesbericht::freigeben($objId, $datum, $u, $d['ausnahme'] ?? null);
            return response()->json(['success' => true, 'version' => $row->version, 'pruefsumme' => $row->pruefsumme]);
        } catch (\InvalidArgumentException $ex) {
            return response()->json(['error' => $ex->getMessage()], 422);
        } catch (\DomainException $ex) {
            return response()->json(['error' => $ex->getMessage()], 409);
        }
    }

    /** POST /api/qm/wachbuch/eintraege {obj_id, datum, art, text, …} — office entry or correction. */
    public function store(Request $request)
    {
        $u = $request->user();
        $objId = (string) $request->input('obj_id');
        if ($e = $this->nichtBereit() ?? $this->objektOderFehler($u, $objId) ?? $this->rechtOderFehler($u, 'wachbuch_eintrag')) return $e;
        [$d, $err] = WachbuchService::pruefeEintrag($request->all());
        if ($err) return Qm::fehler($err);
        // No date given = the running Wachbuch day (before tag_beginn that is still yesterday's).
        $datum = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->input('datum')) ? $request->input('datum') : Qm::wachbuchTag();
        if ($datum > Qm::wachbuchTag()) return Qm::fehler(['datum' => ['Das Datum darf nicht in der Zukunft liegen.']]);
        // Switched off (company or Objekt) = no new entries. Corrections of
        // existing entries stay possible — the record must remain correctable.
        if (empty($d['ref_id']) && !WachbuchService::aktiv($objId)) {
            return response()->json(['error' => 'Das ' . \App\Support\TenantProfile::objektbuchLabel(\App\Services\TenantService::current())
                . ' ist für dieses Objekt nicht aktiv (Einstellungen › Qualität bzw. Objekte & Dienstanweisungen).'], 409);
        }

        // A correction goes onto the sheet of the corrected entry (same chain).
        $blatt = null;
        if (!empty($d['ref_id'])) {
            $ref = Qm::t('qm_wb_eintraege')->find((int) $d['ref_id']);
            if (!$ref || $ref->obj_id !== $objId || in_array($ref->art, ['berichtigung', 'schluessel', 'teamliste'], true)) return response()->json(['error' => 'Eintrag nicht gefunden'], 404);
            $blatt = Qm::t('qm_wb_blaetter')->find($ref->blatt_id);
            if ($blatt && ($blatt->gegengezeichnet_am || !empty($blatt->objektbuch_tag))) {
                $datum = substr((string) $blatt->datum, 0, 10);
                $blatt = WachbuchService::bueroBlatt($objId, $datum);
            }
        }
        $blatt = $blatt ?: WachbuchService::bueroBlatt($objId, $datum);
        if ($blatt->gegengezeichnet_am) return response()->json(['error' => 'Das Blatt ist gegengezeichnet und eingefroren.'], 409);
        [$d, $vorgangError] = WachbuchService::pruefeObjektEintrag($blatt, $d);
        if ($vorgangError) return Qm::fehler($vorgangError);
        try {
            $row = WachbuchService::append($blatt, $d, ['quelle' => 'buero', 'user_id' => $u->id, 'erfasst_von' => Qm::userName($u)]);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        }
        return response()->json(['success' => true, 'eintrag' => WachbuchService::format($row)]);
    }

    /** POST /api/qm/wachbuch/blaetter/{id}/gegenzeichnen */
    public function gegenzeichnen(Request $request, int $id)
    {
        $u = $request->user();
        $b = Qm::t('qm_wb_blaetter')->find($id);
        if (!$b) return response()->json(['error' => 'Blatt nicht gefunden'], 404);
        if ($e = $this->objektOderFehler($u, $b->obj_id) ?? $this->rechtOderFehler($u, 'wachbuch_gegenzeichnen')) return $e;
        if ($b->einsatz_id && !$b->geschlossen_am) return response()->json(['error' => 'Die Schicht läuft noch — gegenzeichnen erst nach dem Dienstende.'], 409);
        if (!$b->einsatz_id && substr((string) $b->datum, 0, 10) >= Qm::wachbuchTag()) {
            return response()->json(['error' => 'Der Tag läuft noch — das Büro-Blatt kann erst nach Tagesende gegengezeichnet werden.'], 409);
        }
        if ($b->gegengezeichnet_am) return response()->json(['error' => 'Bereits gegengezeichnet.'], 409);
        if (($nr = WachbuchService::pruefeKette($id, $b)) !== null) {
            return response()->json(['error' => 'Die Prüfkette ist ab Eintrag ' . $nr . ' beschädigt. Gegenzeichnen nicht möglich.'], 409);
        }
        Qm::t('qm_wb_blaetter')->where('id', $id)->update(['gegengezeichnet_von' => $u->id, 'gegengezeichnet_am' => now(), 'updated_at' => now()]);
        Qm::log('wachbuch_blatt', $id, 'gegengezeichnet', null, null, $u);
        Qm::changed('wachbuch');
        return response()->json(['success' => true]);
    }

    /** POST /api/qm/wachbuch/eintraege/{id}/erledigt — close an incident in the Leitstand (metadata, not hashed). */
    public function erledigt(Request $request, int $id)
    {
        $u = $request->user();
        $r = Qm::t('qm_wb_eintraege')->find($id);
        if (!$r || !in_array($r->art, ['vorkommnis', 'alarm'], true)) return response()->json(['error' => 'Eintrag nicht gefunden'], 404);
        if ($e = $this->objektOderFehler($u, $r->obj_id) ?? $this->rechtOderFehler($u, 'wachbuch_eintrag')) return $e;
        if (Qm::t('qm_wb_blaetter')->where('id', $r->blatt_id)->value('gegengezeichnet_am')) {
            return response()->json(['error' => 'Das Blatt ist gegengezeichnet und eingefroren.'], 409);
        }
        $neu = $request->boolean('offen') ? 'offen' : 'erledigt';
        Qm::t('qm_wb_eintraege')->where('id', $id)->update(['status' => $neu, 'bearbeitet_von' => $u->id, 'bearbeitet_am' => now()]);
        Qm::log('wachbuch_eintrag', $id, 'status', ['status' => $r->status], ['status' => $neu], $u);
        Qm::changed('wachbuch');
        return response()->json(['success' => true, 'status' => $neu]);
    }

    /** GET /api/qm/wachbuch/fotos/{id} — image bytes (scope re-checked). */
    public function foto(Request $request, int $id)
    {
        $f = Qm::t('qm_wb_fotos as f')->join('qm_wb_eintraege as w', 'w.id', '=', 'f.eintrag_id')
            ->where('f.id', $id)->where('w.art', '!=', 'schluessel')->first(['f.pfad', 'w.obj_id']);
        if (!$f || !\App\Support\Qm\QmScope::allowsObjekt($request->user(), $f->obj_id)) abort(404);
        return self::fotoResponse($f->pfad);
    }

    public static function fotoResponse(string $pfad)
    {
        $disk = Storage::disk('local');
        if (!$disk->exists($pfad)) abort(404);
        return response()->file($disk->path($pfad), ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }
}
