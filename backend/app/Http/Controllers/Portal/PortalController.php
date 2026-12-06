<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Api\V1\AuthController as ApiAuth;
use App\Http\Controllers\Controller;
use App\Http\Middleware\PortalSession;
use App\Models\DeviceLinkToken;
use App\Models\SecurityEvent;
use App\Models\Server;
use App\Services\AccessCodes;
use App\Services\Connections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Customer web account: sign in with an access code, download and control the Chrome extension,
 * see devices and usage. Signing in here does not use a device slot.
 */
class PortalController extends Controller
{
    public function home(): Response|RedirectResponse
    {
        if (Auth::guard('portal')->check()) {
            return redirect()->route('portal.account');
        }

        // Live locations for the landing page: where the Chrome extension can connect (nothing sensitive).
        $locations = Server::available()->where('proxy_enabled', true)->with('city.country')->get()
            ->groupBy(fn (Server $sv) => $sv->city->country_code)
            ->map(fn ($g) => ['code' => $g->first()->city->country_code, 'name' => $g->first()->city->country->name,
                'cities' => $g->pluck('city.name')->unique()->sort()->values()])
            ->sortBy('name')->values();

        return Inertia::render('Portal/Home', ['locations' => $locations]);
    }

    public function login(Request $request, AccessCodes $codes): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64']]);
        // Shares the per-IP limits of the app sign-in endpoint.
        $ipKey = 'code-login:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($ipKey.':min', 5) || RateLimiter::tooManyAttempts($ipKey.':day', 20)) {
            throw ValidationException::withMessages(['code' => 'Too many attempts. Try again later.']);
        }
        $code = $codes->find($data['code']);
        if (! $code || ! $code->isUsable()) {
            RateLimiter::hit($ipKey.':min', 60);
            RateLimiter::hit($ipKey.':day', 86400);
            if (RateLimiter::attempts($ipKey.':day') === 20) {
                SecurityEvent::create(['type' => 'access_code_guessing', 'severity' => 'high',
                    'details' => ['ip_hash' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), 'via' => 'web']]);
            }
            throw ValidationException::withMessages(['code' => $code && $code->status !== 'active'
                ? 'This access code is '.($code->status === 'expired' || $code->expires_at?->isPast() ? 'expired' : $code->status).'.'
                : 'That access code is not valid.']);
        }
        RateLimiter::clear($ipKey.':min');
        $request->session()->regenerate();
        Auth::guard('portal')->login($code);
        $request->session()->put('portal_code_fp', PortalSession::fingerprint($code));
        $code->forceFill(['last_used_at' => now()])->save();

        return redirect()->route('portal.account');
    }

    public function account(Request $request): Response
    {
        $code = $request->user('portal');

        return Inertia::render('Portal/Account', [
            'access' => [
                'label' => $code->label,
                'hint' => $code->code_hint,
                'expires_at' => $code->expires_at,
                'device_limit' => $code->device_limit,
            ],
            'devices' => $code->devices()->where('status', 'active')->orderByDesc('last_seen_at')->get()
                ->map(fn ($d) => ApiAuth::deviceJsonStatic($d) + ['app_version' => $d->app_version]),
            'usage' => DB::table('usage_daily')->where('access_code_id', $code->id)
                ->where('date', '>=', now()->subDays(29)->toDateString())
                ->selectRaw('COALESCE(SUM(rx_bytes),0) as rx, COALESCE(SUM(tx_bytes),0) as tx')->first(),
            'billing' => BillingController::accountJson($code, app(\App\Services\Billing\Billing::class)),
            'extension' => [
                'download' => is_file((string) config('ashlab.extension.zip')),
                'store_url' => config('ashlab.extension.store_url'),
                'version' => self::extensionVersion(),
            ],
        ]);
    }

    /** One-time token the page hands to the extension so it can sign in without the code (JSON). */
    public function link(Request $request): JsonResponse
    {
        $code = $request->user('portal');
        $key = 'portal-link:'.$code->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response()->json(['message' => 'Too many attempts. Wait a minute and try again.'], 429);
        }
        RateLimiter::hit($key, 60);

        return response()->json(['link_token' => DeviceLinkToken::issue($code), 'expires_in' => DeviceLinkToken::TTL_MINUTES * 60]);
    }

    public function removeDevice(Request $request, Connections $connections, string $publicId): RedirectResponse
    {
        $device = $request->user('portal')->devices()->where('public_id', $publicId)->where('status', 'active')->firstOrFail();
        $connections->revokeDevice($device);

        return back()->with('success', "“{$device->name}” was signed out.");
    }

    public function download(): BinaryFileResponse
    {
        $zip = (string) config('ashlab.extension.zip');
        abort_unless(is_file($zip), 404);

        return response()->download($zip, 'ashlab-vpn-chrome-'.(self::extensionVersion() ?? 'latest').'.zip', [
            'Content-Type' => 'application/zip', 'Cache-Control' => 'no-store',
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('portal')->logout();
        $request->session()->forget('portal_code_fp');
        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return redirect()->route('portal.home');
    }

    private static function extensionVersion(): ?string
    {
        $manifest = base_path('../extension/manifest.json');
        $v = is_file($manifest) ? (json_decode((string) file_get_contents($manifest), true)['version'] ?? null) : null;

        return $v ?? (is_file($f = dirname((string) config('ashlab.extension.zip')).'/VERSION') ? trim((string) file_get_contents($f)) : null);
    }
}
