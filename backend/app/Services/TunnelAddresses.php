<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Server;
use RuntimeException;

/** Allocates per-server tunnel addresses (/32 inside the server's WireGuard subnet). */
class TunnelAddresses
{
    public function allocate(Server $server): string
    {
        [$gateway, $prefix] = explode('/', $server->wg_address);
        $prefix = (int) $prefix;
        $gw = ip2long($gateway);
        if ($gw === false || $prefix < 16 || $prefix > 30) {
            throw new RuntimeException("Invalid wg_address for server {$server->hostname}");
        }
        $mask = $prefix === 0 ? 0 : (~0 << (32 - $prefix)) & 0xFFFFFFFF;
        $network = $gw & $mask;
        $broadcast = $network | (~$mask & 0xFFFFFFFF);

        $used = Connection::where('server_id', $server->id)->where('status', 'active')
            ->pluck('tunnel_ipv4')->map(fn ($ip) => ip2long($ip))->flip();

        for ($ip = $network + 1; $ip < $broadcast; $ip++) {
            if ($ip === $gw || isset($used[$ip])) {
                continue;
            }

            return long2ip($ip);
        }

        throw new RuntimeException("No free tunnel addresses on {$server->hostname}");
    }

    public static function activeKey(int $serverId, string $ip): string
    {
        return $serverId.':'.$ip;
    }
}
