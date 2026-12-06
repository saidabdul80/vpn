<?php

namespace Tests\Feature;

use App\Services\DesiredState;
use App\Services\ProxyTokens;
use Tests\TestCase;

class ProxyTokenTest extends TestCase
{
    public function test_issued_token_is_accepted_by_the_node_verifier(): void
    {
        $server = $this->liveServer();
        [, $plain] = $this->makeCode();
        [$j, $device] = $this->loginWithCode($plain, ['platform' => 'chrome', 'wg_public_key' => null]);

        $r = $this->postJson('/api/v1/proxy-tokens', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']))
            ->assertCreated()->assertJsonPath('proxy.host', 'gb-lon-01.vpn.ashlabtech.ng')->assertJsonPath('proxy.port', 8443);

        $bin = base_path('../node/bin/ashlab-labcp');
        if (! is_executable($bin)) {
            $this->markTestSkipped('Build node binaries (make -C node build) to run the cross-language check.');
        }
        $pub = app(ProxyTokens::class)->verifyKeys()[0];
        exec(escapeshellarg($bin).' verify --pub '.escapeshellarg($pub).' --aud gb-lon-01 '.escapeshellarg($r->json('token')).' 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
        $claims = json_decode($out[0], true);
        $this->assertSame($device->public_id, $claims['sub']);
        $this->assertSame('gb-lon-01', $claims['aud']);
        $this->assertLessThanOrEqual(3600, $claims['exp'] - $claims['iat']);

        exec(escapeshellarg($bin).' verify --pub '.escapeshellarg($pub).' --aud de-fra-01 '.escapeshellarg($r->json('token')).' 2>&1', $o2, $rc2);
        $this->assertNotSame(0, $rc2, 'token must not be valid for another server');
    }

    public function test_revoked_device_is_listed_for_the_node(): void
    {
        $server = $this->liveServer();
        [, $plain] = $this->makeCode();
        [$j, $device] = $this->loginWithCode($plain, ['platform' => 'chrome', 'wg_public_key' => null]);
        $this->postJson('/api/v1/proxy-tokens', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']))->assertCreated();
        $rev = $server->fresh()->desired_revision;

        $this->postJson('/api/v1/auth/logout', [], $this->bearer($j['access_token']))->assertNoContent();

        $state = app(DesiredState::class)->build($server->fresh());
        $this->assertGreaterThan($rev, $state['revision']);
        $this->assertContains($device->public_id, array_column($state['proxy']['revoked_subjects'], 'sub'));
        $this->assertNotEmpty($state['proxy']['revoked_jtis']);
    }
}
