<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Server;
use App\Services\Connections;
use App\Services\ProxyTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConnectionController extends Controller
{
    public function __construct(private Connections $connections, private ProxyTokens $proxyTokens) {}

    /** Open a WireGuard connection; returns the client tunnel configuration. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['server_id' => ['required', 'string', 'max:32']]);
        $device = $request->attributes->get('device');
        if (! $device->wg_public_key) {
            return response()->json(['message' => 'Register this device\'s WireGuard public key first (PATCH /devices/current).'], 422);
        }
        $server = Server::available()->where('hostname', $data['server_id'])->first();
        if (! $server) {
            return response()->json(['message' => 'Server unavailable.'], 404);
        }
        if ($server->loadRatio() >= 1.0) {
            return response()->json(['message' => 'Server is full. Choose another location.'], 409);
        }
        $conn = $this->connections->open($device, $server);

        return response()->json($this->config($conn, $server), 201);
    }

    public function current(Request $request): JsonResponse
    {
        $conn = $request->attributes->get('device')->connections()->where('status', 'active')->with('server')->latest('id')->first();

        return response()->json(['data' => $conn ? $this->config($conn, $conn->server) : null]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $conn = Connection::where('id', $id)->where('device_id', $request->attributes->get('device')->id)->firstOrFail();
        $this->connections->close($conn);

        return response()->json(null, 204);
    }

    /** Short-lived token for the browser proxy on one server (Chrome extension). */
    public function proxyToken(Request $request): JsonResponse
    {
        $data = $request->validate(['server_id' => ['required', 'string', 'max:32']]);
        $server = Server::available()->where('proxy_enabled', true)->where('hostname', $data['server_id'])->first();
        if (! $server) {
            return response()->json(['message' => 'Server unavailable.'], 404);
        }
        $t = $this->proxyTokens->issue($request->attributes->get('device'), $server);

        return response()->json([
            'token' => $t['token'], 'expires_at' => $t['expires_at']->format(DATE_ATOM),
            'proxy' => ['scheme' => 'https', 'host' => $server->fqdn(), 'port' => $server->proxy_port],
            'note' => 'Protects browser traffic only.',
        ], 201);
    }

    private function config(Connection $c, Server $s): array
    {
        return [
            'connection_id' => $c->id,
            'server' => ['id' => $s->hostname, 'hostname' => $s->fqdn(), 'country' => $s->city?->country_code, 'city' => $s->city?->name],
            'interface' => [
                'address' => $c->tunnel_ipv4.'/32',
                'dns' => [config('ashlab.wireguard.dns')],
                'mtu' => (int) config('ashlab.wireguard.mtu'),
            ],
            'peer' => [
                'public_key' => $s->wg_public_key,
                'endpoint' => $s->fqdn().':'.$s->wg_port,
                'endpoint_ip' => $s->ipv4 ? $s->ipv4.':'.$s->wg_port : null,
                // ::/0 is routed into the tunnel and dropped by the node, which prevents IPv6 leaks.
                'allowed_ips' => ['0.0.0.0/0', '::/0'],
                'persistent_keepalive' => 25,
            ],
        ];
    }
}
