<?php

namespace App\Http\Controllers;

use App\Services\OidcPortalAccess;
use App\Services\WebOidc;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class WebOidcController extends Controller
{
    public function __construct(private WebOidc $oidc, private OidcPortalAccess $access) {}

    public function status(Request $request): Response
    {
        return $this->protect(response()->json(['enabled' => $this->enabled($request)]));
    }

    public function start(Request $request): Response
    {
        abort_unless($this->enabled($request), 404);
        abort_unless($request->isMethod('GET'), 405);
        $request->session()->forget('oidc');
        $request->session()->regenerate(true);
        try {
            [$flow, $url] = $this->oidc->start();
            $request->session()->put('oidc.flow', $flow);
            return $this->protect(redirect()->away($url));
        } catch (Throwable $e) {
            $this->failed('start', $e);
            return $this->loginError();
        }
    }

    public function callback(Request $request): Response
    {
        abort_unless($this->enabled($request), 404);
        abort_unless($request->isMethod('GET'), 405);
        $flow = $request->session()->pull('oidc.flow');
        $state = $request->query('state');
        $code = $request->query('code');
        $issuer = $request->query('iss');
        if (!$flow || $flow['expires'] <= now()->timestamp || !is_string($state) || !hash_equals($flow['state'], $state)
            || !is_string($code) || $code === '' || strlen($code) > 4096
            || ($issuer !== null && $issuer !== config('oidc.issuer')) || $request->query->has('error')
        ) return $this->loginError();
        try {
            $identity = $this->oidc->identity($code, $flow);
            if (!$this->access->choices($identity)) return $this->loginError();
            $request->session()->regenerate(true);
            $request->session()->put('oidc.identity', $identity);
            return $this->protect(redirect('/api/sso/continue'));
        } catch (Throwable $e) {
            $this->failed('callback', $e);
            return $this->loginError();
        }
    }

    public function resume(Request $request): Response
    {
        abort_unless($this->enabled($request), 404);
        if (!$identity = $this->pending($request)) return $this->loginError();
        $choices = $this->access->choices($identity);
        if (!$choices) return $this->loginError();
        return $this->protect(response()->view('auth.oidc-portal', ['choices' => $choices]));
    }

    public function finish(Request $request): Response
    {
        abort_unless($this->enabled($request), 404);
        if (!$identity = $this->pending($request)) {
            return $this->protect(response()->json(['error' => 'Anmeldung abgelaufen. Bitte erneut anmelden.'], 401));
        }
        $data = $request->validate(['membership' => 'required|integer|min:1']);
        $request->session()->forget('oidc.identity');
        try {
            $grant = $this->access->issue($identity, (int) $data['membership']);
            if ($grant) {
                return $this->protect(response()->json($grant));
            }
        } catch (Throwable $e) {
            $this->failed('finish', $e);
        }
        return $this->protect(response()->json(['error' => 'Kein aktiver Zugang. Bitte erneut anmelden oder an den Support wenden.'], 403));
    }

    private function pending(Request $request): ?array
    {
        $identity = $request->session()->get('oidc.identity');
        return $identity && $identity['expires'] > now()->timestamp ? $identity : null;
    }

    private function enabled(Request $request): bool
    {
        return $this->oidc->enabled($request->getSchemeAndHttpHost());
    }

    private function loginError(): Response
    {
        return $this->protect(redirect('/login.php?sso=error'));
    }

    private function failed(string $step, Throwable $e): void
    {
        // Exception messages from providers/HTTP clients may contain credential material.
        Log::warning('OIDC web sign-in failed', ['step' => $step, 'type' => $e::class]);
    }

    private function protect(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Content-Security-Policy', "default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        return $response;
    }
}
