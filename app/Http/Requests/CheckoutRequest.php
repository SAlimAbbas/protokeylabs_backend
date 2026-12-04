<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.variation_id' => ['nullable', 'integer', 'exists:product_variations,id'],
            'items.*.scale' => ['nullable', 'string', 'max:32'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10'],
            'shipping_email' => ['nullable', 'email', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'shipping_name' => ['required', 'string', 'max:255'],
            'shipping_phone' => ['required', 'string', 'max:20', 'regex:/^[\d\s+\-()]{7,20}$/'],
            'shipping_address_line1' => ['required', 'string', 'max:255'],
            'shipping_address_line2' => ['nullable', 'string', 'max:255'],
            'shipping_city' => ['required', 'string', 'max:100'],
            'shipping_state' => ['required', 'string', 'max:100'],
            'shipping_state_code' => ['nullable', 'string', 'max:32'],
            'shipping_pincode' => ['required', 'string', 'max:20'],
            'shipping_country' => ['required', 'string', 'max:100'],
            'shipping_country_code' => ['nullable', 'string', 'size:2'],
            'shipping_method' => ['required', 'in:standard,express'],
            'payment_method' => ['required', 'in:razorpay,cod'],
            'display_currency' => ['nullable', 'string', 'size:3'],
            'coupon_code' => ['nullable', 'string', 'max:64'],
            'customer_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
