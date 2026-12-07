<?php

namespace App\Services;

use App\Models\CurrencyRate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CurrencyRateService
{
    private const CACHE_KEY = 'currency:rates:public';
    private const STALE_CACHE_KEY = 'currency:rates:stale';
    private const ZERO_DECIMAL_CURRENCIES = ['JPY', 'KRW', 'VND', 'ISK', 'CLP', 'PYG', 'UGX', 'RWF'];
    private const THREE_DECIMAL_CURRENCIES = ['KWD', 'BHD', 'OMR', 'JOD', 'TND'];

    public function __construct(protected GeoService $geoService) {}

    /**
     * Refresh USD-based FX rates from ExchangeRate API. Retains prior table on failure.
     */
    public function refreshRates(): array
    {
        $key = (string) config('services.exchangerate.key', '');
        if ($key === '') {
            $this->warnIfStale();
            return ['updated' => false, 'count' => 0, 'message' => 'EXCHANGERATE_API_KEY is not configured.'];
        }

        $maskedUrl = 'https://v6.exchangerate-api.com/v6/***/latest/USD';
        $endpoint = "https://v6.exchangerate-api.com/v6/{$key}/latest/USD";

        try {
            $response = Http::acceptJson()
                ->timeout(5)
                ->retry(2, 200, null, false)
                ->get($endpoint);

            if (!$response->successful()) {
                Log::warning('Exchange rate refresh failed.', [
                    'url' => $maskedUrl,
                    'status' => $response->status(),
                ]);
                $this->warnIfStale();
                return ['updated' => false, 'count' => 0, 'message' => 'Upstream returned HTTP ' . $response->status()];
            }

            $data = $response->json();
            $rawRates = is_array($data) ? ($data['conversion_rates'] ?? $data['rates'] ?? null) : null;
            if (!is_array($rawRates) || empty($rawRates)) {
                Log::warning('Exchange rate refresh payload missing conversion_rates.', ['url' => $maskedUrl]);
                $this->warnIfStale();
                return ['updated' => false, 'count' => 0, 'message' => 'Invalid upstream payload.'];
            }

            $now = now();
            $rows = [];
            foreach ($rawRates as $code => $val) {
                $cleanCode = strtoupper(trim((string) $code));
                if (!preg_match('/^[A-Z]{3}$/', $cleanCode) || !is_numeric($val) || (float) $val <= 0) {
                    continue;
                }
                $rows[$cleanCode] = [
                    'code' => $cleanCode,
                    'rate' => (float) $val,
                    'fetched_at' => $now,
                    'updated_at' => $now,
                    'created_at' => $now,
                ];
            }

            $rows['USD'] = [
                'code' => 'USD',
                'rate' => 1.0,
                'fetched_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ];

            DB::transaction(function () use ($rows) {
                CurrencyRate::upsert(
                    array_values($rows),
                    ['code'],
                    ['rate', 'fetched_at', 'updated_at']
                );
            });

            Cache::forget(self::CACHE_KEY);
            Cache::forever(self::STALE_CACHE_KEY, $this->buildRatesSnapshotFromDb());

            return ['updated' => true, 'count' => count($rows), 'fetched_at' => $now->toIso8601String()];
        } catch (\Throwable $e) {
            // Never log exception message directly if an HTTP client exception includes the API key URL.
            Log::warning('Exchange rate refresh request threw exception.', [
                'url' => $maskedUrl,
                'exception' => get_class($e),
            ]);
            $this->warnIfStale();
            return ['updated' => false, 'count' => 0, 'message' => 'Upstream request failed cleanly.'];
        }
    }

    public function getPublicRatesPayload(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, function () {
            $snapshot = $this->buildRatesSnapshotFromDb();
            if (empty($snapshot['rates'])) {
                $stale = Cache::get(self::STALE_CACHE_KEY);
                if (is_array($stale) && !empty($stale['rates'])) {
                    $snapshot = $stale;
                }
            }

            $rates = $snapshot['rates'] ?? [];
            $countryMeta = $this->geoService->getCountriesWithMeta();
            $countries = $countryMeta['countries'] ?? [];
            $isFallback = !empty($countryMeta['is_fallback']);

            // Only narrow saved FX rates to the country catalog when real upstream/cached metadata is present.
            if (!$isFallback && !empty($countries)) {
                $supportedCodes = collect($countries)
                    ->pluck('currency')
                    ->map(fn ($c) => strtoupper(trim((string) $c)))
                    ->filter(fn ($c) => preg_match('/^[A-Z]{3}$/', $c) === 1)
                    ->push('USD')
                    ->unique()
                    ->all();

                $rates = array_intersect_key($rates, array_flip($supportedCodes));
            }

            if (!isset($rates['USD'])) {
                $rates['USD'] = 1.0;
            }
            ksort($rates);

            return [
                'base' => 'USD',
                'fetched_at' => $snapshot['fetched_at'] ?? null,
                'rates' => $rates,
            ];
        });
    }

    public function convertUsdAmount(float $usdAmount, ?string $requestedCurrency): array
    {
        $code = strtoupper(trim((string) ($requestedCurrency ?: 'USD')));
        if (!preg_match('/^[A-Z]{3}$/', $code) || $code === 'USD') {
            return [
                'display_currency' => 'USD',
                'fx_rate' => 1.0,
                'display_total' => round($usdAmount, 2),
            ];
        }

        $row = CurrencyRate::where('code', $code)->first();
        if (!$row || (float) $row->rate <= 0) {
            return [
                'display_currency' => 'USD',
                'fx_rate' => 1.0,
                'display_total' => round($usdAmount, 2),
            ];
        }

        $rate = (float) $row->rate;
        $decimals = $this->currencyDecimals($code);

        return [
            'display_currency' => $code,
            'fx_rate' => $rate,
            'display_total' => round($usdAmount * $rate, $decimals),
        ];
    }

    public function getRateForCurrency(string $code): ?float
    {
        $upper = strtoupper(trim($code));
        if ($upper === 'USD') {
            return 1.0;
        }
        if (!preg_match('/^[A-Z]{3}$/', $upper)) {
            return null;
        }

        $dbRate = CurrencyRate::where('code', $upper)->value('rate');
        if ($dbRate !== null && (float) $dbRate > 0) {
            return (float) $dbRate;
        }

        $stale = Cache::get(self::STALE_CACHE_KEY);
        $staleRate = is_array($stale) ? ($stale['rates'][$upper] ?? null) : null;
        if ($staleRate !== null && (float) $staleRate > 0) {
            return (float) $staleRate;
        }

        return null;
    }

    public function toSubunits(float $amount, string $currency): int
    {
        $decimals = $this->currencyDecimals($currency);
        $multiplier = 10 ** $decimals;

        return (int) round($amount * $multiplier);
    }

    public function currencyDecimals(string $code): int
    {
        $upper = strtoupper($code);
        if (in_array($upper, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return 0;
        }
        if (in_array($upper, self::THREE_DECIMAL_CURRENCIES, true)) {
            return 3;
        }
        return 2;
    }

    private function buildRatesSnapshotFromDb(): array
    {
        $all = CurrencyRate::all(['code', 'rate', 'fetched_at']);
        if ($all->isEmpty()) {
            return ['fetched_at' => null, 'rates' => ['USD' => 1.0]];
        }

        $latestAt = $all->max('fetched_at');
        $rates = [];
        foreach ($all as $item) {
            $rates[$item->code] = (float) $item->rate;
        }

        return [
            'fetched_at' => $latestAt ? Carbon::parse($latestAt)->toIso8601String() : null,
            'rates' => $rates,
        ];
    }

    private function warnIfStale(): void
    {
        $latest = CurrencyRate::max('fetched_at');
        if ($latest && Carbon::parse($latest)->lt(now()->subHours(48))) {
            Log::warning('Currency rates are older than 48 hours.', [
                'last_fetched_at' => Carbon::parse($latest)->toIso8601String(),
            ]);
        }
    }
}
