<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Services\Billing\Billing;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Customer billing pages. Every purchase page 404s while billing is off; paid-access pages keep working. */
class BillingController extends Controller
{
    public function __construct(private Billing $billing) {}

    public function pricing(Request $request): Response
    {
        $this->requireEnabled();

        return Inertia::render('Portal/Pricing', [
            'plans' => $this->plansJson(),
            'signed_in' => $request->user('portal') !== null,
        ]);
    }

    /** New purchase (guest) or renewal of the signed-in code. */
    public function checkout(Request $request): HttpResponse
    {
        $this->requireEnabled();
        $data = $request->validate([
            'plan_price_id' => ['required', 'integer', Rule::exists('plan_prices', 'id')->where('active', true)],
            'email' => ['required', 'email:rfc', 'max:190'],
            'renew' => ['sometimes', 'boolean'],
        ]);
        $code = $request->boolean('renew') ? $request->user('portal') : null;
        abort_if($request->boolean('renew') && ! $code, 403);
        [$payment, $url] = $this->billing->checkout(PlanPrice::findOrFail($data['plan_price_id']), $data['email'], $code);
        // Only this browser may see the new code on the success page.
        $request->session()->push('billing.refs', $payment->reference);

        return Inertia::location($url);
    }

    /** Paystack sends the buyer back here. The payment is verified server-side before anything happens. */
    public function callback(Request $request): Response
    {
        $ref = (string) $request->query('reference', $request->query('trxref', ''));
        $payment = $ref !== '' ? $this->billing->process($ref) : null;
        abort_unless($payment, 404);
        $mine = in_array($payment->reference, (array) $request->session()->get('billing.refs', []), true);
        $code = null;
        if ($payment->status === 'success' && $mine && $payment->purpose === 'new') {
            $code = $this->billing->revealCode($payment);
        }
        $payment->load('plan', 'subscription');

        return Inertia::render('Portal/BillingResult', [
            'status' => $payment->status,
            'purpose' => $payment->purpose,
            'reference' => $payment->reference,
            'plan' => $payment->plan->name,
            'amount' => Billing::money($payment->amount_minor, $payment->currency),
            'valid_until' => $payment->subscription?->current_period_end,
            'email' => $mine ? $payment->email : null,
            'code' => $code,
            'code_already_shown' => $payment->status === 'success' && $payment->purpose === 'new' && ! $code,
        ]);
    }

    // ---- Trials ----

    public function trial(Request $request): RedirectResponse
    {
        $this->requireEnabled();
        $data = $request->validate(['plan_id' => ['required', 'integer', 'exists:plans,id'], 'email' => ['required', 'email:rfc', 'max:190']]);
        $this->billing->requestTrial(Plan::findOrFail($data['plan_id']), $data['email']);

        return back()->with('success', 'Check your email: if this address has not had a trial, we sent a link to start it.');
    }

    /** Signed link from the email. GET only shows a button, so link scanners cannot use up the trial. */
    public function showTrialClaim(Request $request, Plan $plan): Response
    {
        $this->requireEnabled();

        return Inertia::render('Portal/TrialClaim', ['plan' => ['name' => $plan->name, 'trial_days' => $plan->trial_days],
            'action' => $request->fullUrl(), 'code' => null, 'claimed' => false]);
    }

    public function claimTrial(Request $request, Plan $plan): Response
    {
        $this->requireEnabled();
        $plain = $this->billing->claimTrial($plan, (string) $request->query('email'));

        return Inertia::render('Portal/TrialClaim', ['plan' => ['name' => $plan->name, 'trial_days' => $plan->trial_days],
            'action' => null, 'code' => $plain, 'claimed' => $plain === null]);
    }

    // ---- Code recovery ----

    public function showRecover(): Response
    {
        return Inertia::render('Portal/Recover', ['stage' => 'request']);
    }

    public function recover(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:190']]);
        $this->billing->requestRecovery($data['email']);

        return back()->with('success', 'If that address bought a plan that is still active, we emailed it a link to get a new code.');
    }

