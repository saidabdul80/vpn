<?php

namespace App\Services;

use App\Exceptions\ConflictException;
use App\Models\AccessCode;
use App\Models\AdminUser;
use App\Models\Connection;
use App\Models\DoubleVpnRoute;
use App\Models\ProxyToken;
use App\Models\Server;
use Illuminate\Support\Facades\DB;

/**
 * Dedicated IP: a server flagged "dedicated" serves one access code only. Its
 * static IP is the customer's dedicated address. Nobody else can see it, get a
 * token for it or keep a session on it.
 */
class DedicatedIps
{
    public function __construct(private Connections $connections, private ServerRevisions $revisions) {}

    /** Turn the dedicated flag on or off. Turning it on removes everyone from the server. */
    public function setDedicated(Server $server, bool $dedicated, AdminUser $by): void
    {
        if ($dedicated === $server->dedicated) {
            return;
        }
        if (! $dedicated && $server->dedicated_access_code_id) {
            throw new ConflictException('Release the server from its customer first.');
        }
        DB::transaction(function () use ($server, $dedicated) {
            $server->forceFill(['dedicated' => $dedicated])->save();
            if ($dedicated) {
                DoubleVpnRoute::where('entry_server_id', $server->id)->orWhere('exit_server_id', $server->id)->update(['active' => false]);
            }
        });
        if ($dedicated) {
            $this->evict($server);
        }
        Audit::log($by, $dedicated ? 'server.dedicated_on' : 'server.dedicated_off', $server);
    }

    public function assign(Server $server, AccessCode $code, AdminUser $by, bool $force = false): void
    {
        if (! $server->dedicated) {
            throw new ConflictException('Mark the server as dedicated first.');
        }
        if ($server->dedicated_access_code_id === $code->id) {
            return;
        }
        if ($server->dedicated_access_code_id) {
            throw new ConflictException('This server is assigned to another code. Release it first.');
        }
        if (in_array($code->status, ['revoked'], true)) {
            throw new ConflictException('That access code is revoked.');
        }
        $cooldown = (int) config('ashlab.dedicated_ip.cooldown_hours');
        if (! $force && $server->dedicated_released_at && $server->dedicated_released_at->gt(now()->subHours($cooldown))) {
            $until = $server->dedicated_released_at->copy()->addHours($cooldown);
            throw new ConflictException("This IP was released recently. It can be reassigned after {$until->toDayDateTimeString()} UTC (or force it).");
        }
        $server->forceFill(['dedicated_access_code_id' => $code->id, 'dedicated_assigned_at' => now(), 'dedicated_released_at' => null])->save();
        $this->evict($server);
        Audit::log($by, 'server.dedicated_assigned', $server, ['access_code_id' => $code->id, 'forced' => $force]);
    }

    public function release(Server $server, AdminUser $by): void
    {
        if (! $server->dedicated_access_code_id) {
            return;
        }
        $previous = $server->dedicated_access_code_id;
        $server->forceFill(['dedicated_access_code_id' => null, 'dedicated_released_at' => now()])->save();
        $this->evict($server);
        Audit::log($by, 'server.dedicated_released', $server, ['access_code_id' => $previous]);
    }

    /** Close tunnels and revoke proxy tokens on the server of everyone except its owner. */
    public function evict(Server $server): void
    {
        $owner = $server->dedicated ? $server->dedicated_access_code_id : null;
        $notOwner = fn ($q) => $owner ? $q->where('access_code_id', '!=', $owner) : $q;

        $deviceIds = Connection::where('server_id', $server->id)->where('status', 'active')
            ->whereHas('device', $notOwner)->pluck('device_id');
        if ($deviceIds->isNotEmpty()) {
            $this->connections->closeForDevices($deviceIds);
        }
        ProxyToken::where('server_id', $server->id)->whereNull('revoked_at')->where('expires_at', '>', now())
            ->whereIn('device_id', fn ($q) => $notOwner($q->select('id')->from('devices')))
            ->update(['revoked_at' => now()]);
        $this->revisions->bump($server);
    }
}
