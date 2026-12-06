<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Services\Billing\Billing;
use App\Services\Billing\Paystack;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Paystack webhooks. The signature is checked, each event is stored once, and
 * the payment is then re-verified with Paystack's API (after the response is
 * sent) before anything changes. Unknown references are ignored.
 */
class PaystackWebhookController extends Controller
{
    public function __invoke(Request $request, Paystack $paystack, Billing $billing): Response
    {
        $ips = config('services.paystack.webhook_ips', []);
        if ($ips && ! IpUtils::checkIp((string) $request->ip(), $ips)) {
            return response('', 403);
        }
        $raw = $request->getContent();
        if (strlen($raw) > 512 * 1024 || ! $paystack->validSignature($raw, $request->header('x-paystack-signature'))) {
            return response('', 401);
        }
        $body = json_decode($raw, true);
        if (! is_array($body) || ! isset($body['event'])) {
            return response('', 400);
        }
        $type = (string) $body['event'];
        $data = (array) ($body['data'] ?? []);
        $eventId = $type.':'.($data['id'] ?? hash('sha256', $raw));
        try {
            $event = WebhookEvent::create(['provider' => 'paystack', 'event_id' => mb_substr($eventId, 0, 100), 'type' => mb_substr($type, 0, 64),
                'signature_valid' => true, 'payload' => ['reference' => $data['reference'] ?? ($data['transaction_reference'] ?? null), 'status' => $data['status'] ?? null]]);
        } catch (UniqueConstraintViolationException) {
            return response('', 200); // duplicate delivery
        }

        dispatch(function () use ($event, $type, $data, $billing) {
            try {
                if ($type === 'charge.success' && isset($data['reference'])) {
                    $billing->process((string) $data['reference']);
                } elseif ($type === 'refund.processed') {
                    $ref = $data['transaction_reference'] ?? ($data['transaction']['reference'] ?? null);
                    if ($ref) {
                        Payment::where('reference', $ref)->where('status', 'success')->update(['status' => 'refunded', 'refunded_at' => now()]);
                    }
                }
                $event->forceFill(['processed_at' => now()])->save();
            } catch (\Throwable $e) {
                Log::error('paystack webhook processing failed', ['event' => $event->id, 'error' => $e->getMessage()]);
                $event->forceFill(['error' => mb_substr($e->getMessage(), 0, 500)])->save();
            }
        })->afterResponse();

        return response('', 200);
    }
}
