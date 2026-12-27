<?php

namespace App\Http\Resources;

use App\Services\CloudinaryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'subtotal' => (float) $this->subtotal,
            'discount_amount' => (float) $this->discount_amount,
            'shipping_charge' => (float) $this->shipping_charge,
            'tax_amount' => (float) $this->tax_amount,
            'cod_charge' => (float) $this->cod_charge,
            'total' => (float) $this->total,
            'display_currency' => $this->display_currency ?: 'USD',
            'fx_rate' => $this->fx_rate !== null ? (float) $this->fx_rate : 1.0,
            'display_total' => $this->display_total !== null ? (float) $this->display_total : (float) $this->total,
            'gateway_currency' => is_array($this->payment_data) && !empty($this->payment_data['gateway_currency'])
                ? strtoupper((string) $this->payment_data['gateway_currency'])
                : null,
            'gateway_fx_rate' => is_array($this->payment_data) && isset($this->payment_data['gateway_fx_rate'])
                ? (float) $this->payment_data['gateway_fx_rate']
                : null,
            'gateway_total' => is_array($this->payment_data) && isset($this->payment_data['gateway_amount'])
                ? (float) $this->payment_data['gateway_amount']
                : null,
            'coupon_code' => $this->coupon_code,
            'shipping_name' => $this->shipping_name,
            'shipping_phone' => $this->shipping_phone,
            'shipping_address_line1' => $this->shipping_address_line1,
            'shipping_address_line2' => $this->shipping_address_line2,
            'shipping_city' => $this->shipping_city,
            'shipping_state' => $this->shipping_state,
            'shipping_state_code' => $this->shipping_state_code,
            'shipping_pincode' => $this->shipping_pincode,
            'shipping_country' => $this->shipping_country,
            'shipping_country_code' => $this->shipping_country_code,
            'shipping_method' => $this->shipping_method,
            'shipping_carrier' => $this->shipping_carrier,
            'tracking_number' => $this->tracking_number,
            'tracking_url' => $this->tracking_url,
            'customer_notes' => $this->customer_notes,
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'shipped_at' => $this->shipped_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', function () use ($request) {
                $cld = $request->is('api/admin/*') ? null : app(CloudinaryService::class);
                return $this->items->map(fn ($item) => [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'variation_id' => $item->variation_id,
                    'product_name' => $item->product_name,
                    'scale' => $item->scale,
                    'version' => $item->version,
                    'product_sku' => $item->product_sku,
                    'product_image' => $cld ? $cld->applyWatermarkToUrl($item->product_image) : $item->product_image,
                    'product_series' => $item->product_series,
                    'price' => (float) $item->price,
                    'qty' => (int) $item->qty,
                    'subtotal' => (float) $item->subtotal,
                ]);
            }),
            'status_histories' => $this->whenLoaded('statusHistories', fn () => $this->statusHistories->map(fn ($h) => [
                'id' => $h->id,
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'note' => $h->note,
                'created_at' => $h->created_at?->toIso8601String(),
            ])),
        ];
    }
}
