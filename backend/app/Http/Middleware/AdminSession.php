<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dashboard session rules on top of auth:admin: the admin must still be active, must have MFA,
 * and the session ends a fixed time after login (ashlab.admin.session_max_minutes) however active it is.
 */
class AdminSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = Auth::guard('admin')->user();
        $since = (int) $request->session()->get('admin_login_at', 0);
        $maxAge = (int) config('ashlab.admin.session_max_minutes') * 60;
        if (! $admin instanceof AdminUser || $admin->status !== 'active' || ! $admin->hasMfa() || now()->getTimestamp() - $since > $maxAge) {
            Auth::guard('admin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('admin.login')->with('error', 'Your session has ended. Please sign in again.');
        }
        // Spatie permission checks use the default guard.
        Auth::shouldUse('admin');

        return $next($request);
    }
}
