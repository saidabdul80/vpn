<?php

namespace App\Console\Commands;

use App\Services\Billing\Billing;
use Illuminate\Console\Command;

class RunBilling extends Command
{
    protected $signature = 'ashlab:billing';

    protected $description = 'Charge saved cards for subscriptions that are due and close lapsed subscriptions';

    public function handle(Billing $billing): int
    {
        $r = $billing->renewDue();
        $expired = $billing->expireLapsed();
        $this->info("Renewed {$r['charged']}, failed {$r['failed']}, expired {$expired}.");

        return self::SUCCESS;
    }
}
