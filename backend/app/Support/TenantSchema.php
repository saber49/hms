<?php

namespace App\Support;

use App\Services\TenantService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Cached schema introspection for the tenant connection.
 *
 * Schema::connection('tenant')->hasColumn() runs a fresh information_schema
 * query on EVERY call — list endpoints that support tenants with different
 * migration levels used to fire 25+ of them per request. Tenant schemas only
 * change when a migration runs (i.e. at deploy time, which also restarts the
 * Octane workers), so caching the column/table listing per tenant for one
 * hour. The generation counter below invalidates cached listings after
 * tenant:migrate, including when Redis survives an Octane restart.
 *
 * Keys are namespaced by tenant id — under Octane the same PHP worker serves
 * many tenants, so no cross-tenant leakage is possible.
 */
final class TenantSchema
{
    private const TTL = 3600;

    /** @return array<int,string> lowercased column names of the table */
    public static function columns(string $table): array
    {
        $tenant = TenantService::current();
        if (!$tenant) {
            // No tenant context → no caching (CLI migration paths etc.).
            return array_map('strtolower', Schema::connection('tenant')->getColumnListing($table));
        }
        $key = "tschema_cols:{$tenant->id}:" . self::gen($tenant->id) . ":{$table}";
        return Cache::remember($key, self::TTL, function () use ($table) {
            return array_map('strtolower', Schema::connection('tenant')->getColumnListing($table));
        });
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return in_array(strtolower($column), self::columns($table), true);
    }

    public static function hasTable(string $table): bool
    {
        $tenant = TenantService::current();
        if (!$tenant) {
            return Schema::connection('tenant')->hasTable($table);
        }
        $key = "tschema_tables_v2:{$tenant->id}:" . self::gen($tenant->id);
        $tables = Cache::remember($key, self::TTL, function () use ($tenant) {
            // With no schema argument Laravel lists ALL visible databases and
            // returns qualified names (db.table). Limit this to the active
            // tenant and request unqualified names for the membership check.
            return array_map('strtolower', Schema::connection('tenant')
                ->getTableListing($tenant->database, false));
        });
        return in_array(strtolower($table), $tables, true);
    }

    /**
     * Schema generation of one tenant. Every cache key embeds it, so
     * flush() below can invalidate ALL of the tenant's entries at once —
     * without this, per-table column keys could never be enumerated and a
     * just-migrated column would stay invisible for up to TTL seconds on
     * the Redis cache that survives Octane restarts. Orphaned keys of the
     * old generation expire on their own TTL.
     */
    private static function gen(int $tenantId): int
    {
        return (int) Cache::get("tschema_gen:{$tenantId}", 0);
    }

    /** Invalidate every cached schema entry of one tenant (call after running migrations). */
    public static function flush(int $tenantId): void
    {
        Cache::increment("tschema_gen:{$tenantId}");
    }
}
