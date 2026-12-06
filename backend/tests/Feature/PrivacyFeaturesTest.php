<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Blocklist;
use App\Models\DoubleVpnRoute;
use App\Models\ProxyToken;
use App\Models\Server;
use App\Services\Blocklists;
use App\Services\DedicatedIps;
use App\Services\DesiredState;
use App\Services\ProxyTokens;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Phase 7: Threat Protection, Double VPN and Dedicated IP for the browser proxy. */
class PrivacyFeaturesTest extends TestCase
{
    private string $blDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->blDir = sys_get_temp_dir().'/ashlab-bl-'.uniqid();
        config(['ashlab.threat_protection.storage_dir' => $this->blDir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->blDir);
        parent::tearDown();
    }

    /** Verify a token with the Go node code; returns its claims. */
    private function nodeVerify(string $token, string $aud): ?array
    {
        $bin = base_path('../node/bin/ashlab-labcp');
        if (! is_executable($bin)) {
            $this->markTestSkipped('Build node binaries (make -C node build) to run the cross-language check.');
        }
        $pub = app(ProxyTokens::class)->verifyKeys()[0];
        exec(escapeshellarg($bin).' verify --pub '.escapeshellarg($pub).' --aud '.escapeshellarg($aud).' '.escapeshellarg($token).' 2>&1', $out, $rc);

        return $rc === 0 ? json_decode($out[0], true) : null;
    }

    /** Each request below may use a different code's token: drop the guard's cached user first. */
    private function as(): static
    {
        app('auth')->forgetGuards();

        return $this;
    }

    private function chromeLogin(?array $features = null): array
    {
        [$code, $plain] = $this->makeCode(['features' => $features]);
        [$j, $device] = $this->loginWithCode($plain, ['platform' => 'chrome', 'wg_public_key' => null]);

        return [$code, $this->bearer($j['access_token']), $device];
    }

    public function test_threat_protection_settings_flow_into_proxy_tokens(): void
    {
        $this->liveServer();
        [$code, $auth] = $this->chromeLogin();

        $this->getJson('/api/v1/settings', $auth)->assertOk()
            ->assertJsonPath('threat_protection.available', true)
            ->assertJsonPath('threat_protection.enabled', ['malware']) // default
            ->assertJsonPath('double_vpn.available', true);

        $t = $this->postJson('/api/v1/proxy-tokens', ['server_id' => 'gb-lon-01'], $auth)->assertCreated();
        $this->assertSame(['malware'], $this->nodeVerify($t->json('token'), 'gb-lon-01')['tp']);

        $this->patchJson('/api/v1/settings', ['threat_protection' => ['malware', 'ads']], $auth)->assertOk()
            ->assertJsonPath('threat_protection.enabled', ['malware', 'ads']);
        $this->patchJson('/api/v1/settings', ['threat_protection' => ['porn']], $auth)->assertUnprocessable();
        $t = $this->postJson('/api/v1/proxy-tokens', ['server_id' => 'gb-lon-01'], $auth)->assertCreated();
        $this->assertSame(['malware', 'ads'], $this->nodeVerify($t->json('token'), 'gb-lon-01')['tp']);

        // Changing categories revokes live tokens so browsers re-authenticate with the new ones.
        $this->assertTrue(ProxyToken::whereNull('revoked_at')->count() === 1);
        $this->patchJson('/api/v1/settings', ['threat_protection' => ['malware', 'ads']], $auth)->assertOk();
        $this->assertTrue(ProxyToken::whereNull('revoked_at')->count() === 1, 'unchanged settings keep tokens');
        $this->postJson('/api/v1/proxy-tokens', ['server_id' => 'gb-lon-01', 'fresh' => true], $auth)->assertCreated();
        $this->assertSame(1, ProxyToken::whereNull('revoked_at')->count(), 'a fresh connection ends older tokens');

        // Off for everyone: empty list, no claim.
        $this->patchJson('/api/v1/settings', ['threat_protection' => []], $auth)->assertOk();
        $this->assertSame(0, ProxyToken::whereNull('revoked_at')->count());
        $t = $this->postJson('/api/v1/proxy-tokens', ['server_id' => 'gb-lon-01'], $auth)->assertCreated();
        $this->assertEmpty($this->nodeVerify($t->json('token'), 'gb-lon-01')['tp']);
    }

