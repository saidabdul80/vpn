<?php

namespace App\Http\Middleware;

use App\Models\AccessCode;
use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After auth:sanctum: the token must belong to a usable access code and an
 * active device. Exposes the device as $request->attributes->get('device').
 */
class EnsureActiveAccessCode
{
    public function handle(Request $request, Closure $next): Response
    {
        $code = $request->user();
        $token = $code?->currentAccessToken();
        if (! $code instanceof AccessCode || ! $token || ! str_starts_with($token->name, 'device:')) {
            return $this->deny();
        }
        $device = Device::where('id', (int) substr($token->name, 7))->where('access_code_id', $code->id)->first();
        if (! $code->isUsable() || ! $device || $device->status !== 'active') {
            $token->delete();

            return $this->deny();
        }
        if (! $device->last_seen_at || $device->last_seen_at->lt(now()->subMinutes(5))) {
            $device->forceFill(['last_seen_at' => now()])->saveQuietly();
            $code->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        $request->attributes->set('device', $device);

        return $next($request);
    }

    private function deny(): Response
    {
        return response()->json(['message' => 'Access code is not active.'], 401);
    }
}
