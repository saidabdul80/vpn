<?php

namespace App\Services;

use App\Models\AccessCode;
use App\Models\AdminUser;
use RuntimeException;

/**
 * Generates and looks up access codes. Plain codes are never stored: only an
 * HMAC-SHA256 with a server-side pepper (kept outside the database).
 */
class AccessCodes
{
    /** 32 unambiguous characters (no 0/O/1/I) → 5 bits each; 20 characters ≈ 100 bits. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function generate(): string
    {
        $len = (int) config('ashlab.access_codes.length', 20);
        $s = '';
        for ($i = 0; $i < $len; $i++) {
            $s .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return implode('-', str_split($s, 5));
    }

    public function normalize(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
    }

    public function hash(string $code): string
    {
        $pepper = (string) config('ashlab.access_codes.pepper');
        if (strlen($pepper) < 16) {
            throw new RuntimeException('ASHLAB_ACCESS_CODE_PEPPER is not configured.');
        }

        return hash_hmac('sha256', $this->normalize($code), $pepper);
    }

    /**
     * @param  array{label:string, device_limit?:int, expires_at?:mixed, features?:array, source?:string, is_complimentary?:bool}  $attrs
     * @return array{0: AccessCode, 1: string} the model and the plain code (show it once)
     */
    public function create(array $attrs, ?AdminUser $by = null): array
    {
        $plain = $this->generate();
        $code = AccessCode::create([
            'label' => $attrs['label'],
            'code_hash' => $this->hash($plain),
            'code_hint' => substr($this->normalize($plain), -4),
            'device_limit' => $attrs['device_limit'] ?? config('ashlab.access_codes.default_device_limit'),
            'expires_at' => $attrs['expires_at'] ?? null,
            'features' => $attrs['features'] ?? null, // null = plan or default features
            'source' => $attrs['source'] ?? 'admin',
            'is_complimentary' => $attrs['is_complimentary'] ?? true,
            'status' => 'active',
            'created_by' => $by?->id,
        ]);

        return [$code, $plain];
    }

    /** Replace a code's secret (e.g. after it leaked). Existing sessions are revoked by the caller. */
    public function regenerate(AccessCode $code): string
    {
        $plain = $this->generate();
        $code->forceFill(['code_hash' => $this->hash($plain), 'code_hint' => substr($this->normalize($plain), -4)])->save();

        return $plain;
    }

    public function find(string $plain): ?AccessCode
    {
        $n = $this->normalize($plain);
        if (strlen($n) < 16 || strlen($n) > 64) {
            return null;
        }

        return AccessCode::where('code_hash', $this->hash($n))->first();
    }
}
