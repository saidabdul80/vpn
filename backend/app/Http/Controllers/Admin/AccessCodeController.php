<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\V1\AuthController as UserAuth;
use App\Http\Controllers\Controller;
use App\Models\AccessCode;
use App\Services\AccessCodes;
use App\Services\Audit;
use App\Services\Connections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccessCodeController extends Controller
{
    public function __construct(private AccessCodes $codes, private Connections $connections) {}

    public function index(Request $request): JsonResponse
    {
        $q = AccessCode::query()->withCount(['devices as devices_in_use' => fn ($d) => $d->where('status', 'active')]);
        if ($s = $request->query('status')) {
            $q->where('status', $s);
        }
        if ($search = $request->query('search')) {
            $q->where(fn ($w) => $w->where('label', 'like', '%'.$search.'%')->orWhere('code_hint', strtoupper($search)));
        }

        return response()->json($q->orderByDesc('id')->paginate(50));
    }

    /** Create one or many codes. Plain codes are returned only in this response. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:255'],
            'device_limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'count' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $created = [];
        for ($i = 0; $i < ($data['count'] ?? 1); $i++) {
            $label = ($data['count'] ?? 1) > 1 ? $data['label'].' #'.($i + 1) : $data['label'];
            [$code, $plain] = $this->codes->create(['label' => $label] + $data, $request->user());
            Audit::log($request->user(), 'access_code.created', $code);
            $created[] = ['id' => $code->id, 'label' => $code->label, 'code' => $plain,
                'device_limit' => $code->device_limit, 'expires_at' => $code->expires_at];
        }

        return response()->json(['data' => $created, 'note' => 'Codes are shown only once. Store or share them now.'], 201);
    }

    public function show(AccessCode $accessCode): JsonResponse
    {
        return response()->json($accessCode->loadCount(['devices as devices_in_use' => fn ($d) => $d->where('status', 'active')]));
    }

    public function update(Request $request, AccessCode $accessCode): JsonResponse
    {
        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:255'],
            'device_limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ]);
        $accessCode->fill($data)->save();
        if ($accessCode->status === 'expired' && ($accessCode->expires_at === null || $accessCode->expires_at->isFuture())) {
            $accessCode->forceFill(['status' => 'active'])->save();
        }
        Audit::log($request->user(), 'access_code.updated', $accessCode, array_keys($data));

        return response()->json($accessCode);
    }

    public function action(Request $request, AccessCode $accessCode, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['suspend', 'unsuspend', 'revoke', 'regenerate'], true), 404);
        $result = ['id' => $accessCode->id];
        switch ($action) {
            case 'suspend':
            case 'revoke':
                abort_if($accessCode->status === 'revoked', 409, 'Code is revoked.');
                $this->connections->deactivateCode($accessCode, $action === 'suspend' ? 'suspended' : 'revoked');
                break;
            case 'unsuspend':
                abort_unless($accessCode->status === 'suspended', 409, 'Code is not suspended.');
                $accessCode->forceFill(['status' => 'active'])->save();
                break;
            case 'regenerate':
                abort_if($accessCode->status === 'revoked', 409, 'Code is revoked.');
                $this->connections->deactivateCode($accessCode, $accessCode->status === 'suspended' ? 'suspended' : 'active');
                $result['code'] = $this->codes->regenerate($accessCode);
                $result['note'] = 'All devices were signed out. The new code is shown only once.';
                break;
        }
        Audit::log($request->user(), 'access_code.'.$action, $accessCode);

        return response()->json($result + ['status' => $accessCode->fresh()->status]);
    }

    public function devices(AccessCode $accessCode): JsonResponse
    {
        return response()->json(['data' => $accessCode->devices()->where('status', 'active')->get()
            ->map(fn ($d) => UserAuth::deviceJsonStatic($d))]);
    }

    public function removeDevice(Request $request, AccessCode $accessCode, string $publicId): JsonResponse
    {
        $device = $accessCode->devices()->where('public_id', $publicId)->firstOrFail();
        $this->connections->revokeDevice($device);
        Audit::log($request->user(), 'device.revoked', $device);

        return response()->json(null, 204);
    }
}
