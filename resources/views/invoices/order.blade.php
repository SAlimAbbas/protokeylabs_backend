<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Invoice - {{ $order->order_number }}</title>
    <style>
        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; font-size: 12px; color: #333; line-height: 1.5; margin: 0; padding: 20px; }
        .header { border-bottom: 2px solid #E8A03A; padding-bottom: 15px; margin-bottom: 20px; }
        .logo { font-size: 24px; font-weight: bold; color: #0E0E12; letter-spacing: 2px; }
        .logo span { color: #E8A03A; }
        .invoice-title { font-size: 20px; font-weight: bold; text-align: right; float: right; color: #555; }
        .clear { clear: both; }
        .details-table { width: 100%; margin-bottom: 25px; }
        .details-table td { vertical-align: top; width: 50%; }
        .items-table { width: 100%; border-collapse: collapse; margin-bottom: 25px; }
        .items-table th { background: #0E0E12; color: #FFF; text-align: left; padding: 8px; font-size: 11px; text-transform: uppercase; }
        .items-table td { padding: 8px; border-bottom: 1px solid #EEE; }
        .total-table { width: 40%; float: right; border-collapse: collapse; margin-bottom: 20px; }
        .total-table td { padding: 6px 8px; }
        .total-row { font-size: 14px; font-weight: bold; border-top: 2px solid #E8A03A; color: #0E0E12; }
        .footer { text-align: center; color: #888; font-size: 10px; margin-top: 40px; border-top: 1px solid #EEE; padding-top: 15px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="invoice-title">INVOICE<br><span style="font-size: 12px; font-weight: normal; color: #888;">{{ $order->order_number }}</span></div>
        <div class="logo">PROTO<span>KEY</span>LABS</div>
        <div style="font-size: 10px; color: #777;">Kanpur, Uttar Pradesh, India · orders@protokeylab.com</div>
        <div class="clear"></div>
    </div>

    <table class="details-table">
        <tr>
            <td>
                <strong>Billed & Shipped To:</strong><br>
                {{ $order->shipping_name }}<br>
                {{ $order->shipping_address_line1 }}<br>
                @if($order->shipping_address_line2) {{ $order->shipping_address_line2 }}<br> @endif
                {{ $order->shipping_city }}, {{ $order->shipping_state }} {{ $order->shipping_pincode }}<br>
                {{ $order->shipping_country }}<br>
                Phone: {{ $order->shipping_phone }}
            </td>
            <td style="text-align: right;">
                <strong>Order Date:</strong> {{ $order->created_at->format('F d, Y') }}<br>
                <strong>Payment Method:</strong> {{ strtoupper($order->payment_method) }}<br>
                <strong>Payment Status:</strong> {{ strtoupper($order->payment_status) }}<br>
                <strong>Shipping Tier:</strong> {{ ucfirst($order->shipping_method) }}
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th>Figure / Item Description</th>
                <th>Series</th>
                <th style="text-align: center;">Qty</th>
                <th style="text-align: right;">Unit Price</th>
                <th style="text-align: right;">Line Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($order->items as $item)
            <tr>
                <td><strong>{{ $item->product_name }}</strong>@if($item->scale || $item->version)<br><span style="font-size: 10px; color: #666;">{{ trim(($item->scale ? $item->scale . ' Scale' : '') . ($item->version ? ' · ' . $item->version : '')) }}</span>@endif</td>
                <td>{{ $item->product_series ?? 'Collector Figure' }}</td>
                <td style="text-align: center;">{{ $item->qty }}</td>
                <td style="text-align: right;">${{ number_format($item->price, 2) }}</td>
                <td style="text-align: right;">${{ number_format($item->subtotal, 2) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <table class="total-table">
        <tr>
            <td>Subtotal:</td>
            <td style="text-align: right;">${{ number_format($order->subtotal, 2) }}</td>
        </tr>
        @if($order->discount_amount > 0)
        <tr>
            <td style="color: #4CAF7D;">Discount ({{ $order->coupon_code }}):</td>
            <td style="text-align: right; color: #4CAF7D;">-${{ number_format($order->discount_amount, 2) }}</td>
        </tr>
        @endif
        <tr>
            <td>Shipping:</td>
            <td style="text-align: right;">{{ $order->shipping_charge == 0 ? 'FREE' : '$' . number_format($order->shipping_charge, 2) }}</td>
        </tr>
        @if($order->cod_charge > 0)
        <tr>
            <td>COD Fee:</td>
            <td style="text-align: right;">${{ number_format($order->cod_charge, 2) }}</td>
        </tr>
        @endif
        @php
            $pdata = is_array($order->payment_data) ? $order->payment_data : [];
            $gwCur = strtoupper((string) ($pdata['gateway_currency'] ?? ''));
            $gwTotal = isset($pdata['gateway_amount']) ? (float) $pdata['gateway_amount'] : null;
            $gwRate = isset($pdata['gateway_fx_rate']) ? (float) $pdata['gateway_fx_rate'] : null;
        @endphp
        @if($order->payment_method === 'razorpay' && $gwCur && $gwCur !== 'USD' && $gwTotal !== null)
        @php
            $gwDecimals = in_array($gwCur, ['JPY', 'KRW', 'VND', 'ISK', 'CLP', 'PYG', 'UGX', 'RWF']) ? 0 : (in_array($gwCur, ['KWD', 'BHD', 'OMR', 'JOD', 'TND']) ? 3 : 2);
            $gwFxFormatted = rtrim(rtrim(number_format((float) ($gwRate ?? 1), 4, '.', ''), '0'), '.');
        @endphp
        <tr class="total-row">
            <td>Total Charged ({{ $gwCur }}):</td>
            <td style="text-align: right; color: #E8A03A;">{{ $gwCur }} {{ number_format($gwTotal, $gwDecimals) }}</td>
        </tr>
        <tr>
            <td style="font-size: 11px; color: #333;">Order base total (USD, FX {{ $gwFxFormatted }})</td>
            <td style="text-align: right; font-size: 11px; color: #333;">{{ number_format($order->total, 2) }} USD</td>
        </tr>
        @else
        <tr class="total-row">
            <td>Grand Total (USD):</td>
            <td style="text-align: right; color: #E8A03A;">${{ number_format($order->total, 2) }} USD</td>
        </tr>
        <tr>
            <td style="font-size: 11px; color: #333;">Order total</td>
            <td style="text-align: right; font-size: 11px; color: #333;">{{ number_format($order->total, 2) }} USD</td>
        </tr>
        @endif
        @if($order->payment_method === 'cod')
        @php
            $cur = strtoupper((string) ($order->display_currency ?? 'USD'));
            $decimals = in_array($cur, ['JPY', 'KRW', 'VND', 'ISK', 'CLP', 'PYG', 'UGX', 'RWF']) ? 0 : (in_array($cur, ['KWD', 'BHD', 'OMR', 'JOD', 'TND']) ? 3 : 2);
            $fxFormatted = rtrim(rtrim(number_format((float) ($order->fx_rate ?? 1), 4, '.', ''), '0'), '.');
        @endphp
        <tr>
            <td style="color: #222; font-size: 11px; font-weight: bold;">Cash to pay on delivery:</td>
            <td style="text-align: right; color: #222; font-size: 11px; font-weight: bold;">
                @if($cur !== 'USD' && $order->display_total !== null)
                {{ $cur }} {{ number_format((float) $order->display_total, $decimals) }} (rate {{ $fxFormatted }}, fixed at order time)
                @else
                USD {{ number_format((float) $order->total, 2) }}
                @endif
            </td>
        </tr>
        @elseif(($order->display_currency ?? 'USD') !== 'USD' && $order->display_total !== null)
        @php
            $cur = strtoupper((string) $order->display_currency);
            $decimals = in_array($cur, ['JPY', 'KRW', 'VND', 'ISK', 'CLP', 'PYG', 'UGX', 'RWF']) ? 0 : (in_array($cur, ['KWD', 'BHD', 'OMR', 'JOD', 'TND']) ? 3 : 2);
            $fxFormatted = rtrim(rtrim(number_format((float) ($order->fx_rate ?? 1), 4, '.', ''), '0'), '.');
        @endphp
        <tr>
            <td style="color: #666; font-size: 11px;">Local Equivalent ({{ $cur }}, FX {{ $fxFormatted }}):</td>
            <td style="text-align: right; color: #555; font-size: 11px;">
                {{ $cur }} {{ number_format((float) $order->display_total, $decimals) }}
            </td>
        </tr>
        @endif
    </table>
    <div class="clear"></div>

    <div class="footer">
        Thank you for collecting with ProtoKeyLabs! Figures are protected by our 100% transit guarantee.<br>
        For inquiries or repairs, contact us at orders@protokeylab.com.
    </div>
</body>
</html>
