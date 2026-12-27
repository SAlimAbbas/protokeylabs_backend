<?php

namespace App\Http\Resources;

use App\Services\CloudinaryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductVariationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = $request->is('api/admin/*');
        $cld = $isAdmin ? null : app(CloudinaryService::class);
        $rawUrls = is_array($this->image_urls) ? $this->image_urls : [];
        $mappedUrls = array_values(array_filter(array_map(function ($url) use ($cld) {
            if (!is_string($url) || $url === '') {
                return null;
            }
            return $cld ? $cld->applyWatermarkToUrl($url) : $url;
        }, $rawUrls)));

        return [
            'id' => $this->id,
            'scale' => $this->scale,
            'scale_label' => $this->scale_label,
            'version' => $this->version,
            'version_extra_inr' => $this->version_extra_inr !== null ? (float) $this->version_extra_inr : 0.0,
            'height_cm' => $this->height_cm !== null ? (float) $this->height_cm : null,
            'price' => (float) $this->price,
            'compare_price' => $this->compare_price !== null ? (float) $this->compare_price : null,
            'price_inr' => $this->price_inr !== null ? (float) $this->price_inr : null,
            'compare_price_inr' => $this->compare_price_inr !== null ? (float) $this->compare_price_inr : null,
            'sku' => $this->sku,
            'stock_qty' => (int) $this->stock_qty,
            'is_default' => (bool) $this->is_default,
            'sort_order' => (int) $this->sort_order,
            'image_urls' => $mappedUrls,
        ];
    }
}
