<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Invoice {{ $invoice->number }}</title>
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #0f172a; }
    h1 { font-size: 22px; margin: 0 0 4px; }
    .muted { color: #64748b; }
    table { width: 100%; border-collapse: collapse; margin-top: 24px; }
    th { text-align: left; border-bottom: 1px solid #cbd5e1; padding: 6px 0; font-size: 11px; color: #64748b; }
    td { padding: 8px 0; border-bottom: 1px solid #e2e8f0; }
    .right { text-align: right; }
    .total td { font-weight: bold; border-bottom: 0; }
</style>
</head>
<body>
    <table style="margin-top:0"><tr>
        <td style="border:0"><h1>Invoice</h1><div class="muted">{{ $invoice->number }}</div></td>
        <td style="border:0" class="right"><strong>{{ $business['name'] }}</strong><br><span class="muted">{!! nl2br(e($business['address'])) !!}</span>
            @if ($business['email'])<br><span class="muted">{{ $business['email'] }}</span>@endif</td>
    </tr></table>
    <table style="margin-top:16px"><tr>
        <td style="border:0"><span class="muted">Billed to</span><br>{{ $invoice->buyer_email }}</td>
        <td style="border:0" class="right"><span class="muted">Issued</span><br>{{ $invoice->issued_at->toFormattedDateString() }}<br>
            <span class="muted">Paid</span><br>{{ $payment->paid_at?->toFormattedDateString() }} · {{ $payment->channel ?: 'Paystack' }}<br>
            <span class="muted">Reference</span><br>{{ $payment->reference }}</td>
    </tr></table>
    <table>
        <thead><tr><th>Description</th><th class="right">Amount</th></tr></thead>
        <tbody>
        @foreach ($invoice->lines as $line)
            <tr><td>{{ $line['description'] }}</td><td class="right">{{ \App\Services\Billing\Billing::money((int) $line['amount_minor'], $invoice->currency) }}</td></tr>
        @endforeach
        <tr class="total"><td>Total paid ({{ $invoice->currency }})</td><td class="right">{{ \App\Services\Billing\Billing::money($invoice->amount_minor, $invoice->currency) }}</td></tr>
        </tbody>
    </table>
    @if ($payment->status === 'refunded')
        <p><strong>Refunded</strong> on {{ $payment->refunded_at?->toFormattedDateString() }}.</p>
    @endif
</body>
</html>
