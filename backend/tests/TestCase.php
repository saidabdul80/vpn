<?php

namespace Tests;

use App\Http\Controllers\Admin\ServerController;
use App\Models\AccessCode;
use App\Models\Device;
use App\Models\Server;
use App\Services\AccessCodes;
use App\Services\AgentCertificates;
use App\Services\ProxyTokens;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected string $caDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->caDir = sys_get_temp_dir().'/ashlab-ca-'.uniqid();
        config([
            'ashlab.proxy.signing_key' => ProxyTokens::generateSecretHex(),
            'ashlab.agent.ca_cert' => $this->caDir.'/ca.pem',
            'ashlab.agent.ca_key' => $this->caDir.'/ca.key',
            'ashlab.agent.proxy_secret' => 'test-proxy-secret',
            'ashlab.agent.trusted_proxies' => ['127.0.0.1'],
            'cache.default' => 'array',
            'ashlab.verify.network_probes' => false,
        ]);
        app(AgentCertificates::class)->init();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->caDir);
        parent::tearDown();
    }

    /** @return array{0: AccessCode, 1: string} */
    protected function makeCode(array $attrs = []): array
    {
        return app(AccessCodes::class)->create(['label' => 'Test'] + $attrs);
    }

    protected static function wgKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    /** Log in with a code; returns [json, device]. */
    protected function loginWithCode(string $plain, array $extra = []): array
    {
        $r = $this->postJson('/api/v1/auth/code', $extra + [
            'code' => $plain, 'device_name' => 'Phone', 'platform' => 'android', 'wg_public_key' => self::wgKey(),
        ])->assertCreated();

        return [$r->json(), Device::where('public_id', $r->json('device.id'))->first()];
    }

    /** A live, verified server as if its agent were enrolled and heart-beating. */
    protected function liveServer(string $hostname = 'gb-lon-01', string $country = 'GB', string $city = 'London'): Server
    {
        [$server] = ServerController::createServer(['hostname' => $hostname, 'country_code' => $country,
            'country_name' => $country, 'city' => $city]);
        $server->forceFill([
            'status' => 'active', 'verified_at' => now(), 'wg_public_key' => self::wgKey(),
            'last_heartbeat_at' => now(), 'ipv4' => '203.0.113.10',
        ])->save();

        return $server->fresh();
    }

    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }
}