    public function test_codes_without_the_feature_get_no_threat_protection_or_double_vpn(): void
    {
        $this->liveServer();
        $this->liveServer('us-nyc-01', 'US', 'New York');
        DoubleVpnRoute::create(['entry_server_id' => Server::where('hostname', 'gb-lon-01')->value('id'),
            'exit_server_id' => Server::where('hostname', 'us-nyc-01')->value('id')]);
        [, $auth] = $this->chromeLogin([]); // explicitly no features

        $this->getJson('/api/v1/settings', $auth)->assertJsonPath('threat_protection.available', false)->assertJsonPath('threat_protection.enabled', []);
        $this->patchJson('/api/v1/settings', ['threat_protection' => ['malware']], $auth)->assertForbidden();
        $this->getJson('/api/v1/double-vpn-routes', $auth)->assertOk()->assertJsonPath('available', false)->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/proxy-tokens', ['route_id' => 'gb-lon-01~us-nyc-01'], $auth)->assertForbidden();
        $t = $this->postJson('/api/v1/proxy-tokens', ['server_id' => 'gb-lon-01'], $auth)->assertCreated();
        $this->assertSame([], $t->json('threat_protection'));
    }

    public function test_double_vpn_token_chains_entry_to_exit(): void
    {
        $entry = $this->liveServer();
        $exit = $this->liveServer('us-nyc-01', 'US', 'New York');
        $entry->forceFill(['ipv4' => '203.0.113.11'])->save();
        DoubleVpnRoute::create(['entry_server_id' => $entry->id, 'exit_server_id' => $exit->id]);
        [, $auth, $device] = $this->chromeLogin();

        $this->getJson('/api/v1/double-vpn-routes', $auth)->assertOk()
            ->assertJsonPath('data.0.id', 'gb-lon-01~us-nyc-01')->assertJsonPath('data.0.exit.city', 'New York');

        $r = $this->postJson('/api/v1/proxy-tokens', ['route_id' => 'gb-lon-01~us-nyc-01'], $auth)->assertCreated()
            ->assertJsonPath('proxy.host', 'gb-lon-01.vpn.ashlabtech.ng')->assertJsonPath('exit.id', 'us-nyc-01');
        $outer = $this->nodeVerify($r->json('token'), 'gb-lon-01');
        $this->assertSame('us-nyc-01.vpn.ashlabtech.ng', $outer['nx']['h']);
        $this->assertSame(443, $outer['nx']['p']);
        $this->assertFalse($outer['rl']);
        $inner = $this->nodeVerify($outer['nx']['t'], 'us-nyc-01');
        $this->assertTrue($inner['rl']);
        $this->assertSame($device->public_id, $inner['sub']);
        $this->assertNull($this->nodeVerify($outer['nx']['t'], 'gb-lon-01'), 'relay token is only for the exit');
        $this->assertSame(2, ProxyToken::where('device_id', $device->id)->count());

        // Only the exit trusts the entry as a relay source.
        $this->assertSame(['203.0.113.11'], app(DesiredState::class)->build($exit->fresh())['proxy']['relay_sources']);
        $this->assertSame([], app(DesiredState::class)->build($entry->fresh())['proxy']['relay_sources']);

        // Server/route validation.
        $this->postJson('/api/v1/proxy-tokens', ['route_id' => 'us-nyc-01~gb-lon-01'], $auth)->assertNotFound();
        $this->postJson('/api/v1/proxy-tokens', ['route_id' => 'x', 'server_id' => 'gb-lon-01'], $auth)->assertUnprocessable();
        $exit->forceFill(['status' => 'maintenance'])->save();
        $this->getJson('/api/v1/double-vpn-routes', $auth)->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/proxy-tokens', ['route_id' => 'gb-lon-01~us-nyc-01'], $auth)->assertNotFound();
    }

