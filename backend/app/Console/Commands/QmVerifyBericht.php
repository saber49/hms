<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Qm\WachbuchTagesbericht;
use App\Services\TenantService;
use App\Support\Qm\Qm;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Forensic verification of approved Wachbuch daily reports against the live
 * database — the audit counterpart of the external anchor (chain heads and
 * checksums printed in PDFs and e-mails). For every approved report:
 *
 *   1. the frozen snapshot must still match its stored pruefsumme,
 *   2. every frozen chain head must still sit intact on the live chain.
 *
 * Exit code 1 means at least one report shows manipulation or removal.
 *
 *   php artisan qm:verify-bericht [--tenant=slug] [--objekt=OA-01] [--datum=2026-12-01]
 */
class QmVerifyBericht extends Command
{
    protected $signature = 'qm:verify-bericht
                            {--tenant= : Limit to one tenant slug}
                            {--objekt= : Limit to one obj_id}
                            {--datum= : Limit to one day (YYYY-MM-DD)}';

    protected $description = 'QM & Wachbuch: verify approved Tagesberichte (snapshot checksum + frozen chain heads) against the live database';

    public function handle(): int
    {
        $tenants = $this->option('tenant')
            ? Tenant::where('slug', $this->option('tenant'))->get()
            : Tenant::where('aktiv', true)->get();

        $reports = 0;
        $failures = 0;
        foreach ($tenants as $tenant) {
            try {
                TenantService::switchToTenant($tenant);
                Qm::forget();
                if (!Qm::ready()) continue;
                $q = Qm::t('qm_wb_berichte')->orderBy('datum')->orderBy('version');
                if ($this->option('objekt')) $q->where('obj_id', $this->option('objekt'));
                if ($this->option('datum')) $q->where('datum', $this->option('datum'));
                foreach ($q->get() as $row) {
                    $reports++;
                    $res = WachbuchTagesbericht::verifiziere($row);
                    $date = Carbon::parse($row->datum)->format('Y-m-d');
                    $head = "[{$tenant->slug}] {$row->obj_id} · {$date} · v{$row->version}";
                    if (!$res['pruefsumme_ok']) {
                        $failures++;
                        $this->error("$head — PRÜFSUMME VERLETZT: Snapshot entspricht nicht mehr der gespeicherten Prüfsumme.");
                        continue;
                    }
                    $bad = collect($res['blaetter'])->whereIn('status', ['manipuliert', 'entfernt']);
                    if ($bad->isNotEmpty()) {
                        $failures++;
                        foreach ($bad as $b) {
                            $this->error("$head — Blatt #{$b['id']} " . strtoupper($b['status']) . ': ' . $b['detail']);
                        }
                        continue;
                    }
                    $ext = collect($res['blaetter'])->where('status', 'ok_erweitert')->count();
                    $this->info("$head — OK" . ($ext ? " ($ext Blatt/Blätter nachträglich legitim erweitert)" : ''));
                }
            } catch (\Throwable $e) {
                $failures++;
                $this->error("[{$tenant->slug}] Fehler: " . $e->getMessage());
            } finally {
                TenantService::reset();
            }
        }
        $this->line("Geprüfte Berichte: $reports · Beanstandungen: $failures");
        if ($reports === 0) $this->warn('Keine freigegebenen Berichte gefunden.');
        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
