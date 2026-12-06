<?php

namespace App\Services;

use App\Models\Device;
use App\Models\ProxyToken;
use App\Models\Server;
use DateTimeImmutable;
use Illuminate\Support\Str;
use ParagonIE\Paseto\Builder;
use ParagonIE\Paseto\Keys\Version4\AsymmetricSecretKey;
use RuntimeException;

/**
 * Issues short-lived PASETO v4.public tokens for the browser proxy gateway.
 * Claims must match node/internal/token (jti, sub, aud, iat, nbf, exp).
 */
class ProxyTokens
{
    public function issue(Device $device, Server $server): array
    {
        $ttl = (int) config('ashlab.proxy.token_ttl_minutes', 60);
        $now = new DateTimeImmutable;
        $exp = $now->modify("+{$ttl} minutes");
        $jti = (string) Str::ulid();

        $token = Builder::getPublic($this->secretKey())
            ->setJti($jti)
            ->setSubject($device->public_id)
            ->setAudience($server->hostname)
            ->setIssuedAt($now)
            ->setNotBefore($now->modify('-30 seconds'))
            ->setExpiration($exp)
            ->toString();

        ProxyToken::create(['jti' => $jti, 'device_id' => $device->id, 'server_id' => $server->id, 'expires_at' => $exp]);

        return ['token' => $token, 'jti' => $jti, 'expires_at' => $exp];
    }

    /** @return list<string> hex public keys nodes should accept */
    public function verifyKeys(): array
    {
        $keys = [bin2hex($this->secretKey()->getPublicKey()->raw())];
        foreach (config('ashlab.proxy.previous_verify_keys', []) as $k) {
            if (preg_match('/^[0-9a-f]{64}$/i', trim($k))) {
                $keys[] = strtolower(trim($k));
            }
        }

        return array_values(array_unique($keys));
    }

    public function secretKey(): AsymmetricSecretKey
    {
        $hex = (string) config('ashlab.proxy.signing_key');
        if (! preg_match('/^[0-9a-f]{64}([0-9a-f]{64})?$/i', $hex)) {
            throw new RuntimeException('ASHLAB_PROXY_SIGNING_KEY is missing or malformed (run php artisan ashlab:proxy-key).');
        }

        return new AsymmetricSecretKey(hex2bin($hex));
    }

    public static function generateSecretHex(): string
    {
        return bin2hex(AsymmetricSecretKey::generate()->raw());
    }
}
