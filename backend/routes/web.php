<?php

use App\Http\Controllers\Dashboard\AccessCodeController;
use App\Http\Controllers\Dashboard\AuditController;
use App\Http\Controllers\Dashboard\BillingController as DashboardBilling;
use App\Http\Controllers\Dashboard\AuthController;
use App\Http\Controllers\Dashboard\DeviceController;
use App\Http\Controllers\Dashboard\OverviewController;
use App\Http\Controllers\Dashboard\PrivacyController;
use App\Http\Controllers\Dashboard\ServerController;
use App\Http\Controllers\Portal\BillingController;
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
        // Phase 8: the signed-in code's subscription.
        Route::post('billing/cancel', [BillingController::class, 'cancel'])->name('billing.cancel');
        Route::post('billing/resume', [BillingController::class, 'resume'])->name('billing.resume');
        Route::get('invoices/{invoice}', [BillingController::class, 'invoice'])->name('invoice');
    });
    Route::get('pricing', [BillingController::class, 'pricing'])->name('pricing');
});

/*
| Phase 8 billing (Paystack). Purchase pages return 404 while billing is switched off.
*/
Route::prefix('billing')->name('billing.')->group(function () {
    Route::post('checkout', [BillingController::class, 'checkout'])->middleware('throttle:10,1,checkout')->name('checkout');
    Route::get('callback', [BillingController::class, 'callback'])->middleware('throttle:30,1,billing-callback')->name('callback');
    Route::post('trial', [BillingController::class, 'trial'])->middleware('throttle:5,10,trial')->name('trial');
    Route::get('trial/{plan}', [BillingController::class, 'showTrialClaim'])->middleware('signed')->name('trial.claim');
    Route::post('trial/{plan}', [BillingController::class, 'claimTrial'])->middleware(['signed', 'throttle:10,1,trial-claim'])->name('trial.confirm');
    Route::get('recover', [BillingController::class, 'showRecover'])->name('recover');
    Route::post('recover', [BillingController::class, 'recover'])->middleware('throttle:5,10,recover')->name('recover.request');
    Route::get('recover/{subscription}/{token}', [BillingController::class, 'showRecoverLink'])->middleware('throttle:20,1,recover-link')->name('recover.show');
    Route::post('recover/{subscription}/{token}', [BillingController::class, 'confirmRecover'])->middleware('throttle:10,1,recover-link')->name('recover.confirm');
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
            Route::post('servers/{server}/dedicated/{op}', [ServerController::class, 'dedicated'])
                ->whereIn('op', ['mark', 'assign', 'release'])->name('servers.dedicated');

            // Phase 7: Threat Protection lists and Double VPN routes.
            Route::get('privacy', [PrivacyController::class, 'index'])->name('privacy');
            Route::post('privacy/blocklists', [PrivacyController::class, 'storeList'])->name('privacy.lists.store');
            Route::post('privacy/blocklists/refresh', [PrivacyController::class, 'refresh'])->middleware('throttle:6,1')->name('privacy.lists.refresh');
            Route::patch('privacy/blocklists/{blocklist}', [PrivacyController::class, 'updateList'])->name('privacy.lists.update');
            Route::delete('privacy/blocklists/{blocklist}', [PrivacyController::class, 'destroyList'])->name('privacy.lists.destroy');
            Route::put('privacy/allowlist', [PrivacyController::class, 'allowlist'])->name('privacy.allowlist');
            Route::post('privacy/routes', [PrivacyController::class, 'storeRoute'])->name('privacy.routes.store');
            Route::patch('privacy/routes/{route}', [PrivacyController::class, 'updateRoute'])->name('privacy.routes.update');
            Route::delete('privacy/routes/{route}', [PrivacyController::class, 'destroyRoute'])->name('privacy.routes.destroy');
            Route::post('servers/{server}/{action}', [ServerController::class, 'action'])
                ->whereIn('action', ['verify', 'enable', 'maintenance', 'disable', 'decommission'])->name('servers.action');
        });

        Route::middleware('permission:codes.manage,admin')->group(function () {
            Route::get('codes', [AccessCodeController::class, 'index'])->name('codes.index');
            Route::get('codes-lookup', [AccessCodeController::class, 'lookup'])->name('codes.lookup');
            Route::post('codes', [AccessCodeController::class, 'store'])->name('codes.store');
            Route::get('codes/{accessCode}', [AccessCodeController::class, 'show'])->name('codes.show');
            Route::patch('codes/{accessCode}', [AccessCodeController::class, 'update'])->name('codes.update');
            Route::delete('codes/{accessCode}/devices/{publicId}', [AccessCodeController::class, 'removeDevice'])->name('codes.devices.destroy');
            Route::post('codes/{accessCode}/{action}', [AccessCodeController::class, 'action'])
                ->whereIn('action', ['suspend', 'unsuspend', 'revoke', 'regenerate'])->name('codes.action');
            Route::get('devices', [DeviceController::class, 'index'])->name('devices.index');
            Route::delete('devices/{publicId}', [DeviceController::class, 'revoke'])->name('devices.destroy');
        });

        // Phase 8: Settings → Access & Billing. Uses the codes permission (it decides who pays for codes).
        Route::middleware('permission:codes.manage,admin')->prefix('billing')->name('billing.')->group(function () {
            Route::get('/', [DashboardBilling::class, 'index'])->name('index');
            Route::put('settings', [DashboardBilling::class, 'updateSettings'])->name('settings');
            Route::post('plans', [DashboardBilling::class, 'storePlan'])->name('plans.store');
            Route::patch('plans/{plan}', [DashboardBilling::class, 'updatePlan'])->name('plans.update');
            Route::post('payments/{payment}/reverify', [DashboardBilling::class, 'reverify'])->middleware('throttle:20,1,reverify')->name('payments.reverify');
            Route::post('payments/{payment}/refund', [DashboardBilling::class, 'refund'])->name('payments.refund');
            Route::get('invoices/{invoice}', [DashboardBilling::class, 'invoice'])->name('invoice');
        });
        Route::post('codes/{accessCode}/billing/{action}', [DashboardBilling::class, 'codeAction'])
            ->middleware('permission:codes.manage,admin')->whereIn('action', ['comp', 'plan'])->name('codes.billing');

        Route::middleware('permission:audit.view,admin')->group(function () {
            Route::get('audit', [AuditController::class, 'audit'])->name('audit');
            Route::get('security', [AuditController::class, 'security'])->name('security');
            Route::post('security/{securityEvent}/resolve', [AuditController::class, 'resolve'])->name('security.resolve');
        });
    });
});
