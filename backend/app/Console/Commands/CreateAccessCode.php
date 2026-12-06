<?php

namespace App\Console\Commands;

use App\Services\AccessCodes;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class CreateAccessCode extends Command
{
    protected $signature = 'ashlab:code {label} {--devices= : device limit} {--expires= : e.g. 2027-01-31 or "+30 days"} {--count=1}';

    protected $description = 'Create access code(s); plain codes are printed once';

    public function handle(AccessCodes $codes): int
    {
        $expires = $this->option('expires') ? Carbon::parse($this->option('expires')) : null;
        if ($expires && $expires->isPast()) {
            $this->error('Expiry must be in the future.');

            return self::FAILURE;
        }
        $n = max(1, min(500, (int) $this->option('count')));
        for ($i = 1; $i <= $n; $i++) {
            [$code, $plain] = $codes->create(array_filter([
                'label' => $n > 1 ? $this->argument('label')." #$i" : $this->argument('label'),
                'device_limit' => $this->option('devices') ? (int) $this->option('devices') : null,
                'expires_at' => $expires,
            ], fn ($v) => $v !== null));
            $this->line("$plain  ({$code->label}, {$code->device_limit} devices".($expires ? ", expires {$expires->toDateString()}" : '').')');
        }

        return self::SUCCESS;
    }
}
