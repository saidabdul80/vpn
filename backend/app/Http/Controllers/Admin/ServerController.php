<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Connection;
use App\Models\Country;
use App\Models\Server;
use App\Models\ServerEnrollmentToken;
use App\Services\Audit;
use App\Services\ServerRevisions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ServerController extends Controller
{
    public function __construct(private ServerRevisions $revisions) {}

    public function index(): JsonResponse
    {
        $servers = Server::with('city')->orderBy('hostname')->get()->map(fn (Server $s) => $this->json($s));

        return response()->json(['data' => $servers]);
    }

    public function show(Server $server): JsonResponse
    {
        return response()->json($this->json($server->load('city')));
    }

    /** Register a server record; Terraform/Ansible create the machine and enroll it with the token. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'hostname' => ['required', 'regex:/^[a-z]{2}-[a-z]{3}-[0-9]{2}$/', 'unique:servers,hostname'],
            'country_code' => ['required', 'string', 'size:2'],
            'country_name' => ['required', 'string', 'max:64'],
            'city' => ['required', 'string', 'max:64'],
            'lat' => ['nullable', 'numeric'],
            'lng' => ['nullable', 'numeric'],
            'provider_region' => ['nullable', 'string', 'max:32'],
            'ipv4' => ['nullable', 'ipv4'],
            'capacity_peers' => ['nullable', 'integer', 'min:1', 'max:60000'],
        ]);
        [$server, $token] = self::createServer($data);
        Audit::log($request->user(), 'server.created', $server);

        return response()->json(['server' => $this->json($server), 'enrollment_token' => $token,
            'note' => 'One-time enrollment token, valid for '.config('ashlab.agent.enroll_token_ttl_minutes').' minutes.'], 201);
    }

    public function enrollmentToken(Request $request, Server $server): JsonResponse
    {
        abort_if($server->status === 'decommissioned', 409, 'Server is decommissioned.');
        Audit::log($request->user(), 'server.enrollment_token', $server);

        return response()->json(['enrollment_token' => self::newEnrollmentToken($server)], 201);
    }

    public function action(Request $request, Server $server, string $action): JsonResponse
    {
        $map = ['verify' => 'active', 'enable' => 'active', 'maintenance' => 'maintenance', 'disable' => 'disabled', 'decommission' => 'decommissioned'];
        abort_unless(isset($map[$action]), 404);
        abort_if($server->status === 'decommissioned', 409, 'Server is decommissioned.');

        if (in_array($action, ['verify', 'enable'], true)) {
            $fresh = $server->last_heartbeat_at && $server->last_heartbeat_at->gt(now()->subSeconds(config('ashlab.agent.heartbeat_stale_seconds')));
            if (! $server->wg_public_key || ! $fresh || $server->applied_revision < $server->desired_revision) {
                return response()->json(['message' => 'Server must be enrolled, sending heartbeats and up to date before it can go live.'], 409);
            }
        }
        DB::transaction(function () use ($server, $action, $map) {
            $server->forceFill(['status' => $map[$action]] + ($action === 'verify' ? ['verified_at' => now()] : []))->save();
            if (in_array($action, ['disable', 'decommission', 'maintenance'], true)) {
                // Move clients off: closing connections removes peers; apps reconnect elsewhere.
                Connection::where('server_id', $server->id)->where('status', 'active')
                    ->update(['status' => 'closed', 'closed_at' => now(), 'active_ip_key' => null]);
            }
            if ($action === 'decommission') {
                $server->forceFill(['agent_cert_fingerprint' => null])->save();
            }
        });
        $this->revisions->bump($server);
        Audit::log($request->user(), 'server.'.$action, $server);

        return response()->json($this->json($server->fresh('city')));
    }

    public function metrics(Request $request, Server $server): JsonResponse
    {
        $hours = min(48, max(1, (int) $request->query('hours', 6)));

        return response()->json(['data' => DB::table('server_metrics')->where('server_id', $server->id)
            ->where('recorded_at', '>=', now()->subHours($hours))->orderBy('recorded_at')
            ->get(['recorded_at', 'cpu_percent', 'memory_percent', 'load1', 'peers_total', 'peers_active', 'rx_bytes', 'tx_bytes'])]);
    }

    /** @return array{0: Server, 1: string} */
    public static function createServer(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $country = Country::firstOrCreate(['code' => strtoupper($data['country_code'])], ['name' => $data['country_name']]);
            $city = City::firstOrCreate(['country_code' => $country->code, 'name' => $data['city']],
                ['lat' => $data['lat'] ?? null, 'lng' => $data['lng'] ?? null]);
            $server = Server::create([
                'hostname' => $data['hostname'], 'city_id' => $city->id, 'provider' => 'lightsail',
                'provider_region' => $data['provider_region'] ?? null, 'ipv4' => $data['ipv4'] ?? null,
                'capacity_peers' => $data['capacity_peers'] ?? 500, 'status' => 'provisioning',
            ]);

            return [$server, self::newEnrollmentToken($server)];
        });
    }

    public static function newEnrollmentToken(Server $server): string
    {
        ServerEnrollmentToken::where('server_id', $server->id)->whereNull('used_at')->delete();
        $plain = 'ashe_'.Str::random(48);
        ServerEnrollmentToken::create(['server_id' => $server->id, 'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addMinutes((int) config('ashlab.agent.enroll_token_ttl_minutes'))]);

        return $plain;
    }

    private function json(Server $s): array
    {
        return [
            'id' => $s->id, 'hostname' => $s->hostname, 'fqdn' => $s->fqdn(), 'status' => $s->status,
            'country' => $s->city?->country_code, 'city' => $s->city?->name, 'ipv4' => $s->ipv4,
            'enrolled' => $s->wg_public_key !== null, 'verified_at' => $s->verified_at,
            'last_heartbeat_at' => $s->last_heartbeat_at, 'agent_version' => $s->agent_version,
            'desired_revision' => $s->desired_revision, 'applied_revision' => $s->applied_revision,
            'peers_active' => $s->peers_active, 'capacity_peers' => $s->capacity_peers,
            'health' => $s->last_health, 'agent_cert_expires_at' => $s->agent_cert_expires_at,
        ];
    }
}
