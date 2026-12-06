<?php

namespace App\Services\Billing;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Minimal Paystack API client (https://paystack.com/docs/api). Amounts are in the currency's minor unit. */
class Paystack
{
    public function configured(): bool
    {
        return (bool) preg_match('/^sk_(test|live)_[A-Za-z0-9]+$/', (string) config('services.paystack.secret_key'));
    }

    public function isLiveKey(): bool
    {
        return str_starts_with((string) config('services.paystack.secret_key'), 'sk_live_');
    }

    /** @return array{authorization_url:string, access_code:string, reference:string} */
    public function initialize(array $params): array
    {
        return $this->call('post', '/transaction/initialize', $params);
    }

    /** Full transaction record. Callers must check status, amount, currency and reference themselves. */
    public function verify(string $reference): array
    {
        return $this->call('get', '/transaction/verify/'.rawurlencode($reference));
    }

    /** Charge a saved card (renewals). */
    public function chargeAuthorization(array $params): array
    {
        return $this->call('post', '/transaction/charge_authorization', $params);
    }

    public function refund(string $reference, ?int $amountMinor = null): array
    {
        return $this->call('post', '/refund', array_filter(['transaction' => $reference, 'amount' => $amountMinor]));
    }

    /** x-paystack-signature is HMAC-SHA512 of the raw body with the secret key. */
    public function validSignature(string $rawBody, ?string $signature): bool
    {
        if (! $this->configured() || ! $signature) {
            return false;
        }

        return hash_equals(hash_hmac('sha512', $rawBody, (string) config('services.paystack.secret_key')), strtolower($signature));
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Paystack is not configured (PAYSTACK_SECRET_KEY).');
        }

        return Http::baseUrl(rtrim(config('services.paystack.base_url'), '/'))
            ->withToken((string) config('services.paystack.secret_key'))
            ->acceptJson()->asJson()->timeout(30)->retry(2, 500, throw: false);
    }

    private function call(string $method, string $path, array $data = []): array
    {
        $res = $method === 'get' ? $this->http()->get($path) : $this->http()->post($path, $data);
        $json = $res->json();
        if (! $res->successful() || ! is_array($json) || ($json['status'] ?? false) !== true) {
            throw new PaystackException(is_array($json) && isset($json['message']) ? (string) $json['message'] : 'Paystack error (HTTP '.$res->status().')', $res->status());
        }

        return (array) ($json['data'] ?? []);
    }
}
