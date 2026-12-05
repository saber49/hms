<?php

namespace App\Services;

use App\Http\Controllers\Api\AuthController;
use App\Models\CentralUser;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class OidcPortalAccess
{
    public const LABELS = [
        'office' => 'Verwaltung', 'customer' => 'Kundenportal',
        'subcontractor' => 'Nachunternehmer-Portal', 'worker' => 'Mitarbeiterportal',
    ];

    public const TOKEN_PREFIX = 'oidc-web:';

    public function choices(array $identity): array
    {
        return DB::connection('mysql')->table('oidc_portal_memberships as m')
            ->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('m.identity_key', $identity['key'])->whereNull('m.revoked_at')->where('t.aktiv', true)
            ->when(!$this->officeAllowed($identity), fn ($query) => $query->where('m.portal', '!=', 'office'))
            ->orderBy('t.name')->orderBy('m.portal')->orderBy('m.id')
            ->get(['m.id', 'm.portal', 't.name as company'])
            ->filter(fn ($row) => isset(self::LABELS[$row->portal]))
            ->map(fn ($row) => ['id' => (int) $row->id, 'label' => self::LABELS[$row->portal], 'company' => $row->company])
            ->values()->all();
    }

    public function issue(array $identity, int $membershipId): ?array
    {
        $central = DB::connection('mysql');
        return $central->transaction(function () use ($central, $identity, $membershipId) {
            $link = $central->table('oidc_portal_memberships')->where('identity_key', $identity['key'])
                ->where('id', $membershipId)->whereNull('revoked_at')->lockForUpdate()->first();
            if (!$link || !($tenant = Tenant::where('aktiv', true)->find($link->tenant_id))) return null;
            if ($link->portal === 'office' && !$this->officeAllowed($identity)) return null;
            $account = $this->account($tenant, $link->portal, $link->account_id);
            if (!$account) return null;

            $name = self::TOKEN_PREFIX . $link->id;
            $expires = now()->addHours(12);
            $prefix = '/' . rawurlencode($tenant->slug);
            if ($link->portal === 'office') {
                return [
                    'portal' => 'office',
                    'token' => $account->createToken($name, ['*'], $expires)->plainTextToken,
                    'user' => AuthController::buildLoginUserPayload($account),
                    'tenant' => AuthController::buildTenantPayload($tenant, $account),
                    'redirect' => $prefix . ($tenant->onboarding_completed === false ? '/onboarding.html' : '/'),
                ];
            }

            [$type, $ability, $redirect, $user] = match ($link->portal) {
                'customer' => ['kunden_portal', 'kunden-portal', $prefix . '/kunden_portal.php', null],
                'subcontractor' => ['nu_portal', 'nu-portal', $prefix . '/nu_portal.php', [
                    'nu_id' => $account->nu_id, 'firmenname' => $account->firmenname, 'username' => $account->portal_username,
                ]],
                'worker' => ['worker', 'worker-app', '/worker/', [
                    'id' => $account->id, 'dienst_nr' => $account->dienst_nr, 'vorname' => $account->vorname,
                    'name' => $account->name, 'bereich' => $account->bereich ?? null, 'foto' => $account->foto ?? null,
                ]],
            };
            $token = bin2hex(random_bytes(32));
            $central->table('personal_access_tokens')->insert([
                'tokenable_type' => $type, 'tokenable_id' => $account->id, 'name' => $name,
                'token' => hash('sha256', $token), 'abilities' => json_encode([$ability, 'tenant_id' => (int) $tenant->id]),
                'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return ['portal' => $link->portal, 'token' => $token, 'user' => $user, 'redirect' => $redirect];
        });
    }

    public function account(Tenant $tenant, string $portal, int $id): ?object
    {
        if (!$tenant->aktiv) return null;
        if ($portal === 'office') {
            $user = CentralUser::where('tenant_id', $tenant->id)->where('aktiv', true)->find($id);
            return $user && $user->role !== 'super_admin' && $user->isVerified() && !$user->must_change_password ? $user : null;
        }
        try {
            TenantService::switchToTenant($tenant);
            $db = DB::connection('tenant');
            return match ($portal) {
                'worker' => $db->table('mitarbeiter')->where('aktiv', true)->where('app_zugang', true)
                    ->where(fn ($query) => $query->whereNull('must_change_password')->orWhere('must_change_password', false))->find($id),
                'subcontractor' => $db->table('nachunternehmer')->where('portal_aktiv', true)->find($id),
                'customer' => $db->table('kunden_portal_zugaenge as z')
                    ->join('kunden as k', 'k.kunde_id', '=', 'z.kunde_id')
                    ->where('z.id', $id)->where('z.aktiv', true)->where('k.aktiv', true)->whereNull('z.gesperrt_seit')
                    ->where(fn ($query) => $query->whereNull('z.passwort_aendern')->orWhere('z.passwort_aendern', false))->first(['z.*']),
                default => null,
            };
        } finally {
            TenantService::reset();
        }
    }

    private function officeAllowed(array $identity): bool
    {
        return filled(config('oidc.office_acr')) && config('oidc.office_acr') === ($identity['acr'] ?? null);
    }
}
