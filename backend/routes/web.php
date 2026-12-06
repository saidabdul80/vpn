<?php

use App\Http\Controllers\Dashboard\AccessCodeController;
use App\Http\Controllers\Dashboard\AuditController;
use App\Http\Controllers\Dashboard\AuthController;
use App\Http\Controllers\Dashboard\DeviceController;
use App\Http\Controllers\Dashboard\OverviewController;
use App\Http\Controllers\Dashboard\ServerController;
use App\Http\Controllers\Portal\PortalController;
use Illuminate\Support\Facades\Route;

/*
| Customer account area: sign in with an access code, get and control the Chrome extension.
*/
Route::name('portal.')->group(function () {
    Route::get('/', [PortalController::class, 'home'])->name('home');
    Route::post('login', [PortalController::class, 'login'])->middleware('throttle:20,1')->name('login');
    Route::middleware(['auth:portal', 'portal.session'])->prefix('account')->group(function () {
        Route::get('/', [PortalController::class, 'account'])->name('account');
        Route::post('extension-link', [PortalController::class, 'link'])->name('link');
        Route::get('extension/download', [PortalController::class, 'download'])->name('download');
        Route::delete('devices/{publicId}', [PortalController::class, 'removeDevice'])->name('devices.destroy');
        Route::post('logout', [PortalController::class, 'logout'])->name('logout');
    });
});

/*
| Admin dashboard (Inertia + Vue). Session cookie, password + TOTP, optional IP allow-list.
*/
Route::prefix('admin')->name('admin.')->middleware('admin.ip')->group(function () {
    Route::middleware('guest:admin')->group(function () {
        Route::get('login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('login.attempt');
        Route::get('login/code', [AuthController::class, 'showOtp'])->name('login.otp');
        Route::post('login/code', [AuthController::class, 'verifyOtp'])->middleware('throttle:20,1')->name('login.otp.verify');
        Route::get('mfa/setup', [AuthController::class, 'showMfaSetup'])->name('mfa.setup');
        Route::post('mfa/setup', [AuthController::class, 'confirmMfa'])->middleware('throttle:20,1')->name('mfa.confirm');
    });

    Route::middleware(['auth:admin', 'admin.session'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/', [OverviewController::class, 'index'])->middleware('permission:stats.view,admin')->name('overview');

        Route::middleware('permission:servers.manage,admin')->group(function () {
            Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
            Route::get('servers/create', [ServerController::class, 'create'])->name('servers.create');
            Route::post('servers', [ServerController::class, 'store'])->name('servers.store');
            Route::get('servers/{server}', [ServerController::class, 'show'])->name('servers.show');
            Route::patch('servers/{server}', [ServerController::class, 'update'])->name('servers.update');
            Route::post('servers/{server}/enrollment-token', [ServerController::class, 'enrollmentToken'])->name('servers.token');
            Route::post('servers/{server}/provision', [ServerController::class, 'provision'])->name('servers.provision');
            Route::post('servers/{server}/{action}', [ServerController::class, 'action'])
                ->whereIn('action', ['verify', 'enable', 'maintenance', 'disable', 'decommission'])->name('servers.action');
        });

        Route::middleware('permission:codes.manage,admin')->group(function () {
            Route::get('codes', [AccessCodeController::class, 'index'])->name('codes.index');
            Route::post('codes', [AccessCodeController::class, 'store'])->name('codes.store');
            Route::get('codes/{accessCode}', [AccessCodeController::class, 'show'])->name('codes.show');
            Route::patch('codes/{accessCode}', [AccessCodeController::class, 'update'])->name('codes.update');
            Route::delete('codes/{accessCode}/devices/{publicId}', [AccessCodeController::class, 'removeDevice'])->name('codes.devices.destroy');
            Route::post('codes/{accessCode}/{action}', [AccessCodeController::class, 'action'])
                ->whereIn('action', ['suspend', 'unsuspend', 'revoke', 'regenerate'])->name('codes.action');
            Route::get('devices', [DeviceController::class, 'index'])->name('devices.index');
            Route::delete('devices/{publicId}', [DeviceController::class, 'revoke'])->name('devices.destroy');
        });

        Route::middleware('permission:audit.view,admin')->group(function () {
            Route::get('audit', [AuditController::class, 'audit'])->name('audit');
            Route::get('security', [AuditController::class, 'security'])->name('security');
            Route::post('security/{securityEvent}/resolve', [AuditController::class, 'resolve'])->name('security.resolve');
        });
    });
});
