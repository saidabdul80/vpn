<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Connections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function __construct(private Connections $connections) {}

    public function me(Request $request): JsonResponse
    {
        $code = $request->user();

        return response()->json([
            'label' => $code->label,
            'status' => $code->status,
            'expires_at' => $code->expires_at,
            'device_limit' => $code->device_limit,
            'devices_in_use' => $code->activeDeviceCount(),
            'current_device' => AuthController::deviceJsonStatic($request->attributes->get('device')),
        ]);
    }

    public function devices(Request $request): JsonResponse
    {
        $current = $request->attributes->get('device');
        $list = $request->user()->devices()->where('status', 'active')->orderBy('id')->get()
            ->map(fn (Device $d) => AuthController::deviceJsonStatic($d) + ['current' => $d->id === $current->id]);

        return response()->json(['data' => $list]);
    }

    /** Update the current device: rename, app version, or set/rotate its WireGuard public key. */
    public function updateCurrent(Request $request): JsonResponse
    {
        $device = $request->attributes->get('device');
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:64'],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
            'wg_public_key' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9+\/]{43}=$/'],
        ]);
        if (isset($data['wg_public_key']) && $data['wg_public_key'] !== $device->wg_public_key) {
            if (Device::where('wg_public_key', $data['wg_public_key'])->exists()) {
                return response()->json(['message' => 'This WireGuard key is already registered.'], 409);
            }
            $this->connections->closeForDevices([$device->id]); // old key must leave every node
        }
        $device->fill($data)->save();

        return response()->json(AuthController::deviceJsonStatic($device));
    }

    public function renameDevice(Request $request, string $publicId): JsonResponse
    {
        $device = $this->ownDevice($request, $publicId);
        $device->update($request->validate(['name' => ['required', 'string', 'max:64']]));

        return response()->json(AuthController::deviceJsonStatic($device));
    }

    public function removeDevice(Request $request, string $publicId): JsonResponse
    {
        $this->connections->revokeDevice($this->ownDevice($request, $publicId));

        return response()->json(null, 204);
    }

    public function usage(Request $request): JsonResponse
    {
        $rows = \DB::table('usage_daily')->where('access_code_id', $request->user()->id)
            ->where('date', '>=', now()->subDays(30)->toDateString())->orderBy('date')->get(['date', 'rx_bytes', 'tx_bytes']);

        return response()->json(['data' => $rows]);
    }

    public function ip(Request $request): JsonResponse
    {
        return response()->json(['ip' => $request->ip()]);
    }

    private function ownDevice(Request $request, string $publicId): Device
    {
        return $request->user()->devices()->where('public_id', $publicId)->where('status', 'active')->firstOrFail();
    }
}
