<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Admin\ServerController as ApiServers;
use App\Http\Controllers\Controller;
use App\Models\AccessCode;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\Device;
use App\Models\SecurityEvent;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OverviewController extends Controller
{
    public function index(): Response
    {
        $from = now()->subDays(13)->startOfDay();
        $usage = DB::table('usage_daily')->where('date', '>=', $from->toDateString())
            ->groupBy('date')->orderBy('date')
            ->selectRaw('date, SUM(rx_bytes) as rx, SUM(tx_bytes) as tx')->get()->keyBy(fn ($r) => (string) $r->date);
        $bandwidth = collect(range(0, 13))->map(function ($i) use ($from, $usage) {
            $d = $from->copy()->addDays($i)->toDateString();

            return ['date' => $d, 'rx' => (int) ($usage[$d]->rx ?? 0), 'tx' => (int) ($usage[$d]->tx ?? 0)];
        });

        return Inertia::render('Overview', [
            'stats' => [
                'codes' => AccessCode::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
                'devices_active' => Device::where('status', 'active')->count(),
                'connections_active' => Connection::where('status', 'active')->count(),
                'servers' => Server::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
                'servers_online' => Server::available()->count(),
                'open_security_events' => SecurityEvent::whereNull('resolved_at')->count(),
            ],
            'servers' => Server::with('city')->where('status', '!=', 'decommissioned')->orderBy('hostname')->get()
                ->map(fn ($s) => ApiServers::present($s) + ['online' => $s->last_heartbeat_at?->gt(now()->subSeconds(config('ashlab.agent.heartbeat_stale_seconds'))) ?? false]),
            'bandwidth' => $bandwidth,
            'events' => SecurityEvent::whereNull('resolved_at')->orderByDesc('id')->limit(5)->get(),
            'activity' => AuditLog::with('admin:id,name')->orderByDesc('id')->limit(8)->get(),
        ]);
    }
}
