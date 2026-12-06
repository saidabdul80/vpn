<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $u = $request->user();
        if (! $u instanceof AdminUser || $u->status !== 'active') {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $next($request);
    }
}
