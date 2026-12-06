<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Services\AdminMfa;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dashboard sign-in: password → TOTP (or recovery code) → session.
 * An admin without MFA is taken to enrolment and must sign in again afterwards.
 * Between steps only a short-lived "pending" marker is kept in the session; the admin is not logged in.
 */
class AuthController extends Controller
{
    private const PENDING_TTL = 300;

    public function __construct(private AdminMfa $mfa) {}

    public function showLogin(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $key = $this->throttleKey($data['email'], $request);
        $this->ensureNotThrottled($key);

        $admin = AdminUser::where('email', strtolower($data['email']))->first();
        if (! $admin || $admin->status !== 'active' || ! Hash::check($data['password'], $admin->password)) {
            RateLimiter::hit($key, 900);
            throw ValidationException::withMessages(['email' => 'Invalid email or password.']);
        }
        $request->session()->regenerate();
        $request->session()->put('admin_pending', ['id' => $admin->id, 'at' => time(), 'mfa' => $admin->hasMfa()]);

        return $admin->hasMfa() ? redirect()->route('admin.login.otp') : redirect()->route('admin.mfa.setup');
    }

    public function showOtp(Request $request): Response|RedirectResponse
    {
        if (! $this->pending($request, true)) {
            return redirect()->route('admin.login');
        }

        return Inertia::render('Auth/Otp');
    }

    public function verifyOtp(Request $request): RedirectResponse
    {
        $admin = $this->pending($request, true);
        if (! $admin) {
            return redirect()->route('admin.login')->with('error', 'Sign-in expired. Start again.');
        }
        $data = $request->validate(['otp' => ['required', 'string', 'max:32']]);
        $key = $this->throttleKey($admin->email, $request);
        $this->ensureNotThrottled($key, 'otp');
        if (! $this->mfa->check($admin, $data['otp'])) {
            RateLimiter::hit($key, 900);
            throw ValidationException::withMessages(['otp' => 'That code is not valid.']);
        }
        RateLimiter::clear($key);
        $request->session()->forget('admin_pending');
        Auth::guard('admin')->login($admin);
        $request->session()->regenerate();
        $request->session()->put('admin_login_at', now()->getTimestamp());
        $admin->forceFill(['last_login_at' => now()])->save();
        Audit::log($admin, 'admin.login', null, ['via' => 'dashboard']);

        return redirect()->intended(route('admin.overview'));
    }

    public function showMfaSetup(Request $request): Response|RedirectResponse
    {
        $admin = $this->pending($request, false);
        if (! $admin) {
            return redirect()->route('admin.login');
        }
        // Keep the same secret across reloads of this page.
        $setup = $request->session()->get('admin_mfa_setup');
        if (! $setup || $setup['id'] !== $admin->id) {
            $setup = ['id' => $admin->id] + $this->mfa->begin($admin);
            $request->session()->put('admin_mfa_setup', $setup);
        }

        return Inertia::render('Auth/MfaSetup', ['secret' => $setup['secret'], 'otpauth_uri' => $setup['otpauth_uri'], 'email' => $admin->email]);
    }

    public function confirmMfa(Request $request): RedirectResponse
    {
        $admin = $this->pending($request, false);
        if (! $admin) {
            return redirect()->route('admin.login')->with('error', 'Sign-in expired. Start again.');
        }
        $data = $request->validate(['otp' => ['required', 'digits:6']]);
        $codes = $this->mfa->confirm($admin, $data['otp']);
        if ($codes === null) {
            throw ValidationException::withMessages(['otp' => 'That code is not valid. Check the time on your phone.']);
        }
        $request->session()->forget(['admin_pending', 'admin_mfa_setup']);

        return redirect()->route('admin.login')
            ->with('success', 'Two-factor authentication is on. Sign in again with a code from your app.')
            ->with('secret', ['type' => 'recovery_codes', 'items' => $codes]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Audit::log($request->user('admin'), 'admin.logout');
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }

    private function pending(Request $request, bool $withMfa): ?AdminUser
    {
        $p = $request->session()->get('admin_pending');
        if (! $p || time() - $p['at'] > self::PENDING_TTL || $p['mfa'] !== $withMfa) {
            return null;
        }
        $admin = AdminUser::find($p['id']);

        return $admin && $admin->status === 'active' && $admin->hasMfa() === $withMfa ? $admin : null;
    }

    private function throttleKey(string $email, Request $request): string
    {
        return 'admin-login:'.sha1(strtolower($email).'|'.$request->ip());
    }

    private function ensureNotThrottled(string $key, string $field = 'email'): void
    {
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([$field => 'Too many attempts. Try again in '.ceil(RateLimiter::availableIn($key) / 60).' minutes.']);
        }
    }
}
