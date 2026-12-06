<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Connections;
use App\Support\Features;
use Illuminate\Validation\Rule;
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
            'features' => $code->effectiveFeatures(),
            'dedicated_servers' => $code->dedicatedServers()->get(['hostname', 'ipv4'])
                ->map(fn ($s) => ['id' => $s->hostname, 'ip' => $s->ipv4])->values(),
            'current_device' => AuthController::deviceJsonStatic($request->attributes->get('device')),
        ]);
    }

    /** Account preferences shared by all devices (Threat Protection). */
    public function settings(Request $request): JsonResponse
    {
        return response()->json($this->settingsJson($request->user()));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $code = $request->user();
        $data = $request->validate([
            'threat_protection' => ['present', 'array', 'max:8'],
            'threat_protection.*' => ['string', Rule::in(array_keys(Features::THREAT_CATEGORIES))],
        ]);
        if (! $code->hasFeature(Features::THREAT_PROTECTION) && $data['threat_protection']) {
            return response()->json(['message' => 'Threat Protection is not included in your access.'], 403);
        }
        $before = $code->threatProtection();
        $code->forceFill(['settings' => array_merge($code->settings ?? [],
            ['threat_protection' => array_values(array_unique($data['threat_protection']))])])->save();

        // Proxy tokens carry the categories. Revoking them makes every browser of this
        // code re-authenticate (and pick up a token with the new categories) right away.
        if ($before !== $code->threatProtection()) {
            app(\App\Services\ProxyTokens::class)->revokeForDevices($code->devices()->pluck('id'));
        }
        return response()->json($this->settingsJson($code));
    }

    public static function settingsJson($code): array
    {
        return [
            'threat_protection' => [
                'available' => $code->hasFeature(Features::THREAT_PROTECTION),
                'enabled' => $code->threatProtection(),
                'categories' => collect(Features::THREAT_CATEGORIES)->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values(),
            ],
            'double_vpn' => ['available' => $code->hasFeature(Features::DOUBLE_VPN)],
        ];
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
