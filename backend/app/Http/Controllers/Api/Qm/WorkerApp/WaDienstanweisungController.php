<?php

namespace App\Http\Controllers\Api\Qm\WorkerApp;

use App\Http\Controllers\Controller;
use App\Services\Qm\DienstanweisungService;
use App\Support\Qm\Qm;
use Illuminate\Http\Request;

/**
 * Worker app › Dienstanweisungen (spec §6.7).
 * Fetching the PDF marks it as opened — only then "Gelesen und verstanden"
 * is accepted.
 */
class WaDienstanweisungController extends Controller
{
    /** GET /api/worker-app/qm/dienstanweisungen */
    public function index(Request $request)
    {
        if (!Qm::ready()) return response()->json(['dienstanweisungen' => [], 'offen' => 0]);
        $list = collect($this->erlaubte($request));
        return response()->json(['dienstanweisungen' => $list, 'offen' => $list->whereNull('bestaetigt_am')->count()]);
    }

    /** GET /api/worker-app/qm/dienstanweisungen/{id}/pdf */
    public function pdf(Request $request, int $id)
    {
        $da = $this->laden($request, $id);
        return $this->workerPdf($request, $da, (string) $request->attributes->get('worker_dienst_nr'));
    }

    /**
     * GET /api/worker-app/qm/dienstanweisungen/{id}/link — signed URL (10 min)
     * for the native PDF viewer / a browser tab (they cannot send the bearer
     * token). Opening it marks the PDF as opened for this worker.
     */
    public function link(Request $request, int $id)
    {
        $da = $this->laden($request, $id);
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('qm.da.pdf', now()->addMinutes(10), [
            't' => (int) $request->attributes->get('tenant_id'), 'da' => (int) $da->id,
            'dn' => (string) $request->attributes->get('worker_dienst_nr'),
            'q' => 'app',
        ]);
        return response()->json(['url' => $url, 'seiten' => (int) $da->seiten]);
    }

    /** GET /api/qm-da/{t}/{da}/{dn}?signature=… — public, `signed` middleware. */
    public function signiert(Request $request, int $t, int $da, string $dn)
    {
        abort_unless($request->query('q') === 'app' && !$request->has('terminal'), 404);
        $tenant = \App\Models\Tenant::find($t);
        if (!$tenant || !$tenant->aktiv) abort(404);
        \App\Services\TenantService::switchToTenant($tenant);
        $row = Qm::ready() ? Qm::t('qm_dienstanweisungen')->find($da) : null;
        if (!$row || $row->status !== 'freigegeben') abort(404);
        return $this->workerPdf($request, $row, $dn);
    }

    /** POST /api/worker-app/qm/dienstanweisungen/{id}/bestaetigen */
    public function bestaetigen(Request $request, int $id)
    {
        $da = $this->laden($request, $id);
        if ($err = DienstanweisungService::bestaetigen($da, (string) $request->attributes->get('worker_dienst_nr'), 'app')) {
            return response()->json(['error' => $err, 'pdf_noetig' => true], 422);
        }
        return response()->json(['success' => true]);
    }

    /** Only current versions of objects the worker works at. */
    private function laden(Request $request, int $id): object
    {
        if (!Qm::ready() || !collect($this->erlaubte($request))->contains('id', $id)) abort(404);
        return Qm::t('qm_dienstanweisungen')->find($id);
    }

    private function erlaubte(Request $request): array
    {
        return DienstanweisungService::fuerMitarbeiter((string) $request->attributes->get('worker_dienst_nr'));
    }

    private function workerPdf(Request $request, object $da, string $dienstNr)
    {
        $response = DienstanweisungService::pdfResponse($da);
        if ($request->isMethod('GET')) DienstanweisungService::geoeffnet($da, $dienstNr);
        return $response;
    }
}
