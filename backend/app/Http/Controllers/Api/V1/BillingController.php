<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Services\Billing\Billing;
use Illuminate\Http\JsonResponse;

/** Public billing info for the apps and the extension, which hide all purchase UI when billing is off. */
class BillingController extends Controller
{
    public function config(Billing $billing): JsonResponse
    {
        return response()->json($billing->publicConfig());
    }

    public function plans(Billing $billing): JsonResponse
    {
        abort_unless($billing->enabled(), 404);

        return response()->json(['data' => $billing->publicPlans()->map(fn (Plan $p) => [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'description' => $p->description,
            'duration_days' => $p->duration_days, 'device_limit' => $p->device_limit, 'trial_days' => $p->trial_days,
            'features' => $p->featureList(),
            'prices' => $p->prices->map(fn ($pr) => ['currency' => $pr->currency, 'amount_minor' => $pr->amount_minor,
                'display' => Billing::money($pr->amount_minor, $pr->currency)])->values(),
        ])->values()]);
    }
}
