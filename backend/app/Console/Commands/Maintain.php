<?php

namespace App\Console\Commands;

use App\Models\AccessCode;
use App\Models\Server;
use App\Services\Connections;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Runs every minute: enforces expiry and health, applies retention limits. */
class Maintain extends Command
{
    protected $signature = 'ashlab:maintain';

    protected $description = 'Expire access codes, mark stale servers degraded, prune data past retention';

    public function handle(Connections $connections): int
    {
        foreach (AccessCode::where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', now())->get() as $code) {
            $connections->deactivateCode($code, 'expired');
        }

        Server::where('status', 'active')
            ->where(fn ($q) => $q->whereNull('last_heartbeat_at')
                ->orWhere('last_heartbeat_at', '<', now()->subSeconds(config('ashlab.agent.heartbeat_stale_seconds'))))
            ->update(['status' => 'degraded']);

        // Retention (docs/architecture/03-database-schema.md).
        DB::table('connections')->where('status', 'closed')->where('closed_at', '<', now()->subDay())->delete();
        DB::table('proxy_tokens')->where('expires_at', '<', now()->subHours(2))->delete();
        DB::table('refresh_tokens')->where('expires_at', '<', now())->delete();
        DB::table('server_enrollment_tokens')->where('expires_at', '<', now()->subDay())->delete();
        DB::table('device_link_tokens')->where('expires_at', '<', now()->subHour())->delete();
        DB::table('server_metrics')->where('recorded_at', '<', now()->subHours(48))->delete();
        DB::table('usage_daily')->where('date', '<', now()->subDays(90)->toDateString())->delete();
        DB::table('personal_access_tokens')->where('expires_at', '<', now())->delete();

        return self::SUCCESS;
    }
}