    public function test_dedicated_server_is_private_to_its_code_and_evicts_others(): void
    {
        $shared = $this->liveServer();
        $ded = $this->liveServer('de-fra-01', 'DE', 'Frankfurt');
        [$owner, $ownerAuth] = $this->chromeLogin();
        [, $otherAuth, $otherDevice] = $this->chromeLogin();
        $admin = AdminUser::create(['name' => 'A', 'email' => 'a@example.test', 'password' => 'correct horse battery']);

        // Someone is using it while it is still shared.
        $this->as()->postJson('/api/v1/proxy-tokens', ['server_id' => 'de-fra-01'], $otherAuth)->assertCreated();

        $svc = app(DedicatedIps::class);
        $svc->setDedicated($ded, true, $admin);
        $this->assertNotNull(ProxyToken::where('device_id', $otherDevice->id)->where('server_id', $ded->id)->value('revoked_at'));
        $svc->assign($ded->fresh(), $owner, $admin);

        $hosts = fn ($auth) => collect($this->as()->getJson('/api/v1/locations', $auth)->json('data'))
            ->flatMap(fn ($c) => collect($c['cities'])->flatMap(fn ($city) => collect($city['servers'])->pluck('id')))->all();
        $this->assertEqualsCanonicalizing(['gb-lon-01', 'de-fra-01'], $hosts($ownerAuth));
        $this->assertSame(['gb-lon-01'], $hosts($otherAuth));
        $this->as()->postJson('/api/v1/proxy-tokens', ['server_id' => 'de-fra-01'], $otherAuth)->assertNotFound();
        $this->as()->postJson('/api/v1/proxy-tokens', ['server_id' => 'de-fra-01'], $ownerAuth)->assertCreated();
        $this->as()->getJson('/api/v1/servers/recommended', $ownerAuth)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'gb-lon-01');
        $this->as()->getJson('/api/v1/me', $ownerAuth)->assertJsonPath('dedicated_servers.0.ip', '203.0.113.10');

