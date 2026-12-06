<?php
// Seed the TEST database for the extension e2e test. Prints the access code.
use App\Http\Controllers\Admin\ServerController;
use App\Services\AccessCodes;

[$s] = ServerController::createServer(['hostname' => 'gb-lon-01', 'country_code' => 'GB', 'country_name' => 'United Kingdom', 'city' => 'London', 'lat' => 51.5, 'lng' => -0.12]);
// Live for the whole test run (heartbeat in the future keeps it "available").
$s->forceFill(['status' => 'active', 'verified_at' => now(), 'wg_public_key' => base64_encode(random_bytes(32)),
    'last_heartbeat_at' => now()->addHour(), 'ipv4' => '127.0.0.1', 'proxy_enabled' => true, 'proxy_port' => 8443])->save();
[$s2] = ServerController::createServer(['hostname' => 'de-fra-01', 'country_code' => 'DE', 'country_name' => 'Germany', 'city' => 'Frankfurt']);
$s2->forceFill(['status' => 'active', 'verified_at' => now(), 'wg_public_key' => base64_encode(random_bytes(32)),
    'last_heartbeat_at' => now()->addHour(), 'proxy_enabled' => false])->save(); // WireGuard-only: must not be offered
[, $plain] = app(AccessCodes::class)->create(['label' => 'E2E', 'device_limit' => 2]);
file_put_contents(getenv('E2E_OUT').'/code.txt', $plain);
echo "seeded\n";
