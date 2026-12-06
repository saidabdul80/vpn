<?php

namespace App\Services;

use App\Models\AdminUser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** TOTP enrolment and second-factor checks for admins (shared by the admin API and the dashboard). */
class AdminMfa
{
    public function __construct(private Google2FA $totp) {}

    /** @return array{secret:string, otpauth_uri:string} */
    public function begin(AdminUser $admin): array
    {
        $secret = $this->totp->generateSecretKey(32);
        $admin->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => null])->save();

        return ['secret' => $secret, 'otpauth_uri' => $this->totp->getQRCodeUrl('Ashlab VPN Admin', $admin->email, $secret)];
    }

    /** @return list<string>|null recovery codes (shown once), or null if the code is wrong */
    public function confirm(AdminUser $admin, string $otp): ?array
    {
        if ($admin->hasMfa() || ! $admin->mfa_secret || ! $this->totp->verifyKey($admin->mfa_secret, $otp, 1)) {
            return null;
        }
        $codes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
        $admin->forceFill([
            'mfa_confirmed_at' => now(),
            'mfa_recovery_codes' => array_map(fn ($c) => Hash::make($c), $codes),
        ])->save();
        $admin->tokens()->delete();
        Audit::log($admin, 'admin.mfa_enabled');

        return $codes;
    }

    /** Check a 6-digit TOTP (not replayable) or a single-use recovery code. */
    public function check(AdminUser $admin, string $otp): bool
    {
        $otp = trim($otp);
        if (preg_match('/^\d{6}$/', $otp)) {
            $last = (int) cache()->get("admin-otp-ts:{$admin->id}", 0);
            $ts = $this->totp->verifyKeyNewer($admin->mfa_secret, $otp, $last, 1);
            if ($ts === false) {
                return false;
            }
            cache()->put("admin-otp-ts:{$admin->id}", $ts === true ? (int) floor(time() / 30) : (int) $ts, now()->addMinutes(5));

            return true;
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
}
