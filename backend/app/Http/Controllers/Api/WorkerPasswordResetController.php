<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\SystemMail;
use App\Models\Tenant;
use App\Services\TenantService;
use App\Support\TenantSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Self-service "Passwort vergessen?" for workers.
 *
 *  POST /api/worker-app/auth/forgot-password
 *  POST /api/worker-app/auth/reset-password
 *
 * Security mirrors the central PasswordResetController:
 *  - Generic 200 response (no email enumeration).
 *  - 64-byte token, only SHA-256 stored (table `password_resets`,
 *    same as central but `subject='worker'` + `tenant_id` populated).
 *  - 60-minute single-use tokens.
 *  - On successful reset, all the worker's Sanctum tokens are revoked.
 *
 * Without an unambiguous active account, return the same generic response
 * but do not issue a link for an arbitrary company.
 */
class WorkerPasswordResetController extends Controller
{
    private const TTL_MINUTES = 60;

    public function forgot(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email|max:255',
        ]);

        $email = strtolower(trim($request->input('email')));

        $genericResponse = response()->json([
            'success' => true,
            'message' => 'Falls die E-Mail-Adresse bei uns hinterlegt ist, '
                       . 'erhalten Sie in Kürze eine Nachricht mit einem '
                       . 'Link zum Zurücksetzen Ihres Passworts.',
        ]);

        [$tenant, $worker] = $this->resolveWorker($email);
        if (!$tenant || !$worker) {
            // Equalise timing so attackers can't infer existence.
            Hash::check('dummy', '$2y$12$' . str_repeat('a', 53));
            return $genericResponse;
        }

        $plainToken = Str::random(64);
        $tokenHash  = hash('sha256', $plainToken);
        $now        = now();
        $expiresAt  = $now->copy()->addMinutes(self::TTL_MINUTES);

        // Wipe any older live tokens for this (worker, email, tenant).
        DB::connection('mysql')->table('password_resets')
            ->where('subject', 'worker')
            ->where('tenant_id', $tenant->id)
            ->where('email', $email)
            ->delete();

        DB::connection('mysql')->table('password_resets')->insert([
            'email'      => $email,
            'subject'    => 'worker',
            'tenant_id'  => $tenant->id,
            'token_hash' => $tokenHash,
            'ip_address' => $request->ip(),
            'created_at' => $now,
            'expires_at' => $expiresAt,
        ]);

        // Reset link points at the worker portal page. Tenant slug is
        // included for convenience but the token row is the source of
        // truth — we will not trust the URL parameter at reset time.
        $base     = rtrim(config('app.url'), '/');
        $resetUrl = $base . '/worker/reset-password.php'
                  . '?token=' . urlencode($plainToken)
                  . '&email=' . urlencode($email)
                  . '&tenant=' . urlencode($tenant->slug);

        $fullName = trim(($worker->vorname ?? '') . ' ' . ($worker->name ?? ''));
        if ($fullName === '') $fullName = $email;

        try {
            Mail::to($email, $fullName)
                ->queue(new SystemMail(
                    blade: 'emails.password-reset',
                    subjectLine: 'Passwort zurücksetzen — ' . $tenant->name,
                    payload: [
                        'company'   => $tenant->name,
                        'full_name' => $fullName,
                        'email'     => $email,
                        'reset_url' => $resetUrl,
                    ],
                ));
        } catch (\Throwable $e) {
            Log::warning('worker password-reset mail queue failed', [
                'email' => $email,
                'err'   => $e->getMessage(),
            ]);
        }

        return $genericResponse;
    }

    public function reset(Request $request): JsonResponse
    {
        $request->validate([
            'email'                 => 'required|email|max:255',
            'token'                 => 'required|string|min:32|max:128',
            'password'              => 'required|string|min:8|confirmed',
            'password_confirmation' => 'required|string',
        ], ['password.min' => 'Das Passwort muss mindestens 8 Zeichen haben.']);

        $email      = strtolower(trim($request->input('email')));
        $plainToken = $request->input('token');
        $tokenHash  = hash('sha256', $plainToken);

        // Look up by token+email — tenant_id comes from the row itself so
        // a URL-tampered tenant slug cannot redirect the reset elsewhere.
        $row = DB::connection('mysql')->table('password_resets')
            ->where('subject', 'worker')
            ->where('email', $email)
            ->where('token_hash', $tokenHash)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->first();

        if (!$row || !$row->tenant_id) {
            return response()->json([
                'error' => 'Der Link ist ungültig oder abgelaufen. '
                         . 'Bitte fordern Sie einen neuen an.',
            ], 422);
        }

        $tenant = Tenant::where('id', $row->tenant_id)->where('aktiv', true)->first();
        if (!$tenant) {
            return response()->json(['error' => 'Konto nicht gefunden.'], 422);
        }

        TenantService::switchToTenant($tenant);

        try {
            $update = ['password_hash' => Hash::make($request->input('password'))];
            if (TenantSchema::hasColumn('mitarbeiter', 'must_change_password')) $update['must_change_password'] = false;
            $legacySessions = TenantSchema::hasColumn('worker_sessions', 'mitarbeiter_id');
            $central = DB::connection('mysql');
            $db = DB::connection('tenant');

            $completed = $central->transaction(function () use ($central, $db, $tenant, $update, $legacySessions, $row, $email) {
                return $db->transaction(function () use ($central, $db, $tenant, $update, $legacySessions, $row, $email) {
                    $workers = $db->table('mitarbeiter')->where('email', $email)->where('aktiv', 1)
                        ->where('app_zugang', 1)->limit(2)->lockForUpdate()->get();
                    if ($workers->count() !== 1) return false;
                    $worker = $workers->first();

                    $claimed = $central->table('password_resets')->where('id', $row->id)
                        ->whereNull('consumed_at')->where('expires_at', '>', now())->update(['consumed_at' => now()]);
                    if (!$claimed) return false;

                    $db->table('mitarbeiter')->where('id', $worker->id)->update($update);
                    if ($legacySessions) {
                        $db->table('worker_sessions')->where('mitarbeiter_id', $worker->id)->delete();
                    }
                    $central->table('personal_access_tokens')
                        ->where('tokenable_type', 'worker')->where('tokenable_id', $worker->id)
                        ->where('abilities->tenant_id', (int) $tenant->id)->delete();
                    $central->table('password_resets')
                        ->where('subject', 'worker')->where('tenant_id', $tenant->id)->where('email', $email)
                        ->where('id', '!=', $row->id)->whereNull('consumed_at')->delete();
                    return true;
                });
            });
        } finally {
            TenantService::reset();
        }
        if (!$completed) {
            return response()->json(['error' => 'Der Link ist ungültig oder abgelaufen.'], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Passwort erfolgreich geändert. Sie können sich jetzt anmelden.',
        ]);
    }

    /**
     * Resolve only a unique, enabled worker across active tenants.
     */
    private function resolveWorker(string $email): array
    {
        $match = [null, null];
        try {
            foreach (Tenant::where('aktiv', true)->orderBy('id')->get() as $tenant) {
                TenantService::switchToTenant($tenant);
                if (!TenantSchema::hasColumn('mitarbeiter', 'app_zugang')) continue;
                $workers = DB::connection('tenant')->table('mitarbeiter')
                    ->where('email', $email)
                    ->where('aktiv', 1)
                    ->where('app_zugang', 1)
                    ->limit(2)->get();
                foreach ($workers as $worker) {
                    if ($match[0] !== null) return [null, null];
                    $match = [$tenant, $worker];
                }
            }
            return $match;
        } catch (\Throwable $e) {
            Log::warning('Worker password reset lookup unavailable', ['type' => $e::class]);
            return [null, null];
        } finally {
            TenantService::reset();
        }
    }
}
