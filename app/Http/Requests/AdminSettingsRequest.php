<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdminSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_name' => ['sometimes', 'string', 'max:120'],
            'store_tagline' => ['sometimes', 'string', 'max:255'],
            'support_email' => ['sometimes', 'email', 'max:255'],
            'studio_origin' => ['sometimes', 'string', 'max:255'],
            'free_shipping_threshold' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'shipping_fee_standard' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'shipping_fee_express' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'cod_enabled' => ['sometimes', 'boolean'],
            'cod_charge' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'instagram_url' => ['sometimes', 'nullable', 'url', 'max:500', 'starts_with:https://'],
            'etsy_url' => ['sometimes', 'nullable', 'url', 'max:500', 'starts_with:https://'],
            'materials_and_finish' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'ship_to_unlisted_countries' => ['sometimes', 'boolean'],
        ];
    }
}
