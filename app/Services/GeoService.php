<?php

namespace App\Services;

use App\Models\ShippingZoneCountry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class GeoService
{
    private const BASE_URL = 'https://api.countrystatecity.in/v1';
    private const CACHE_KEY_COUNTRIES = 'geo:countries:fresh';
    private const STALE_KEY_COUNTRIES = 'geo:countries:stale';
    private const TTL_DAYS = 30;

    /**
     * Get cached list of countries mapped strictly to our own schema (no emojis).
     */
    public function getCountries(): array
    {
        return $this->getCountriesWithMeta()['countries'];
    }

    /**
     * Return countries plus whether data came strictly from shipping-zone fallback rows.
     *
     * @return array{countries: array<int, array<string, mixed>>, is_fallback: bool}
     */
    public function getCountriesWithMeta(): array
    {
        $fresh = Cache::get(self::CACHE_KEY_COUNTRIES);
        if (is_array($fresh) && count($fresh) > 0) {
            return ['countries' => $fresh, 'is_fallback' => false];
        }

        $apiKey = (string) config('services.countrystatecity.key', '');
        if ($apiKey !== '') {
            try {
                $response = Http::withHeaders(['X-CSCAPI-KEY' => $apiKey])
                    ->acceptJson()
                    ->timeout(5)
                    ->retry(2, 200, null, false)
                    ->get(self::BASE_URL . '/countries');

                if ($response->successful() && is_array($response->json())) {
                    $mapped = [];
                    foreach ($response->json() as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $iso2 = strtoupper(trim((string) ($row['iso2'] ?? '')));
                        $name = trim((string) ($row['name'] ?? ''));
                        if (!preg_match('/^[A-Z]{2}$/', $iso2) || $name === '') {
                            continue;
                        }
                        $phoneCode = preg_replace('/[^0-9+\-]/', '', (string) ($row['phonecode'] ?? $row['phone_code'] ?? '')) ?? '';
                        if ($phoneCode !== '' && !str_starts_with($phoneCode, '+')) {
                            $phoneCode = '+' . $phoneCode;
                        }
                        $currency = strtoupper(trim((string) ($row['currency'] ?? 'USD')));
                        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                            $currency = 'USD';
                        }
                        $mapped[] = [
                            'iso2' => $iso2,
                            'name' => $name,
                            'phone_code' => $phoneCode,
                            'currency' => $currency,
                        ];
                    }

                    if (count($mapped) > 0) {
                        usort($mapped, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
                        Cache::put(self::CACHE_KEY_COUNTRIES, $mapped, now()->addDays(self::TTL_DAYS));
                        Cache::forever(self::STALE_KEY_COUNTRIES, $mapped);
                        return ['countries' => $mapped, 'is_fallback' => false];
                    }
                } else {
                    Log::warning('Geo countries upstream returned non-200 status.', ['status' => $response->status()]);
                }
            } catch (\Throwable $e) {
                Log::warning('Geo countries upstream request failed.', ['error' => $e->getMessage()]);
            }
        }

        $stale = Cache::get(self::STALE_KEY_COUNTRIES);
        if (is_array($stale) && count($stale) > 0) {
            return ['countries' => $stale, 'is_fallback' => false];
        }

        $fallbackRows = ShippingZoneCountry::query()
            ->select(['country_iso2', 'country_name'])
            ->distinct()
            ->orderBy('country_name')
            ->get()
            ->map(fn (ShippingZoneCountry $c) => [
                'iso2' => strtoupper($c->country_iso2),
                'name' => $c->country_name,
                'phone_code' => '',
                'currency' => 'USD',
            ])
            ->values()
            ->all();

        return ['countries' => $fallbackRows, 'is_fallback' => true];
    }

    /**
     * Get states/regions for an ISO2 country code (30-day cache + stale backup).
     */
    public function getStates(string $iso2): array
    {
        $cleanIso2 = strtoupper(trim($iso2));
        if (!preg_match('/^[A-Z]{2}$/', $cleanIso2)) {
            throw ValidationException::withMessages([
                'iso2' => ['Country code must be a valid 2-letter ISO code.'],
            ]);
        }

        $freshKey = "geo:states:fresh:{$cleanIso2}";
        $staleKey = "geo:states:stale:{$cleanIso2}";

        $fresh = Cache::get($freshKey);
        if (is_array($fresh)) {
            return $fresh;
        }

        $apiKey = (string) config('services.countrystatecity.key', '');
        if ($apiKey !== '') {
            try {
                $response = Http::withHeaders(['X-CSCAPI-KEY' => $apiKey])
                    ->acceptJson()
                    ->timeout(5)
                    ->retry(2, 200, null, false)
                    ->get(self::BASE_URL . "/countries/{$cleanIso2}/states");

                if ($response->successful() && is_array($response->json())) {
                    $mapped = [];
                    foreach ($response->json() as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $code = strtoupper(trim((string) ($row['iso2'] ?? $row['code'] ?? '')));
                        $name = trim((string) ($row['name'] ?? ''));
                        if ($name === '') {
                            continue;
                        }
                        $mapped[] = [
                            'code' => $code !== '' ? $code : substr(strtoupper($name), 0, 10),
                            'name' => $name,
                        ];
                    }

                    usort($mapped, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
                    Cache::put($freshKey, $mapped, now()->addDays(self::TTL_DAYS));
                    Cache::forever($staleKey, $mapped);
                    return $mapped;
                }

                Log::warning('Geo states upstream returned non-200 status.', [
                    'iso2' => $cleanIso2,
                    'status' => $response->status(),
                ]);
            } catch (\Throwable $e) {
                Log::warning('Geo states upstream request failed.', [
                    'iso2' => $cleanIso2,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $stale = Cache::get($staleKey);
        return is_array($stale) ? $stale : [];
    }

    public function resolveCountryMeta(string $input): ?array
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        $countries = $this->getCountries();
        $upper = strtoupper($trimmed);
        $lower = strtolower($trimmed);

        foreach ($countries as $country) {
            if ($country['iso2'] === $upper || strtolower($country['name']) === $lower) {
                return $country;
            }
        }

        return null;
    }
}
