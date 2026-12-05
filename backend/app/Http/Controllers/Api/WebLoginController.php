<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Services\Qm\PortalService;
use App\Services\TenantService;
use App\Support\Qm\Qm;
use App\Support\TenantSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

class WebLoginController extends Controller
{
    private const PORTALS = ['office', 'worker', 'customer', 'subcontractor'];

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => 'required|string|max:254',
            'password' => 'required|string|max:200',
            'portal' => ['nullable', Rule::in(self::PORTALS)],
            'tenant_slug' => ['nullable', 'string', 'max:100', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/'],
        ]);

        try {
            $candidate = $this->find($data['login'], $data['portal'] ?? null, $data['tenant_slug'] ?? null);
            if ($candidate === false) {
                return $this->answer([
                    'code' => 'login_scope_required',
                    'error' => 'Dieser Anmeldename passt zu mehreren Konten. Bitte wähle deinen Kontotyp oder verwende eine andere Anmeldekennung.',
                ], 409);
            }
            if (!$candidate) return $this->invalid();
            [$portal, $tenant, $row] = $candidate;
            if (!$tenant->aktiv) return $this->invalid();
            $slug = '/' . rawurlencode($tenant->slug);

            if ($portal === 'office') {
                if (!Hash::check($data['password'], $row->password)) return $this->invalid();
                $redirect = !$row->isVerified() ? '/verify-email.php'
                    : ($row->must_change_password ? '/change-password.php'
                    : $slug . ($tenant->onboarding_completed === false ? '/onboarding.html' : '/'));
                return $this->answer(AuthController::issueSession($row) + ['portal' => $portal, 'redirect' => $redirect]);
            }

            if ((int) TenantService::current()?->id !== (int) $tenant->id) TenantService::switchToTenant($tenant);
            if ($portal === 'customer') {
                [$session, $status] = PortalService::loginAccount($tenant, $row, $data['password']);
                return $session
                    ? $this->answer($session + ['portal' => $portal, 'redirect' => $slug . '/kunden_portal.php'])
                    : $this->invalid($status);
            }
            if ($portal === 'worker') {
                $row = DB::connection('tenant')->table('mitarbeiter')->where('email', $data['login'])
                    ->where('aktiv', true)->where('app_zugang', true)->find($row->id);
                if (!$row || !$row->password_hash || !Hash::check($data['password'], $row->password_hash)) return $this->invalid();
                return $this->answer(WorkerAppAuthController::issueSession($tenant, $row, $row->email)
                    + ['portal' => $portal, 'redirect' => '/worker/']);
            }
            $row = DB::connection('tenant')->table('nachunternehmer')->where('portal_username', $data['login'])
                ->where('portal_aktiv', true)->find($row->id);
            if (!$row || !$row->portal_password || !Hash::check($data['password'], $row->portal_password)) return $this->invalid();
            return $this->answer(NuPortalController::issueSession($tenant, $row)
                + ['portal' => $portal, 'redirect' => $slug . '/nu_portal.php']);
        } catch (Throwable $e) {
            Log::warning('Shared web login unavailable', ['type' => $e::class]);
            return $this->answer(['error' => 'Anmeldung derzeit nicht verfügbar. Bitte versuche es erneut.'], 503);
        } finally {
            TenantService::reset();
            Qm::forget();
        }
    }

    /** Resolve an identifier without checking passwords. False means ambiguous. */
    private function find(string $login, ?string $portal, ?string $slug): array|false|null
    {
        $match = null;
        if ($portal === null || $portal === 'office') {
            $users = CentralUser::with('tenant')->where('aktiv', true)
                ->where(fn ($q) => $q->where('email', $login)->orWhere('name', $login))
                ->whereHas('tenant', fn ($q) => $q->where('aktiv', true)->when($slug !== null, fn ($q) => $q->where('slug', $slug)))
                ->limit(2)->get();
            if ($users->count() > 1) return false;
            if ($user = $users->first()) $match = ['office', $user->tenant, $user];
            if ($portal === 'office') return $match;
        }

        $spec = [
            'worker' => ['mitarbeiter', 'email', 'password_hash'],
            'customer' => ['kunden_portal_zugaenge', 'username', 'password'],
            'subcontractor' => ['nachunternehmer', 'portal_username', 'portal_password'],
        ];
        $tenants = Tenant::where('aktiv', true)->when($slug !== null, fn ($q) => $q->where('slug', $slug))->orderBy('id')->get();

        foreach ($tenants as $tenant) {
            TenantService::switchToTenant($tenant);
            $db = DB::connection('tenant');
            foreach ($spec as $kind => [$table, $key, $passwordColumn]) {
                if ($portal && $portal !== $kind) continue;
                // Older tenants may not have a portal installed. Never ignore a failed lookup in an installed portal.
                if (!TenantSchema::hasColumn($table, $passwordColumn)) continue;
                $query = $db->table($table . ' as a')->where('a.' . $key, $login)
                    ->whereNotNull('a.' . $passwordColumn)->where('a.' . $passwordColumn, '!=', '');
                match ($kind) {
                    'worker' => $query->where('a.aktiv', true)->where('a.app_zugang', true),
                    'customer' => $query->join('kunden as k', 'k.kunde_id', '=', 'a.kunde_id')->where('a.aktiv', true)->where('k.aktiv', true),
                    'subcontractor' => $query->where('a.portal_aktiv', true),
                };
                foreach ($query->limit(2)->get(['a.id', 'a.' . $key]) as $row) {
                    if ($match !== null) return false;
                    $match = [$kind, $tenant, $row];
                }
            }
        }
        return $match;
    }

    private function invalid(int $status = 401): JsonResponse
    {
        return $this->answer([
            'error' => $status === 423
                ? 'Der Zugang ist gesperrt. Bitte wende dich an deinen Dienstleister.'
                : 'Ungültige Anmeldedaten oder Zugang nicht aktiviert.',
        ], $status);
    }

    private function answer(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
