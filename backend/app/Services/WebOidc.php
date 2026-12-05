<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use UnexpectedValueException;

class WebOidc
{
    public const FLOW_TTL = 300;

    public function enabled(string $origin): bool
    {
        $issuer = (string) config('oidc.issuer');
        return config('oidc.enabled') && $this->isHttps($origin)
            && config('oidc.redirect_uri') === $origin . '/api/sso/callback'
            && $this->isHttps($issuer) && parse_url($issuer, PHP_URL_QUERY) === null
            && filled(config('oidc.client_id')) && filled(config('oidc.client_secret'))
            && in_array(config('oidc.token_auth'), ['client_secret_basic', 'client_secret_post'], true)
            && config('session.secure') === true && config('session.http_only') === true
            && config('session.same_site') === 'lax' && !config('session.domain')
            && !in_array(config('session.driver'), ['cookie', 'array', null], true);
    }

    public function start(): array
    {
        $flow = [
            'state' => self::base64url(random_bytes(32)),
            'nonce' => self::base64url(random_bytes(32)),
            'verifier' => self::base64url(random_bytes(32)),
            'expires' => now()->timestamp + self::FLOW_TTL,
        ];
        $params = [
            'client_id' => config('oidc.client_id'),
            'response_type' => 'code',
            'scope' => 'openid',
            'redirect_uri' => config('oidc.redirect_uri'),
            'prompt' => 'login',
            'state' => $flow['state'],
            'nonce' => $flow['nonce'],
            'code_challenge' => self::base64url(hash('sha256', $flow['verifier'], true)),
            'code_challenge_method' => 'S256',
        ];

        return [$flow, $this->metadata()['authorization_endpoint'] . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986)];
    }

    public function identity(string $code, array $flow): array
    {
        $provider = $this->metadata();
        $params = [
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => config('oidc.redirect_uri'),
            'code_verifier' => $flow['verifier'],
        ];
        $http = $this->http()->asForm();
        if (config('oidc.token_auth') === 'client_secret_post') {
            $params['client_id'] = config('oidc.client_id');
            $params['client_secret'] = config('oidc.client_secret');
        } else {
            $http = $http->withBasicAuth(urlencode(config('oidc.client_id')), urlencode(config('oidc.client_secret')));
        }
        $response = $http->post($provider['token_endpoint'], $params);
        $jwt = $response->successful() ? $response->json('id_token') : null;
        if (!is_string($jwt) || strlen($jwt) > 16384) throw new RuntimeException('OIDC exchange failed.');

        $uri = $provider['jwks_uri'];
        try {
            $claims = JWT::decode($jwt, $this->keys($uri));
        } catch (UnexpectedValueException $e) {
            // The provider may have rotated its signing key since the last login.
            $claims = JWT::decode($jwt, $this->keys($uri, true));
        }
        $client = config('oidc.client_id');
        $audience = is_string($claims->aud ?? null) ? [$claims->aud] : ($claims->aud ?? []);
        if (($claims->iss ?? null) !== config('oidc.issuer')
            || !is_array($audience) || !in_array($client, $audience, true)
            || ((count($audience) > 1 || isset($claims->azp)) && ($claims->azp ?? null) !== $client)
            || !is_int($claims->exp ?? null) || !is_int($claims->iat ?? null)
            || $claims->iat < now()->timestamp - self::FLOW_TTL
            || $claims->iat > now()->timestamp + 30
            || !is_string($claims->nonce ?? null) || !hash_equals($flow['nonce'], $claims->nonce)
            || !self::validSubject($claims->sub ?? null)
        ) throw new RuntimeException('OIDC claims rejected.');

        return [
            'key' => self::identityKey(config('oidc.issuer'), $claims->sub),
            'acr' => is_string($claims->acr ?? null) ? $claims->acr : null,
            'expires' => min($claims->exp, now()->timestamp + self::FLOW_TTL),
        ];
    }

    public static function validSubject(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[\x21-\x7e]{1,255}\z/', $value) === 1;
    }

    public static function identityKey(string $issuer, string $subject): string
    {
        return hash('sha256', $issuer . "\n" . $subject);
    }

    private function metadata(): array
    {
        $issuer = (string) config('oidc.issuer');
        return Cache::remember('oidc-discovery:' . hash('sha256', $issuer), now()->addMinutes(15), function () use ($issuer) {
            $json = $this->get(rtrim($issuer, '/') . '/.well-known/openid-configuration');
            if (($json['issuer'] ?? null) !== $issuer) throw new RuntimeException('OIDC issuer mismatch.');
            foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
                if (!$this->isHttps($json[$key] ?? '') || parse_url($json[$key], PHP_URL_QUERY) !== null) {
                    throw new RuntimeException('Invalid OIDC provider metadata.');
                }
            }
            return $json;
        });
    }

    private function keys(string $uri, bool $refresh = false): array
    {
        $key = 'oidc-jwks:' . hash('sha256', $uri);
        if ($refresh) Cache::forget($key);
        $set = Cache::remember($key, now()->addMinutes(15), fn () => $this->get($uri));
        $keys = array_values(array_filter($set['keys'] ?? [], static fn ($jwk) => is_array($jwk)
            && ($jwk['kty'] ?? null) === 'RSA' && ($jwk['use'] ?? 'sig') === 'sig'
            && ($jwk['alg'] ?? 'RS256') === 'RS256' && is_string($jwk['kid'] ?? null)));
        return JWK::parseKeySet(['keys' => $keys], 'RS256');
    }

    private function get(string $url): array
    {
        $response = $this->http()->get($url);
        if (!$response->successful() || !is_array($json = $response->json())) {
            throw new RuntimeException('OIDC provider unavailable.');
        }
        return $json;
    }

    private function isHttps(mixed $url): bool
    {
        $parts = is_string($url) ? parse_url($url) : false;
        return ($parts['scheme'] ?? null) === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    private function http()
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5);
    }

    private static function base64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
