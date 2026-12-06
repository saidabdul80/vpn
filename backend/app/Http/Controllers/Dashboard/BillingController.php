<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\BillingController as PortalBilling;
use App\Models\AccessCode;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Services\Audit;
use App\Services\Billing\Billing;
use App\Services\Billing\Paystack;
use App\Services\Settings;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Settings → Access & Billing, plans and payments. */
class BillingController extends Controller
{
    public function __construct(private Billing $billing, private Settings $settings, private Paystack $paystack) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(['pending', 'success', 'failed', 'abandoned', 'refunded'])]]);

        return Inertia::render('Billing/Index', [
            'settings' => collect(Billing::SETTINGS)->mapWithKeys(fn ($d, $k) => [str_replace('billing.', '', $k) => $this->billing->setting($k)]),
            'paystack' => ['configured' => $this->paystack->configured(), 'live' => $this->paystack->isLiveKey(),
                'webhook_url' => route('webhooks.paystack'), 'callback_url' => route('billing.callback')],
            'live' => $this->billing->enabled(),
            'plans' => Plan::with('prices')->withCount(['prices'])->orderBy('sort_order')->orderBy('id')->get()->map(fn (Plan $p) => $p->toArray() + [
                'subscribers' => Subscription::where('plan_id', $p->id)->whereIn('status', Subscription::LIVE)->count(),
                'features' => $p->featureList(),
            ]),
            'feature_catalogue' => Features::ALL,
            'currencies' => config('ashlab.billing.currencies'),
            'payments' => Payment::with(['plan:id,name', 'accessCode:id,label,code_hint', 'invoice:id,payment_id,number'])
                ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->orderByDesc('id')->paginate(25)->withQueryString()
                ->through(fn (Payment $p) => [
                    'id' => $p->id, 'reference' => $p->reference, 'purpose' => $p->purpose, 'email' => $p->email, 'status' => $p->status,
                    'amount' => Billing::money($p->amount_minor, $p->currency), 'plan' => $p->plan?->name, 'created_at' => $p->created_at,
                    'paid_at' => $p->paid_at, 'failure_reason' => $p->failure_reason, 'code' => $p->accessCode?->only(['id', 'label', 'code_hint']),
                    'invoice' => $p->invoice?->only(['id', 'number']),
                ]),
            'filters' => ['status' => $filters['status'] ?? null],
            'stats' => [
                'subscriptions' => Subscription::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
                'revenue_30d' => Payment::where('status', 'success')->where('paid_at', '>=', now()->subDays(30))
                    ->select('currency', DB::raw('sum(amount_minor) as total'))->groupBy('currency')->get()
                    ->map(fn ($r) => Billing::money((int) $r->total, $r->currency))->values(),
                'renewals_failing' => Subscription::where('renewal_failures', '>', 0)->whereIn('status', ['active', 'past_due'])->count(),
            ],
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:30'],
            'business_name' => ['required', 'string', 'max:120'],
            'business_address' => ['nullable', 'string', 'max:500'],
            'support_email' => ['nullable', 'email', 'max:190'],
        ]);
        if ($data['enabled'] && ! $this->paystack->configured()) {
            return back()->with('error', 'Add PAYSTACK_SECRET_KEY to the server .env before switching billing on.');
        }
        if ($data['enabled'] && $this->billing->publicPlans()->isEmpty()) {
            return back()->with('error', 'Create at least one public plan with a price before switching billing on.');
        }
        foreach ($data as $k => $v) {
            $this->settings->set('billing.'.$k, $v);
        }
        Audit::log($request->user(), 'billing.settings_updated', null, ['enabled' => $data['enabled']]);

        return back()->with('success', $data['enabled'] ? 'Billing is on. Purchase pages are live.' : 'Billing settings saved. Purchase pages are hidden.');
    }

    public function storePlan(Request $request): RedirectResponse
    {
        $plan = DB::transaction(function () use ($request) {
            $data = $this->validatePlan($request);
            $plan = Plan::create($data['plan']);
            $this->syncPrices($plan, $data['prices']);

            return $plan;
        });
        Audit::log($request->user(), 'plan.created', $plan);

        return back()->with('success', "Plan “{$plan->name}” created.");
    }

    public function updatePlan(Request $request, Plan $plan): RedirectResponse
    {
        DB::transaction(function () use ($request, $plan) {
            $data = $this->validatePlan($request, $plan);
            $plan->update($data['plan']);
            $this->syncPrices($plan, $data['prices']);
        });
        Audit::log($request->user(), 'plan.updated', $plan);

        return back()->with('success', "Plan “{$plan->name}” saved. Existing subscribers keep their current period; renewals use the new price.");
    }

    public function reverify(Request $request, Payment $payment): RedirectResponse
    {
        $p = $this->billing->process($payment->reference);
        Audit::log($request->user(), 'payment.reverified', $payment, ['status' => $p?->status]);

        return back()->with($p?->status === 'success' ? 'success' : 'error', "Paystack reports this payment as: {$p?->status}.");
    }

    public function refund(Request $request, Payment $payment): RedirectResponse
    {
        $this->billing->refund($payment);
        Audit::log($request->user(), 'payment.refunded', $payment);

        return back()->with('success', 'Refund requested from Paystack. The access code still works: suspend it from its page if access should end.');
    }

    public function invoice(Invoice $invoice): HttpResponse
    {
        return PortalBilling::invoicePdf($invoice, $this->billing);
    }

    /** From the access-code page: make free, or move to a plan. */
    public function codeAction(Request $request, AccessCode $accessCode, string $action): RedirectResponse
    {
        if ($action === 'comp') {
            $this->billing->comp($accessCode);
            Audit::log($request->user(), 'access_code.comp', $accessCode);

            return back()->with('success', 'The code is now free: it is never billed and does not expire unless you set a date.');
        }
        $data = $request->validate(['plan_id' => ['nullable', 'integer', 'exists:plans,id']]);
        $accessCode->forceFill(['plan_id' => $data['plan_id']])->save();
        if ($data['plan_id'] && ($sub = $accessCode->subscription)) {
            $sub->forceFill(['plan_id' => $data['plan_id'], 'plan_price_id' => null])->save();
        }
        Audit::log($request->user(), 'access_code.plan_changed', $accessCode, ['plan_id' => $data['plan_id']]);

        return back()->with('success', 'Plan changed. Features follow the new plan unless the code has its own feature list.');
    }

    private function validatePlan(Request $request, ?Plan $plan = null): array
    {
        $v = $request->validate([
            'code' => ['required', 'regex:/^[a-z0-9-]{2,40}$/', Rule::unique('plans', 'code')->ignore($plan?->id)],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3660'],
            'device_limit' => ['required', 'integer', 'min:1', 'max:50'],
            'trial_days' => ['required', 'integer', 'min:0', 'max:90'],
            'is_public' => ['required', 'boolean'],
            'active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'features' => ['present', 'array'],
            'features.*' => [Rule::in(array_keys(Features::ALL))],
            'prices' => ['present', 'array', 'max:5'],
            'prices.*.currency' => ['required', 'distinct', Rule::in(config('ashlab.billing.currencies'))],
            'prices.*.amount' => ['required', 'numeric', 'min:1', 'max:100000000'],
            'prices.*.active' => ['required', 'boolean'],
        ], ['code.regex' => 'Use lowercase letters, numbers and dashes.']);

        return [
            'plan' => collect($v)->except('prices')->all() + ['sort_order' => $v['sort_order'] ?? 0],
            'prices' => $v['prices'],
        ];
    }

    private function syncPrices(Plan $plan, array $prices): void
    {
        $keep = [];
        foreach ($prices as $p) {
            $price = PlanPrice::updateOrCreate(['plan_id' => $plan->id, 'currency' => $p['currency']],
                ['amount_minor' => (int) round($p['amount'] * 100), 'active' => (bool) $p['active']]);
            $keep[] = $price->id;
        }
        // Prices are referenced by payments: deactivate instead of deleting.
        PlanPrice::where('plan_id', $plan->id)->whereNotIn('id', $keep)->update(['active' => false]);
    }
}
