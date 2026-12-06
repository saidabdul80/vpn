<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Services\Connections;
use App\Services\DesiredState;
use Tests\TestCase;

class ConnectionFlowTest extends TestCase
{
    public function test_connect_allocates_unique_addresses_and_updates_desired_state(): void
    {
        $server = $this->liveServer();
        $rev0 = $server->desired_revision;
        [, $plain] = $this->makeCode(['device_limit' => 3]);
        [$j1, $d1] = $this->loginWithCode($plain);
        [$j2, $d2] = $this->loginWithCode($plain);

        $c1 = $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j1['access_token']))->assertCreated();
        $this->app['auth']->forgetGuards();
        $c2 = $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j2['access_token']))->assertCreated();

        $this->assertSame('10.8.0.2/32', $c1->json('interface.address'));
        $this->assertSame('10.8.0.3/32', $c2->json('interface.address'));
        $this->assertSame($server->wg_public_key, $c1->json('peer.public_key'));
        $this->assertSame('gb-lon-01.vpn.ashlabtech.ng:51820', $c1->json('peer.endpoint'));
        $this->assertContains('::/0', $c1->json('peer.allowed_ips'));

        $state = app(DesiredState::class)->build($server->fresh());
        $this->assertGreaterThan($rev0, $state['revision']);
        $this->assertEqualsCanonicalizing([
            ['public_key' => $d1->wg_public_key, 'allowed_ips' => ['10.8.0.2/32']],
            ['public_key' => $d2->wg_public_key, 'allowed_ips' => ['10.8.0.3/32']],
        ], $state['peers']);
    }

    public function test_reconnecting_elsewhere_moves_the_peer(): void
    {
        $lon = $this->liveServer('gb-lon-01');
        $fra = $this->liveServer('de-fra-01', 'DE', 'Frankfurt');
        [, $plain] = $this->makeCode();
        [$j] = $this->loginWithCode($plain);
        $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']))->assertCreated();
        $this->postJson('/api/v1/connections', ['server_id' => 'de-fra-01'], $this->bearer($j['access_token']))->assertCreated();

        $this->assertSame([], app(DesiredState::class)->build($lon->fresh())['peers']);
        $this->assertCount(1, app(DesiredState::class)->build($fra->fresh())['peers']);
    }

    public function test_freed_addresses_are_reused(): void
    {
        $server = $this->liveServer();
        [, $plain] = $this->makeCode();
        [$j] = $this->loginWithCode($plain);
        $id = $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']))->json('connection_id');
        $this->deleteJson("/api/v1/connections/$id", [], $this->bearer($j['access_token']))->assertNoContent();
        $again = $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']));
        $this->assertSame('10.8.0.2/32', $again->json('interface.address'));
        $this->assertSame(1, Connection::where('server_id', $server->id)->where('status', 'active')->count());
    }

    public function test_revoked_code_disappears_from_node_state(): void
    {
        $server = $this->liveServer();
        [$code, $plain] = $this->makeCode();
        [$j] = $this->loginWithCode($plain);
        $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']))->assertCreated();
        $before = $server->fresh()->desired_revision;

        app(Connections::class)->deactivateCode($code, 'revoked');

        $state = app(DesiredState::class)->build($server->fresh());
        $this->assertSame([], $state['peers']);
        $this->assertGreaterThan($before, $state['revision']);
    }

    public function test_unavailable_servers_are_hidden_and_refused(): void
    {
        $server = $this->liveServer();
        $server->forceFill(['last_heartbeat_at' => now()->subMinutes(10)])->save(); // stale
        $this->liveServer('de-fra-01', 'DE', 'Frankfurt')->forceFill(['verified_at' => null])->save(); // unverified
        [, $plain] = $this->makeCode();
        [$j] = $this->loginWithCode($plain);

        $this->getJson('/api/v1/locations', $this->bearer($j['access_token']))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']))->assertNotFound();
    }

    public function test_locations_and_recommendations(): void
    {
        $this->liveServer('gb-lon-01');
        $busy = $this->liveServer('gb-lon-02');
        $busy->forceFill(['peers_active' => 400])->save();
        [, $plain] = $this->makeCode();
        [$j] = $this->loginWithCode($plain);

        $this->getJson('/api/v1/locations', $this->bearer($j['access_token']))
            ->assertOk()->assertJsonPath('data.0.code', 'GB')->assertJsonCount(2, 'data.0.cities.0.servers');
        $this->getJson('/api/v1/servers/recommended?country=gb', $this->bearer($j['access_token']))
            ->assertOk()->assertJsonPath('data.0.id', 'gb-lon-01')->assertJsonPath('data.1.load', 'high');
    }

    public function test_connection_of_another_code_cannot_be_closed(): void
    {
        $this->liveServer();
        [, $a] = $this->makeCode();
        [, $b] = $this->makeCode();
        [$ja] = $this->loginWithCode($a);
        [$jb] = $this->loginWithCode($b);
        $id = $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($ja['access_token']))->json('connection_id');
        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/v1/connections/$id", [], $this->bearer($jb['access_token']))->assertNotFound();
    }
}
