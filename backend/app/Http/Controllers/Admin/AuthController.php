<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Admin login: password + TOTP (or a one-time recovery code). An admin without
 * MFA only gets a token that can enrol MFA; nothing else.
 */
class AuthController extends Controller
{
    public function __construct(private Google2FA $totp) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'otp' => ['nullable', 'string', 'max:32'],
        ]);
        $key = 'admin-login:'.sha1(strtolower($data['email']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['message' => 'Too many attempts. Try again later.'], 429);
        }
        $admin = AdminUser::where('email', strtolower($data['email']))->first();
        if (! $admin || $admin->status !== 'active' || ! Hash::check($data['password'], $admin->password)) {
            RateLimiter::hit($key, 900);

            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if (! $admin->hasMfa()) {
            $token = $admin->createToken('admin-mfa-setup', ['mfa-setup'], now()->addMinutes(15))->plainTextToken;

            return response()->json(['mfa_setup_required' => true, 'access_token' => $token]);
        }
        if (empty($data['otp']) || ! $this->checkSecondFactor($admin, $data['otp'])) {
            RateLimiter::hit($key, 900);

            return response()->json(['message' => 'Invalid credentials.', 'mfa_required' => true], 401);
        }
        RateLimiter::clear($key);
        $admin->forceFill(['last_login_at' => now()])->save();
        Audit::log($admin, 'admin.login');
        $exp = now()->addMinutes((int) config('ashlab.tokens.admin_ttl_minutes'));

        return response()->json([
            'access_token' => $admin->createToken('admin', ['admin'], $exp)->plainTextToken,
            'expires_at' => $exp->toIso8601String(),
            'roles' => $admin->getRoleNames(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(null, 204);
    }

    /** Step 1: create a TOTP secret (shown once as an otpauth URI for the authenticator app). */
    public function mfaSetup(Request $request): JsonResponse
    {
        $admin = $request->user();
        if ($admin->hasMfa()) {
            return response()->json(['message' => 'MFA is already enabled.'], 409);
        }
        $secret = $this->totp->generateSecretKey(32);
        $admin->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => null])->save();

        return response()->json([
            'secret' => $secret,
            'otpauth_uri' => $this->totp->getQRCodeUrl('Ashlab VPN Admin', $admin->email, $secret),
        ]);
    }

    /** Step 2: confirm with a current code; returns recovery codes once. Log in again afterwards. */
    public function mfaConfirm(Request $request): JsonResponse
    {
        $admin = $request->user();
        $data = $request->validate(['otp' => ['required', 'digits:6']]);
        if ($admin->hasMfa() || ! $admin->mfa_secret || ! $this->totp->verifyKey($admin->mfa_secret, $data['otp'], 1)) {
            return response()->json(['message' => 'Invalid code.'], 422);
        }
        $codes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)));
        $admin->forceFill([
            'mfa_confirmed_at' => now(),
            'mfa_recovery_codes' => $codes->map(fn ($c) => Hash::make($c))->all(),
        ])->save();
        $admin->tokens()->delete();
        Audit::log($admin, 'admin.mfa_enabled');

        return response()->json(['recovery_codes' => $codes, 'message' => 'MFA enabled. Log in again with your code.']);
    }

    private function checkSecondFactor(AdminUser $admin, string $otp): bool
    {
        if (preg_match('/^\d{6}$/', $otp)) {
            return (bool) $this->totp->verifyKeyNewer($admin->mfa_secret, $otp, (int) cache()->get("admin-otp-ts:{$admin->id}", 0), 1)
                && $this->rememberOtp($admin);
        }
        $codes = $admin->mfa_recovery_codes ?? [];
        foreach ($codes as $i => $hash) {
            if (Hash::check(strtoupper($otp), $hash)) {
                unset($codes[$i]);
                $admin->forceFill(['mfa_recovery_codes' => array_values($codes)])->save();
                Audit::log($admin, 'admin.recovery_code_used', null, ['remaining' => count($codes)]);

                return true;
            }
        }

        return false;
    }

    /** Prevent replaying the same TOTP code within its time window. */
    private function rememberOtp(AdminUser $admin): bool
    {
        cache()->put("admin-otp-ts:{$admin->id}", (int) floor(time() / 30), now()->addMinutes(5));

        return true;
    }
}
