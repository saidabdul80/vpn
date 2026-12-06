<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SecurityEvent;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Audit log (append-only) and security events. */
class AuditController extends Controller
{
    public function audit(Request $request): Response
    {
        $filters = $request->validate(['action' => ['nullable', 'string', 'max:64', 'regex:/^[a-z_.]+$/']]);
        $q = AuditLog::with('admin:id,name,email')->orderByDesc('id');
        if ($a = $filters['action'] ?? null) {
            $q->where('action', 'like', $a.'%');
        }

        return Inertia::render('Audit/Index', [
            'logs' => $q->paginate(50)->withQueryString(),
            'filters' => $filters + ['action' => null],
        ]);
    }

    public function security(Request $request): Response
    {
        $filters = $request->validate(['state' => ['nullable', 'in:open,resolved,all']]);
        $state = $filters['state'] ?? 'open';
        $q = SecurityEvent::query()->orderByDesc('id');
        if ($state === 'open') {
            $q->whereNull('resolved_at');
        } elseif ($state === 'resolved') {
            $q->whereNotNull('resolved_at');
        }

        return Inertia::render('Security/Index', [
            'events' => $q->paginate(50)->withQueryString(),
            'filters' => ['state' => $state],
        ]);
    }

    public function resolve(Request $request, SecurityEvent $securityEvent): RedirectResponse
    {
        if ($securityEvent->resolved_at === null) {
            $securityEvent->forceFill(['resolved_at' => now(), 'resolved_by' => $request->user()->id])->save();
            Audit::log($request->user(), 'security_event.resolved', $securityEvent);
        }

        return back()->with('success', 'Event marked as resolved.');
    }
}
