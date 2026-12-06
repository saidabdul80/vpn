<?php

namespace App\Services\Billing;

use App\Exceptions\ConflictException;
use App\Mail\BillingMail;
use App\Models\AccessCode;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Services\AccessCodes;
use App\Services\Connections;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Optional billing (Phase 8, Paystack only). A purchased access code is only
 * created or extended after this server called Paystack's verify endpoint and
 * the reference, amount and currency matched: never from a webhook body or a
 * browser redirect alone.
 */
class Billing
{
    public const SETTINGS = [
        'billing.enabled' => false,
        'billing.grace_days' => 3,
        'billing.business_name' => 'Ashlab Technologies',
        'billing.business_address' => '',
        'billing.support_email' => '',
    ];

    public function __construct(private Settings $settings, private Paystack $paystack, private AccessCodes $codes, private Connections $connections) {}

    // ---- Settings -------------------------------------------------------------------------

    public function setting(string $key): mixed
    {
        return $this->settings->get($key, self::SETTINGS[$key] ?? null);
    }

    /** Billing is live only when the admin switched it on and Paystack keys are configured. */
    public function enabled(): bool
    {
        return (bool) $this->setting('billing.enabled') && $this->paystack->configured();
    }

    public function graceDays(): int
    {
        return max(0, (int) $this->setting('billing.grace_days'));
    }

    /** What clients need to show or hide purchase UI. */
    public function publicConfig(): array
    {
        $on = $this->enabled();

        return [
            'enabled' => $on,
            'providers' => $on ? ['paystack'] : [],
            'currencies' => $on ? PlanPrice::where('active', true)->whereHas('plan', fn ($q) => $q->where('active', true)->where('is_public', true))
                ->distinct()->orderBy('currency')->pluck('currency')->values() : [],
            'pricing_url' => $on ? route('portal.pricing') : null,
        ];
    }

    /** Public, active plans with active prices (for the pricing page and the API). */
    public function publicPlans()
    {
        return Plan::where('active', true)->where('is_public', true)->orderBy('sort_order')->orderBy('id')
            ->with(['prices' => fn ($q) => $q->where('active', true)->orderBy('currency')])->get()
            ->filter(fn (Plan $p) => $p->prices->isNotEmpty())->values();
    }

    // ---- Checkout ------------------------------------------------------------------------

