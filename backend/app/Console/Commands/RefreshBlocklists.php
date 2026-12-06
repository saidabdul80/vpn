<?php

namespace App\Console\Commands;

use App\Services\Blocklists;
use Illuminate\Console\Command;

class RefreshBlocklists extends Command
{
    protected $signature = 'ashlab:blocklists {--compile-only : Rebuild from the stored copies without downloading}';

    protected $description = 'Download Threat Protection source lists and publish merged lists to the nodes';

    public function handle(Blocklists $blocklists): int
    {
        if ($this->option('compile-only')) {
            $changed = $blocklists->compile();
            $this->info($changed ? 'Compiled; nodes are updating.' : 'Compiled; no changes.');

            return self::SUCCESS;
        }
        $r = $blocklists->refreshAll();
        foreach ($blocklists->compiled() as $cat => $c) {
            $this->line(sprintf('%-8s %8d domains  %s', $cat, $c['entries'], substr($c['version'], 0, 12)));
        }
        $this->info("Fetched {$r['fetched']}, failed {$r['failed']}, ".($r['changed'] ? 'changed.' : 'unchanged.'));

        return $r['failed'] > 0 && $r['fetched'] === 0 ? self::FAILURE : self::SUCCESS;
    }
}
