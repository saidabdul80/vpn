<?php

namespace App\Console\Commands;

use App\Services\AgentCertificates;
use Illuminate\Console\Command;

class InitAgentCa extends Command
{
    protected $signature = 'ashlab:agent-ca';

    protected $description = 'Create the private CA that issues node agent client certificates';

    public function handle(AgentCertificates $certs): int
    {
        $r = $certs->init();
        $this->info("Agent CA created: {$r['cert']}");
        $this->line('Configure nginx for agent.'.config('ashlab.vpn_domain').' with ssl_client_certificate pointing at this file.');

        return self::SUCCESS;
    }
}
