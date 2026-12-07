<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CurrencyRateService;
use App\Services\GeoService;
use App\Services\RazorpayPaymentService;
use App\Services\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeoCurrencyController extends Controller
{
    public function __construct(
        protected GeoService $geoService,
        protected CurrencyRateService $currencyRateService,
        protected ShippingService $shippingService,
        protected RazorpayPaymentService $razorpayService
    ) {}

    public function shippingCountries(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'countries' => $this->shippingService->getShippableCountries(),
        ]);
    }

    public function countries(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'countries' => $this->geoService->getCountries(),
        ]);
    }

    public function states(string $iso2): JsonResponse
    {
        if (!preg_match('/^[A-Za-z]{2}$/', $iso2)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid country code. Expected a 2-letter ISO code.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'country' => strtoupper($iso2),
            'states' => $this->geoService->getStates($iso2),
        ]);
    }

    public function detect(Request $request): JsonResponse
    {
        $country = null;

        // Only trust CF-IPCountry when the request arrived through a configured trusted proxy.
        if ($request->isFromTrustedProxy()) {
            $raw = strtoupper(trim((string) $request->header('CF-IPCountry', '')));
            if (preg_match('/^[A-Z]{2}$/', $raw) && !in_array($raw, ['XX', 'T1'], true)) {
                $country = $raw;
            }
        }

        return response()->json([
            'success' => true,
            'country' => $country,
        ]);
    }

    public function rates(): JsonResponse
    {
        $payload = $this->currencyRateService->getPublicRatesPayload();

        return response()->json([
            'success' => true,
            'base' => $payload['base'],
            'fetched_at' => $payload['fetched_at'],
            'rates' => $payload['rates'],
            'gateway_currency' => $this->razorpayService->getCurrency(),
        ]);
    }
}
