<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Maps authenticated central_users accounts to their tenant.users mirror row.
 * Chat and worker-message tables still reference tenant users; the office
 * session, however, is authenticated against the central database.
 */
class TenantUserResolver
{
    public static function tenantUserId($central, bool $createMissing = false): ?int
    {
        if (!$central) return null;

        // Match by username first/common case and full_name for the legacy
        // owner row seeded as username='admin'. tenant.users has no email.
        $row = DB::connection('tenant')->table('users')
            ->where(function ($q) use ($central) {
                $q->where('username', $central->name)
                  ->orWhere('full_name', $central->full_name);
            })
            ->where('aktiv', 1)
            ->select('id')
            ->first();
        if ($row) return (int) $row->id;
        if (!$createMissing) return null;

        if (empty($central->aktiv) || str_starts_with((string) $central->name, 'deleted_')) return null;
        $username = trim((string) $central->name);
        if ($username === '') return null;
        $taken = DB::connection('tenant')->table('users')->where('username', $username)->first();
        if ($taken) return null;

        $isAdmin = !empty($central->is_owner) || in_array($central->role ?? '', ['tenant_admin', 'super_admin'], true);
        $id = DB::connection('tenant')->table('users')->insertGetId([
            'username'      => $username,
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT),
            'full_name'     => trim((string) ($central->full_name ?? '')) !== '' ? $central->full_name : $username,
            'role'          => $isAdmin ? 'admin' : 'viewer',
            'aktiv'         => 1,
            'created_at'    => now(),
        ]);
        Log::info('Created missing tenant.users mirror', ['central_user_id' => $central->id, 'tenant_user_id' => $id]);
        return (int) $id;
    }

    /**
     * Best-effort reverse mapping used for targeted realtime fan-out. It uses
     * the same username/full_name identity rule as the rest of the chat layer.
     *
     * @return array<int>
     */
    public static function centralIdsForTenantUserIds(int $tenantId, array $tenantUserIds): array
    {
        $tenantUserIds = array_values(array_unique(array_filter(array_map('intval', $tenantUserIds))));
        if (!$tenantUserIds) return [];

        $rows = DB::connection('tenant')->table('users')
            ->whereIn('id', $tenantUserIds)
            ->get(['username', 'full_name']);
        $names = $rows->pluck('username')->filter()->values()->all();
        $fullNames = $rows->pluck('full_name')->filter()->values()->all();
        if (!$names && !$fullNames) return [];

        return DB::table('central_users')
            ->where('tenant_id', $tenantId)
            ->where('aktiv', 1)
            ->where(function ($q) use ($names, $fullNames) {
                if ($names) $q->whereIn('name', $names);
                if ($fullNames) $q->orWhereIn('full_name', $fullNames);
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
