<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Order Confirmation — {{ $order->order_number }}</title>
</head>
<body style="font-family: Arial, sans-serif; background-color: #0A0A0A; color: #F4F2EE; padding: 24px;">
    <div style="max-width: 600px; margin: 0 auto; background-color: #121212; border: 1px solid #262626; border-radius: 8px; padding: 24px;">
        <h1 style="margin: 0 0 8px; color: #E8A03A; font-size: 22px;">Order Confirmed</h1>
        <p style="margin: 0 0 16px; color: #A09FA8; font-size: 14px;">
            Hi {{ $order->shipping_name }}, thank you for your order with ProtoKeyLabs.
        </p>

        <p style="margin: 0 0 16px; font-size: 14px;">
            <strong>Order Reference:</strong> {{ $order->order_number }}<br>
            <strong>Payment Method:</strong> {{ strtoupper($order->payment_method) }} ({{ ucfirst($order->payment_status) }})<br>
            <strong>Status:</strong> {{ ucfirst($order->status) }}
        </p>

        <table style="width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 14px;">
            <thead>
                <tr>
                    <th style="text-align: left; border-bottom: 1px solid #262626; padding: 8px 0; color: #A09FA8;">Item</th>
                    <th style="text-align: center; border-bottom: 1px solid #262626; padding: 8px 0; color: #A09FA8;">Qty</th>
                    <th style="text-align: right; border-bottom: 1px solid #262626; padding: 8px 0; color: #A09FA8;">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($order->items as $item)
                <tr>
                    <td style="padding: 8px 0; border-bottom: 1px solid #1E1E1E;">
                        {{ $item->product_name }}@if ($item->scale || $item->version) ({{ trim(($item->scale ? $item->scale . ' Scale' : '') . ($item->version ? ' — ' . $item->version : '')) }})@endif
                    </td>
                    <td style="text-align: center; padding: 8px 0; border-bottom: 1px solid #1E1E1E;">{{ $item->qty }}</td>
                    <td style="text-align: right; padding: 8px 0; border-bottom: 1px solid #1E1E1E;">${{ number_format((float) $item->subtotal, 2) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        <p style="margin: 0 0 16px; font-size: 14px; text-align: right;">
            @if ((float) $order->discount_amount > 0)
            Discount: -${{ number_format((float) $order->discount_amount, 2) }}<br>
            @endif
            Shipping: ${{ number_format((float) $order->shipping_charge, 2) }}<br>
            @if ((float) $order->cod_charge > 0)
            COD Handling: ${{ number_format((float) $order->cod_charge, 2) }}<br>
            @endif
            @php
                $pdata = is_array($order->payment_data) ? $order->payment_data : [];
                $gwCur = strtoupper((string) ($pdata['gateway_currency'] ?? ''));
                $gwTotal = isset($pdata['gateway_amount']) ? (float) $pdata['gateway_amount'] : null;
                $gwRate = isset($pdata['gateway_fx_rate']) ? (float) $pdata['gateway_fx_rate'] : null;
            @endphp
            @if ($order->payment_method === 'razorpay' && $gwCur && $gwCur !== 'USD' && $gwTotal !== null)
            @php
                $gwDecimals = in_array($gwCur, ['JPY', 'KRW', 'VND', 'ISK', 'CLP', 'PYG', 'UGX', 'RWF']) ? 0 : (in_array($gwCur, ['KWD', 'BHD', 'OMR', 'JOD', 'TND']) ? 3 : 2);
                $gwFxFormatted = rtrim(rtrim(number_format((float) ($gwRate ?? 1), 4, '.', ''), '0'), '.');
            @endphp
            <strong style="color: #E8A03A; font-size: 16px;">Total Charged ({{ $gwCur }}): {{ $gwCur }} {{ number_format($gwTotal, $gwDecimals) }}</strong>
            <br><span style="color: #F4F2EE; font-size: 13px;">Order total ${{ number_format((float) $order->total, 2) }} USD (FX {{ $gwFxFormatted }})</span>
            @else
            <strong style="color: #E8A03A; font-size: 16px;">Total Charged (USD): ${{ number_format((float) $order->total, 2) }} USD</strong>
            <br><span style="color: #F4F2EE; font-size: 13px;">Order total {{ number_format((float) $order->total, 2) }} USD</span>
            @endif
            @if ($order->payment_method === 'cod')
            @php
                $cur = strtoupper((string) ($order->display_currency ?? 'USD'));
                $decimals = in_array($cur, ['JPY', 'KRW', 'VND', 'ISK', 'CLP', 'PYG', 'UGX', 'RWF']) ? 0 : (in_array($cur, ['KWD', 'BHD', 'OMR', 'JOD', 'TND']) ? 3 : 2);
                $fxFormatted = rtrim(rtrim(number_format((float) ($order->fx_rate ?? 1), 4, '.', ''), '0'), '.');
            @endphp
            <br><span style="color: #E8A03A; font-size: 13px; font-weight: bold;">
                @if ($cur !== 'USD' && $order->display_total !== null)
                Cash to pay on delivery: {{ $cur }} {{ number_format((float) $order->display_total, $decimals) }} (rate {{ $fxFormatted }}, fixed at order time)
                @else
                Cash to pay on delivery: USD {{ number_format((float) $order->total, 2) }}
                @endif
            </span>
            @elseif (($order->display_currency ?? 'USD') !== 'USD' && $order->display_total !== null)
            @php
                $cur = strtoupper((string) $order->display_currency);
                $decimals = in_array($cur, ['JPY', 'KRW', 'VND', 'ISK', 'CLP', 'PYG', 'UGX', 'RWF']) ? 0 : (in_array($cur, ['KWD', 'BHD', 'OMR', 'JOD', 'TND']) ? 3 : 2);
                $fxFormatted = rtrim(rtrim(number_format((float) ($order->fx_rate ?? 1), 4, '.', ''), '0'), '.');
            @endphp
            <br><span style="color: #A09FA8; font-size: 12px;">
                Approx. local total ({{ $cur }} at rate {{ $fxFormatted }}): {{ $cur }} {{ number_format((float) $order->display_total, $decimals) }}
            </span>
            @endif
        </p>

        <p style="margin: 0 0 10px; color: #A09FA8; font-size: 12px;">
            Shipping to: {{ $order->shipping_address_line1 }}, {{ $order->shipping_city }}, {{ $order->shipping_state }} {{ $order->shipping_pincode }}, {{ $order->shipping_country }}
        </p>
        <p style="margin: 0; color: #A09FA8; font-size: 12px;">
            Questions about your order? Reply directly or email <a href="mailto:{{ config('mail.support_reply_to', 'protokeylabs@gmail.com') }}" style="color: #E8A03A;">{{ config('mail.support_reply_to', 'protokeylabs@gmail.com') }}</a>.
        </p>
    </div>
</body>
</html>
