<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\V1\AuthController as UserAuth;
use App\Http\Controllers\Controller;
use App\Models\AccessCode;
use App\Services\AccessCodeAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccessCodeController extends Controller
{
    public function __construct(private AccessCodeAdmin $admin) {}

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
        $created = $this->admin->createMany($data, $request->user());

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
        $this->admin->update($accessCode, $data, $request->user());

        return response()->json($accessCode);
    }

    public function action(Request $request, AccessCode $accessCode, string $action): JsonResponse
    {
        abort_unless(in_array($action, AccessCodeAdmin::ACTIONS, true), 404);
        $result = $this->admin->perform($accessCode, $action, $request->user());
        if (isset($result['code'])) {
            $result['note'] = 'All devices were signed out. The new code is shown only once.';
        }

        return response()->json(['id' => $accessCode->id] + $result);
    }

    public function devices(AccessCode $accessCode): JsonResponse
    {
        return response()->json(['data' => $accessCode->devices()->where('status', 'active')->get()
            ->map(fn ($d) => UserAuth::deviceJsonStatic($d))]);
    }

    public function removeDevice(Request $request, AccessCode $accessCode, string $publicId): JsonResponse
    {
        $device = $accessCode->devices()->where('public_id', $publicId)->firstOrFail();
        $this->admin->revokeDevice($device, $request->user());

        return response()->json(null, 204);
    }
}
