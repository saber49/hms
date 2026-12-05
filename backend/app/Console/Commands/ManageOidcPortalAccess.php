<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\OidcPortalAccess;
use App\Services\WebOidc;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManageOidcPortalAccess extends Command
{
    protected $signature = 'oidc:portal-access {action : link or revoke} {tenant} {portal} {account}
        {--subject= : Verified OIDC subject for this client, required for link}';

    protected $description = 'Link a verified OIDC subject to an existing portal account or revoke the link and its sessions';

    public function handle(OidcPortalAccess $access): int
    {
        $action = $this->argument('action');
        $portal = $this->argument('portal');
        $account = filter_var($this->argument('account'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $tenant = Tenant::where('slug', $this->argument('tenant'))->first();
        if (!in_array($action, ['link', 'revoke'], true) || !isset(OidcPortalAccess::LABELS[$portal]) || !$account || !$tenant) {
            $this->error('Specify a valid action, company slug, portal and account ID.');
            return self::FAILURE;
        }
        $central = DB::connection('mysql');
        $attributes = ['tenant_id' => $tenant->id, 'portal' => $portal, 'account_id' => $account];
        if ($action === 'revoke') {
            if (!$this->confirm('Revoke this OIDC link and its issued web sessions? Legacy access is not changed.')) return self::FAILURE;
            $central->transaction(function () use ($central, $attributes) {
                $query = $central->table('oidc_portal_memberships')->where($attributes);
                if (!$link = $query->lockForUpdate()->first()) return;
                $query->update(['revoked_at' => now(), 'updated_at' => now()]);
                $central->table('personal_access_tokens')->where('name', OidcPortalAccess::TOKEN_PREFIX . $link->id)->delete();
            });
            Log::notice('OIDC portal access revoked', $attributes);
            $this->info('OIDC portal access revoked.');
            return self::SUCCESS;
        }

        $subject = $this->option('subject');
        $issuer = config('oidc.issuer');
        if (!filled($issuer) || !WebOidc::validSubject($subject) || !$access->account($tenant, $portal, $account)) {
            $this->error('A configured issuer, verified subject and eligible existing account are required.');
            return self::FAILURE;
        }
        if (!$this->confirm('Link this verified identity to the specified portal account?')) return self::FAILURE;
        $key = WebOidc::identityKey($issuer, $subject);
        $central->transaction(function () use ($central, $attributes, $key) {
            $query = $central->table('oidc_portal_memberships')->where($attributes);
            if ($link = $query->lockForUpdate()->first()) {
                if ($link->identity_key !== $key && !$link->revoked_at) throw new \RuntimeException('Revoke the existing link first.');
                $query->update(['identity_key' => $key, 'revoked_at' => null, 'updated_at' => now()]);
            } else {
                $central->table('oidc_portal_memberships')->insert($attributes + [
                    'identity_key' => $key, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        Log::notice('OIDC portal access linked', $attributes);
        $this->info('OIDC portal access linked.');
        return self::SUCCESS;
    }
}