    public function showRecoverLink(Subscription $subscription, string $token): Response
    {
        return Inertia::render('Portal/Recover', ['stage' => $this->billing->validRecovery($subscription, $token) ? 'confirm' : 'invalid',
            'action' => route('billing.recover.confirm', ['subscription' => $subscription->id, 'token' => $token])]);
    }

    public function confirmRecover(Subscription $subscription, string $token): Response
    {
        return Inertia::render('Portal/Recover', ['stage' => 'done', 'code' => $this->billing->recover($subscription, $token)]);
    }

    // ---- Signed-in account ----

    public function cancel(Request $request): RedirectResponse
    {
        $this->billing->cancel($this->ownSubscription($request));

        return back()->with('success', 'Automatic renewal is off. You keep access until the end of the paid period.');
    }

    public function resume(Request $request): RedirectResponse
    {
        $this->billing->resume($this->ownSubscription($request));

        return back()->with('success', 'Automatic renewal is on again.');
    }

    public function invoice(Request $request, Invoice $invoice): HttpResponse
    {
        abort_unless($invoice->payment->access_code_id === $request->user('portal')->id, 404);

        return self::invoicePdf($invoice, $this->billing);
    }

    public static function invoicePdf(Invoice $invoice, Billing $billing): HttpResponse
    {
        return Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice, 'payment' => $invoice->payment,
            'business' => ['name' => $billing->setting('billing.business_name'), 'address' => (string) $billing->setting('billing.business_address'),
                'email' => $billing->setting('billing.support_email')],
        ])->download($invoice->number.'.pdf');
    }

    /** Billing block for the account page. */
    public static function accountJson(\App\Models\AccessCode $code, Billing $billing): ?array
    {
        $sub = $code->subscription()->with('plan')->first();
        if (! $sub && ! $billing->enabled()) {
            return null;
        }

        return [
            'enabled' => $billing->enabled(),
            'complimentary' => $code->is_complimentary && ! $sub,
            'subscription' => $sub ? [
                'plan' => $sub->plan->name, 'plan_id' => $sub->plan_id, 'status' => $sub->status, 'auto_renew' => $sub->auto_renew,
                'can_auto_renew' => $sub->canAutoRenew(), 'card' => $sub->card_summary, 'email' => $sub->buyer_email,
                'current_period_end' => $sub->current_period_end,
            ] : null,
            'payments' => Payment::where('access_code_id', $code->id)->whereIn('status', ['success', 'refunded'])->with('invoice')
                ->orderByDesc('id')->limit(12)->get()->map(fn (Payment $p) => [
                    'id' => $p->id, 'date' => $p->paid_at, 'amount' => Billing::money($p->amount_minor, $p->currency),
                    'status' => $p->status, 'invoice_id' => $p->invoice?->id, 'invoice_number' => $p->invoice?->number,
                ]),
            // Renewal options: only for codes that are billed.
            'plans' => $billing->enabled() && ! ($code->is_complimentary && ! $sub) ? (new self($billing))->plansJson() : [],
        ];
    }

    private function plansJson(): array
    {
        return $this->billing->publicPlans()->map(fn (Plan $p) => [
            'id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'duration_days' => $p->duration_days,
            'device_limit' => $p->device_limit, 'trial_days' => $p->trial_days,
            'features' => collect($p->featureList())->map(fn ($f) => \App\Support\Features::ALL[$f])->values(),
            'prices' => $p->prices->map(fn (PlanPrice $pr) => ['id' => $pr->id, 'currency' => $pr->currency, 'amount_minor' => $pr->amount_minor,
                'amount' => Billing::money($pr->amount_minor, $pr->currency, true)])->values(),
        ])->values()->all();
    }

    private function ownSubscription(Request $request): Subscription
    {
        $sub = $request->user('portal')->subscription;
        abort_unless($sub, 404);

        return $sub;
    }

    private function requireEnabled(): void
    {
        abort_unless($this->billing->enabled(), 404);
    }
}
