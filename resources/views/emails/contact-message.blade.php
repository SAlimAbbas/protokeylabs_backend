<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Contact Inquiry — {{ $contactMessage->subject }}</title>
</head>
<body style="font-family: Arial, sans-serif; background-color: #0A0A0A; color: #F4F2EE; padding: 24px;">
    <div style="max-width: 600px; margin: 0 auto; background-color: #121212; border: 1px solid #262626; border-radius: 8px; padding: 24px;">
        <h1 style="margin: 0 0 8px; color: #E8A03A; font-size: 20px;">New Contact Inquiry</h1>
        <p style="margin: 0 0 16px; color: #A09FA8; font-size: 14px;">
            Received from the ProtoKeyLabs storefront contact form.
        </p>

        <p style="margin: 0 0 16px; font-size: 14px; line-height: 1.6;">
            <strong>From:</strong> {{ $contactMessage->name }} ({{ $contactMessage->email }})<br>
            <strong>Subject:</strong> {{ $contactMessage->subject }}<br>
            <strong>Submitted:</strong> {{ $contactMessage->created_at?->toDateTimeString() ?? now()->toDateTimeString() }}
        </p>

        <div style="background-color: #181818; border: 1px solid #262626; border-radius: 6px; padding: 16px; font-size: 14px; line-height: 1.6; white-space: pre-wrap;">{{ $contactMessage->message }}</div>
    </div>
</body>
</html>
