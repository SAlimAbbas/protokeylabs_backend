<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Services\AuditService;
use App\Services\CurrencyRateService;
use App\Services\GeoService;
use App\Services\SettingService;
use App\Support\CatalogCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminShippingController extends Controller
{
    public function __construct(
        protected SettingService $settingService,
        protected AuditService $auditService,
        protected GeoService $geoService,
        protected CurrencyRateService $currencyRateService
    ) {}

    public function index(): JsonResponse
    {
        $zones = ShippingZone::with('countries')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'zones' => $zones,
            'ship_to_unlisted_countries' => filter_var(
                $this->settingService->get('ship_to_unlisted_countries', false),
                FILTER_VALIDATE_BOOLEAN
            ),
            'currency_rates' => $this->currencyRateService->getPublicRatesPayload(),
            'inr_rate' => $this->currencyRateService->getRateForCurrency('INR') ?? 85.0,
        ]);
    }

    public function storeZone(Request $request): JsonResponse
    {
        $data = $this->validateZonePayload($request);
        $countries = $data['countries'];
        $moveExisting = !empty($data['move_existing_countries']);
        unset($data['countries'], $data['move_existing_countries']);

        if (!isset($data['sort_order'])) {
            $data['sort_order'] = ((int) ShippingZone::max('sort_order')) + 1;
        }

        return DB::transaction(function () use ($request, $data, $countries, $moveExisting) {
            $this->assertCountryAssignments($countries, null, $moveExisting);
            $zone = ShippingZone::create($data);
            $this->syncZoneCountries($zone, $countries);

            $this->audit($request, 'shipping_zone.created', $zone->id, [
                'name' => $zone->name,
                'countries' => array_column($countries, 'iso2'),
            ]);
            CatalogCache::bump();

            return response()->json([
                'success' => true,
                'zone' => $zone->load('countries'),
                'message' => 'Shipping zone created.',
            ], 201);
        });
    }

    public function updateZone(Request $request, int $id): JsonResponse
    {
        $zone = ShippingZone::findOrFail($id);
        $data = $this->validateZonePayload($request);
        $countries = $data['countries'];
        $moveExisting = !empty($data['move_existing_countries']);
        unset($data['countries'], $data['move_existing_countries']);

        return DB::transaction(function () use ($request, $zone, $data, $countries, $moveExisting) {
            $this->assertCountryAssignments($countries, $zone->id, $moveExisting);
            $zone->update($data);
            $this->syncZoneCountries($zone, $countries);

            $this->audit($request, 'shipping_zone.updated', $zone->id, [
                'name' => $zone->name,
                'countries' => array_column($countries, 'iso2'),
            ]);
            CatalogCache::bump();

            return response()->json([
                'success' => true,
                'zone' => $zone->fresh('countries'),
                'message' => 'Shipping zone updated.',
            ]);
        });
    }

    public function destroyZone(Request $request, int $id): JsonResponse
    {
        $zone = ShippingZone::findOrFail($id);
        $name = $zone->name;
        $zone->delete();

        $this->audit($request, 'shipping_zone.deleted', $id, ['name' => $name]);
        CatalogCache::bump();

        return response()->json(['success' => true, 'message' => 'Shipping zone deleted.']);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ship_to_unlisted_countries' => ['required', 'boolean'],
        ]);

        $flag = (bool) $validated['ship_to_unlisted_countries'];
        $this->settingService->set('ship_to_unlisted_countries', $flag ? '1' : '0', 'shipping', false);
        CatalogCache::bump();

        $this->audit($request, 'shipping_settings.updated', null, [
            'ship_to_unlisted_countries' => $flag,
        ]);

        return response()->json([
            'success' => true,
            'ship_to_unlisted_countries' => $flag,
            'message' => 'Shipping policy updated.',
        ]);
    }

    public function refreshRates(Request $request): JsonResponse
    {
        $result = $this->currencyRateService->refreshRates();
        $this->audit($request, 'currency_rates.refreshed', null, $result);

        return response()->json([
            'success' => (bool) ($result['updated'] ?? false),
            'result' => $result,
            'currency_rates' => $this->currencyRateService->getPublicRatesPayload(),
        ], !empty($result['updated']) ? 200 : 502);
    }

    protected function validateZonePayload(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'standard_rate_usd' => ['required_without:standard_rate_inr', 'nullable', 'numeric', 'min:0', 'max:10000'],
            'express_rate_usd' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'free_shipping_threshold_usd' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'standard_rate_inr' => ['required_without:standard_rate_usd', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'express_rate_inr' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'free_shipping_threshold_inr' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'estimated_days_min' => ['required_without:estimated_weeks_min', 'nullable', 'integer', 'min:1', 'max:365'],
            'estimated_days_max' => ['required_without:estimated_weeks_max', 'nullable', 'integer', 'min:1', 'max:365', 'gte:estimated_days_min'],
            'estimated_weeks_min' => ['required_without:estimated_days_min', 'nullable', 'integer', 'min:1', 'max:52'],
            'estimated_weeks_max' => ['required_without:estimated_days_max', 'nullable', 'integer', 'min:1', 'max:52', 'gte:estimated_weeks_min'],
            'cod_allowed' => ['boolean'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer'],
            'move_existing_countries' => ['boolean'],
            'countries' => ['nullable', 'array', 'max:260'],
            'countries.*.iso2' => ['required_with:countries', 'string', 'regex:/^[A-Za-z]{2}$/'],
            'countries.*.name' => ['required_with:countries', 'string', 'max:120'],
        ]);

        $inrRate = $this->currencyRateService->getRateForCurrency('INR') ?? 85.0;
        if (array_key_exists('standard_rate_inr', $validated) && $validated['standard_rate_inr'] !== null) {
            $validated['standard_rate_usd'] = round(((float) $validated['standard_rate_inr']) / $inrRate, 2);
        }
        if (array_key_exists('express_rate_inr', $validated)) {
            $validated['express_rate_usd'] = $validated['express_rate_inr'] !== null
                ? round(((float) $validated['express_rate_inr']) / $inrRate, 2)
                : null;
        }
        if (array_key_exists('free_shipping_threshold_inr', $validated)) {
            $validated['free_shipping_threshold_usd'] = $validated['free_shipping_threshold_inr'] !== null
                ? round(((float) $validated['free_shipping_threshold_inr']) / $inrRate, 2)
                : null;
        }
        unset($validated['standard_rate_inr'], $validated['express_rate_inr'], $validated['free_shipping_threshold_inr']);

        if (isset($validated['estimated_weeks_min']) && isset($validated['estimated_weeks_max'])) {
            $wMin = (int) $validated['estimated_weeks_min'];
            $wMax = (int) $validated['estimated_weeks_max'];
            $validated['estimated_weeks_min'] = $wMin;
            $validated['estimated_weeks_max'] = $wMax;
            $validated['estimated_days_min'] = $wMin * 7;
            $validated['estimated_days_max'] = $wMax * 7;
        } else {
            $dMin = (int) ($validated['estimated_days_min'] ?? 28);
            $dMax = (int) ($validated['estimated_days_max'] ?? 56);
            $wMin = max(1, (int) ceil($dMin / 7));
            $wMax = max($wMin, (int) ceil($dMax / 7));
            $validated['estimated_days_min'] = $dMin;
            $validated['estimated_days_max'] = $dMax;
            $validated['estimated_weeks_min'] = $wMin;
            $validated['estimated_weeks_max'] = $wMax;
        }

        $normalized = [];
        foreach ($validated['countries'] ?? [] as $row) {
            $iso2 = strtoupper(trim((string) $row['iso2']));
            $normalized[$iso2] = [
                'iso2' => $iso2,
                'name' => trim((string) $row['name']),
            ];
        }
        $validated['countries'] = array_values($normalized);

        return $validated;
    }

    protected function assertCountryAssignments(array $countries, ?int $currentZoneId, bool $moveExisting): void
    {
        $iso2List = array_column($countries, 'iso2');
        if (empty($iso2List)) {
            return;
        }

        $conflicts = ShippingZoneCountry::with('zone:id,name')
            ->whereIn('country_iso2', $iso2List)
            ->when($currentZoneId, fn ($q) => $q->where('zone_id', '!=', $currentZoneId))
            ->get();

        if ($conflicts->isEmpty()) {
            return;
        }

        if (!$moveExisting) {
            $labels = $conflicts->map(fn ($c) => "{$c->country_name} ({$c->country_iso2}) is already in {$c->zone?->name}")->all();
            throw ValidationException::withMessages([
                'countries' => [implode('; ', $labels) . '. Confirm move to reassign them.'],
            ]);
        }

        ShippingZoneCountry::whereIn('id', $conflicts->pluck('id')->all())->delete();
    }

    protected function syncZoneCountries(ShippingZone $zone, array $countries): void
    {
        $zone->countries()->delete();
        foreach ($countries as $country) {
            ShippingZoneCountry::create([
                'zone_id' => $zone->id,
                'country_iso2' => $country['iso2'],
                'country_name' => $country['name'],
            ]);
        }
    }

    protected function audit(Request $request, string $action, ?int $targetId, array $metadata = []): void
    {
        /** @var AdminUser|null $admin */
        $admin = $request->attributes->get('admin_user');
        $this->auditService->log(
            action: $action,
            actorType: 'admin',
            actorId: $admin?->id,
            actorEmail: $admin?->email,
            targetType: 'shipping_zone',
            targetId: $targetId,
            metadata: $metadata,
            request: $request
        );
    }
}
