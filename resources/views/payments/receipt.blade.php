<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payment Receipt {{ $payment->receipt_number }}</title>
    <style>
        body { color: #1c1917; font-family: Arial, sans-serif; margin: 0; background: #f5f5f4; }
        .receipt { width: min(760px, calc(100% - 32px)); margin: 32px auto; padding: 32px; box-sizing: border-box; background: white; border: 1px solid #d6d3d1; }
        .header { display: flex; justify-content: space-between; gap: 24px; border-bottom: 3px solid #166534; padding-bottom: 18px; }
        h1 { color: #14532d; margin: 0 0 6px; font-size: 24px; }
        .muted { color: #78716c; font-size: 13px; }
        table { border-collapse: collapse; width: 100%; margin-top: 24px; }
        th, td { border-bottom: 1px solid #e7e5e4; padding: 11px 4px; text-align: left; }
        th { color: #78716c; width: 42%; font-weight: normal; }
        .amount { font-size: 22px; font-weight: bold; color: #14532d; }
        .footer { margin-top: 28px; text-align: center; color: #57534e; font-size: 12px; }
        .actions { text-align: center; margin: 20px; }
        button { background: #166534; color: white; border: 0; border-radius: 6px; padding: 10px 18px; cursor: pointer; }
        @media print { body { background: white; } .receipt { margin: 0 auto; border: 0; } .actions { display: none; } }
    </style>
</head>
<body>
    <main class="receipt">
        <header class="header">
            <div>
                <h1>{{ config('services.payment_receipt.legal_name') }}</h1>
                @if (config('services.payment_receipt.address'))
                    <div class="muted">{{ config('services.payment_receipt.address') }}</div>
                @endif
            </div>
            <div>
                <strong>PAYMENT RECEIPT</strong>
                <div class="muted">{{ $payment->receipt_number }}</div>
            </div>
        </header>

        <table aria-label="Payment receipt details">
            <tr><th>Received from</th><td>{{ $payerName }}</td></tr>
            <tr><th>Purpose</th><td>{{ $purpose }}</td></tr>
            <tr><th>Application / Member reference</th><td>{{ $reference }}</td></tr>
            @if ($payment->billing_period)
                <tr><th>Membership period</th><td>{{ \App\Models\Setting::PERIODS[$payment->billing_period] ?? ucfirst($payment->billing_period) }}</td></tr>
            @endif
            <tr><th>Amount received</th><td class="amount">₹{{ number_format($payment->amount, 2) }} {{ $payment->currency }}</td></tr>
            <tr><th>Payment date</th><td>{{ optional($payment->paid_at)->format('d M Y, h:i A') }}</td></tr>
            <tr><th>Razorpay Payment ID</th><td>{{ $payment->gateway_payment_id }}</td></tr>
            <tr><th>Razorpay Order ID</th><td>{{ $payment->gateway_order_id }}</td></tr>
            @if (config('services.payment_receipt.pan'))
                <tr><th>PAN</th><td>{{ config('services.payment_receipt.pan') }}</td></tr>
            @endif
            @if (config('services.payment_receipt.gstin'))
                <tr><th>GSTIN</th><td>{{ config('services.payment_receipt.gstin') }}</td></tr>
            @endif
        </table>

        <footer class="footer">
            This is a computer-generated payment receipt and does not require a signature.
            @if (config('services.payment_receipt.support_email') || config('services.payment_receipt.support_phone'))
                <br>Support: {{ config('services.payment_receipt.support_email') }} {{ config('services.payment_receipt.support_phone') }}
            @endif
        </footer>
    </main>
    <div class="actions"><button type="button" onclick="window.print()">Print / Save as PDF</button></div>
</body>
</html>
