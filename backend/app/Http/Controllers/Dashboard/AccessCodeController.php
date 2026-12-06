<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AccessCode;
use App\Models\AuditLog;
use App\Services\AccessCodeAdmin;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AccessCodeController extends Controller
{
    public function __construct(private AccessCodeAdmin $admin) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'suspended', 'revoked', 'expired'])],
            'search' => ['nullable', 'string', 'max:64'],
        ]);
        $q = AccessCode::query()->withCount(['devices as devices_in_use' => fn ($d) => $d->where('status', 'active')]);
        if ($s = $filters['status'] ?? null) {
            $q->where('status', $s);
        }
        if ($search = $filters['search'] ?? null) {
            $q->where(fn ($w) => $w->where('label', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('code_hint', strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $search), -4))));
        }

        return Inertia::render('AccessCodes/Index', [
            'codes' => $q->orderByDesc('id')->paginate(25)->withQueryString(),
            'filters' => $filters + ['status' => null, 'search' => null],
            'default_device_limit' => config('ashlab.access_codes.default_device_limit'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:200'],
            'device_limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'count' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $created = $this->admin->createMany(array_filter($data, fn ($v) => $v !== null), $request->user());

        return redirect()->route('admin.codes.index')
            ->with('success', count($created) === 1 ? 'Access code created.' : count($created).' access codes created.')
            ->with('secret', ['type' => 'access_codes', 'items' => $created]);
    }

    public function show(AccessCode $accessCode): Response
    {
        $accessCode->loadCount(['devices as devices_in_use' => fn ($d) => $d->where('status', 'active')]);

        return Inertia::render('AccessCodes/Show', [
            'code' => $accessCode,
            'features' => [
                'catalogue' => Features::ALL,
                'custom' => $accessCode->features !== null,
                'effective' => $accessCode->effectiveFeatures(),
                'defaults' => Features::defaults(),
                'threat_protection' => $accessCode->threatProtection(),
                'categories' => Features::THREAT_CATEGORIES,
            ],
            'dedicated_servers' => $accessCode->dedicatedServers()->get(['id', 'hostname', 'ipv4', 'status']),
            'billing' => [
                'plans' => \App\Models\Plan::orderBy('sort_order')->get(['id', 'name', 'active']),
                'subscription' => $accessCode->subscription()->with('plan:id,name')->first()?->only(['status', 'auto_renew', 'buyer_email', 'current_period_end', 'card_summary', 'plan']),
            ],
            'devices' => $accessCode->devices()->orderByRaw("status = 'active' desc")->orderByDesc('last_seen_at')->limit(50)
                ->get(['id', 'public_id', 'name', 'platform', 'app_version', 'status', 'last_seen_at', 'revoked_at', 'created_at']),
            'usage' => DB::table('usage_daily')->where('access_code_id', $accessCode->id)
                ->where('date', '>=', now()->subDays(29)->toDateString())->orderBy('date')->get(['date', 'rx_bytes', 'tx_bytes']),
            'history' => AuditLog::with('admin:id,name')->where('subject_type', 'AccessCode')->where('subject_id', $accessCode->id)
                ->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    public function update(Request $request, AccessCode $accessCode): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:255'],
            'device_limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            // null = use the plan's (or default) features; an array = exactly these.
            'features' => ['sometimes', 'nullable', 'array'],
            'features.*' => ['string', Rule::in(array_keys(Features::ALL))],
        ]);
        $this->admin->update($accessCode, $data, $request->user());

        return back()->with('success', 'Access code updated.');
    }

    public function action(Request $request, AccessCode $accessCode, string $action): RedirectResponse
    {
        abort_unless(in_array($action, AccessCodeAdmin::ACTIONS, true), 404);
        $result = $this->admin->perform($accessCode, $action, $request->user());
        $back = back()->with('success', [
            'suspend' => 'Code suspended. Its devices were signed out.',
            'unsuspend' => 'Code reactivated.',
            'revoke' => 'Code revoked permanently.',
            'regenerate' => 'New code issued. All devices were signed out.',
        ][$action]);
        if (isset($result['code'])) {
            $back->with('secret', ['type' => 'access_codes', 'items' => [['id' => $accessCode->id, 'label' => $accessCode->label, 'code' => $result['code']]]]);
        }

        return $back;
    }

    /** Small search used by pickers (e.g. assigning a dedicated IP). */
    public function lookup(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = trim((string) $request->validate(['q' => ['nullable', 'string', 'max:64']])['q']);
        $codes = AccessCode::query()->where('status', '!=', 'revoked')
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('label', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('code_hint', strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $q), -4)))
                ->orWhere('id', ctype_digit($q) ? (int) $q : 0)))
            ->orderByDesc('id')->limit(10)->get(['id', 'label', 'code_hint', 'status']);

        return response()->json(['data' => $codes]);
    }

    public function removeDevice(Request $request, AccessCode $accessCode, string $publicId): RedirectResponse
    {
        $device = $accessCode->devices()->where('public_id', $publicId)->where('status', 'active')->firstOrFail();
        $this->admin->revokeDevice($device, $request->user());

        return back()->with('success', "Device “{$device->name}” signed out.");
    }
}
