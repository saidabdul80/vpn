<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Device;
use App\Models\DoubleVpnRoute;
use App\Models\ProxyToken;
use App\Models\Server;

/** Builds the full desired-state snapshot for a node (docs/agent-protocol.md). */
class DesiredState
{
    public function __construct(private ProxyTokens $proxyTokens, private Blocklists $blocklists) {}

    public function build(Server $server): array
    {
        $peers = Connection::query()
            ->join('devices', 'devices.id', '=', 'connections.device_id')
            ->join('access_codes', 'access_codes.id', '=', 'devices.access_code_id')
            ->where('connections.server_id', $server->id)
            ->where('connections.status', 'active')
            ->where('connections.protocol', 'wireguard')
            ->where('devices.status', 'active')
            ->whereNotNull('devices.wg_public_key')
            ->where('access_codes.status', 'active')
            ->where(fn ($q) => $q->whereNull('access_codes.expires_at')->orWhere('access_codes.expires_at', '>', now()))
            ->orderBy('connections.id')
            ->get(['devices.wg_public_key', 'connections.tunnel_ipv4'])
            ->map(fn ($r) => ['public_key' => $r->wg_public_key, 'allowed_ips' => [$r->tunnel_ipv4.'/32']])
            ->values()->all();

        $tokenWindow = now()->subMinutes((int) config('ashlab.proxy.token_ttl_minutes', 60) + 5);

        $revokedJtis = ProxyToken::where('server_id', $server->id)
            ->whereNotNull('revoked_at')->where('expires_at', '>', now())
            ->pluck('jti')->all();

        // Devices revoked recently, or whose access code is no longer usable: reject all their tokens.
        $revokedSubjects = Device::query()
            ->join('access_codes', 'access_codes.id', '=', 'devices.access_code_id')
            ->where(function ($q) use ($tokenWindow) {
                $q->where(fn ($q) => $q->where('devices.status', 'revoked')->where('devices.revoked_at', '>', $tokenWindow))
                    ->orWhere(fn ($q) => $q->where('access_codes.status', '!=', 'active')->where('access_codes.updated_at', '>', $tokenWindow))
                    ->orWhere(fn ($q) => $q->whereNotNull('access_codes.expires_at')
                        ->whereBetween('access_codes.expires_at', [$tokenWindow, now()]));
            })
            ->whereIn('devices.id', ProxyToken::where('server_id', $server->id)->where('expires_at', '>', now())->select('device_id'))
            ->pluck('devices.public_id')
            ->map(fn ($sub) => ['sub' => $sub, 'before' => now()->addMinutes((int) config('ashlab.proxy.token_ttl_minutes', 60) + 5)->getTimestamp()])
            ->values()->all();

        return [
            'revision' => (int) $server->desired_revision,
            'peers' => $peers,
            'proxy' => [
                'enabled' => (bool) $server->proxy_enabled && in_array($server->status, ['active', 'verifying', 'degraded'], true),
                'verify_keys' => $this->proxyTokens->verifyKeys(),
                'revoked_jtis' => $revokedJtis,
                'revoked_subjects' => $revokedSubjects,
                'max_conns_per_token' => (int) config('ashlab.proxy.max_conns_per_token', 256),
                'blocklists' => $this->blocklists->forNodes(),
                // Double VPN: entry nodes allowed to relay through this node.
                'relay_sources' => DoubleVpnRoute::where('exit_server_id', $server->id)->where('active', true)
                    ->join('servers', 'servers.id', '=', 'double_vpn_routes.entry_server_id')
                    ->whereNotNull('servers.ipv4')->distinct()->pluck('servers.ipv4')->values()->all(),
            ],
        ];
    }
}
