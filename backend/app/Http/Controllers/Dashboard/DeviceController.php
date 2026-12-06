<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\AccessCodeAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DeviceController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'platform' => ['nullable', Rule::in(Device::PLATFORMS)],
            'status' => ['nullable', Rule::in(['active', 'revoked'])],
            'search' => ['nullable', 'string', 'max:64'],
        ]);
        $q = Device::query()->with(['accessCode:id,label,code_hint,status'])
            ->withCount(['connections as connections_active' => fn ($c) => $c->where('status', 'active')]);
        $q->where('status', $filters['status'] ?? 'active');
        if ($p = $filters['platform'] ?? null) {
            $q->where('platform', $p);
        }
        if ($s = $filters['search'] ?? null) {
            $q->where('name', 'like', '%'.addcslashes($s, '%_\\').'%');
        }

        return Inertia::render('Devices/Index', [
            'devices' => $q->orderByDesc('last_seen_at')->paginate(50)->withQueryString()
                ->through(fn (Device $d) => $d->only(['public_id', 'name', 'platform', 'app_version', 'status', 'last_seen_at', 'created_at', 'connections_active'])
                    + ['access_code' => $d->accessCode?->only(['id', 'label', 'code_hint', 'status'])]),
            'filters' => $filters + ['platform' => null, 'status' => null, 'search' => null],
            'platforms' => Device::PLATFORMS,
        ]);
    }

    public function revoke(Request $request, AccessCodeAdmin $admin, string $publicId): RedirectResponse
    {
        $device = Device::where('public_id', $publicId)->where('status', 'active')->firstOrFail();
        $admin->revokeDevice($device, $request->user());

        return back()->with('success', "Device “{$device->name}” signed out.");
    }
}
