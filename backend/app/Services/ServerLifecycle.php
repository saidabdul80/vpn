<?php

namespace App\Services;

use App\Exceptions\ConflictException;
use App\Jobs\RunProvisioning;
use App\Models\AdminUser;
use App\Models\Connection;
use App\Models\ProvisioningRun;
use App\Models\Server;
use App\Models\ServerEnrollmentToken;
use Illuminate\Support\Facades\DB;

/**
 * Server lifecycle (docs/architecture/05-vpn-provisioning.md), shared by the admin API and the dashboard:
 *
 *   provisioning → verifying (agent enrolled) → active (verify passes) ⇄ maintenance / disabled → decommissioned
 */
class ServerLifecycle
{
    public const ACTIONS = ['verify', 'enable', 'maintenance', 'disable', 'decommission'];

    /** Which states each action may start from. */
    private const FROM = [
        'verify' => ['provisioning', 'verifying', 'active', 'degraded', 'maintenance', 'disabled'],
        'enable' => ['maintenance', 'disabled', 'degraded'],
        'maintenance' => ['active', 'degraded', 'verifying'],
        'disable' => ['provisioning', 'verifying', 'active', 'degraded', 'maintenance'],
        'decommission' => ['provisioning', 'verifying', 'maintenance', 'disabled'],
    ];

    public function __construct(private ServerRevisions $revisions) {}

    /**
     * Go-live checks. Agent-reported checks always run; network probes from the control plane
     * (DNS and proxy port) run when ashlab.verify.network_probes is on.
     *
     * @return list<array{key:string, label:string, ok:bool, detail:string}>
     */
    public function checks(Server $s): array
    {
        $stale = (int) config('ashlab.agent.heartbeat_stale_seconds');
        $hb = $s->last_heartbeat_at;
        $services = (array) ($s->last_health['services'] ?? []);
        $down = array_keys(array_filter($services, fn ($state) => $state !== 'active'));

        $checks = [
            $this->check('enrolled', 'Agent enrolled (WireGuard key + client certificate)',
                $s->wg_public_key !== null && $s->agent_cert_fingerprint !== null,
                $s->wg_public_key ? 'Public key '.substr($s->wg_public_key, 0, 12).'…' : 'The node has not enrolled yet.'),
            $this->check('heartbeat', 'Heartbeat in the last '.$stale.' s',
                $hb !== null && $hb->gt(now()->subSeconds($stale)),
                $hb ? 'Last heartbeat '.$hb->diffForHumans() : 'No heartbeat yet.'),
            $this->check('revision', 'Peer configuration up to date',
                $s->applied_revision >= $s->desired_revision,
                "applied {$s->applied_revision} / desired {$s->desired_revision}"),
            $this->check('services', 'Node services running',
                $services !== [] && $down === [],
                $services === [] ? 'The agent has not reported service states.' : ($down ? 'Not running: '.implode(', ', $down) : implode(', ', array_keys($services)))),
            $this->check('certificate', 'Agent certificate valid for 3+ days',
                $s->agent_cert_expires_at !== null && $s->agent_cert_expires_at->gt(now()->addDays(3)),
                $s->agent_cert_expires_at ? 'Expires '.$s->agent_cert_expires_at->toDayDateTimeString() : 'No certificate.'),
        ];

        if (config('ashlab.verify.network_probes')) {
            // Probes can block for seconds; the dashboard polls, so results are cached briefly per server/IP.
            $key = "server-probes:{$s->id}:{$s->ipv4}:".(int) $s->proxy_enabled.':'.$s->proxy_port;
            $checks = array_merge($checks, cache()->remember($key, 60, fn () => $this->networkProbes($s)));
        }

        return $checks;
    }

    /** Run from the control plane: does the hostname resolve to the server, and is the proxy port open? */
    private function networkProbes(Server $s): array
    {
        $ip = $s->ipv4;
        $resolved = $ip ? gethostbyname($s->fqdn()) : null;
        $resolvedOk = $resolved !== null && $resolved !== $s->fqdn();
        $checks = [$this->check('dns', 'DNS '.$s->fqdn().' → server IP', $ip !== null && $resolved === $ip,
            ! $ip ? 'Server has no public IP recorded.' : ($resolvedOk ? "Resolves to {$resolved}, expected {$ip}" : "Does not resolve yet (expected {$ip})."))];
        if ($s->proxy_enabled) {
            $sock = $ip ? @fsockopen($ip, $s->proxy_port, $errno, $errstr, 4) : false;
            if ($sock) {
                fclose($sock);
            }
            $checks[] = $this->check('proxy', "Proxy gateway reachable on {$s->proxy_port}/tcp",
                (bool) $sock, $sock ? 'TCP connect succeeded.' : ($ip ? "Connect failed: {$errstr}" : 'No IP.'));
        }

        return $checks;
    }

