<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class SettingService
{
    protected array $requestCache = [];

    public const ALLOWED_KEYS = [
        'store_name',
        'store_tagline',
        'support_email',
        'studio_origin',
        'free_shipping_threshold',
        'shipping_fee_standard',
        'shipping_fee_express',
        'cod_enabled',
        'cod_charge',
        'instagram_url',
        'etsy_url',
        'materials_and_finish',
        'ship_to_unlisted_countries',
    ];

    public const SECRET_KEYS = [
        'razorpay_key_id',
        'razorpay_key_secret',
        'razorpay_webhook_secret',
        'cloudinary_cloud_name',
        'cloudinary_api_key',
        'cloudinary_api_secret',
        'cloudinary_upload_preset',
        'google_client_id',
        'google_client_secret',
    ];

    public function flushRequestCache(): void
    {
        $this->requestCache = [];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (in_array($key, self::SECRET_KEYS, true)) {
            return $default;
        }

        if (array_key_exists($key, $this->requestCache)) {
            return $this->requestCache[$key] ?? $default;
        }

        $resolved = Cache::remember("setting.{$key}", 300, function () use ($key) {
            $setting = Setting::where('key', $key)->first();
            if (!$setting) {
                return null;
            }

            $val = $setting->value;
            if ($setting->is_encrypted || (is_string($val) && str_starts_with($val, 'eyJpdiI'))) {
                try {
                    return Crypt::decryptString($val);
                } catch (\Throwable $e) {
                    return null;
                }
            }

            return $val;
        });

        $this->requestCache[$key] = $resolved;

        return $resolved ?? $default;
    }

    public function set(string $key, mixed $value, string $group = 'general', bool $isEncrypted = false): void
    {
        if (!in_array($key, self::ALLOWED_KEYS, true)) {
            throw new \InvalidArgumentException("Setting key [{$key}] is not editable via database settings.");
        }

        Setting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'group' => $group, 'is_encrypted' => $isEncrypted]
        );
        unset($this->requestCache[$key]);
        Cache::forget("setting.{$key}");
        Cache::forget("settings.group.{$group}");
    }

    public function getGroup(string $group): array
    {
        $settings = Setting::where('group', $group)->get();
        $res = [];
        foreach ($settings as $s) {
            if (in_array($s->key, self::SECRET_KEYS, true)) {
                continue;
            }
            $res[$s->key] = $s->value;
        }
        return $res;
    }
}
