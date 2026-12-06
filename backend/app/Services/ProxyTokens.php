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
 * Claims must match node/internal/token (jti, sub, aud, iat, nbf, exp, and optional tp/nx/rl).
 */
class ProxyTokens
{
    /**
     * Token for the proxy on $server. With $exit set (Double VPN), the token also
     * carries a relay token for the exit node, which the entry node presents there.
     *
     * @return array{token:string, jti:string, expires_at:DateTimeImmutable}
     */
    public function issue(Device $device, Server $server, ?Server $exit = null): array
    {
        $ttl = (int) config('ashlab.proxy.token_ttl_minutes', 60);
        $now = new DateTimeImmutable;
        $exp = $now->modify("+{$ttl} minutes");
        $tp = $device->accessCode->threatProtection();

        $claims = ['tp' => $tp];
        if ($exit) {
            $inner = $this->sign($device, $exit, $now, $exp, ['tp' => $tp, 'rl' => true]);
            $claims['nx'] = ['h' => $exit->fqdn(), 'p' => (int) $exit->proxy_port, 't' => $inner];
        }
        $jti = (string) Str::ulid();
        $token = $this->build($jti, $device, $server, $now, $exp, $claims);
        ProxyToken::create(['jti' => $jti, 'device_id' => $device->id, 'server_id' => $server->id, 'expires_at' => $exp]);

        return ['token' => $token, 'jti' => $jti, 'expires_at' => $exp];
    }

    private function sign(Device $device, Server $server, DateTimeImmutable $now, DateTimeImmutable $exp, array $claims): string
    {
        $jti = (string) Str::ulid();
        $token = $this->build($jti, $device, $server, $now, $exp, $claims);
        ProxyToken::create(['jti' => $jti, 'device_id' => $device->id, 'server_id' => $server->id, 'expires_at' => $exp]);

        return $token;
    }

    /** Claims must match node/internal/token (tp, nx, rl are optional). */
    private function build(string $jti, Device $device, Server $server, DateTimeImmutable $now, DateTimeImmutable $exp, array $claims): string
    {
        $b = Builder::getPublic($this->secretKey())
            ->setJti($jti)
            ->setSubject($device->public_id)
            ->setAudience($server->hostname)
            ->setIssuedAt($now)
            ->setNotBefore($now->modify('-30 seconds'))
            ->setExpiration($exp);
        if (! empty($claims['tp'])) {
            $b = $b->with('tp', implode(',', $claims['tp'])); // string: this library encodes arrays as JSON objects
        }
        if (! empty($claims['nx'])) {
            $b = $b->with('nx', $claims['nx']);
        }
        if (! empty($claims['rl'])) {
            $b = $b->with('rl', true);
        }

        return $b->toString();
    }

    /** Revoke every live proxy token of these devices (nodes reject them within seconds). */
    public function revokeForDevices(iterable $deviceIds): void
    {
        $q = ProxyToken::whereIn('device_id', collect($deviceIds))->whereNull('revoked_at')->where('expires_at', '>', now());
        $servers = (clone $q)->distinct()->pluck('server_id');
        if ($servers->isEmpty()) {
            return;
        }
        $q->update(['revoked_at' => now()]);
        app(ServerRevisions::class)->bumpMany($servers);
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
