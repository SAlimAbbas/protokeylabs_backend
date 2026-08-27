<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class SettingService
{
    public function get(string $key, mixed $default = null): mixed
    {
        $setting = Setting::where('key', $key)->first();
        if (!$setting) return $default;

        $val = $setting->value;
        if ($setting->is_encrypted || (is_string($val) && str_starts_with($val, 'eyJpdiI'))) {
            try {
                return Crypt::decryptString($val);
            } catch (\Throwable $e) {
                return $val;
            }
        }

        return $val ?? $default;
    }

    public function set(string $key, mixed $value, string $group = 'general', bool $isEncrypted = false): void
    {
        Setting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'group' => $group, 'is_encrypted' => false]
        );
        Cache::forget("setting.{$key}");
        Cache::forget("settings.group.{$group}");
    }

    public function getGroup(string $group): array
    {
        $settings = Setting::where('group', $group)->get();
        $res = [];
        foreach ($settings as $s) {
            $val = $s->value;
            if ($s->is_encrypted || (is_string($val) && str_starts_with($val, 'eyJpdiI'))) {
                try {
                    $val = Crypt::decryptString($val);
                } catch (\Throwable $e) {}
            }
            $res[$s->key] = $val;
        }
        return $res;
    }
}
