<?php

use App\Http\Controllers\Admin\AccessCodeController;
use App\Http\Controllers\Admin\AuthController as AdminAuth;
use App\Http\Controllers\Admin\OverviewController;
use App\Http\Controllers\Admin\ServerController;
use App\Http\Controllers\Agent\AgentController;
use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ConnectionController;
use App\Http\Controllers\Api\V1\LocationController;
use Illuminate\Support\Facades\Route;

/*
| User API (apps and Chrome extension) — /api/v1
*/
Route::prefix('v1')->group(function () {
    Route::post('auth/code', [AuthController::class, 'code']);
    Route::post('auth/link', [AuthController::class, 'link'])->middleware('throttle:10,1');
    Route::post('auth/refresh', [AuthController::class, 'refresh'])->middleware('throttle:30,1');
    Route::get('ip', [AccountController::class, 'ip'])->middleware('throttle:60,1');

    Route::middleware(['auth:sanctum', 'abilities:vpn', 'access.code', 'throttle:120,1'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('me', [AccountController::class, 'me']);
        Route::get('usage', [AccountController::class, 'usage']);
        Route::get('devices', [AccountController::class, 'devices']);
        Route::patch('devices/current', [AccountController::class, 'updateCurrent']);
        Route::patch('devices/{publicId}', [AccountController::class, 'renameDevice']);
        Route::delete('devices/{publicId}', [AccountController::class, 'removeDevice']);
        Route::get('locations', [LocationController::class, 'index']);
        Route::get('servers/recommended', [LocationController::class, 'recommended']);
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('connections', [ConnectionController::class, 'store']);
            Route::post('proxy-tokens', [ConnectionController::class, 'proxyToken']);
        });
        Route::get('connections/current', [ConnectionController::class, 'current']);
        Route::delete('connections/{id}', [ConnectionController::class, 'destroy'])->whereNumber('id');
    });
});

/*
| Agent API (node agents, mTLS via nginx) — /api/agent/v1  (agent.vpn.ashlabtech.ng/agent/v1 is rewritten here)
*/
Route::prefix('agent/v1')->group(function () {
    Route::post('enroll', [AgentController::class, 'enroll'])->middleware('throttle:10,1');
    Route::middleware(['agent', 'throttle:600,1'])->group(function () {
        Route::get('state', [AgentController::class, 'state']);
        Route::post('heartbeat', [AgentController::class, 'heartbeat']);
        Route::post('certificate/renew', [AgentController::class, 'renew']);
    });
});

/*
| Admin API — /api/admin/v1 (dashboard in Phase 4 uses it)
*/
Route::prefix('admin/v1')->middleware('admin.ip')->group(function () {
    Route::post('auth/login', [AdminAuth::class, 'login'])->middleware('throttle:20,1');

    Route::middleware(['auth:sanctum', 'admin'])->group(function () {
        Route::post('mfa/setup', [AdminAuth::class, 'mfaSetup'])->middleware('ability:mfa-setup,admin');
        Route::post('mfa/confirm', [AdminAuth::class, 'mfaConfirm'])->middleware('ability:mfa-setup,admin');
    });

    Route::middleware(['auth:sanctum', 'admin', 'abilities:admin', 'throttle:300,1'])->group(function () {
        Route::post('auth/logout', [AdminAuth::class, 'logout']);
        Route::get('overview', [OverviewController::class, 'overview'])->middleware('permission:stats.view,sanctum');
        Route::get('audit-logs', [OverviewController::class, 'auditLogs'])->middleware('permission:audit.view,sanctum');
        Route::get('security-events', [OverviewController::class, 'securityEvents'])->middleware('permission:audit.view,sanctum');
        Route::post('security-events/{securityEvent}/resolve', [OverviewController::class, 'resolveSecurityEvent'])->middleware('permission:audit.view,sanctum');

        Route::middleware('permission:codes.manage,sanctum')->group(function () {
            Route::get('access-codes', [AccessCodeController::class, 'index']);
            Route::post('access-codes', [AccessCodeController::class, 'store']);
            Route::get('access-codes/{accessCode}', [AccessCodeController::class, 'show']);
            Route::patch('access-codes/{accessCode}', [AccessCodeController::class, 'update']);
            Route::post('access-codes/{accessCode}/{action}', [AccessCodeController::class, 'action']);
            Route::get('access-codes/{accessCode}/devices', [AccessCodeController::class, 'devices']);
            Route::delete('access-codes/{accessCode}/devices/{publicId}', [AccessCodeController::class, 'removeDevice']);
        });

        Route::middleware('permission:servers.manage,sanctum')->group(function () {
            Route::get('servers', [ServerController::class, 'index']);
            Route::post('servers', [ServerController::class, 'store']);
            Route::get('servers/{server}', [ServerController::class, 'show']);
            Route::get('servers/{server}/metrics', [ServerController::class, 'metrics']);
            Route::get('servers/{server}/checks', [ServerController::class, 'checks']);
            Route::post('servers/{server}/enrollment-token', [ServerController::class, 'enrollmentToken']);
            Route::post('servers/{server}/{action}', [ServerController::class, 'action']);
        });
    });
});
