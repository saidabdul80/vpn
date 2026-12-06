<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Country;
use App\Models\Server;
use App\Models\ServerEnrollmentToken;
use App\Services\Audit;
use App\Services\ServerLifecycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ServerController extends Controller
{
    public function __construct(private ServerLifecycle $lifecycle) {}

    public function index(): JsonResponse
    {
        $servers = Server::with('city')->orderBy('hostname')->get()->map(fn (Server $s) => self::present($s));

        return response()->json(['data' => $servers]);
    }

    public function show(Server $server): JsonResponse
    {
        return response()->json(self::present($server->load('city')));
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
            'provider_zone' => ['nullable', 'string', 'max:32'],
            'bundle_id' => ['nullable', 'string', 'max:32'],
            'ipv4' => ['nullable', 'ipv4'],
            'capacity_peers' => ['nullable', 'integer', 'min:1', 'max:60000'],
        ]);
        [$server, $token] = self::createServer($data);
        Audit::log($request->user(), 'server.created', $server);

        return response()->json(['server' => self::present($server), 'enrollment_token' => $token,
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
        abort_unless(in_array($action, ServerLifecycle::ACTIONS, true), 404);

        return response()->json(self::present($this->lifecycle->apply($server, $action, $request->user())));
    }

    public function checks(Server $server): JsonResponse
    {
        return response()->json(['data' => $this->lifecycle->checks($server)]);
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
                'provider_region' => $data['provider_region'] ?? null, 'provider_zone' => $data['provider_zone'] ?? null,
                'bundle_id' => $data['bundle_id'] ?? null, 'ipv4' => $data['ipv4'] ?? null,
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

    public static function present(Server $s): array
    {
        return [
            'id' => $s->id, 'hostname' => $s->hostname, 'fqdn' => $s->fqdn(), 'status' => $s->status,
            'country' => $s->city?->country_code, 'city' => $s->city?->name, 'ipv4' => $s->ipv4,
            'enrolled' => $s->wg_public_key !== null, 'verified_at' => $s->verified_at,
            'last_heartbeat_at' => $s->last_heartbeat_at, 'agent_version' => $s->agent_version,
            'desired_revision' => $s->desired_revision, 'applied_revision' => $s->applied_revision,
            'peers_active' => $s->peers_active, 'capacity_peers' => $s->capacity_peers,
            'health' => $s->last_health, 'agent_cert_expires_at' => $s->agent_cert_expires_at,
            'provider_region' => $s->provider_region, 'provider_zone' => $s->provider_zone, 'bundle_id' => $s->bundle_id,
            'lat' => $s->city?->lat !== null ? (float) $s->city->lat : null, 'lng' => $s->city?->lng !== null ? (float) $s->city->lng : null,
            'proxy_enabled' => $s->proxy_enabled, 'proxy_port' => $s->proxy_port, 'wg_port' => $s->wg_port,
        ];
    }
}
