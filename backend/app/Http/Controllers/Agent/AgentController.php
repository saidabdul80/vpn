<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Device;
use App\Models\Server;
use App\Models\ServerEnrollmentToken;
use App\Services\AgentCertificates;
use App\Services\Audit;
use App\Services\Connections;
use App\Services\DesiredState;
use App\Services\ServerRevisions;
use App\Services\Blocklists;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Agent API v1 — see docs/agent-protocol.md. */
class AgentController extends Controller
{
    public function __construct(
        private AgentCertificates $certs,
        private ServerRevisions $revisions,
        private DesiredState $desired,
        private Connections $connections,
    ) {}

    public function enroll(Request $request): JsonResponse
    {
        $bearer = (string) $request->bearerToken();
        $data = $request->validate([
            'csr_pem' => ['required', 'string', 'max:8192'],
            'wg_public_key' => ['required', 'string', 'regex:/^[A-Za-z0-9+\/]{43}=$/'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'hostname' => ['nullable', 'string', 'max:255'],
        ]);
        if ($bearer === '') {
            return response()->json(['message' => 'Enrollment token required.'], 401);
        }

        return DB::transaction(function () use ($bearer, $data) {
            $tok = ServerEnrollmentToken::where('token_hash', hash('sha256', $bearer))->lockForUpdate()->first();
            if (! $tok || $tok->used_at || $tok->expires_at->isPast()) {
                return response()->json(['message' => 'Invalid or expired enrollment token.'], 401);
            }
            $server = Server::lockForUpdate()->find($tok->server_id);
            if (! $server || in_array($server->status, ['decommissioned', 'disabled'], true)) {
                return response()->json(['message' => 'Server cannot be enrolled.'], 409);
            }
            if (Server::where('wg_public_key', $data['wg_public_key'])->where('id', '!=', $server->id)->exists()) {
                return response()->json(['message' => 'WireGuard key already used by another server.'], 409);
            }
            try {
                $cert = $this->certs->signCsr($data['csr_pem'], $server->hostname);
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            $tok->forceFill(['used_at' => now()])->save();
            $server->forceFill([
                'wg_public_key' => $data['wg_public_key'],
                'agent_cert_fingerprint' => $cert['fingerprint'],
                'agent_cert_expires_at' => now()->setTimestamp($cert['not_after']),
                'agent_version' => $data['agent_version'] ?? null,
                'status' => $server->status === 'provisioning' ? 'verifying' : $server->status,
            ])->save();
            $this->revisions->bump($server);
            Audit::log(null, 'server.enrolled', $server, ['agent_version' => $data['agent_version'] ?? null]);

            return response()->json([
                'server_id' => $server->hostname,
                'certificate_pem' => $cert['pem'],
                'client_ca_pem' => $this->certs->caPem(),
                'wireguard' => ['address' => $server->wg_address, 'listen_port' => $server->wg_port, 'mtu' => (int) config('ashlab.wireguard.mtu')],
            ]);
        });
    }

    /** Long-poll for a revision newer than `since`. */
    public function state(Request $request): JsonResponse|Response
    {
        /** @var Server $server */
        $server = $request->attributes->get('server');
        $since = max(0, (int) $request->query('since', 0));
        $wait = min(max(0, (int) $request->query('wait', 0)), (int) config('ashlab.agent.long_poll_max_seconds', 20));
        $deadline = microtime(true) + $wait;

        while (true) {
            if ($this->revisions->current($server->id) > $since) {
                return response()->json($this->desired->build($server->fresh()));
            }
            if (microtime(true) >= $deadline) {
                return response()->noContent();
            }
            usleep(500_000);
        }
    }

    public function heartbeat(Request $request): Response
    {
        /** @var Server $server */
        $server = $request->attributes->get('server');
        $hb = $request->validate([
            'agent_version' => ['nullable', 'string', 'max:32'],
            'revision_applied' => ['required', 'integer', 'min:0'],
            'uptime_seconds' => ['nullable', 'integer'],
            'cpu_percent' => ['nullable', 'numeric'],
            'memory_percent' => ['nullable', 'numeric'],
            'load1' => ['nullable', 'numeric'],
            'peers_total' => ['nullable', 'integer'],
            'peers_active' => ['nullable', 'integer'],
            'rx_bytes' => ['nullable', 'integer'],
            'tx_bytes' => ['nullable', 'integer'],
            'peer_counters' => ['present', 'array', 'max:20000'],
            'peer_counters.*.public_key' => ['required', 'string', 'max:44'],
            'peer_counters.*.rx_bytes' => ['required', 'integer', 'min:0'],
            'peer_counters.*.tx_bytes' => ['required', 'integer', 'min:0'],
            'peer_counters.*.last_handshake_unix' => ['required', 'integer', 'min:0'],
            'proxy_usage' => ['nullable', 'array'],
            'proxy_usage.boot_id' => ['required_with:proxy_usage', 'string', 'max:32'],
            'proxy_usage.counters' => ['nullable', 'array'],
            'proxy_usage.counters.*.sub' => ['required', 'string', 'max:40'],
            'proxy_usage.counters.*.rx_bytes' => ['required', 'integer', 'min:0'],
            'proxy_usage.counters.*.tx_bytes' => ['required', 'integer', 'min:0'],
            'proxy_usage.blocked' => ['nullable', 'integer', 'min:0'],
            'services' => ['nullable', 'array'],
            'cert_not_after' => ['nullable', 'integer'],
        ]);

        $server->forceFill([
            'last_heartbeat_at' => now(),
            'applied_revision' => $hb['revision_applied'],
            'agent_version' => $hb['agent_version'] ?? $server->agent_version,
            'peers_active' => (int) ($hb['peers_active'] ?? 0),
            'last_health' => [
                'cpu_percent' => $hb['cpu_percent'] ?? null, 'memory_percent' => $hb['memory_percent'] ?? null,
                'load1' => $hb['load1'] ?? null, 'uptime_seconds' => $hb['uptime_seconds'] ?? null,
                'services' => $hb['services'] ?? [], 'peers_total' => $hb['peers_total'] ?? 0,
                // Requests refused by Threat Protection since the proxy started (a count only).
                'tp_blocked' => (int) ($hb['proxy_usage']['blocked'] ?? 0),
            ],
            'status' => $server->status === 'degraded' ? 'active' : $server->status,
        ])->save();

        DB::table('server_metrics')->insert([
            'server_id' => $server->id, 'recorded_at' => now(),
            'cpu_percent' => (float) ($hb['cpu_percent'] ?? 0), 'memory_percent' => (float) ($hb['memory_percent'] ?? 0),
            'load1' => (float) ($hb['load1'] ?? 0), 'peers_total' => (int) ($hb['peers_total'] ?? 0),
            'peers_active' => (int) ($hb['peers_active'] ?? 0), 'rx_bytes' => (int) ($hb['rx_bytes'] ?? 0), 'tx_bytes' => (int) ($hb['tx_bytes'] ?? 0),
        ]);

        $this->accountTunnelUsage($server, $hb['peer_counters']);
        if (! empty($hb['proxy_usage'])) {
            $this->accountProxyUsage($server, $hb['proxy_usage']);
        }
        $this->closeIdleConnections($server);

        return response()->noContent();
    }

    /** Compiled Threat Protection list, addressed by its SHA-256 (see DesiredState blocklists). */
    public function blocklist(Request $request, Blocklists $blocklists, string $category): BinaryFileResponse|Response
    {
        $path = $blocklists->fileFor($category, (string) $request->query('version'));
        if (! $path) {
            return response('', 404);
        }

        return response()->file($path, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public function renew(Request $request): JsonResponse
    {
        /** @var Server $server */
        $server = $request->attributes->get('server');
        $data = $request->validate(['csr_pem' => ['required', 'string', 'max:8192']]);
        try {
            $cert = $this->certs->signCsr($data['csr_pem'], $server->hostname);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $server->forceFill(['agent_cert_fingerprint' => $cert['fingerprint'], 'agent_cert_expires_at' => now()->setTimestamp($cert['not_after'])])->save();
        Audit::log(null, 'server.certificate_renewed', $server);

        return response()->json(['certificate_pem' => $cert['pem']]);
    }

    /** Converts cumulative per-peer counters to deltas and adds them to usage_daily per access code. */
    private function accountTunnelUsage(Server $server, array $counters): void
    {
        if ($counters === []) {
            return;
        }
        $byKey = collect($counters)->keyBy('public_key');
        $conns = Connection::query()->join('devices', 'devices.id', '=', 'connections.device_id')
            ->where('connections.server_id', $server->id)->where('connections.status', 'active')
            ->whereIn('devices.wg_public_key', $byKey->keys())
            ->get(['connections.*', 'devices.wg_public_key', 'devices.access_code_id']);
        $totals = [];
        foreach ($conns as $c) {
            $pc = $byKey[$c->wg_public_key];
            // Counters reset when the peer is re-added or the node restarts.
            $drx = $pc['rx_bytes'] >= $c->last_rx_bytes ? $pc['rx_bytes'] - $c->last_rx_bytes : $pc['rx_bytes'];
            $dtx = $pc['tx_bytes'] >= $c->last_tx_bytes ? $pc['tx_bytes'] - $c->last_tx_bytes : $pc['tx_bytes'];
            Connection::whereKey($c->id)->update([
                'last_rx_bytes' => $pc['rx_bytes'], 'last_tx_bytes' => $pc['tx_bytes'],
                'last_handshake_at' => $pc['last_handshake_unix'] > 0 ? date('Y-m-d H:i:s', $pc['last_handshake_unix']) : null,
            ]);
            $totals[$c->access_code_id] = [($totals[$c->access_code_id][0] ?? 0) + $drx, ($totals[$c->access_code_id][1] ?? 0) + $dtx];
        }
        $this->addUsage($totals);
    }

    private function accountProxyUsage(Server $server, array $usage): void
    {
        $totals = [];
        foreach ($usage['counters'] ?? [] as $c) {
            $key = "ashlab:proxy-usage:{$server->id}:{$usage['boot_id']}:{$c['sub']}";
            $prev = Cache::get($key, [0, 0]);
            Cache::put($key, [$c['rx_bytes'], $c['tx_bytes']], now()->addDays(2));
            $codeId = Device::where('public_id', $c['sub'])->value('access_code_id');
            if (! $codeId) {
                continue;
            }
            $drx = max(0, $c['rx_bytes'] - $prev[0]);
            $dtx = max(0, $c['tx_bytes'] - $prev[1]);
            $totals[$codeId] = [($totals[$codeId][0] ?? 0) + $drx, ($totals[$codeId][1] ?? 0) + $dtx];
        }
        $this->addUsage($totals);
    }

    private function addUsage(array $totals): void
    {
        $date = now()->toDateString();
        foreach ($totals as $codeId => [$rx, $tx]) {
            if ($rx === 0 && $tx === 0) {
                continue;
            }
            DB::statement('INSERT INTO usage_daily (access_code_id, date, rx_bytes, tx_bytes) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE rx_bytes = rx_bytes + VALUES(rx_bytes), tx_bytes = tx_bytes + VALUES(tx_bytes)',
                [$codeId, $date, $rx, $tx]);
        }
    }

    /** Remove peers that never connected or went quiet, so nodes hold only live state. */
    private function closeIdleConnections(Server $server): void
    {
        $cutoff = now()->subMinutes((int) config('ashlab.agent.idle_connection_minutes', 10));
        $idle = Connection::where('server_id', $server->id)->where('status', 'active')->where('created_at', '<', $cutoff)
            ->where(fn ($q) => $q->whereNull('last_handshake_at')->orWhere('last_handshake_at', '<', $cutoff))
            ->get();
        foreach ($idle as $c) {
            $c->forceFill(['status' => 'closed', 'closed_at' => now(), 'active_ip_key' => null])->save();
        }
        if ($idle->isNotEmpty()) {
            $this->revisions->bump($server);
        }
    }
}
