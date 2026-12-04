<?php

namespace App\Services\Qm;

use App\Support\Qm\Qm;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class WachbuchSchichtplan
{
    private const NACHLAUF_MIN = 180;

    /** Today's roster and yesterday's shifts that still matter in the Leitstand. */
    public static function geplantJetzt(array $objIds): Collection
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
