<?php

namespace Tests\Feature;

use App\Services\TenantService;
use App\Services\WebOidc;
use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class OidcWebLoginTest extends TestCase
{
    private const APP = 'https://hms.test';
    private const ISSUER = 'https://idp.test/realms/hms';
    private const SUBJECT = 'verified-subject-with-two-company-memberships';
    private static $key;
    private array $files = [];
    private array $oauth = [];
    private array $claims = [];
    private int $exchanges = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'session.driver' => 'database', 'session.connection' => 'mysql',
            'session.secure' => true, 'session.domain' => null, 'session.cookie' => 'hms_test_session',
            'database.default' => 'mysql',
            'oidc' => [
                'enabled' => true, 'issuer' => self::ISSUER, 'client_id' => 'hms-test',
                'client_secret' => 'never-a-real-secret', 'token_auth' => 'client_secret_basic',
                'redirect_uri' => self::APP . '/api/sso/callback', 'office_acr' => 'mfa',
            ],
        ]);
        foreach (['mysql', 'tenant'] as $connection) {
            config(["database.connections.$connection" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($connection);
        }
        $central = Schema::connection('mysql');
        $central->create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('ip_address')->nullable();
            $t->text('user_agent')->nullable();
            $t->integer('user_id')->nullable();
            $t->text('payload');
            $t->integer('last_activity');
        });
        $central->create('tenants', function (Blueprint $t) {
            $t->id();
            foreach (['name', 'slug', 'database'] as $field) $t->string($field);
            $t->boolean('aktiv')->default(true);
        });
        (require database_path('migrations/2024_01_01_000002_create_central_users_table.php'))->up();
        $central->table('central_users', function (Blueprint $t) {
            $t->integer('tenant_id');
            $t->boolean('must_change_password')->default(false);
            $t->string('role')->default('user');
        });
        (require database_path('migrations/2026_12_05_050000_create_oidc_portal_memberships.php'))->up();
        foreach (['alpha', 'bravo'] as $slug) $this->addTenant($slug);
        $this->link(1, 1, 'worker');
        $this->link(2, 2, 'customer');
        $this->link(3, 2, 'subcontractor', 'other-subject');
        DB::connection('mysql')->table('central_users')->insert([
            'id' => 1, 'tenant_id' => 1, 'name' => 'office', 'email' => 'shared@example.test',
            'password' => 'unused', 'email_verified_at' => now(),
        ]);
        $this->link(4, 1, 'office');
        $this->fakeProvider();
    }

    protected function tearDown(): void
    {
        TenantService::reset();
        foreach ($this->files as $file) unlink($file);
        parent::tearDown();
    }

    public function test_successful_login_checks_pkce_and_only_exchanges_once_for_an_allowed_portal(): void
    {
        $this->start();
        $this->returnFromProvider()->assertRedirect('/api/sso/continue');
        $this->get(self::APP . '/api/sso/continue')->assertOk()->assertSee('Mitarbeiterportal')->assertSee('Kundenportal')
            ->assertDontSee('Nachunternehmer-Portal')->assertDontSee('Verwaltung')->assertDontSee('never-a-real-secret');
        $response = $this->postJson(self::APP . '/api/sso/session', ['membership' => 1])
            ->assertOk()->assertJsonPath('redirect', '/worker/')->assertJsonPath('user.dienst_nr', 'ALPHA-1')
            ->assertHeader('referrer-policy', 'no-referrer');
        $token = $response->json('token');
        $row = DB::connection('mysql')->table('personal_access_tokens')->sole();
        $this->assertSame('worker', $row->tokenable_type);
        $this->assertSame(1, json_decode($row->abilities, true)['tenant_id']);
        $this->assertSame(hash('sha256', $token), $row->token);
        $this->getJson(self::APP . '/api/worker-app/qm/wachbuch', ['Authorization' => 'Bearer ' . $token])->assertOk();
        $this->assertSame($row->expires_at, DB::connection('mysql')->table('personal_access_tokens')->value('expires_at'));
        $this->travel(13)->hours();
        $this->getJson(self::APP . '/api/worker-app/qm/wachbuch', ['Authorization' => 'Bearer ' . $token])->assertUnauthorized();
        $this->travelBack();
        $this->postJson(self::APP . '/api/sso/session', ['membership' => 2])->assertUnauthorized();
        $this->returnFromProvider()->assertRedirect('/login.php?sso=error');
        $this->assertSame(1, $this->exchanges);
    }

    public function test_another_subjects_membership_and_email_based_linking_are_rejected(): void
    {
        $this->start();
        $this->returnFromProvider()->assertRedirect('/api/sso/continue');
        $this->postJson(self::APP . '/api/sso/session', ['membership' => 3])->assertForbidden();
        $this->postJson(self::APP . '/api/sso/session', ['membership' => 1])->assertUnauthorized();

        $this->claims = ['sub' => 'unlinked-subject', 'email' => 'shared@example.test', 'email_verified' => true];
        $this->start();
        $this->returnFromProvider()->assertRedirect('/login.php?sso=error');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_invalid_state_and_untrusted_claims_never_create_a_portal_session(): void
    {
        $this->start();
        $this->returnFromProvider('wrong-state')->assertRedirect('/login.php?sso=error');
        $this->returnFromProvider()->assertRedirect('/login.php?sso=error');
        $this->assertSame(0, $this->exchanges);

        foreach ([
            ['nonce' => 'wrong-nonce'], ['iss' => 'https://another-issuer.test'],
            ['aud' => ['hms-test', 'other-client']], ['aud' => 'other-client'],
            ['exp' => time() - 1],
        ] as $claims) {
            $this->claims = $claims;
            $this->start();
            $this->returnFromProvider()->assertRedirect('/login.php?sso=error');
        }
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_office_requires_the_mfa_context_even_when_the_membership_id_is_known(): void
    {
        $this->start();
        $this->returnFromProvider()->assertRedirect('/api/sso/continue');
        $this->postJson(self::APP . '/api/sso/session', ['membership' => 4])->assertForbidden();
        $this->claims = ['acr' => 'mfa'];
        $this->start();
        $this->returnFromProvider()->assertRedirect('/api/sso/continue');
        $this->get(self::APP . '/api/sso/continue')->assertOk()->assertSee('Verwaltung');
        $this->postJson(self::APP . '/api/sso/session', ['membership' => 4])->assertOk()
            ->assertJsonPath('portal', 'office')->assertJsonPath('user.email_verified', true);
    }

    public function test_customer_and_subcontractor_get_tenant_scoped_sessions_and_revocation_is_scoped(): void
    {
        $tokens = [];
        foreach ([[2, self::SUBJECT, 'kunden_portal'], [3, 'other-subject', 'nu_portal']] as [$id, $subject, $portal]) {
            $this->claims = ['sub' => $subject];
            $this->start();
            $this->returnFromProvider()->assertRedirect('/api/sso/continue');
            $tokens[$portal] = $this->postJson(self::APP . '/api/sso/session', ['membership' => $id])->assertOk()
                ->assertJsonPath('redirect', '/bravo/' . $portal . '.php')->json('token');
        }
        $this->artisan('oidc:portal-access', ['action' => 'revoke', 'tenant' => 'bravo', 'portal' => 'customer', 'account' => 1])
            ->expectsConfirmation('Revoke this OIDC link and its issued web sessions? Legacy access is not changed.', 'yes')
            ->assertSuccessful();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_type' => 'nu_portal', 'name' => 'oidc-web:3']);
        $this->claims = ['sub' => self::SUBJECT];
        $this->start();
        $this->returnFromProvider()->assertRedirect('/api/sso/continue');
        $this->postJson(self::APP . '/api/sso/session', ['membership' => 2])->assertForbidden();
        $this->postJson(self::APP . '/api/nu-portal/logout', [], ['Authorization' => 'Bearer ' . $tokens['nu_portal']])->assertOk();
        $this->postJson(self::APP . '/api/nu-portal/logout', [], ['Authorization' => 'Bearer ' . $tokens['nu_portal']])->assertUnauthorized();
    }

    public function test_disabled_and_noncanonical_origins_never_contact_the_provider(): void
    {
        $this->getJson('https://other.test/api/sso/status')->assertJsonPath('enabled', false);
        config(['oidc.enabled' => false]);
        $this->getJson(self::APP . '/api/sso/status')->assertJsonPath('enabled', false);
        $this->get(self::APP . '/api/sso/start')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_portal_handoff_requires_csrf_and_does_not_consume_the_grant_on_csrf_failure(): void
    {
        $this->app->bind(\App\Http\Middleware\VerifyCsrfToken::class, RequireOidcCsrfInTest::class);
        $this->start();
        $this->returnFromProvider()->assertRedirect('/api/sso/continue');
        $screen = $this->get(self::APP . '/api/sso/continue')->assertOk();
        $this->assertSame(1, preg_match('/name="csrf-token" content="([^"]+)"/', $screen->getContent(), $match));
        $this->postJson(self::APP . '/api/sso/session', ['membership' => 1])->assertStatus(419);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson(self::APP . '/api/sso/session', ['membership' => 1], ['X-CSRF-TOKEN' => $match[1]])->assertOk();
    }

    private function start(): void
    {
        $response = $this->get(self::APP . '/api/sso/start')->assertRedirect()->assertHeader('referrer-policy', 'no-referrer');
        $this->rememberCookie($response);
        $cookie = $response->getCookie('hms_test_session', false);
        $this->assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $this->oauth);
        $this->assertSame('S256', $this->oauth['code_challenge_method']);
        $this->assertArrayNotHasKey('client_secret', $this->oauth);
    }

    private function returnFromProvider(?string $state = null): TestResponse
    {
        $response = $this->get(self::APP . '/api/sso/callback?' . http_build_query([
            'state' => $state ?? $this->oauth['state'], 'code' => 'test-single-use-code', 'iss' => self::ISSUER,
        ]));
        $this->rememberCookie($response);
        return $response;
    }

    private function rememberCookie(TestResponse $response): void
    {
        if ($cookie = $response->getCookie('hms_test_session', false)) {
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        }
    }

    private function fakeProvider(): void
    {
        self::$key ??= openssl_pkey_new(['private_key_bits' => 2048]);
        $rsa = openssl_pkey_get_details(self::$key)['rsa'];
        Http::preventStrayRequests();
        Http::fake([
            self::ISSUER . '/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER, 'authorization_endpoint' => self::ISSUER . '/authorize',
                'token_endpoint' => self::ISSUER . '/token', 'jwks_uri' => self::ISSUER . '/keys',
            ]),
            self::ISSUER . '/keys' => Http::response(['keys' => [[
                'kid' => 'test-signing-key', 'kty' => 'RSA', 'alg' => 'RS256',
                'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
            ]]]),
            self::ISSUER . '/token' => function (Request $request) {
                ++$this->exchanges;
                $this->assertSame($this->oauth['code_challenge'], JWT::urlsafeB64Encode(hash('sha256', $request['code_verifier'], true)));
                return Http::response(['id_token' => JWT::encode($this->claims + [
                    'iss' => self::ISSUER, 'aud' => 'hms-test', 'sub' => self::SUBJECT,
                    'exp' => time() + 300, 'iat' => time(), 'nonce' => $this->oauth['nonce'],
                ], self::$key, 'RS256', 'test-signing-key')]);
            },
        ]);
    }

    private function addTenant(string $slug): void
    {
        $file = tempnam(sys_get_temp_dir(), 'oidc-test-');
        $this->files[] = $file;
        $id = DB::connection('mysql')->table('tenants')->insertGetId([
            'slug' => $slug, 'name' => ucfirst($slug), 'database' => $file,
        ]);
        TenantService::switchToTenant(\App\Models\Tenant::findOrFail($id));
        $schema = Schema::connection('tenant');
        $schema->create('mitarbeiter', function (Blueprint $t) {
            $t->id();
            foreach (['dienst_nr', 'vorname', 'name'] as $field) $t->string($field);
            foreach (['aktiv', 'app_zugang', 'must_change_password'] as $field) $t->boolean($field);
        });
        $schema->create('kunden', fn (Blueprint $t) => [$t->string('kunde_id'), $t->boolean('aktiv')]);
        $schema->create('kunden_portal_zugaenge', function (Blueprint $t) {
            $t->id();
            $t->string('kunde_id');
            $t->boolean('aktiv');
            $t->boolean('passwort_aendern')->default(false);
            $t->timestamp('gesperrt_seit')->nullable();
        });
        $schema->create('nachunternehmer', function (Blueprint $t) {
            $t->id();
            foreach (['nu_id', 'firmenname', 'portal_username'] as $field) $t->string($field);
            $t->boolean('portal_aktiv');
        });
        $db = DB::connection('tenant');
        $db->table('mitarbeiter')->insert(['id' => 1, 'dienst_nr' => strtoupper($slug) . '-1',
            'vorname' => 'Test', 'name' => 'Worker', 'aktiv' => true, 'app_zugang' => true, 'must_change_password' => false]);
        $db->table('kunden')->insert(['kunde_id' => 'C1', 'aktiv' => true]);
        $db->table('kunden_portal_zugaenge')->insert(['kunde_id' => 'C1', 'aktiv' => true]);
        $db->table('nachunternehmer')->insert([
            'nu_id' => 'NU1', 'firmenname' => 'Test NU', 'portal_username' => 'test', 'portal_aktiv' => true,
        ]);
        TenantService::reset();
    }

    private function link(int $id, int $tenant, string $portal, string $subject = self::SUBJECT): void
    {
        DB::connection('mysql')->table('oidc_portal_memberships')->insert([
            'id' => $id, 'identity_key' => WebOidc::identityKey(self::ISSUER, $subject),
            'tenant_id' => $tenant, 'portal' => $portal, 'account_id' => 1,
        ]);
    }
}

class RequireOidcCsrfInTest extends \App\Http\Middleware\VerifyCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}
