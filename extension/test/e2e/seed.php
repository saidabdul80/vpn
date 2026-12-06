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
[$code, $plain] = app(AccessCodes::class)->create(['label' => 'E2E', 'device_limit' => 2]);

// Phase 7: a Double VPN exit and a dedicated server for this code (UI checks only; no gateways run for them).
$live = fn ($srv) => $srv->forceFill(['status' => 'active', 'verified_at' => now(), 'wg_public_key' => base64_encode(random_bytes(32)),
    'last_heartbeat_at' => now()->addHour(), 'ipv4' => '198.51.100.'.random_int(2, 250), 'proxy_enabled' => true, 'proxy_port' => 8443])->save();
[$ny] = ServerController::createServer(['hostname' => 'us-nyc-01', 'country_code' => 'US', 'country_name' => 'United States', 'city' => 'New York']);
$live($ny);
$ny->forceFill(['peers_active' => 400])->save(); // busier than London, so "fastest" stays London
\App\Models\DoubleVpnRoute::create(['entry_server_id' => $s->id, 'exit_server_id' => $ny->id]);
[$par] = ServerController::createServer(['hostname' => 'fr-par-01', 'country_code' => 'FR', 'country_name' => 'France', 'city' => 'Paris']);
$live($par);
$par->forceFill(['dedicated' => true, 'dedicated_access_code_id' => $code->id, 'dedicated_assigned_at' => now()])->save();
file_put_contents(getenv('E2E_OUT').'/code.txt', $plain);
echo "seeded\n";
