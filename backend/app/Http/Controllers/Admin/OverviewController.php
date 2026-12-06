<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccessCode;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\Device;
use App\Models\SecurityEvent;
use App\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OverviewController extends Controller
{
    public function overview(): JsonResponse
    {
        return response()->json([
            'access_codes' => AccessCode::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
            'devices_active' => Device::where('status', 'active')->count(),
            'connections_active' => Connection::where('status', 'active')->count(),
            'servers' => Server::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
            'servers_online' => Server::available()->count(),
            'bandwidth_today' => DB::table('usage_daily')->where('date', now()->toDateString())
                ->selectRaw('COALESCE(SUM(rx_bytes),0) as rx_bytes, COALESCE(SUM(tx_bytes),0) as tx_bytes')->first(),
            'open_security_events' => SecurityEvent::whereNull('resolved_at')->count(),
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        return response()->json(AuditLog::orderByDesc('id')->paginate(100));
    }

    public function securityEvents(): JsonResponse
    {
        return response()->json(SecurityEvent::orderByDesc('id')->paginate(100));
    }
}
