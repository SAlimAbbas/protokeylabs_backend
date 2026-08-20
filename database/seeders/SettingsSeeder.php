<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['key' => 'store_name', 'value' => 'ProtoKeyLabs', 'group' => 'general'],
            ['key' => 'store_tagline', 'value' => 'Handcrafted 3D Printed & Hand-Painted Anime Collectible Figures', 'group' => 'general'],
            ['key' => 'support_email', 'value' => 'orders@protokeylab.com', 'group' => 'general'],
            ['key' => 'studio_origin', 'value' => 'Kanpur, Uttar Pradesh, India', 'group' => 'general'],
            ['key' => 'free_shipping_threshold', 'value' => '75.00', 'group' => 'shipping'],
            ['key' => 'shipping_fee_standard', 'value' => '9.99', 'group' => 'shipping'],
            ['key' => 'shipping_fee_express', 'value' => '24.99', 'group' => 'shipping'],
            ['key' => 'cod_enabled', 'value' => '1', 'group' => 'payments'],
            ['key' => 'cod_charge', 'value' => '2.00', 'group' => 'payments'],
            ['key' => 'instagram_url', 'value' => 'https://instagram.com/protokeylabs', 'group' => 'social'],
            ['key' => 'etsy_url', 'value' => 'https://etsy.com/shop/ProtoKeyLabs', 'group' => 'social'],
        ];

        foreach ($settings as $setting) {
            Setting::updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}
