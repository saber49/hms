<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Helpers\IdGenerator;
use App\Models\Tenant;
use App\Services\TenantService;

/**
 * Unify order numbers: ONE id per order across the whole system.
 *
 * Historically every order carried TWO ids — the Bestelleingang
 * (BE-YYYYMM-NNNN) and its auto-created Bestellung (B-YYYYMM-NNNN)
 * with independent random suffixes. The surviving identity is the
 * Bestellung's B- number: each bestelleingang row is renumbered to the
 * bestell_id of its paired bestellung, so afterwards
 *     bestelleingang.eingang_id == bestellungen.bestell_id
 * for every pair.
 *
 * FK cascades (cascadeOnUpdate) carry bestelleingang_tage and
 * bestellungen.eingang_id automatically. Tables WITHOUT a foreign key
 * are rewritten explicitly below:
 *   - bestelleingang_log.eingang_id
 *   - auftragsbestaetigung_versionen.eingang_id
 * einsaetze / bestellung_pdfs reference bestell_id, which never changes
 * in this direction — they are untouched by design.
 *
 * Run:    php artisan order:unify-ids --dry            (preview, all tenants)
 *         php artisan order:unify-ids --tenant=54      (one tenant, live)
 */
class UnifyOrderIds extends Command
{
    protected $signature = 'order:unify-ids
                            {--tenant= : Only this tenant id}
                            {--dry : Preview only, no changes}';
    protected $description = 'Renumber bestelleingang rows to their paired B- bestell_id (one order number system-wide)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');
        $tenants = Tenant::where('aktiv', true)
            ->when($this->option('tenant'), fn ($q) => $q->where('id', (int) $this->option('tenant')))
            ->get();

        if ($tenants->isEmpty()) {
            $this->error('No matching active tenant found.');
            return 1;
        }

        $this->info('=== Order ID unification (BE-* eliminated, B- survives) ===');
        $this->line('Mode: ' . ($dry ? 'DRY-RUN — no changes' : 'LIVE'));
        $this->newLine();

        $exit = 0;
        foreach ($tenants as $tenant) {
            $this->line("--- Tenant {$tenant->id}: <info>{$tenant->name}</info> ---");
            try {
                TenantService::switchToTenant($tenant);
                $this->unifyTenant($dry);
            } catch (\Throwable $e) {
                $exit = 1;
                $this->error('  FAILED: ' . $e->getMessage());
            } finally {
                TenantService::reset();
            }
            $this->newLine();
        }
        return $exit;
    }

    private function unifyTenant(bool $dry): void
    {
        $db = DB::connection('tenant');

        $eingaenge = $db->table('bestelleingang')->orderBy('id')->get();
        $totalE = $eingaenge->count();
        if ($totalE === 0) {
            $this->line('  (no bestelleingang rows)');
            return;
        }

        // Pair map: eingang_id -> bestellung row (first match wins; 1:1 in practice)
        $pairs = [];
        foreach ($db->table('bestellungen')->whereNotNull('eingang_id')->get() as $b) {
            if (!isset($pairs[$b->eingang_id])) $pairs[$b->eingang_id] = $b;
        }

        $plan = [];   // old => ['new'=>…, 'reason'=>…]
        $skippedUnified = 0;
        $problems = [];

        foreach ($eingaenge as $e) {
            $old = (string) $e->eingang_id;
            $pair = $pairs[$old] ?? null;

            if ($pair && (string) $pair->bestell_id === $old) {
                $skippedUnified++;   // already unified
                continue;
            }

            if ($pair) {
                $new = (string) $pair->bestell_id;
                $reason = 'paired bestellung';
            } elseif (preg_match('/^BE-(.+)$/', $old, $m)) {
                // Unpaired legacy eingang (cancelled before sync etc.):
                // keep its suffix in B- shape when free, else fresh id.
                $candidate = 'B-' . $m[1];
                $free = !$db->table('bestelleingang')->where('eingang_id', $candidate)->exists()
                     && !$db->table('bestellungen')->where('bestell_id', $candidate)->exists()
                     && $candidate !== $old;
                $new = $free ? $candidate : IdGenerator::uniqueOrderId();
                $reason = 'unpaired (suffix kept: ' . ($free ? 'yes' : 'no') . ')';
            } else {
                $problems[] = "  ! {$old}: no pair and no BE- prefix — left untouched";
                continue;
            }

            // Collision guard: the target must not belong to ANOTHER eingang row.
            $clash = $db->table('bestelleingang')->where('eingang_id', $new)->exists();
            if ($clash) {
                $problems[] = "  ! {$old} -> {$new}: target already exists as eingang — left untouched";
                continue;
            }
            $plan[$old] = ['new' => $new, 'reason' => $reason];
        }

        $this->line("  eingänge total: {$totalE} | already unified: {$skippedUnified} | to renumber: " . count($plan));
        foreach (array_slice($plan, 0, 5, true) as $old => $p) {
            $this->line("    {$old}  ->  {$p['new']}  ({$p['reason']})");
        }
        if (count($plan) > 5) $this->line('    … ' . (count($plan) - 5) . ' more');
        foreach ($problems as $p) $this->warn($p);

        if ($dry || !$plan) {
            if ($dry) $this->line('  dry-run: nothing changed');
            return;
        }

        $logUpdated = 0;
        $abUpdated = 0;
        $db->transaction(function () use ($db, $plan, &$logUpdated, &$abUpdated) {
            foreach ($plan as $old => $p) {
                // Parent key first — ON UPDATE CASCADE carries
                // bestelleingang_tage and bestellungen.eingang_id along.
                $db->table('bestelleingang')->where('eingang_id', $old)
                    ->update(['eingang_id' => $p['new']]);
                // No-FK side tables follow explicitly.
                $logUpdated += $db->table('bestelleingang_log')->where('eingang_id', $old)
                    ->update(['eingang_id' => $p['new']]);
                try {
                    $abUpdated += $db->table('auftragsbestaetigung_versionen')->where('eingang_id', $old)
                        ->update(['eingang_id' => $p['new']]);
                } catch (\Throwable $ignored) { /* table may not exist on older tenants */ }
            }
        });

        // Verify: no pair may diverge, no BE- prefix may survive.
        $divergent = $db->table('bestellungen')->whereNotNull('eingang_id')
            ->whereColumn('eingang_id', '!=', 'bestell_id')->count();
        $beLeft = $db->table('bestelleingang')->where('eingang_id', 'like', 'BE-%')->count();
        $this->line("  renumbered: " . count($plan) . " | log rows moved: {$logUpdated} | ab versions moved: {$abUpdated}");
        $this->line("  verify: divergent pairs = {$divergent}, BE- ids left = {$beLeft}");
        if ($divergent > 0 || $beLeft > 0) {
            $this->warn('  !! verification not clean — investigate before rolling further');
        } else {
            $this->info('  ✓ tenant unified cleanly');
        }
    }
}