    public function passes(Server $s): bool
    {
        return collect($this->checks($s))->every(fn ($c) => $c['ok']);
    }

    /** @throws ConflictException */
    public function apply(Server $server, string $action, ?AdminUser $by): Server
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException("Unknown action $action");
        }
        if ($server->status === 'decommissioned') {
            throw new ConflictException('Server is decommissioned.');
        }
        if (! in_array($server->status, self::FROM[$action], true)) {
            throw new ConflictException("Cannot {$action} a server that is {$server->status}.");
        }
        if ($action === 'verify' && ! $this->passes($server)) {
            throw new ConflictException('Server must be enrolled, sending heartbeats and up to date before it can go live. Failed: '
                .collect($this->checks($server))->reject(fn ($c) => $c['ok'])->pluck('label')->implode('; '));
        }
        if ($action === 'enable') {
            if ($server->verified_at === null) {
                throw new ConflictException('Verify the server before enabling it.');
            }
            if (! $this->passes($server)) {
                throw new ConflictException('Server must be enrolled, sending heartbeats and up to date before it can go live.');
            }
        }

        $status = ['verify' => 'active', 'enable' => 'active', 'maintenance' => 'maintenance',
            'disable' => 'disabled', 'decommission' => 'decommissioned'][$action];

        DB::transaction(function () use ($server, $action, $status) {
            $server->forceFill(['status' => $status] + ($action === 'verify' ? ['verified_at' => now()] : []))->save();
            if (in_array($action, ['disable', 'decommission', 'maintenance'], true)) {
                // Move clients off: closing connections removes peers; apps reconnect elsewhere.
                Connection::where('server_id', $server->id)->where('status', 'active')
                    ->update(['status' => 'closed', 'closed_at' => now(), 'active_ip_key' => null]);
            }
            if ($action === 'decommission') {
                $server->forceFill(['agent_cert_fingerprint' => null])->save();
                ServerEnrollmentToken::where('server_id', $server->id)->whereNull('used_at')->delete();
            }
        });
        $this->revisions->bump($server);
        Audit::log($by, 'server.'.$action, $server);

        if ($action === 'decommission' && config('ashlab.provisioner.mode') === 'automatic' && $server->provider_zone) {
            $this->startRun($server, 'destroy', $by);
        }

        return $server->fresh('city');
    }

    /** Queue a Terraform/Ansible run (automatic provisioner mode only). */
    public function startRun(Server $server, string $kind, ?AdminUser $by): ProvisioningRun
    {
        if (config('ashlab.provisioner.mode') !== 'automatic') {
            throw new ConflictException('Automatic provisioning is off. Run the command shown on the server page.');
        }
        if (! $server->provider_region || ! $server->provider_zone) {
            throw new ConflictException('Set the server\'s AWS region and availability zone first.');
        }
        if (ProvisioningRun::where('server_id', $server->id)->whereIn('status', ['queued', 'running'])->exists()) {
            throw new ConflictException('A provisioning run is already in progress for this server.');
        }
        if ($kind === 'provision' && $server->status !== 'provisioning') {
            throw new ConflictException('Only servers in the provisioning state can be provisioned.');
        }
        $run = ProvisioningRun::create(['server_id' => $server->id, 'kind' => $kind, 'status' => 'queued', 'admin_user_id' => $by?->id]);
        Audit::log($by, 'server.'.$kind.'_queued', $server, ['run' => $run->id]);
        RunProvisioning::dispatch($run->id);

        return $run;
    }

    /** The shell command an operator runs on the ops host in manual mode (no secrets except the one-time token). */
    public function manualCommand(Server $server, ?string $token): string
    {
        $region = $server->provider_region ?: '<region>';
        $zone = $server->provider_zone ?: '<availability-zone>';

        return "sudo -E ASHLAB_ENROLL_TOKEN='".($token ?: '<enrollment-token>')."' \\\n"
            ."  infra/scripts/provision-node.sh {$server->hostname} {$region} {$zone}";
    }

    private function check(string $key, string $label, bool $ok, string $detail): array
    {
        return compact('key', 'label', 'ok', 'detail');
    }
}
