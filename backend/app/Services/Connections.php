<?php

namespace App\Services;

use App\Models\AccessCode;
use App\Models\Connection;
use App\Models\Device;
use App\Models\ProxyToken;
use App\Models\RefreshToken;
use App\Models\Server;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Opens/closes tunnel connections and applies revocations; keeps node state in sync. */
class Connections
{
    public function __construct(private TunnelAddresses $addresses, private ServerRevisions $revisions) {}

    /** One active connection per device: connecting elsewhere closes the previous one. */
    public function open(Device $device, Server $server, string $protocol = 'wireguard'): Connection
    {
        $affected = [$server->id];
        $conn = null;
        for ($attempt = 0; $attempt < 5 && $conn === null; $attempt++) {
            try {
                $conn = DB::transaction(function () use ($device, $server, $protocol, &$affected) {
                    foreach ($device->connections()->where('status', 'active')->lockForUpdate()->get() as $old) {
                        $affected[] = $old->server_id;
                        $this->markClosed($old);
                    }
                    $ip = $this->addresses->allocate($server);

                    return Connection::create([
                        'device_id' => $device->id, 'server_id' => $server->id, 'protocol' => $protocol,
                        'tunnel_ipv4' => $ip, 'status' => 'active',
                        'active_ip_key' => TunnelAddresses::activeKey($server->id, $ip),
                    ]);
                });
            } catch (UniqueConstraintViolationException) {
                // Another request took the same address; retry with a fresh allocation.
            }
        }
        if ($conn === null) {
            throw new \RuntimeException('Could not allocate a tunnel address; try again.');
        }
        $this->revisions->bumpMany($affected);

        return $conn;
    }

    public function close(Connection $conn): void
    {
        if ($conn->status !== 'active') {
            return;
        }
        $this->markClosed($conn);
        $this->revisions->bump($conn->server_id);
    }

    public function closeForDevices(iterable $deviceIds): void
    {
        $conns = Connection::whereIn('device_id', collect($deviceIds))->where('status', 'active')->get();
        foreach ($conns as $c) {
            $this->markClosed($c);
        }
        $this->revisions->bumpMany($conns->pluck('server_id'));
    }

    public function revokeDevice(Device $device): void
    {
        $device->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
        $device->accessCode->tokens()->where('name', self::tokenName($device))->delete();
        RefreshToken::where('device_id', $device->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $servers = ProxyToken::where('device_id', $device->id)->where('expires_at', '>', now())->pluck('server_id');
        ProxyToken::where('device_id', $device->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->closeForDevices([$device->id]);
        $this->revisions->bumpMany($servers);
    }

    /** Suspend, revoke or expire a code: end every session and remove every peer. */
    public function deactivateCode(AccessCode $code, string $status): void
    {
        $code->forceFill(['status' => $status, 'revoked_at' => $status === 'revoked' ? now() : $code->revoked_at])->save();
        $code->tokens()->delete();
        RefreshToken::where('access_code_id', $code->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $deviceIds = $code->devices()->pluck('id');
        $servers = ProxyToken::whereIn('device_id', $deviceIds)->where('expires_at', '>', now())->pluck('server_id');
        ProxyToken::whereIn('device_id', $deviceIds)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->closeForDevices($deviceIds);
        $this->revisions->bumpMany($servers);
    }

    /** Sanctum tokens belong to the access code; each is named after its device. */
    public static function tokenName(Device $device): string
    {
        return 'device:'.$device->id;
    }

    private function markClosed(Connection $c): void
    {
        $c->forceFill(['status' => 'closed', 'closed_at' => now(), 'active_ip_key' => null])->save();
    }
}
