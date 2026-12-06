<?php

use App\Exceptions\ConflictException;
use App\Http\Middleware\AdminIpAllowlist;
use App\Http\Middleware\AdminSession;
use App\Http\Middleware\AuthenticateAgent;
use App\Http\Middleware\EnsureActiveAccessCode;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PortalSession;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // nginx (Hestia) on this host proxies to Apache/PHP; trust it for the real client IP.
        $middleware->trustProxies(at: array_filter(explode(',', (string) env('ASHLAB_TRUSTED_PROXIES', '127.0.0.1'))));
        // The admin IP allow-list must run before authentication so blocked clients learn nothing.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: AdminIpAllowlist::class);
        $middleware->web(append: [HandleInertiaRequests::class, SecurityHeaders::class]);
        $middleware->redirectGuestsTo(fn (Request $r) => $r->is('admin', 'admin/*') ? route('admin.login') : route('portal.home'));
        $middleware->redirectUsersTo(fn () => route('admin.overview'));
        $middleware->alias([
            'admin.ip' => AdminIpAllowlist::class,
            'admin.session' => AdminSession::class,
            'portal.session' => PortalSession::class,
            'access.code' => EnsureActiveAccessCode::class,
            'agent' => AuthenticateAgent::class,
            'admin' => EnsureAdmin::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // State conflicts: JSON 409 for the API, a flash error back to the page for the dashboard.
        $exceptions->render(function (ConflictException $e, Request $request) {
            if ($request->is('api/*') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return response()->json(['message' => $e->getMessage()], 409);
            }

            return back()->with('error', $e->getMessage());
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
