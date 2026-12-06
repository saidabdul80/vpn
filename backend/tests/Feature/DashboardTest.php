<?php

namespace Tests\Feature;

use App\Jobs\RunProvisioning;
use App\Models\AccessCode;
use App\Models\AdminUser;
use App\Models\ProvisioningRun;
use App\Models\SecurityEvent;
use App\Models\Server;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    private function admin(string $role = 'super_admin', bool $mfa = true): AdminUser
    {
        $a = AdminUser::create(['name' => 'Ada', 'email' => "$role@example.test", 'password' => 'correct horse battery']);
        $a->assignRole($role);
        if ($mfa) {
            $a->forceFill(['mfa_secret' => app(Google2FA::class)->generateSecretKey(32), 'mfa_confirmed_at' => now()])->save();
        }

        return $a;
    }

    /** Sign in through the dashboard forms. */
    private function signIn(AdminUser $a): static
    {
        $this->post('/admin/login', ['email' => $a->email, 'password' => 'correct horse battery'])->assertRedirect('/admin/login/code');
        $this->post('/admin/login/code', ['otp' => app(Google2FA::class)->getCurrentOtp($a->mfa_secret)])->assertRedirect('/admin');

        return $this;
    }

    public function test_guests_are_sent_to_login_and_allowlist_hides_the_dashboard(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/Login'))
            ->assertHeader('X-Frame-Options', 'DENY');

        config(['ashlab.admin.ip_allowlist' => ['198.51.100.0/24']]);
        $this->get('/admin/login')->assertNotFound();
        $this->getJson('/api/admin/v1/overview')->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get('/admin/login')->assertOk();
    }

    public function test_password_then_totp_signs_in(): void
    {
        $a = $this->admin();
        // Wrong password
        $this->post('/admin/login', ['email' => $a->email, 'password' => 'nope'])->assertSessionHasErrors('email');
        // Password alone does not sign in
        $this->post('/admin/login', ['email' => $a->email, 'password' => 'correct horse battery'])->assertRedirect('/admin/login/code');
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->post('/admin/login/code', ['otp' => '000000'])->assertSessionHasErrors('otp');
        $otp = app(Google2FA::class)->getCurrentOtp($a->mfa_secret);
        $this->post('/admin/login/code', ['otp' => $otp])->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Overview')
            ->where('auth.email', $a->email)->has('stats')->has('bandwidth', 14));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.login', 'admin_user_id' => $a->id]);

        // The same TOTP code cannot be replayed for a second sign-in.
        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->post('/admin/login', ['email' => $a->email, 'password' => 'correct horse battery']);
        $this->post('/admin/login/code', ['otp' => $otp])->assertSessionHasErrors('otp');
    }

    public function test_admin_without_mfa_must_enrol_first(): void
    {
        $a = $this->admin('super_admin', false);
        $this->post('/admin/login', ['email' => $a->email, 'password' => 'correct horse battery'])->assertRedirect('/admin/mfa/setup');
        $page = $this->get('/admin/mfa/setup')->assertOk();
        $secret = $page->viewData('page')['props']['secret'];
        $this->assertSame($secret, $this->get('/admin/mfa/setup')->viewData('page')['props']['secret'], 'secret is stable across reloads');
        $this->get('/admin')->assertRedirect('/admin/login');

        $this->post('/admin/mfa/setup', ['otp' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect('/admin/login')->assertSessionHas('secret', fn ($s) => $s['type'] === 'recovery_codes' && count($s['items']) === 8);
        $this->assertTrue($a->fresh()->hasMfa());
    }

    public function test_session_has_an_absolute_lifetime(): void
    {
        $this->signIn($this->admin());
        $this->get('/admin')->assertOk();
        $this->travel(config('ashlab.admin.session_max_minutes') + 1)->minutes();
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_roles_limit_dashboard_sections(): void
    {
        $this->signIn($this->admin('support'));
        $this->get('/admin/codes')->assertOk();
        $this->get('/admin/servers')->assertForbidden();
        $this->get('/admin/audit')->assertForbidden();
    }

    public function test_provision_verify_enable_and_decommission_a_node_from_the_ui(): void
    {
        $this->signIn($this->admin());
        $r = $this->post('/admin/servers', ['hostname' => 'gb-lon-01', 'country_code' => 'GB', 'country_name' => 'United Kingdom',
            'city' => 'London', 'lat' => 51.5, 'lng' => -0.12, 'provider_region' => 'eu-west-2', 'provider_zone' => 'eu-west-2a',
            'bundle_id' => 'small_3_0', 'capacity_peers' => 500]);
        $server = Server::where('hostname', 'gb-lon-01')->firstOrFail();
        $r->assertRedirect("/admin/servers/{$server->id}")->assertSessionHas('secret', fn ($s) => $s['type'] === 'enrollment_token');
        $token = session('secret')['items'][0];

        $this->get("/admin/servers/{$server->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Servers/Show')
            ->where('server.status', 'provisioning')->where('server.provider_zone', 'eu-west-2a')
            ->where('checks.0.ok', false)
            ->where('manual_command', fn ($c) => str_contains($c, 'provision-node.sh gb-lon-01 eu-west-2 eu-west-2a')));

        // Cannot go live before the node has enrolled.
        $this->from("/admin/servers/{$server->id}")->post("/admin/servers/{$server->id}/verify")->assertSessionHas('error');

        // The node enrolls with the token and sends a heartbeat (what provision-node.sh + the agent do).
        $cert = $this->enrollAgent($token);
        $this->heartbeat($cert, $server->fresh()->desired_revision, ['ashlab-proxy' => 'failed', 'unbound' => 'active']);
        $this->from("/admin/servers/{$server->id}")->post("/admin/servers/{$server->id}/verify")
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'Node services running'));
        $this->heartbeat($cert, $server->fresh()->desired_revision, ['ashlab-proxy' => 'active', 'unbound' => 'active', 'nftables' => 'active']);

        $this->get("/admin/servers/{$server->id}")->assertInertia(fn (Assert $p) => $p->where('checks', fn ($c) => collect($c)->every(fn ($x) => $x['ok'])));
        $this->post("/admin/servers/{$server->id}/verify")->assertSessionHas('success');
        $this->assertSame('active', $server->fresh()->status);
        $this->assertNotNull($server->fresh()->verified_at);

        $this->post("/admin/servers/{$server->id}/maintenance")->assertSessionHas('success');
        // Enabling waits until the agent has applied the configuration change.
        $this->post("/admin/servers/{$server->id}/enable")->assertSessionHas('error');
        $this->heartbeat($cert, $server->fresh()->desired_revision, ['ashlab-proxy' => 'active', 'unbound' => 'active', 'nftables' => 'active']);
        $this->post("/admin/servers/{$server->id}/enable")->assertSessionHas('success');
        $this->assertSame('active', $server->fresh()->status);

        // Decommission needs disabling first and the name typed.
        $this->post("/admin/servers/{$server->id}/decommission", ['confirm' => 'gb-lon-01'])->assertSessionHas('error');
        $this->post("/admin/servers/{$server->id}/disable")->assertSessionHas('success');
        $this->post("/admin/servers/{$server->id}/decommission", ['confirm' => 'wrong'])->assertSessionHasErrors('confirm');
        $this->post("/admin/servers/{$server->id}/decommission", ['confirm' => 'gb-lon-01'])->assertSessionHas('success');
        $this->assertSame('decommissioned', $server->fresh()->status);
        $this->assertNull($server->fresh()->agent_cert_fingerprint);
        foreach (['server.created', 'server.verify', 'server.maintenance', 'server.enable', 'server.disable', 'server.decommission'] as $a) {
            $this->assertDatabaseHas('audit_logs', ['action' => $a, 'subject_id' => $server->id]);
        }
    }

    public function test_automatic_provisioner_runs_the_script_and_records_output(): void
    {
        $repo = sys_get_temp_dir().'/ashlab-repo-'.uniqid();
        File::makeDirectory($repo.'/infra/scripts', 0755, true);
        File::put($repo.'/infra/scripts/provision-node.sh', "#!/usr/bin/env bash\necho \"provisioning \$1 in \$2/\$3 bundle=\$ASHLAB_BUNDLE\"\n[[ \$ASHLAB_ENROLL_TOKEN == ashe_* ]] || exit 9\necho '==> Done: '\$1' (203.0.113.77). The control plane marks it active after verification passes.'\n");
        File::put($repo.'/infra/scripts/decommission-node.sh', "#!/usr/bin/env bash\n[[ \$ASHLAB_CONFIRM == \$1 ]] && echo destroyed \$1\n");
        chmod($repo.'/infra/scripts/provision-node.sh', 0755);
        chmod($repo.'/infra/scripts/decommission-node.sh', 0755);
        config(['ashlab.provisioner.mode' => 'automatic', 'ashlab.provisioner.repo_path' => $repo]);

        $this->signIn($this->admin());
        $this->post('/admin/servers', ['hostname' => 'de-fra-01', 'country_code' => 'DE', 'country_name' => 'Germany', 'city' => 'Frankfurt',
            'provider_region' => 'eu-central-1', 'provider_zone' => 'eu-central-1a', 'bundle_id' => 'micro_3_0']);
        $server = Server::where('hostname', 'de-fra-01')->firstOrFail();

        $this->post("/admin/servers/{$server->id}/provision")->assertSessionHas('success'); // runs synchronously in tests
        $run = ProvisioningRun::where('server_id', $server->id)->firstOrFail();
        $this->assertSame('succeeded', $run->status, (string) $run->output);
        $this->assertStringContainsString('provisioning de-fra-01 in eu-central-1/eu-central-1a bundle=micro_3_0', $run->output);
        $this->assertSame('203.0.113.77', $server->fresh()->ipv4);
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.provision_succeeded']);

        // Disable + decommission queues terraform destroy.
        Queue::fake();
        $this->post("/admin/servers/{$server->id}/disable");
        $this->post("/admin/servers/{$server->id}/decommission", ['confirm' => 'de-fra-01'])->assertSessionHas('success');
        Queue::assertPushed(RunProvisioning::class);
        $this->assertDatabaseHas('provisioning_runs', ['server_id' => $server->id, 'kind' => 'destroy', 'status' => 'queued']);
        File::deleteDirectory($repo);
    }

    public function test_manual_mode_refuses_automatic_provisioning(): void
    {
        $this->signIn($this->admin());
        $s = $this->liveServer();
        $s->forceFill(['status' => 'provisioning', 'provider_region' => 'eu-west-2', 'provider_zone' => 'eu-west-2a'])->save();
        $this->from("/admin/servers/{$s->id}")->post("/admin/servers/{$s->id}/provision")
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'Automatic provisioning is off'));
    }

    public function test_access_code_management(): void
    {
        $this->signIn($this->admin());
        $this->post('/admin/codes', ['label' => 'Beta', 'count' => 3, 'device_limit' => 2, 'expires_at' => now()->addMonth()->toIso8601String()])
            ->assertRedirect('/admin/codes')->assertSessionHas('secret', fn ($s) => $s['type'] === 'access_codes' && count($s['items']) === 3);
        $plain = session('secret')['items'][0]['code'];
        $code = AccessCode::where('label', 'Beta #1')->firstOrFail();
        $this->assertSame(2, $code->device_limit);

        $this->get('/admin/codes?search=beta')->assertInertia(fn (Assert $p) => $p->component('AccessCodes/Index')->has('codes.data', 3)
            ->missing('codes.data.0.code_hash'));
        $this->get('/admin/codes?search='.substr($plain, -4))->assertInertia(fn (Assert $p) => $p->has('codes.data', 1));

        // A device signs in, then the admin signs it out.
        [, $device] = $this->loginWithCode($plain);
        $this->get("/admin/codes/{$code->id}")->assertInertia(fn (Assert $p) => $p->component('AccessCodes/Show')->has('devices', 1));
        $this->delete("/admin/codes/{$code->id}/devices/{$device->public_id}")->assertSessionHas('success');
        $this->assertSame('revoked', $device->fresh()->status);

        $this->patch("/admin/codes/{$code->id}", ['device_limit' => 5, 'label' => 'Beta lead'])->assertSessionHas('success');
        $this->post("/admin/codes/{$code->id}/suspend")->assertSessionHas('success');
        $this->assertSame('suspended', $code->fresh()->status);
        $this->post("/admin/codes/{$code->id}/unsuspend");
        $this->post("/admin/codes/{$code->id}/regenerate")->assertSessionHas('secret', fn ($s) => $s['items'][0]['code'] !== $plain);
        $this->post("/admin/codes/{$code->id}/revoke");
        $this->from("/admin/codes/{$code->id}")->post("/admin/codes/{$code->id}/suspend")->assertSessionHas('error', 'Code is revoked.');
    }

    public function test_devices_audit_and_security_pages(): void
    {
        $this->signIn($this->admin());
        [, $plain] = $this->makeCode();
        [, $device] = $this->loginWithCode($plain);
        $this->get('/admin/devices')->assertInertia(fn (Assert $p) => $p->component('Devices/Index')->has('devices.data', 1)
            ->where('devices.data.0.public_id', $device->public_id)->missing('devices.data.0.wg_public_key'));
        $this->delete("/admin/devices/{$device->public_id}")->assertSessionHas('success');

        $this->get('/admin/audit?action=device.')->assertInertia(fn (Assert $p) => $p->component('Audit/Index')
            ->where('logs.data.0.action', 'device.revoked'));

        $e = SecurityEvent::create(['type' => 'refresh_token_reuse', 'severity' => 'high', 'details' => ['family' => 'x']]);
        $this->get('/admin/security')->assertInertia(fn (Assert $p) => $p->component('Security/Index')->has('events.data', 1));
        $this->post("/admin/security/{$e->id}/resolve")->assertSessionHas('success');
        $this->assertNotNull($e->fresh()->resolved_at);
        $this->get('/admin/security')->assertInertia(fn (Assert $p) => $p->has('events.data', 0));
    }

    public function test_every_page_renders(): void
    {
        $this->signIn($this->admin());
        $s = $this->liveServer();
        [$code] = $this->makeCode();
        foreach (['/admin' => 'Overview', '/admin/servers' => 'Servers/Index', '/admin/servers/create' => 'Servers/Create',
            "/admin/servers/{$s->id}" => 'Servers/Show', '/admin/codes' => 'AccessCodes/Index', "/admin/codes/{$code->id}" => 'AccessCodes/Show',
            '/admin/devices' => 'Devices/Index', '/admin/audit' => 'Audit/Index', '/admin/security' => 'Security/Index'] as $url => $component) {
            $this->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->component($component));
        }
    }

    private function enrollAgent(string $token): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_csr_export(openssl_csr_new(['commonName' => 'node'], $key, ['digest_alg' => 'sha256']), $csr);

        return $this->postJson('/api/agent/v1/enroll', ['csr_pem' => $csr, 'wg_public_key' => self::wgKey(), 'agent_version' => '0.1.0'],
            $this->bearer($token))->assertOk()->json('certificate_pem');
    }

    private function heartbeat(string $cert, int $revision, array $services): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson('/api/agent/v1/heartbeat', [
            'agent_version' => '0.1.0', 'revision_applied' => $revision, 'cpu_percent' => 3, 'memory_percent' => 20, 'load1' => 0.1,
            'peers_total' => 0, 'peers_active' => 0, 'rx_bytes' => 0, 'tx_bytes' => 0, 'peer_counters' => [], 'services' => $services,
        ], ['X-SSL-Client-Verify' => 'SUCCESS', 'X-SSL-Client-Cert' => rawurlencode($cert), 'X-Ashlab-Proxy-Secret' => 'test-proxy-secret'])
            ->assertNoContent();
    }
}
