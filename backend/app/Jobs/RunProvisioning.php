<?php

namespace App\Jobs;

use App\Http\Controllers\Admin\ServerController;
use App\Models\ProvisioningRun;
use App\Services\Audit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Process;

/**
 * Runs infra/scripts/provision-node.sh or decommission-node.sh for one server (automatic provisioner mode).
 * Output is streamed into provisioning_runs.output for the dashboard. Credentials come from the worker's
 * environment (AWS profile/role and the ASHLAB_* variables below), never from the database.
 */
class RunProvisioning implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $runId)
    {
        $this->onQueue(config('ashlab.provisioner.queue'));
    }

    public function handle(): void
    {
        $run = ProvisioningRun::with('server')->findOrFail($this->runId);
        if ($run->status !== 'queued') {
            return;
        }
        $server = $run->server;
        $repo = rtrim((string) config('ashlab.provisioner.repo_path'), '/');
        $script = $repo.'/infra/scripts/'.($run->kind === 'provision' ? 'provision-node.sh' : 'decommission-node.sh');
        $env = array_filter((array) config('ashlab.provisioner.env'), fn ($v) => $v !== null && $v !== '');
        if ($server->bundle_id) {
            $env['ASHLAB_BUNDLE'] = $server->bundle_id;
        }
        if ($run->kind === 'provision') {
            $env['ASHLAB_ENROLL_TOKEN'] = ServerController::newEnrollmentToken($server);
        } else {
            $env['ASHLAB_CONFIRM'] = $server->hostname;
        }

        $run->forceFill(['status' => 'running', 'started_at' => now(), 'output' => '$ '.basename($script)." {$server->hostname} {$server->provider_region} {$server->provider_zone}\n"])->save();
        $buffer = '';
        $flushAt = microtime(true);
        $flush = function () use ($run, &$buffer, &$flushAt) {
            if ($buffer !== '') {
                $run->forceFill(['output' => mb_substr($run->output.$buffer, -500_000)])->save();
                $buffer = '';
            }
            $flushAt = microtime(true);
        };

        if (! is_file($script)) {
            $result = null;
            $buffer .= "Script not found: {$script}. Set ASHLAB_REPO_PATH to the repository checkout on this host.\n";
        } else {
            $result = Process::path($repo)->env($env)->timeout($this->timeout - 60)->input('')
                ->run([$script, $server->hostname, $server->provider_region, $server->provider_zone],
                    function (string $type, string $out) use (&$buffer, &$flushAt, $flush) {
                        $buffer .= self::clean($out);
                        if (microtime(true) - $flushAt > 2) {
                            $flush();
                        }
                    });
        }
        $flush();

        $ok = $result?->successful() ?? false;
        $run->forceFill(['status' => $ok ? 'succeeded' : 'failed', 'exit_code' => $result?->exitCode(), 'finished_at' => now()])->save();
        if ($ok && $run->kind === 'provision' && preg_match('/==> Done: \S+ \((\d{1,3}(?:\.\d{1,3}){3})\)/', (string) $run->output, $m)) {
            $server->forceFill(['ipv4' => $m[1]])->save();
        }
        Audit::log(null, 'server.'.$run->kind.($ok ? '_succeeded' : '_failed'), $server, ['run' => $run->id, 'exit_code' => $run->exit_code]);
    }

    public function failed(?\Throwable $e): void
    {
        ProvisioningRun::whereKey($this->runId)->whereIn('status', ['queued', 'running'])->update([
            'status' => 'failed', 'finished_at' => now(),
        ]);
    }

    /** Strip ANSI colour codes and carriage-return progress lines. */
    private static function clean(string $s): string
    {
        return preg_replace(['/\e\[[0-9;?]*[A-Za-z]/', '/\r(?!\n)/'], ['', "\n"], $s);
    }
}
