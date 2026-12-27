<?php

namespace App\Services;

use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Support\CatalogCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShippingService
{
    public function __construct(
        protected SettingService $settingService,
        protected GeoService $geoService
    ) {}

    /**
     * Countries selectable on checkout/account forms (active zone countries unless unlisted is allowed).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getShippableCountries(): array
    {
        $version = CatalogCache::version();
        $allowUnlisted = filter_var($this->settingService->get('ship_to_unlisted_countries', false), FILTER_VALIDATE_BOOLEAN);
        $cacheKey = "shipping:countries:v{$version}:" . ($allowUnlisted ? 'all' : 'zones');

        return Cache::remember($cacheKey, 300, function () use ($allowUnlisted) {
            if ($allowUnlisted) {
                return $this->geoService->getCountries();
            }

            $zoneCountries = ShippingZoneCountry::query()
                ->whereHas('zone', fn ($q) => $q->where('is_active', true))
                ->orderBy('country_name')
                ->get(['country_iso2', 'country_name']);

            if ($zoneCountries->isEmpty()) {
                return [];
            }

            $geoLookup = [];
            $cachedGeo = Cache::get('geo:countries:fresh') ?? Cache::get('geo:countries:stale') ?? [];
            if (is_array($cachedGeo)) {
                foreach ($cachedGeo as $row) {
                    if (is_array($row) && !empty($row['iso2'])) {
                        $geoLookup[strtoupper((string) $row['iso2'])] = $row;
                    }
                }
            }

            return $zoneCountries->map(function (ShippingZoneCountry $c) use ($geoLookup) {
                $iso2 = strtoupper($c->country_iso2);
                $meta = $geoLookup[$iso2] ?? null;
                return [
                    'iso2' => $iso2,
                    'name' => $meta['name'] ?? $c->country_name,
                    'phone_code' => $meta['phone_code'] ?? '',
                    'currency' => $meta['currency'] ?? 'USD',
                ];
            })->values()->all();
        });
    }

    /**
     * Resolve authoritative shipping zone and country identity for a checkout/quote input.
     */
    public function resolveForCountry(string $countryInput, ?string $countryCodeInput = null): array
    {
        $raw = trim($countryCodeInput ?: $countryInput);
        if ($raw === '') {
            throw ValidationException::withMessages([
                'shipping_country' => ['Please select a shipping country.'],
            ]);
        }

        $zoneCountry = $this->findZoneCountry($raw, trim($countryInput));
        if ($zoneCountry && $zoneCountry->zone && $zoneCountry->zone->is_active) {
            $zone = $zoneCountry->zone;

            return [
                'country_iso2' => strtoupper($zoneCountry->country_iso2),
                'country_name' => $zoneCountry->country_name,
                'zone_id' => $zone->id,
                'zone_name' => $zone->name,
                'standard_rate_usd' => (float) $zone->standard_rate_usd,
                'express_rate_usd' => $zone->express_rate_usd !== null ? (float) $zone->express_rate_usd : null,
                'free_shipping_threshold_usd' => $zone->free_shipping_threshold_usd !== null
                    ? (float) $zone->free_shipping_threshold_usd
                    : null,
                'estimated_days_min' => (int) $zone->estimated_days_min,
                'estimated_days_max' => (int) $zone->estimated_days_max,
                'estimated_weeks_min' => (int) ($zone->estimated_weeks_min ?? max(1, (int) ceil(((int) $zone->estimated_days_min) / 7))),
                'estimated_weeks_max' => (int) ($zone->estimated_weeks_max ?? max(1, (int) ceil(((int) $zone->estimated_days_max) / 7))),
                'cod_allowed' => (bool) $zone->cod_allowed,
            ];
        }

        $allowUnlisted = filter_var($this->settingService->get('ship_to_unlisted_countries', false), FILTER_VALIDATE_BOOLEAN);
        if (!$allowUnlisted) {
            throw ValidationException::withMessages([
                'shipping_country' => ['We do not ship to this country yet.'],
            ]);
        }

        $meta = $this->geoService->resolveCountryMeta($raw) ?? $this->geoService->resolveCountryMeta($countryInput);
        $iso2 = $meta['iso2'] ?? (preg_match('/^[A-Za-z]{2}$/', $raw) ? strtoupper($raw) : null);
        $name = $meta['name'] ?? (trim($countryInput) !== '' ? trim($countryInput) : $raw);

        return [
            'country_iso2' => $iso2,
            'country_name' => $name,
            'zone_id' => null,
            'zone_name' => 'Default global fallback',
            'standard_rate_usd' => (float) $this->settingService->get('shipping_fee_standard', 9.99),
            'express_rate_usd' => (float) $this->settingService->get('shipping_fee_express', 24.99),
            'free_shipping_threshold_usd' => (float) $this->settingService->get('free_shipping_threshold', 75.0),
            'estimated_days_min' => 28,
            'estimated_days_max' => 56,
            'estimated_weeks_min' => 4,
            'estimated_weeks_max' => 8,
            'cod_allowed' => (bool) $this->settingService->get('cod_enabled', true),
        ];
    }

    private function findZoneCountry(string $primary, string $fallbackName): ?ShippingZoneCountry
    {
        if (preg_match('/^[A-Za-z]{2}$/', $primary)) {
            $byIso = ShippingZoneCountry::with('zone')
                ->where('country_iso2', strtoupper($primary))
                ->first();
            if ($byIso) {
                return $byIso;
            }
        }

        $candidates = array_values(array_unique(array_filter([strtolower($primary), strtolower($fallbackName)])));
        if (!empty($candidates)) {
            $byName = ShippingZoneCountry::with('zone')
                ->whereIn(DB::raw('LOWER(country_name)'), $candidates)
                ->first();
            if ($byName) {
                return $byName;
            }
        }

        $meta = $this->geoService->resolveCountryMeta($primary) ?? $this->geoService->resolveCountryMeta($fallbackName);
        if ($meta) {
            return ShippingZoneCountry::with('zone')
                ->where('country_iso2', $meta['iso2'])
                ->first();
        }

        return null;
    }
}
