<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Services\TenantService;

class ResolveTenant
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['error' => 'Nicht angemeldet'], 401);
        }

        // Re-check activation on EVERY request, not only at login: Sanctum
        // resolves the bearer token straight to the user row, so without
        // this a deactivated (e.g. former) employee keeps full access
        // through every token issued before the deactivation. The worker
        // app has always done this (ResolveWorkerToken) — office users
        // must not be weaker. 401 so the frontend drops the dead session
        // back to the login screen instead of looping permission errors.
        if (!($user->aktiv ?? false)) {
            return response()->json(['error' => 'Konto deaktiviert'], 401);
        }

        $tenant = $user->tenant;

        if (!$tenant || !$tenant->aktiv) {
            return response()->json(['error' => 'Firma nicht gefunden oder deaktiviert'], 403);
        }

        if ($user->must_change_password && !$request->routeIs('auth.change-password')) {
            return response()->json(['error' => 'Bitte zuerst das Passwort ändern.', 'code' => 'password_change_required'], 403);
        }

        TenantService::switchToTenant($tenant);

        // Stash the authoritative tenant id so EnsureTenantBoundary can
        // verify the active 'tenant' DB connection.
        $request->attributes->set('tenant_id', (int) $tenant->id);

        return $next($request);
    }
}