    /**
     * Start a Paystack checkout. With $code, the payment renews that code (same code keeps working);
     * without, a new code is generated after payment.
     *
     * @return array{0: Payment, 1: string} the payment and the Paystack URL to send the buyer to
     */
    public function checkout(PlanPrice $price, string $email, ?AccessCode $code = null): array
    {
        $this->ensure($this->enabled(), 'Purchases are not available right now.');
        $price->loadMissing('plan');
        $plan = $price->plan;
        $this->ensure($price->active && $plan->active, 'This plan is not available.');
        if ($code) {
            $this->ensure(! $code->is_complimentary, 'This access code is free and does not need renewing.');
            $this->ensure($code->status !== 'revoked', 'This access code was revoked.');
        } else {
            $this->ensure($plan->is_public, 'This plan is not available.');
        }

        $payment = Payment::create([
            'subscription_id' => $code?->subscription?->id, 'access_code_id' => $code?->id,
            'plan_id' => $plan->id, 'plan_price_id' => $price->id, 'provider' => 'paystack',
            'reference' => 'ash_'.Str::lower((string) Str::ulid()), 'purpose' => $code ? 'renew' : 'new',
            'email' => strtolower(trim($email)), 'amount_minor' => $price->amount_minor, 'currency' => $price->currency, 'status' => 'pending',
        ]);
        try {
            $init = $this->paystack->initialize([
                'email' => $payment->email, 'amount' => $payment->amount_minor, 'currency' => $payment->currency,
                'reference' => $payment->reference, 'callback_url' => route('billing.callback'),
                'metadata' => ['payment_id' => $payment->id, 'purpose' => $payment->purpose, 'plan' => $plan->code,
                    'cancel_action' => route('portal.pricing')],
            ]);
        } catch (Throwable $e) {
            $payment->forceFill(['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 255)])->save();
            Log::warning('paystack initialize failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);
            throw new ConflictException('The payment page could not be opened. Please try again in a minute.');
        }

        return [$payment, (string) $init['authorization_url']];
    }

    // ---- Verification (callback, webhook, renewals, admin re-verify) -----------------------

    /** Verify a payment with Paystack and apply it once. Safe to call any number of times. */
    public function process(string $reference): ?Payment
    {
        $payment = Payment::where('reference', $reference)->first();
        if (! $payment || in_array($payment->status, ['success', 'refunded'], true)) {
            return $payment;
        }
        try {
            $tx = $this->paystack->verify($reference);
        } catch (PaystackException $e) {
            Log::warning('paystack verify failed', ['reference' => $reference, 'error' => $e->getMessage()]);

            return $payment;
        }

        $mail = [];
        $payment = DB::transaction(function () use ($payment, $tx, &$mail) {
            $p = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if (in_array($p->status, ['success', 'refunded'], true)) {
                return $p;
            }
            $status = (string) ($tx['status'] ?? '');
            $expected = $p->amount_minor;
            $matches = ($tx['reference'] ?? null) === $p->reference
                && strtoupper((string) ($tx['currency'] ?? '')) === $p->currency
                && (int) ($tx['requested_amount'] ?? $tx['amount'] ?? -1) === $expected
                && (int) ($tx['amount'] ?? -1) >= $expected;
            if ($status === 'success' && ! $matches) {
                Log::error('paystack verify mismatch', ['payment' => $p->id, 'reference' => $p->reference]);
                $p->forceFill(['status' => 'failed', 'failure_reason' => 'Amount, currency or reference did not match.', 'verified_at' => now()])->save();

                return $p;
            }
            if ($status === 'success') {
                $mail = $this->apply($p, $tx);
            } elseif (in_array($status, ['failed', 'abandoned', 'reversed'], true)) {
                $p->forceFill(['status' => $status === 'reversed' ? 'failed' : $status, 'verified_at' => now(),
                    'failure_reason' => mb_substr((string) ($tx['gateway_response'] ?? $status), 0, 255)])->save();
            }

            return $p;
        });
        foreach ($mail as $m) {
            $this->mail(...$m);
        }

        return $payment;
    }

    /** Apply a verified, matching payment. Runs inside process()'s transaction. @return list<array> mails to send after commit */
    private function apply(Payment $p, array $tx): array
    {
        $plan = Plan::findOrFail($p->plan_id);
        $auth = (array) ($tx['authorization'] ?? []);
        $reusable = ($auth['reusable'] ?? false) === true && ! empty($auth['authorization_code']);
        $mails = [];
        $plain = null;

        if ($p->purpose === 'new') {
            [$code, $plain] = $this->codes->create([
                'label' => $plan->name.' (purchased)', 'device_limit' => $plan->device_limit,
                'source' => 'purchase', 'is_complimentary' => false,
            ]);
            $code->forceFill(['plan_id' => $plan->id])->save();
            $sub = Subscription::create([
                'access_code_id' => $code->id, 'plan_id' => $plan->id, 'plan_price_id' => $p->plan_price_id,
                'buyer_email' => $p->email, 'status' => 'active', 'auto_renew' => $reusable, 'provider' => 'paystack',
            ]);
            $start = now();
        } else {
            $code = AccessCode::lockForUpdate()->findOrFail($p->access_code_id);
            $sub = $code->subscription ?: Subscription::create([
                'access_code_id' => $code->id, 'plan_id' => $plan->id, 'plan_price_id' => $p->plan_price_id,
                'buyer_email' => $p->email, 'status' => 'active', 'provider' => 'paystack',
            ]);
            $start = $sub->current_period_end && $sub->current_period_end->isFuture() && $sub->status !== 'trialing'
                ? $sub->current_period_end->copy() : now();
            if ($p->purpose === 'renew' && $reusable) {
                $sub->auto_renew = true; // paying again by card opts back in to renewals
                $sub->cancelled_at = null;
            }
        }

        $end = $start->copy()->addDays($plan->duration_days);
        $sub->forceFill([
            'plan_id' => $plan->id, 'plan_price_id' => $p->plan_price_id, 'status' => 'active',
            'current_period_start' => $start, 'current_period_end' => $end,
            'renewal_failures' => 0, 'next_renewal_attempt_at' => null,
        ]);
        if ($reusable) {
            $sub->authorization = ['authorization_code' => $auth['authorization_code'], 'signature' => $auth['signature'] ?? null,
                'email' => strtolower((string) ($tx['customer']['email'] ?? $p->email))];
            $sub->card_summary = trim(($auth['card_type'] ?? $auth['brand'] ?? 'card').' •••• '.($auth['last4'] ?? ''));
        }
        $sub->save();

        $code->forceFill([
            'plan_id' => $plan->id, 'device_limit' => max($plan->device_limit, 1), 'is_complimentary' => false,
            'expires_at' => $end->copy()->addDays($this->graceDays()),
            'status' => $code->status === 'expired' ? 'active' : $code->status,
        ])->save();

        $p->forceFill([
            'status' => 'success', 'subscription_id' => $sub->id, 'access_code_id' => $code->id,
            'paid_at' => isset($tx['paid_at']) ? Carbon::parse($tx['paid_at']) : now(), 'verified_at' => now(),
            'provider_transaction_id' => isset($tx['id']) ? (string) $tx['id'] : null, 'channel' => $tx['channel'] ?? null,
            'code_ciphertext' => $plain ? Crypt::encryptString($plain) : null,
        ])->save();
        $invoice = $this->invoice($p, $plan, $start, $end);

        if ($plain) {
            $mails[] = [$p->email, 'Your Ashlab VPN access code', [
                'Thank you for your purchase of '.$plan->name.'. Here is your access code. Keep it private: anyone with it can use your plan.',
                'Valid until '.$end->toFormattedDayDateString().($sub->auto_renew ? ', renewing automatically.' : '.'),
                'Invoice '.$invoice->number.' is available from your account page.',
            ], ['url' => route('portal.home'), 'label' => 'Sign in to your account'], $plain];
        } else {
            $mails[] = [$p->email, 'Payment received: '.$invoice->number, [
                'We received your payment for '.$plan->name.'. Your access code now runs until '.$end->toFormattedDayDateString().'.',
                'Your access code has not changed.',
            ], ['url' => route('portal.home'), 'label' => 'View your account'], null];
        }

        return $mails;
    }

    private function invoice(Payment $p, Plan $plan, Carbon $start, Carbon $end): Invoice
    {
        $inv = Invoice::create([
            'payment_id' => $p->id, 'subscription_id' => $p->subscription_id, 'number' => 'tmp-'.Str::random(12),
            'issued_at' => now(), 'buyer_email' => $p->email, 'currency' => $p->currency, 'amount_minor' => $p->amount_minor,
            'lines' => [['description' => "{$plan->name}: {$start->toDateString()} to {$end->toDateString()}", 'amount_minor' => $p->amount_minor]],
        ]);
        $inv->forceFill(['number' => sprintf('ASH-%s-%06d', now()->format('Y'), $inv->id)])->save();

        return $inv;
    }

    /** The new code of a successful purchase, once; later calls return null. */
    public function revealCode(Payment $payment): ?string
    {
        return DB::transaction(function () use ($payment) {
            $p = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $p->code_ciphertext) {
                return null;
            }
            $plain = Crypt::decryptString($p->code_ciphertext);
            $p->forceFill(['code_ciphertext' => null])->save();

            return $plain;
        });
    }

    // ---- Renewals and expiry (scheduled) ---------------------------------------------------

    /** Charge saved cards for subscriptions ending within a day. @return array{charged:int, failed:int} */
    public function renewDue(): array
    {
        $out = ['charged' => 0, 'failed' => 0];
        if (! $this->enabled()) {
            return $out;
        }
        $due = Subscription::whereIn('status', ['active', 'past_due'])->where('auto_renew', true)->whereNotNull('authorization')
            ->where('current_period_end', '<=', now()->addDay())
            ->where(fn ($q) => $q->whereNull('next_renewal_attempt_at')->orWhere('next_renewal_attempt_at', '<=', now()))
            ->whereHas('accessCode', fn ($q) => $q->where('is_complimentary', false)->whereNotIn('status', ['revoked', 'suspended']))
            ->with(['plan', 'price'])->get();
        foreach ($due as $sub) {
            $this->renew($sub) ? $out['charged']++ : $out['failed']++;
        }

        return $out;
    }

    public function renew(Subscription $sub): bool
    {
        $price = ($sub->price && $sub->price->active) ? $sub->price
            : PlanPrice::where('plan_id', $sub->plan_id)->where('active', true)->orderByRaw('currency = ? desc', [$sub->price?->currency ?? 'NGN'])->first();
        if (! $price || ! $sub->plan->active || ! $sub->canAutoRenew()) {
            $sub->forceFill(['auto_renew' => false])->save();

            return false;
        }
        $payment = Payment::create([
            'subscription_id' => $sub->id, 'access_code_id' => $sub->access_code_id, 'plan_id' => $sub->plan_id, 'plan_price_id' => $price->id,
            'provider' => 'paystack', 'reference' => 'ash_'.Str::lower((string) Str::ulid()), 'purpose' => 'auto_renew',
            'email' => $sub->buyer_email, 'amount_minor' => $price->amount_minor, 'currency' => $price->currency, 'status' => 'pending',
        ]);
        try {
            $this->paystack->chargeAuthorization([
                'authorization_code' => $sub->authorization['authorization_code'],
                'email' => $sub->authorization['email'] ?? $sub->buyer_email,
                'amount' => $payment->amount_minor, 'currency' => $payment->currency, 'reference' => $payment->reference,
                'metadata' => ['payment_id' => $payment->id, 'purpose' => 'auto_renew'],
            ]);
        } catch (PaystackException $e) {
            $payment->forceFill(['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 255)])->save();
        }
        $payment = $this->process($payment->reference) ?? $payment;
        if ($payment->status === 'success') {
            return true;
        }
        if ($payment->status === 'pending') {
            // Some charges settle later; the webhook or the next run picks the result up.
            $sub->forceFill(['next_renewal_attempt_at' => now()->addHours(6)])->save();

            return false;
        }
        $sub->forceFill([
            'renewal_failures' => $sub->renewal_failures + 1, 'next_renewal_attempt_at' => now()->addDay(),
            'status' => $sub->current_period_end->isPast() ? 'past_due' : $sub->status,
        ])->save();
        if ($sub->renewal_failures === 1) {
            $this->mail($sub->buyer_email, 'We could not renew your Ashlab VPN plan', [
                "Charging your saved card ({$sub->card_summary}) for {$sub->plan->name} did not work. We will try again daily.",
                'To keep your access without interruption, renew with another card from your account page.',
            ], ['url' => route('portal.home'), 'label' => 'Renew now'], null);
        }

        return false;
    }

    /** Subscriptions whose access ended (code expiry itself is done by ashlab:maintain). */
    public function expireLapsed(): int
    {
        $n = 0;
        foreach (Subscription::whereIn('status', Subscription::LIVE)->where('current_period_end', '<', now()->subDays($this->graceDays()))->get() as $sub) {
            $sub->forceFill(['status' => 'expired'])->save();
            $n++;
        }

        return $n;
    }

    // ---- Customer actions -------------------------------------------------------------------

    public function cancel(Subscription $sub): void
    {
        $sub->forceFill(['auto_renew' => false, 'cancelled_at' => now()])->save();
    }

    public function resume(Subscription $sub): void
    {
        $this->ensure($sub->canAutoRenew(), 'Pay once with a card to turn automatic renewal on.');
        $this->ensure(in_array($sub->status, Subscription::LIVE, true), 'This subscription has ended. Renew it instead.');
        $sub->forceFill(['auto_renew' => true, 'cancelled_at' => null, 'next_renewal_attempt_at' => null])->save();
    }

    // ---- Free trials ------------------------------------------------------------------------

    public function emailHash(string $email): string
    {
        return hash_hmac('sha256', strtolower(trim($email)), (string) config('ashlab.access_codes.pepper'));
    }

    /** Email a one-time link that creates the trial code (proves the address; one trial per address). */
    public function requestTrial(Plan $plan, string $email): void
    {
        $this->ensure($this->enabled() && $plan->active && $plan->is_public && $plan->trial_days > 0, 'Free trials are not available.');
        if (DB::table('trial_claims')->where('email_hash', $this->emailHash($email))->exists()) {
            return; // same response either way; nothing is sent
        }
        $url = URL::temporarySignedRoute('billing.trial.claim', now()->addHours((int) config('ashlab.billing.trial_link_hours')),
            ['plan' => $plan->id, 'email' => strtolower(trim($email))]);
        $this->mail($email, 'Start your free Ashlab VPN trial', [
            "Click below to get your access code for a {$plan->trial_days}-day free trial of {$plan->name}. No card needed.",
            'If you did not ask for this, ignore this email.',
        ], ['url' => $url, 'label' => 'Get my trial code'], null);
    }

    /** @return string|null the new plain code, or null if this address already had a trial */
    public function claimTrial(Plan $plan, string $email): ?string
    {
        $this->ensure($this->enabled() && $plan->active && $plan->trial_days > 0, 'Free trials are not available.');

        return DB::transaction(function () use ($plan, $email) {
            $hash = $this->emailHash($email);
            if (DB::table('trial_claims')->where('email_hash', $hash)->lockForUpdate()->exists()) {
                return null;
            }
            [$code, $plain] = $this->codes->create(['label' => $plan->name.' (trial)', 'device_limit' => $plan->device_limit,
                'source' => 'purchase', 'is_complimentary' => false]);
            $end = now()->addDays($plan->trial_days);
            $code->forceFill(['plan_id' => $plan->id, 'expires_at' => $end])->save();
            Subscription::create(['access_code_id' => $code->id, 'plan_id' => $plan->id, 'buyer_email' => strtolower(trim($email)),
                'status' => 'trialing', 'current_period_start' => now(), 'current_period_end' => $end, 'auto_renew' => false]);
            DB::table('trial_claims')->insert(['email_hash' => $hash, 'access_code_id' => $code->id, 'created_at' => now(), 'updated_at' => now()]);

            return $plain;
        });
    }

    // ---- Code recovery ----------------------------------------------------------------------

    /** Email a single-use link for each live subscription bought with this address. Silent if none. */
    public function requestRecovery(string $email): void
    {
        $email = strtolower(trim($email));
        foreach (Subscription::where('buyer_email', $email)->whereIn('status', Subscription::LIVE)->with('plan')->get() as $sub) {
            $token = Str::random(48);
            $sub->forceFill(['recovery_token_hash' => hash('sha256', $token),
                'recovery_expires_at' => now()->addMinutes((int) config('ashlab.billing.recovery_link_minutes'))])->save();
            $this->mail($email, 'Recover your Ashlab VPN access code', [
                "Someone asked to recover the access code for your {$sub->plan->name} plan.",
                'Opening the link issues a new code: the old one stops working and your devices are signed out. The link works once, for one hour.',
                'If this was not you, ignore this email: nothing changes.',
            ], ['url' => route('billing.recover.show', ['subscription' => $sub->id, 'token' => $token]), 'label' => 'Get a new code'], null);
        }
    }

    public function validRecovery(Subscription $sub, string $token): bool
    {
        return $sub->recovery_token_hash && $sub->recovery_expires_at?->isFuture()
            && hash_equals($sub->recovery_token_hash, hash('sha256', $token));
    }

    /** Replace the code's secret (single use). @return string the new plain code */
    public function recover(Subscription $sub, string $token): string
    {
        return DB::transaction(function () use ($sub, $token) {
            $s = Subscription::whereKey($sub->id)->lockForUpdate()->first();
            $this->ensure($this->validRecovery($s, $token), 'This link has expired or was already used. Ask for a new one.');
            $s->forceFill(['recovery_token_hash' => null, 'recovery_expires_at' => null])->save();
            $code = $s->accessCode;
            $this->connections->deactivateCode($code, $code->status);

            return $this->codes->regenerate($code);
        });
    }

    // ---- Admin ------------------------------------------------------------------------------

    /** Make a code free: never billed, never expired by billing. */
    public function comp(AccessCode $code): void
    {
        DB::transaction(function () use ($code) {
            $code->forceFill(['is_complimentary' => true, 'expires_at' => null,
                'status' => $code->status === 'expired' ? 'active' : $code->status])->save();
            $code->subscription?->forceFill(['auto_renew' => false, 'status' => 'cancelled', 'cancelled_at' => now()])->save();
        });
    }

    public function refund(Payment $payment): void
    {
        $this->ensure($payment->status === 'success', 'Only successful payments can be refunded.');
        try {
            $this->paystack->refund($payment->reference);
        } catch (PaystackException $e) {
            throw new ConflictException('Paystack refused the refund: '.$e->getMessage());
        }
        $payment->forceFill(['status' => 'refunded', 'refunded_at' => now()])->save();
    }

    // ---- Helpers ----------------------------------------------------------------------------

    /** Mail never breaks billing: failures are logged (the code is still shown on screen / recoverable). */
    public function mail(string $to, string $subject, array $lines, ?array $action, ?string $code): void
    {
        try {
            Mail::to($to)->send(new BillingMail($subject, $lines, $action, $code, (string) $this->setting('billing.business_name'),
                (string) $this->setting('billing.support_email')));
        } catch (Throwable $e) {
            Log::error('billing mail failed', ['subject' => $subject, 'error' => $e->getMessage()]);
        }
    }

    /** "₦5,000.00"; with $short, whole amounts drop the decimals ("₦5,000") for price tags. */
    public static function money(int $minor, string $currency, bool $short = false): string
    {
        $sym = ['NGN' => '₦', 'USD' => '$', 'GHS' => 'GH₵', 'ZAR' => 'R', 'KES' => 'KSh'][$currency] ?? $currency.' ';

        return $sym.number_format($minor / 100, $short && $minor % 100 === 0 ? 0 : 2);
    }

    private function ensure(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new ConflictException($message);
        }
    }
}
