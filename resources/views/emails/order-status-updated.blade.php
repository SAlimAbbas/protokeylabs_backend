<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $headline }} — {{ $order->order_number }}</title>
</head>
<body style="font-family: Arial, sans-serif; background-color: #0A0A0A; color: #F4F2EE; padding: 24px;">
    <div style="max-width: 600px; margin: 0 auto; background-color: #121212; border: 1px solid #262626; border-radius: 8px; padding: 24px;">
        <h1 style="margin: 0 0 8px; color: #E8A03A; font-size: 22px;">{{ $headline }}</h1>
        <p style="margin: 0 0 16px; color: #A09FA8; font-size: 14px;">
            Hi {{ $order->shipping_name ?: 'Collector' }}, here is the latest update for your ProtoKeyLabs order.
        </p>

        <div style="background-color: #181818; border: 1px solid #262626; border-radius: 6px; padding: 14px; margin-bottom: 16px; font-size: 14px; line-height: 1.6;">
            <strong>Order Reference:</strong> {{ $order->order_number }}<br>
            <strong>Current Status:</strong> <span style="color: #E8A03A; font-weight: bold;">{{ ucfirst($order->status) }}</span>
            @if ($previousStatus && $previousStatus !== $order->status)
                <span style="color: #A09FA8; font-size: 12px;">(was {{ ucfirst($previousStatus) }})</span>
            @endif
            <br>
            <strong>Payment:</strong> {{ strtoupper($order->payment_method) }} ({{ ucfirst($order->payment_status) }})
            @if ($statusNote)
                <br><strong>Studio Note:</strong> {{ $statusNote }}
            @endif
        </div>

        @if ($order->shipping_carrier || $order->tracking_number || $order->tracking_url)
        <div style="background-color: #181818; border: 1px solid #E8A03A; border-radius: 6px; padding: 14px; margin-bottom: 16px; font-size: 14px; line-height: 1.6;">
            <div style="color: #E8A03A; font-weight: bold; margin-bottom: 6px;">Shipping &amp; Courier Details</div>
            @if ($order->shipping_carrier)
                <strong>Courier:</strong> {{ $order->shipping_carrier }}<br>
            @endif
            @if ($order->tracking_number)
                <strong>Tracking Number:</strong> <span style="font-family: monospace;">{{ $order->tracking_number }}</span><br>
            @endif
            @php
                $rawTrackUrl = is_string($order->tracking_url) ? trim($order->tracking_url) : '';
                $safeTrackingUrl = (\App\Support\SafeLink::isValidCustomUrl($rawTrackUrl) || (filter_var($rawTrackUrl, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://[a-zA-Z0-9.-]+#i', $rawTrackUrl) === 1))
                    ? $rawTrackUrl
                    : null;
            @endphp
            @if ($safeTrackingUrl)
                <div style="margin-top: 10px;">
                    <a href="{{ $safeTrackingUrl }}" style="display: inline-block; background-color: #E8A03A; color: #0A0A0A; font-weight: bold; text-decoration: none; padding: 8px 14px; border-radius: 6px; font-size: 13px;">
                        Track Shipment
                    </a>
                </div>
                <div style="margin-top: 6px; font-size: 12px; color: #A09FA8; word-break: break-all;">
                    Courier link: {{ $safeTrackingUrl }}
                </div>
            @endif
        </div>
        @endif

        @if ($order->items && $order->items->count() > 0)
        <table style="width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 13px;">
            <thead>
                <tr>
                    <th style="text-align: left; border-bottom: 1px solid #262626; padding: 6px 0; color: #A09FA8;">Item</th>
                    <th style="text-align: center; border-bottom: 1px solid #262626; padding: 6px 0; color: #A09FA8;">Qty</th>
                    <th style="text-align: right; border-bottom: 1px solid #262626; padding: 6px 0; color: #A09FA8;">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($order->items as $item)
                <tr>
                    <td style="padding: 6px 0; border-bottom: 1px solid #1E1E1E;">
                        {{ $item->product_name }}@if ($item->scale || $item->version) ({{ trim(($item->scale && $item->scale !== 'Standard' ? $item->scale . ' Scale' : '') . ($item->version ? ' — ' . $item->version : '')) }})@endif
                    </td>
                    <td style="text-align: center; padding: 6px 0; border-bottom: 1px solid #1E1E1E;">{{ $item->qty }}</td>
                    <td style="text-align: right; padding: 6px 0; border-bottom: 1px solid #1E1E1E;">${{ number_format((float) $item->subtotal, 2) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif

        <p style="margin: 0 0 10px; color: #A09FA8; font-size: 12px; line-height: 1.5;">
            Delivery address: {{ $order->shipping_address_line1 }}, {{ $order->shipping_city }}, {{ $order->shipping_state }} {{ $order->shipping_pincode }}, {{ $order->shipping_country }}
        </p>
        <p style="margin: 0; color: #A09FA8; font-size: 12px; line-height: 1.5;">
            Questions about your order? Reply directly or email <a href="mailto:{{ config('mail.support_reply_to', 'protokeylabs@gmail.com') }}" style="color: #E8A03A;">{{ config('mail.support_reply_to', 'protokeylabs@gmail.com') }}</a>.
        </p>
    </div>
</body>
</html>
