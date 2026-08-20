<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0E0E12">

    <title inertia>{{ config('app.name', 'ProtoKeyLabs') }}</title>

    <!-- Google Fonts Preconnect & Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Bebas+Neue&family=DM+Sans:ital,opsz,wght@0,9..40,100..1000;1,9..40,100..1000&family=Space+Mono:ital,wght@0,400;0,700;1,400;1,700&display=swap" rel="stylesheet">

    <!-- Razorpay Checkout Script -->
    <script src="https://checkout.razorpay.com/v1/checkout.js"></script>

    @routes
    @viteReactRefresh
    @vite(['src/main.tsx', "src/Pages/{$page['component']}.tsx"])
    @inertiaHead
</head>
<body class="bg-[#0E0E12] text-[#F4F2EE] font-sans antialiased selection:bg-[#E8A03A] selection:text-[#0E0E12]">
    @inertia
</body>
</html>
