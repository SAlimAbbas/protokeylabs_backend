<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Custom Commission — {{ $customOrder->reference_number }}</title>
</head>
<body style="font-family: Arial, sans-serif; background-color: #0A0A0A; color: #F4F2EE; padding: 24px;">
    <div style="max-width: 600px; margin: 0 auto; background-color: #121212; border: 1px solid #262626; border-radius: 8px; padding: 24px;">
        <h1 style="margin: 0 0 8px; color: #E8A03A; font-size: 22px;">
            {{ $isSubmissionAck ? 'Custom Commission Received' : 'Custom Commission Updated' }}
        </h1>
        <p style="margin: 0 0 16px; color: #A09FA8; font-size: 14px;">
            Hi {{ $customOrder->name ?: 'Collector' }},
            @if ($isSubmissionAck)
                thank you for submitting your custom commission request with ProtoKeyLabs. Our studio team will review your references and reply soon.
            @else
                there is an update on your custom commission request with ProtoKeyLabs.
            @endif
        </p>

        @php
            $statusLabel = ucwords(str_replace('_', ' ', (string) ($customOrder->status ?: 'new')));
            $sizeLabel = $customOrder->size_preference === 'life_size' ? 'Life size' : (string) $customOrder->size_preference;
        @endphp

        <div style="background-color: #181818; border: 1px solid #262626; border-radius: 6px; padding: 14px; margin-bottom: 16px; font-size: 14px; line-height: 1.65;">
            <strong>Reference Number:</strong> <span style="font-family: monospace; color: #E8A03A;">{{ $customOrder->reference_number }}</span><br>
            <strong>Character:</strong> {{ $customOrder->character_name }}<br>
            @if ($customOrder->series_reference)
                <strong>Series:</strong> {{ $customOrder->series_reference }}<br>
            @endif
            <strong>Scale / Size:</strong> {{ $sizeLabel }}<br>
            <strong>Status:</strong> <span style="color: #E8A03A; font-weight: bold;">{{ $statusLabel }}</span>
            @if ($customOrder->quoted_price_inr !== null)
                <br><strong>Quoted Price:</strong> <span style="color: #4CAF7D; font-weight: bold;">₹{{ number_format((float) $customOrder->quoted_price_inr, 2) }} INR</span>
                @if ($customOrder->quoted_price !== null)
                    <span style="color: #A09FA8; font-size: 12px;"> (approx. ${{ number_format((float) $customOrder->quoted_price, 2) }} USD)</span>
                @endif
            @elseif ($customOrder->quoted_price !== null)
                <br><strong>Quoted Price:</strong> <span style="color: #4CAF7D; font-weight: bold;">${{ number_format((float) $customOrder->quoted_price, 2) }} USD</span>
            @endif
        </div>

        @if ($customOrder->admin_notes)
        <div style="background-color: #181818; border-left: 3px solid #E8A03A; border-radius: 4px; padding: 12px 14px; margin-bottom: 16px; font-size: 14px; line-height: 1.55;">
            <div style="color: #E8A03A; font-weight: bold; margin-bottom: 4px; font-size: 12px; text-transform: uppercase;">Studio Notes</div>
            <div style="color: #F4F2EE;">{!! nl2br(e($customOrder->admin_notes)) !!}</div>
        </div>
        @endif

        <p style="margin: 0; color: #A09FA8; font-size: 12px; line-height: 1.5;">
            If you have questions or additional reference photos, reply directly to <a href="mailto:{{ config('mail.support_reply_to', 'protokeylabs@gmail.com') }}" style="color: #E8A03A;">{{ config('mail.support_reply_to', 'protokeylabs@gmail.com') }}</a> or visit <a href="{{ rtrim((string) config('app.url'), '/') }}/contact" style="color: #E8A03A;">ProtoKeyLabs Contact</a>.
        </p>
    </div>
</body>
</html>
