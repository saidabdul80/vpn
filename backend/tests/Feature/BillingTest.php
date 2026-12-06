<?php

namespace Tests\Feature;

use App\Mail\BillingMail;
use App\Models\AccessCode;
use App\Models\AdminUser;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Services\AccessCodes;
use App\Services\Billing\Billing;
use App\Services\Settings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Phase 8: optional billing with Paystack (API faked). */
class BillingTest extends TestCase
{
    private const SK = 'sk_test_abc123';

    /** reference => fake Paystack transaction */
    private array $tx = [];

    private array $charges = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paystack.secret_key' => self::SK]);
        Mail::fake();
        Http::fake(function (HttpRequest $r) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            $this->assertSame('Bearer '.self::SK, $r->header('Authorization')[0] ?? null);
            if ($path === '/transaction/initialize') {
                $ref = $r['reference'];
                $this->tx[$ref] ??= ['status' => 'success', 'reference' => $ref, 'amount' => $r['amount'], 'currency' => $r['currency'],
                    'id' => random_int(1, 1e9), 'channel' => 'card', 'paid_at' => now()->toIso8601String(), 'customer' => ['email' => $r['email']],
                    'authorization' => ['authorization_code' => 'AUTH_'.$ref, 'reusable' => true, 'card_type' => 'visa', 'last4' => '4081', 'channel' => 'card']];

                return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/'.$ref, 'access_code' => 'x', 'reference' => $ref]]);
            }
            if (str_starts_with($path, '/transaction/verify/')) {
                $ref = rawurldecode(substr($path, strlen('/transaction/verify/')));

                return isset($this->tx[$ref]) ? Http::response(['status' => true, 'data' => $this->tx[$ref]])
                    : Http::response(['status' => false, 'message' => 'Transaction reference not found'], 400);
            }
            if ($path === '/transaction/charge_authorization') {
                $this->charges[] = $r->data();
                $ok = $r['authorization_code'] !== 'AUTH_DECLINED';
                $this->tx[$r['reference']] = ['status' => $ok ? 'success' : 'failed', 'reference' => $r['reference'], 'amount' => $r['amount'],
                    'currency' => $r['currency'], 'id' => random_int(1, 1e9), 'gateway_response' => $ok ? 'Approved' : 'Declined',
                    'authorization' => ['authorization_code' => $r['authorization_code'], 'reusable' => true, 'last4' => '4081']];

                return Http::response(['status' => true, 'data' => $this->tx[$r['reference']]]);
            }
            if ($path === '/refund') {
                return Http::response(['status' => true, 'data' => ['status' => 'pending']]);
            }

            return Http::response(['status' => false], 404);
        });
    }

    private function plan(array $attrs = []): PlanPrice
    {
        $plan = Plan::create($attrs + ['code' => 'monthly', 'name' => 'Monthly', 'duration_days' => 30, 'device_limit' => 3,
            'features' => ['threat_protection'], 'trial_days' => 7, 'is_public' => true, 'active' => true]);

        return PlanPrice::create(['plan_id' => $plan->id, 'currency' => 'NGN', 'amount_minor' => 500000, 'active' => true]);
    }

    private function enable(): void
    {
        app(Settings::class)->set('billing.enabled', true);
    }

    /** Start a checkout in this session; returns the payment reference. */
    private function buy(PlanPrice $price, string $email = 'buyer@example.test', array $extra = []): string
    {
        $this->post('/billing/checkout', ['plan_price_id' => $price->id, 'email' => $email] + $extra, ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location');

        return Payment::latest('id')->value('reference');
    }

    private function signature(string $body): array
    {
        return ['x-paystack-signature' => hash_hmac('sha512', $body, self::SK), 'Content-Type' => 'application/json'];
    }

    private function webhook(array $payload, ?string $sig = null)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/webhooks/paystack', [], [], [], $this->transformHeadersToServerVars(
            $sig === null ? $this->signature($body) : ['x-paystack-signature' => $sig, 'Content-Type' => 'application/json']), $body);
    }

    public function test_billing_off_hides_everything(): void
    {
        $price = $this->plan();
        $this->get('/pricing')->assertNotFound();
        $this->getJson('/api/v1/billing/config')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('providers', []);
        $this->getJson('/api/v1/plans')->assertNotFound();
        $this->post('/billing/checkout', ['plan_price_id' => $price->id, 'email' => 'a@example.test'])->assertNotFound();
        $this->get('/')->assertInertia(fn (Assert $p) => $p->where('billing_enabled', false));

        // Switched on but no key: still off.
        $this->enable();
        config(['services.paystack.secret_key' => null]);
        $this->getJson('/api/v1/billing/config')->assertJsonPath('enabled', false);
    }

    public function test_purchase_creates_a_code_only_after_server_side_verification(): void
    {
        $price = $this->plan();
        $this->enable();
        $this->getJson('/api/v1/billing/config')->assertJsonPath('enabled', true)->assertJsonPath('currencies', ['NGN']);
        $this->getJson('/api/v1/plans')->assertOk()->assertJsonPath('data.0.prices.0.display', '₦5,000.00');
        $this->get('/pricing')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Portal/Pricing')->has('plans', 1));

        $ref = $this->buy($price, 'Buyer@Example.test');
        $this->assertSame(0, AccessCode::count(), 'nothing before payment');

        $page = $this->get('/billing/callback?reference='.$ref)->assertOk();
        $code = $page->viewData('page')['props']['code'];
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{5}(-[A-Z2-9]{5}){3}$/', $code);
        $this->assertSame('success', $page->viewData('page')['props']['status']);

        $ac = app(AccessCodes::class)->find($code);
        $this->assertSame('purchase', $ac->source);
        $this->assertFalse($ac->is_complimentary);
        $this->assertSame(3, $ac->device_limit);
        $this->assertSame(['threat_protection'], $ac->effectiveFeatures(), 'features follow the plan');
        $sub = $ac->subscription;
        $this->assertSame('active', $sub->status);
        $this->assertTrue($sub->auto_renew);
        $this->assertSame('buyer@example.test', $sub->buyer_email);
        $this->assertSame('visa •••• 4081', $sub->card_summary);
        $this->assertEqualsWithDelta(now()->addDays(33)->timestamp, $ac->expires_at->timestamp, 5, 'period + 3 grace days');
        $this->assertSame(1, \App\Models\Invoice::count());
        Mail::assertSent(BillingMail::class, fn (BillingMail $m) => $m->code === $code && $m->hasTo('buyer@example.test'));

        // Shown once; reloading or another browser does not reveal it again.
        $this->get('/billing/callback?reference='.$ref)->assertInertia(fn (Assert $p) => $p->where('code', null)->where('code_already_shown', true));
        $this->assertNull(Payment::first()->code_ciphertext);

        // The new code signs in.
        $this->postJson('/api/v1/auth/code', ['code' => $code, 'device_name' => 'Chrome', 'platform' => 'chrome'])->assertCreated();
    }

    public function test_mismatched_failed_and_forged_payments_never_create_codes(): void
    {
        $price = $this->plan();
        $this->enable();

        $ref = $this->buy($price);
        $this->tx[$ref]['amount'] = 100; // paid less than the price
        $this->tx[$ref]['requested_amount'] = 100;
        $this->get('/billing/callback?reference='.$ref)->assertInertia(fn (Assert $p) => $p->where('status', 'failed')->where('code', null));

        $ref2 = $this->buy($price);
        $this->tx[$ref2]['currency'] = 'USD';
        $this->get('/billing/callback?reference='.$ref2)->assertInertia(fn (Assert $p) => $p->where('status', 'failed'));

        $ref3 = $this->buy($price);
        $this->tx[$ref3]['status'] = 'abandoned';
        $this->get('/billing/callback?reference='.$ref3)->assertInertia(fn (Assert $p) => $p->where('status', 'abandoned'));

        $ref4 = $this->buy($price);
        $this->tx[$ref4]['status'] = 'ongoing';
        $this->get('/billing/callback?reference='.$ref4)->assertInertia(fn (Assert $p) => $p->where('status', 'pending'));

        // Forged webhook: bad signature is refused before anything is stored.
        $this->webhook(['event' => 'charge.success', 'data' => ['id' => 1, 'reference' => $ref4, 'status' => 'success']], 'deadbeef')->assertStatus(401);
        // Correctly signed but Paystack's API still says "ongoing": not applied.
        $this->webhook(['event' => 'charge.success', 'data' => ['id' => 2, 'reference' => $ref4, 'status' => 'success']])->assertOk();
        $this->assertSame('pending', Payment::where('reference', $ref4)->value('status'));
        // Unknown reference: ignored.
        $this->webhook(['event' => 'charge.success', 'data' => ['id' => 3, 'reference' => 'ash_unknown']])->assertOk();
        $this->get('/billing/callback?reference=ash_unknown')->assertNotFound();

        $this->assertSame(0, AccessCode::count());
    }

    public function test_webhook_completes_payment_once_and_code_is_still_shown_to_the_buyer(): void
    {
        $price = $this->plan();
        $this->enable();
        $ref = $this->buy($price);

        $payload = ['event' => 'charge.success', 'data' => ['id' => 99, 'reference' => $ref, 'status' => 'success']];
        $this->webhook($payload)->assertOk();
        $this->webhook($payload)->assertOk(); // duplicate delivery
        $this->assertSame(1, AccessCode::count());
        $this->assertSame(1, \App\Models\WebhookEvent::count());
        $this->assertNotNull(\App\Models\WebhookEvent::first()->processed_at);

        // The buyer's browser returns afterwards and still gets the code once.
        $this->get('/billing/callback?reference='.$ref)->assertInertia(fn (Assert $p) => $p->where('status', 'success')->whereType('code', 'string'));
        // Another browser (no session) does not.
        $this->flushSession();
        $this->get('/billing/callback?reference='.$ref)->assertInertia(fn (Assert $p) => $p->where('code', null));
    }

    public function test_auto_renewal_extends_the_same_code_and_failures_are_retried(): void
    {
        $price = $this->plan();
        $this->enable();
        $ref = $this->buy($price);
        $code = $this->get('/billing/callback?reference='.$ref)->viewData('page')['props']['code'];
        $ac = app(AccessCodes::class)->find($code);
        $sub = $ac->subscription;

        // Not due yet.
        $this->assertSame(['charged' => 0, 'failed' => 0], app(Billing::class)->renewDue());

        $this->travel(29)->days();
        $this->artisan('ashlab:billing')->assertSuccessful();
        $this->assertCount(1, $this->charges);
        $this->assertSame('AUTH_'.$ref, $this->charges[0]['authorization_code']);
        $this->assertSame(500000, $this->charges[0]['amount']);
        $sub->refresh();
        $this->assertEqualsWithDelta(now()->addDays(31)->timestamp, $sub->current_period_end->timestamp, 60, 'added after the old period');
        $this->assertSame($ac->code_hash, $ac->fresh()->code_hash, 'same code');
        $this->assertSame(2, Payment::where('status', 'success')->count());

        // Declined card: past due, retried tomorrow, one email.
        $sub->forceFill(['authorization' => ['authorization_code' => 'AUTH_DECLINED', 'email' => 'buyer@example.test']])->save();
        $this->travel(31)->days();
        app(Billing::class)->renewDue();
        $sub->refresh();
        $this->assertSame('past_due', $sub->status);
        $this->assertSame(1, $sub->renewal_failures);
        $this->assertSame(0, app(Billing::class)->renewDue()['failed'], 'not retried within the day');
        Mail::assertSent(BillingMail::class, fn ($m) => str_contains($m->title, 'could not renew'));

        // Cancelled: no more attempts; lapsed after the grace period.
        app(Billing::class)->cancel($sub);
        $this->travel(2)->days();
        $this->assertSame(['charged' => 0, 'failed' => 0], app(Billing::class)->renewDue());
        $this->travel(5)->days();
        $this->artisan('ashlab:billing');
        $this->artisan('ashlab:maintain');
        $this->assertSame('expired', $sub->fresh()->status);
        $this->assertSame('expired', $ac->fresh()->status);

        // Billing off: no charges at all.
        app(Settings::class)->set('billing.enabled', false);
        $this->assertSame(['charged' => 0, 'failed' => 0], app(Billing::class)->renewDue());
    }

    public function test_signed_in_customer_renews_an_expired_code_from_the_account_page(): void
    {
        $price = $this->plan();
        $this->enable();
        $ref = $this->buy($price);
        $code = $this->get('/billing/callback?reference='.$ref)->viewData('page')['props']['code'];
        $ac = app(AccessCodes::class)->find($code);
        $this->travel(40)->days();
        $this->artisan('ashlab:maintain');
        $this->assertSame('expired', $ac->fresh()->status);

        // An expired code cannot sign in to the portal, so renew happens while still valid: reactivate for the test.
        $ac->refresh()->forceFill(['status' => 'active', 'expires_at' => now()->addDay()])->save();
        $this->post('/login', ['code' => $code])->assertRedirect('/account');
        $this->get('/account')->assertInertia(fn (Assert $p) => $p->where('billing.subscription.plan', 'Monthly')->has('billing.plans', 1));
        $ref2 = $this->buy($price, 'buyer@example.test', ['renew' => true]);
        $this->assertSame($ac->id, Payment::where('reference', $ref2)->value('access_code_id'));
        $this->get('/billing/callback?reference='.$ref2)->assertInertia(fn (Assert $p) => $p->where('status', 'success')->where('code', null));
        $this->assertSame(1, AccessCode::count(), 'no new code');
        $this->assertTrue($ac->fresh()->expires_at->gt(now()->addDays(30)));

        // Turning auto-renew off and on.
        $this->post('/account/billing/cancel')->assertSessionHas('success');
        $this->assertFalse($ac->subscription->fresh()->auto_renew);
        $this->post('/account/billing/resume')->assertSessionHas('success');
        $this->assertTrue($ac->subscription->fresh()->auto_renew);

        // Invoices are private to the code.
        $inv = \App\Models\Invoice::latest('id')->first();
        $this->get('/account/invoices/'.$inv->id)->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_admin_codes_cannot_be_renewed_by_payment(): void
    {
        $price = $this->plan();
        $this->enable();
        [, $plain] = $this->makeCode();
        $this->post('/login', ['code' => $plain]);
        $this->get('/account')->assertInertia(fn (Assert $p) => $p->where('billing.complimentary', true)->where('billing.plans', []));
        $this->post('/billing/checkout', ['plan_price_id' => $price->id, 'email' => 'a@example.test', 'renew' => true])->assertSessionHas('error');
        $this->assertSame(0, Payment::count());
    }

    public function test_free_trial_is_once_per_email_and_link_scanners_cannot_use_it_up(): void
    {
        $price = $this->plan();
        $this->enable();
        $this->post('/billing/trial', ['plan_id' => $price->plan_id, 'email' => 'Trial@Example.test'])->assertSessionHas('success');
        $url = null;
        Mail::assertSent(BillingMail::class, function ($m) use (&$url) {
            $url = $m->action['url'];

            return str_contains($m->title, 'free');
        });
        $this->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Portal/TrialClaim')->where('code', null));
        $this->assertSame(0, AccessCode::count(), 'GET does not claim');

        $code = $this->post($url)->viewData('page')['props']['code'];
        $ac = app(AccessCodes::class)->find($code);
        $this->assertSame('trialing', $ac->subscription->status);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $ac->expires_at->timestamp, 5);
        $this->post($url)->assertInertia(fn (Assert $p) => $p->where('code', null)->where('claimed', true));

        Mail::fake();
        $this->post('/billing/trial', ['plan_id' => $price->plan_id, 'email' => 'trial@example.test'])->assertSessionHas('success');
        Mail::assertNothingSent();
        $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
    }

    public function test_code_recovery_by_email_issues_a_new_code_once(): void
    {
        $price = $this->plan();
        $this->enable();
        $ref = $this->buy($price, 'lost@example.test');
        $old = $this->get('/billing/callback?reference='.$ref)->viewData('page')['props']['code'];
        [$j] = $this->loginWithCode($old, ['platform' => 'chrome', 'wg_public_key' => null]);

        $this->post('/billing/recover', ['email' => 'nobody@example.test'])->assertSessionHas('success');
        Mail::assertNotSent(BillingMail::class, fn ($m) => str_contains($m->title, 'Recover'));
        $this->post('/billing/recover', ['email' => 'LOST@example.test'])->assertSessionHas('success');
        $url = null;
        Mail::assertSent(BillingMail::class, function ($m) use (&$url) {
            $url = $m->action['url'] ?? null;

            return str_contains($m->title, 'Recover');
        });
        $this->get($url)->assertInertia(fn (Assert $p) => $p->where('stage', 'confirm'));
        $new = $this->post($url)->viewData('page')['props']['code'];
        $this->assertNotSame($old, $new);
        $this->assertNull(app(AccessCodes::class)->find($old));
        $this->assertNotNull(app(AccessCodes::class)->find($new));
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/me', $this->bearer($j['access_token']))->assertUnauthorized();
        $this->get($url)->assertInertia(fn (Assert $p) => $p->where('stage', 'invalid'));
    }

    public function test_admin_manages_plans_settings_payments_and_comp(): void
    {
        $a = AdminUser::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
        $a->assignRole('super_admin');
        $a->forceFill(['mfa_secret' => app(Google2FA::class)->generateSecretKey(32), 'mfa_confirmed_at' => now()])->save();
        $this->post('/admin/login', ['email' => $a->email, 'password' => 'correct horse battery']);
        $this->post('/admin/login/code', ['otp' => app(Google2FA::class)->getCurrentOtp($a->mfa_secret)])->assertRedirect('/admin');

        $this->get('/admin/billing')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Billing/Index')->where('live', false));
        $settings = ['enabled' => true, 'grace_days' => 2, 'business_name' => 'Ashlab', 'business_address' => 'Lagos', 'support_email' => 'help@example.test'];
        $this->put('/admin/billing/settings', $settings)->assertSessionHas('error'); // no plans yet

        $plan = ['code' => 'yearly', 'name' => 'Yearly', 'description' => null, 'duration_days' => 365, 'device_limit' => 5, 'trial_days' => 0,
            'is_public' => true, 'active' => true, 'sort_order' => 1, 'features' => ['threat_protection', 'double_vpn'],
            'prices' => [['currency' => 'NGN', 'amount' => '45000', 'active' => true], ['currency' => 'USD', 'amount' => '29.99', 'active' => true]]];
        $this->post('/admin/billing/plans', $plan)->assertSessionHas('success');
        $this->post('/admin/billing/plans', $plan)->assertSessionHasErrors('code');
        $p = Plan::where('code', 'yearly')->first();
        $this->assertSame(['NGN' => 4500000, 'USD' => 2999], $p->prices()->pluck('amount_minor', 'currency')->sortKeys()->all());
        $plan['prices'] = [['currency' => 'NGN', 'amount' => '50000', 'active' => true]];
        $this->patch("/admin/billing/plans/{$p->id}", $plan)->assertSessionHas('success');
        $this->assertFalse(PlanPrice::where('currency', 'USD')->value('active'), 'removed price is deactivated');

        $this->put('/admin/billing/settings', $settings)->assertSessionHas('success');
        $this->assertTrue(app(Billing::class)->enabled());
        $this->assertSame(2, app(Billing::class)->graceDays());

        // A payment, refunded by the admin.
        $ref = $this->buy(PlanPrice::where('currency', 'NGN')->first());
        app(Billing::class)->process($ref);
        $pay = Payment::where('reference', $ref)->first();
        $this->get("/admin/billing/invoices/{$pay->invoice->id}")->assertOk();
        $this->post("/admin/billing/payments/{$pay->id}/refund")->assertSessionHas('success');
        $this->assertSame('refunded', $pay->fresh()->status);

        // Make the bought code free.
        $code = $pay->accessCode;
        $this->post("/admin/codes/{$code->id}/billing/comp")->assertSessionHas('success');
        $this->assertTrue($code->fresh()->is_complimentary);
        $this->assertNull($code->fresh()->expires_at);
        $this->assertFalse($code->subscription->fresh()->auto_renew);
        $this->get("/admin/codes/{$code->id}")->assertInertia(fn (Assert $p) => $p->where('billing.subscription.status', 'cancelled'));

        // Billing off again hides purchase pages immediately.
        $this->put('/admin/billing/settings', ['enabled' => false] + $settings)->assertSessionHas('success');
        app('auth')->forgetGuards();
        $this->get('/pricing')->assertNotFound();
    }
}
