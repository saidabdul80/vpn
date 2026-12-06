<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AccessCode;
use App\Models\Device;
use App\Models\DeviceLinkToken;
use App\Models\RefreshToken;
use App\Models\SecurityEvent;
use App\Services\AccessCodes;
use App\Services\Connections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function __construct(private AccessCodes $codes, private Connections $connections) {}

    /** Exchange an access code for tokens and register this device. */
    public function code(Request $request): JsonResponse
    {
        $ipKey = 'code-login:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($ipKey.':min', 5) || RateLimiter::tooManyAttempts($ipKey.':day', 20)) {
            return response()->json(['message' => 'Too many attempts. Try again later.'], 429);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'device_name' => ['required', 'string', 'max:64'],
            'platform' => ['required', Rule::in(Device::PLATFORMS)],
            'app_version' => ['nullable', 'string', 'max:32'],
            'wg_public_key' => ['nullable', 'string', 'regex:/^[A-Za-z0-9+\/]{43}=$/'],
        ]);

        $code = $this->codes->find($data['code']);
        if (! $code || ! $code->isUsable()) {
            RateLimiter::hit($ipKey.':min', 60);
            RateLimiter::hit($ipKey.':day', 86400);
            if (RateLimiter::attempts($ipKey.':day') === 20) {
                SecurityEvent::create(['type' => 'access_code_guessing', 'severity' => 'high',
                    'details' => ['ip_hash' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'))]]);
            }

            return response()->json(['message' => 'Invalid access code.'], 401);
        }
        RateLimiter::clear($ipKey.':min');

        return $this->registerDevice($code, $data);
    }

    /**
     * Sign a device in with a one-time link token created in the web account area
     * (e.g. "Connect this browser"), so the access code does not have to be typed again.
     */
    public function link(Request $request): JsonResponse
    {
        $data = $request->validate([
            'link_token' => ['required', 'string', 'max:80'],
            'device_name' => ['required', 'string', 'max:64'],
            'platform' => ['required', Rule::in(Device::PLATFORMS)],
            'app_version' => ['nullable', 'string', 'max:32'],
            'wg_public_key' => ['nullable', 'string', 'regex:/^[A-Za-z0-9+\/]{43}=$/'],
        ]);
        // Atomically consume the token so it works exactly once.
        $hash = hash('sha256', $data['link_token']);
        $consumed = DeviceLinkToken::where('token_hash', $hash)->whereNull('used_at')->where('expires_at', '>', now())
            ->update(['used_at' => now()]);
        $link = $consumed ? DeviceLinkToken::where('token_hash', $hash)->first() : null;
        $code = $link ? AccessCode::find($link->access_code_id) : null;
        if (! $code || ! $code->isUsable()) {
            return response()->json(['message' => 'This sign-in link has expired. Try again from your account page.'], 401);
        }

        return $this->registerDevice($code, $data);
    }

    private function registerDevice(AccessCode $code, array $data): JsonResponse
    {
        if (! empty($data['wg_public_key']) && Device::where('wg_public_key', $data['wg_public_key'])->exists()) {
            return response()->json(['message' => 'This WireGuard key is already registered.'], 409);
        }

        $result = DB::transaction(function () use ($code, $data) {
            $locked = AccessCode::whereKey($code->id)->lockForUpdate()->first();
            if ($locked->activeDeviceCount() >= $locked->device_limit) {
                return null;
            }
            $device = Device::create([
                'access_code_id' => $locked->id,
                'name' => $data['device_name'],
                'platform' => $data['platform'],
                'app_version' => $data['app_version'] ?? null,
                'wg_public_key' => $data['wg_public_key'] ?? null,
                'status' => 'active',
            ]);
            $locked->forceFill(['last_used_at' => now()])->save();

            return [$locked, $device];
        });
        if ($result === null) {
            return response()->json(['message' => 'Device limit reached for this access code. Remove a device first.',
                'code' => 'device_limit_reached'], 403);
        }
        [$code, $device] = $result;

        return response()->json($this->issueTokens($code, $device, (string) Str::ulid()) + [
            'device' => $this->deviceJson($device),
            'access' => ['label' => $code->label, 'expires_at' => $code->expires_at, 'device_limit' => $code->device_limit],
        ], 201);
    }

    /** Rotate tokens. Reusing a refresh token revokes its whole family (theft detection). */
    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate(['refresh_token' => ['required', 'string', 'max:200']]);
        $rt = RefreshToken::where('token_hash', hash('sha256', $data['refresh_token']))->first();
        if (! $rt) {
            return response()->json(['message' => 'Invalid refresh token.'], 401);
        }
        $device = Device::find($rt->device_id);
        $code = AccessCode::find($rt->access_code_id);

        if ($rt->used_at || $rt->revoked_at) {
            RefreshToken::where('family', $rt->family)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            if ($device && $code) {
                $code->tokens()->where('name', Connections::tokenName($device))->delete();
            }
            SecurityEvent::create(['type' => 'refresh_token_reuse', 'severity' => 'high', 'access_code_id' => $rt->access_code_id,
                'details' => ['device_id' => $rt->device_id]]);

            return response()->json(['message' => 'Invalid refresh token.'], 401);
        }
        if ($rt->expires_at->isPast() || ! $code?->isUsable() || $device?->status !== 'active') {
            return response()->json(['message' => 'Session expired. Enter your access code again.'], 401);
        }
        $rt->forceFill(['used_at' => now()])->save();
        $code->tokens()->where('name', Connections::tokenName($device))->delete();

        return response()->json($this->issueTokens($code, $device, $rt->family));
    }

    /** Sign this device out: tokens revoked, tunnels closed, device slot freed. */
    public function logout(Request $request): JsonResponse
    {
        $this->connections->revokeDevice($request->attributes->get('device'));

        return response()->json(null, 204);
    }

    private function issueTokens(AccessCode $code, Device $device, string $family): array
    {
        $accessExp = now()->addMinutes((int) config('ashlab.tokens.access_ttl_minutes'));
        $access = $code->createToken(Connections::tokenName($device), ['vpn'], $accessExp)->plainTextToken;
        $refresh = Str::random(64);
        RefreshToken::create([
            'access_code_id' => $code->id, 'device_id' => $device->id, 'token_hash' => hash('sha256', $refresh),
            'family' => $family, 'expires_at' => now()->addDays((int) config('ashlab.tokens.refresh_ttl_days')),
        ]);

        return ['token_type' => 'Bearer', 'access_token' => $access, 'expires_at' => $accessExp->toIso8601String(), 'refresh_token' => $refresh];
    }

    public static function deviceJsonStatic(Device $d): array
    {
        return ['id' => $d->public_id, 'name' => $d->name, 'platform' => $d->platform, 'status' => $d->status,
            'has_wireguard_key' => $d->wg_public_key !== null, 'last_seen_at' => $d->last_seen_at, 'created_at' => $d->created_at];
    }

    private function deviceJson(Device $d): array
    {
        return self::deviceJsonStatic($d);
    }
}
