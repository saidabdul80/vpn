<?php

namespace App\Console\Commands;

use App\Services\ProxyTokens;
use Illuminate\Console\Command;

class GenerateProxyKey extends Command
{
    protected $signature = 'ashlab:proxy-key';

    protected $description = 'Generate a new proxy-token signing key (prints an .env line; does not modify files)';

    public function handle(): int
    {
        $this->line('ASHLAB_PROXY_SIGNING_KEY='.ProxyTokens::generateSecretHex());
        $this->line('When rotating, put the old public key in ASHLAB_PROXY_PREVIOUS_VERIFY_KEYS for at least 1 hour.');

        return self::SUCCESS;
    }
}
