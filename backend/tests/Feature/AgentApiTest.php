<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ServerController;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AgentApiTest extends TestCase
{
    private function csr(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $csr = openssl_csr_new(['commonName' => 'node'], $key, ['digest_alg' => 'sha256']);
        openssl_csr_export($csr, $pem);

        return [$pem, $key];
    }

    /** Enroll a fresh server; returns [server, certPem]. */
    private function enroll(string $host = 'gb-lon-01'): array
    {
        [$server, $token] = ServerController::createServer(['hostname' => $host, 'country_code' => 'GB', 'country_name' => 'UK', 'city' => 'London']);
        [$csr] = $this->csr();
        $r = $this->postJson('/api/agent/v1/enroll', ['csr_pem' => $csr, 'wg_public_key' => self::wgKey(), 'agent_version' => '0.1.0'],
            $this->bearer($token))->assertOk();
        $this->assertSame($host, $r->json('server_id'));
        $this->assertSame('10.8.0.1/16', $r->json('wireguard.address'));

        return [$server->fresh(), $r->json('certificate_pem'), $token];
    }

    private function agentHeaders(string $certPem, string $secret = 'test-proxy-secret', string $verify = 'SUCCESS'): array
    {
        return ['X-SSL-Client-Verify' => $verify, 'X-SSL-Client-Cert' => rawurlencode($certPem), 'X-Ashlab-Proxy-Secret' => $secret];
    }

    public function test_enrollment_issues_a_client_certificate_and_token_is_single_use(): void
    {
        [$server, $cert, $token] = $this->enroll();
        $this->assertSame('verifying', $server->status);
        $this->assertNotNull($server->wg_public_key);
        $info = openssl_x509_parse($cert);
        $this->assertSame('TLS Web Client Authentication', $info['extensions']['extendedKeyUsage'] ?? null);
        $this->assertSame(1, openssl_x509_verify($cert, file_get_contents(config('ashlab.agent.ca_cert'))));

        [$csr] = $this->csr();
        $this->postJson('/api/agent/v1/enroll', ['csr_pem' => $csr, 'wg_public_key' => self::wgKey()], $this->bearer($token))
            ->assertUnauthorized();
    }

    public function test_state_long_poll_returns_snapshot_or_204(): void
    {
        [$server, $cert] = $this->enroll();
        $h = $this->agentHeaders($cert);
        $snap = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('/api/agent/v1/state?since=0&wait=0', $h)->assertOk();
        $this->assertSame($server->desired_revision, $snap->json('revision'));
        $this->assertSame([], $snap->json('peers'));
        $this->assertCount(1, $snap->json('proxy.verify_keys'));

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->get('/api/agent/v1/state?since='.$snap->json('revision').'&wait=0', $h)->assertNoContent();
    }

    public function test_agent_auth_rejects_forged_or_unknown_credentials(): void
    {
        [, $cert] = $this->enroll();
        $cases = [
            'wrong proxy secret' => [$this->agentHeaders($cert, 'nope'), '127.0.0.1'],
            'not verified by nginx' => [$this->agentHeaders($cert, 'test-proxy-secret', 'FAILED:self signed'), '127.0.0.1'],
            'not from local proxy' => [$this->agentHeaders($cert), '198.51.100.7'],
        ];
        // A certificate signed by the same CA but never registered to a server.
        $dn = ['commonName' => 'rogue'];
        $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $rogue = openssl_csr_sign(openssl_csr_new($dn, $k), null, $k, 1);
        openssl_x509_export($rogue, $roguePem);
        $cases['unknown certificate'] = [$this->agentHeaders($roguePem), '127.0.0.1'];

        foreach ($cases as $name => [$headers, $ip]) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->getJson('/api/agent/v1/state?since=0&wait=0', $headers)->assertUnauthorized();
        }
    }

    public function test_heartbeat_updates_health_and_accounts_usage(): void
    {
        [$server, $cert] = $this->enroll();
        $server->forceFill(['status' => 'active', 'verified_at' => now(), 'last_heartbeat_at' => now()])->save();
        [, $plain] = $this->makeCode();
        [$j, $device] = $this->loginWithCode($plain);
        $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']))->assertCreated();

        $hb = fn (int $rx, int $tx) => [
            'agent_version' => '0.1.1', 'revision_applied' => $server->fresh()->desired_revision, 'cpu_percent' => 12.5,
            'memory_percent' => 40, 'load1' => 0.2, 'peers_total' => 1, 'peers_active' => 1, 'rx_bytes' => 0, 'tx_bytes' => 0,
            'peer_counters' => [['public_key' => $device->wg_public_key, 'rx_bytes' => $rx, 'tx_bytes' => $tx, 'last_handshake_unix' => time()]],
            'proxy_usage' => ['boot_id' => 'b1', 'counters' => []], 'services' => ['unbound' => 'active'],
        ];
        $h = $this->agentHeaders($cert);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson('/api/agent/v1/heartbeat', $hb(1000, 5000), $h)->assertNoContent();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson('/api/agent/v1/heartbeat', $hb(1500, 9000), $h)->assertNoContent();

        $s = $server->fresh();
        $this->assertSame('0.1.1', $s->agent_version);
        $this->assertSame(1, $s->peers_active);
        $usage = DB::table('usage_daily')->where('access_code_id', $device->access_code_id)->first();
        $this->assertSame(1500, (int) $usage->rx_bytes);
        $this->assertSame(9000, (int) $usage->tx_bytes);
        $this->assertSame(2, DB::table('server_metrics')->where('server_id', $s->id)->count());
    }

    public function test_certificate_renewal_rotates_the_pinned_fingerprint(): void
    {
        [$server, $cert] = $this->enroll();
        [$csr] = $this->csr();
        $new = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->postJson('/api/agent/v1/certificate/renew', ['csr_pem' => $csr], $this->agentHeaders($cert))->assertOk()->json('certificate_pem');
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('/api/agent/v1/state?since=0&wait=0', $this->agentHeaders($cert))->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('/api/agent/v1/state?since=0&wait=0', $this->agentHeaders($new))->assertOk();
    }
}