        // Release + cool-down before someone else can have the IP.
        $svc->release($ded->fresh(), $admin);
        $this->assertTrue(ProxyToken::where('server_id', $ded->id)->whereNull('revoked_at')->doesntExist());
        [$next] = $this->makeCode();
        try {
            $svc->assign($ded->fresh(), $next, $admin);
            $this->fail('cool-down not enforced');
        } catch (\App\Exceptions\ConflictException) {
        }
        $svc->assign($ded->fresh(), $next, $admin, force: true);
        $this->assertSame($next->id, $ded->fresh()->dedicated_access_code_id);
        $this->assertSame([], app(DesiredState::class)->build($shared->fresh())['proxy']['relay_sources']);
    }

    public function test_blocklists_are_fetched_compiled_and_served_to_nodes(): void
    {
        $down = false;
        Http::fake(function ($req) use (&$down) {
            $url = $req->url();

            return match (true) {
                $down => Http::response('nope', 500),
                str_contains($url, 'tif.mini') => Http::response("# header\nevil.example\n*.phish.test\nbad\n10.0.0.1\nlocalhost.localdomain\n"),
                str_contains($url, 'light') => Http::response("ads.example\ntracker.example\n"),
                default => Http::response("0.0.0.0 hosts-ad.example\n127.0.0.1 localhost\n"),
            };
        });
        $server = $this->liveServer();
        $rev = $server->desired_revision;
        $bl = app(Blocklists::class);

        $r = $bl->refreshAll();
        $this->assertSame(['fetched' => 2, 'failed' => 0, 'changed' => true], $r); // StevenBlack is seeded disabled
        $compiled = $bl->compiled();
        $this->assertSame(2, $compiled['malware']['entries']);
        $this->assertSame(2, $compiled['ads']['entries']);
        $this->assertGreaterThan($rev, $server->fresh()->desired_revision);

        $state = app(DesiredState::class)->build($server->fresh());
        $this->assertEqualsCanonicalizing(['malware', 'ads'], array_column($state['proxy']['blocklists'], 'category'));

        // Unchanged content: no revision bump.
        $rev = $server->fresh()->desired_revision;
        $this->assertFalse($bl->refreshAll()['changed']);
        $this->assertSame($rev, $server->fresh()->desired_revision);

        // Allow-list removes a domain and its subdomains.
        [$saved, $bad] = $bl->setAllowlist("tracker.example\nnot a domain");
        $this->assertSame(['tracker.example'], $saved);
        $this->assertSame(['not', 'a', 'domain'], $bad);
        $this->assertTrue($bl->compile());
        $this->assertSame(1, $bl->compiled()['ads']['entries']);

        // Enabling the hosts-format list adds its domain.
        Blocklist::where('format', 'hosts')->update(['enabled' => true]);
        $bl->refreshAll();
        $this->assertSame(2, $bl->compiled()['ads']['entries']);

        // A failing source keeps its previous copy.
        $down = true;
        $r = $bl->refreshAll();
        $this->assertSame(3, $r['failed']);
        $this->assertSame(2, $bl->compiled()['malware']['entries']);
        $this->assertStringContainsString('HTTP 500', Blocklist::where('category', 'malware')->value('last_error'));

        // Nodes download the file by version over the agent API.
        [$token] = [\App\Http\Controllers\Admin\ServerController::newEnrollmentToken($server)];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_csr_export(openssl_csr_new(['commonName' => 'node'], $key, ['digest_alg' => 'sha256']), $csr);
        $cert = $this->postJson('/api/agent/v1/enroll', ['csr_pem' => $csr, 'wg_public_key' => self::wgKey(), 'agent_version' => '0.1.0'],
            $this->bearer($token))->assertOk()->json('certificate_pem');
        $h = ['X-SSL-Client-Verify' => 'SUCCESS', 'X-SSL-Client-Cert' => rawurlencode($cert), 'X-Ashlab-Proxy-Secret' => 'test-proxy-secret'];
        $v = $bl->compiled()['malware']['version'];
        $res = $this->get('/api/agent/v1/blocklists/malware?version='.$v, $h)->assertOk();
        $this->assertSame($v, hash('sha256', $res->streamedContent() ?: file_get_contents($res->baseResponse->getFile()->getPathname())));
        $this->get('/api/agent/v1/blocklists/malware?version='.str_repeat('0', 64), $h)->assertNotFound();
        $this->get('/api/agent/v1/blocklists/malware?version='.$v)->assertUnauthorized();
    }

    public function test_admin_manages_privacy_features_from_the_dashboard(): void
    {
        Http::fake(['*' => Http::response("evil.example\n")]);
        $a = AdminUser::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
        $a->assignRole('super_admin');
        $a->forceFill(['mfa_secret' => app(Google2FA::class)->generateSecretKey(32), 'mfa_confirmed_at' => now()])->save();
        $this->post('/admin/login', ['email' => $a->email, 'password' => 'correct horse battery']);
        $this->post('/admin/login/code', ['otp' => app(Google2FA::class)->getCurrentOtp($a->mfa_secret)])->assertRedirect('/admin');

        $entry = $this->liveServer();
        $exit = $this->liveServer('us-nyc-01', 'US', 'New York');

        $this->get('/admin/privacy')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Privacy/Index')->has('lists', 3)->has('routes', 0));
        $this->post('/admin/privacy/blocklists/refresh')->assertSessionHas('success');
        $this->post('/admin/privacy/blocklists', ['name' => 'Mine', 'category' => 'ads', 'source_url' => 'http://insecure.example/x', 'format' => 'domains'])
            ->assertSessionHasErrors('source_url');
        $this->post('/admin/privacy/routes', ['entry_server_id' => $entry->id, 'exit_server_id' => $exit->id])->assertSessionHas('success');
        $this->post('/admin/privacy/routes', ['entry_server_id' => $entry->id, 'exit_server_id' => $exit->id])->assertSessionHasErrors('exit_server_id');
        $this->post('/admin/privacy/routes', ['entry_server_id' => $entry->id, 'exit_server_id' => $entry->id])->assertSessionHasErrors('exit_server_id');
        $route = DoubleVpnRoute::first();
        $this->patch("/admin/privacy/routes/{$route->id}", ['active' => false])->assertSessionHas('success');
        $this->assertFalse($route->fresh()->active);

        // Dedicated IP from the server page.
        [$code] = $this->makeCode();
        $this->post("/admin/servers/{$exit->id}/dedicated/assign", ['access_code_id' => $code->id])->assertSessionHas('error');
        $this->post("/admin/servers/{$exit->id}/dedicated/mark", ['dedicated' => true])->assertSessionHas('success');
        $this->post("/admin/servers/{$exit->id}/dedicated/assign", ['access_code_id' => $code->id])->assertSessionHas('success');
        $this->post("/admin/servers/{$exit->id}/dedicated/mark", ['dedicated' => false])->assertSessionHas('error');
        $this->get("/admin/servers/{$exit->id}")->assertInertia(fn (Assert $p) => $p->where('dedicated.owner.id', $code->id));
        $this->getJson('/admin/codes-lookup?q=Test')->assertOk()->assertJsonPath('data.0.id', $code->id);

        // Features per code.
        $this->patch("/admin/codes/{$code->id}", ['features' => ['double_vpn']])->assertSessionHas('success');
        $this->assertSame(['double_vpn'], $code->fresh()->effectiveFeatures());
        $this->patch("/admin/codes/{$code->id}", ['features' => null])->assertSessionHas('success');
        $this->assertSame(['threat_protection', 'double_vpn'], $code->fresh()->effectiveFeatures());
        $this->get("/admin/codes/{$code->id}")->assertInertia(fn (Assert $p) => $p->where('features.custom', false)->has('dedicated_servers', 1));
    }
}
