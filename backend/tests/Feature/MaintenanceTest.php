<?php

namespace Tests\Feature;

use App\Services\DesiredState;
use Tests\TestCase;

class MaintenanceTest extends TestCase
{
    public function test_expired_codes_are_disconnected_and_stale_servers_degraded(): void
    {
        $server = $this->liveServer();
        [$code, $plain] = $this->makeCode(['expires_at' => now()->addMinutes(5)]);
        [$j] = $this->loginWithCode($plain);
        $this->postJson('/api/v1/connections', ['server_id' => 'gb-lon-01'], $this->bearer($j['access_token']))->assertCreated();

        $this->travel(6)->minutes();
        $this->artisan('ashlab:maintain')->assertSuccessful();

        $this->assertSame('expired', $code->fresh()->status);
        $this->assertSame([], app(DesiredState::class)->build($server->fresh())['peers']);
        $this->assertSame('degraded', $server->fresh()->status); // no heartbeat for 6 minutes
    }
}
