<?php

namespace App\Http\Middleware;

use App\Models\AccessCode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Customer account session: ends as soon as the code is suspended, revoked, expired or regenerated
 * (the session remembers a fingerprint of the code hash it signed in with).
 */
class PortalSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $code = Auth::guard('portal')->user();
        $fp = $request->session()->get('portal_code_fp');
        if (! $code instanceof AccessCode || ! $code->isUsable() || ! hash_equals((string) $fp, self::fingerprint($code))) {
            Auth::guard('portal')->logout();
            $request->session()->forget('portal_code_fp');
            $request->session()->regenerate();

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => 'Your session ended. Sign in again.'], 401)
                : redirect()->route('portal.home')->with('error', 'Your session ended. Sign in again.');
        }

        return $next($request);
    }

    public static function fingerprint(AccessCode $code): string
    {
        return hash_hmac('sha256', $code->code_hash, (string) config('app.key'));
    }
}
