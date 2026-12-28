<?php

namespace App\Http\Resources;

use App\Services\CloudinaryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = $request->is('api/admin/*');
        $cld = $isAdmin ? null : app(CloudinaryService::class);

        $primaryImg = null;
        if ($this->relationLoaded('primaryImage')) {
            $primaryImg = $this->primaryImage?->url;
        }
        if ($primaryImg === null && $this->relationLoaded('images')) {
            $primaryImg = $this->images->firstWhere('is_primary', true)?->url ?? $this->images->first()?->url;
        }
        if ($cld && is_string($primaryImg)) {
            $primaryImg = $cld->applyWatermarkToUrl($primaryImg);
        }

        $isDetail = $this->relationLoaded('reviews');
        $images = $this->whenLoaded('images', function () use ($isDetail) {
            if ($isDetail) {
                return ProductImageResource::collection($this->images);
            }

            // Card payloads: up to 6 still images sorted primary-first to keep list JSON compact.
            $cardImages = $this->images
                ->filter(fn ($img) => ($img->media_type ?? 'image') === 'image')
                ->sortBy([
                    ['is_primary', 'desc'],
                    ['sort_order', 'asc'],
                ])
                ->take(6)
                ->values();

            return ProductImageResource::collection($cardImages);
        });

        return [
            'id' => $this->id,
            'series_id' => $this->series_id,
            'category_id' => $this->category_id,
            'brand_id' => $this->brand_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'short_description' => $this->short_description,
            'description' => $this->when($isDetail, $this->description),
            'materials_and_finish' => $this->when($isDetail, $this->materials_and_finish),
            'price' => (float) $this->price,
            'compare_price' => $this->compare_price !== null ? (float) $this->compare_price : null,
            'price_inr' => $this->price_inr !== null ? (float) $this->price_inr : null,
            'compare_price_inr' => $this->compare_price_inr !== null ? (float) $this->compare_price_inr : null,
            'sku' => $this->sku,
            'weight_kg' => $this->weight_kg !== null ? (float) $this->weight_kg : null,
            'height_cm' => $this->height_cm !== null ? (float) $this->height_cm : null,
            'material' => $this->material,
            'has_scales' => (bool) ($this->has_scales ?? true),
            'custom_fields' => is_array($this->custom_fields) ? array_values($this->custom_fields) : [],
            'stock_qty' => (int) $this->stock_qty,
            'estimated_weeks_min' => (int) ($this->estimated_weeks_min ?? 4),
            'estimated_weeks_max' => (int) ($this->estimated_weeks_max ?? 8),
            'is_active' => (bool) $this->is_active,
            'is_featured' => (bool) $this->is_featured,
            'is_new_arrival' => (bool) $this->is_new_arrival,
            'primary_image_url' => $primaryImg,
            'series' => new SeriesResource($this->whenLoaded('series')),
            'category' => new CategoryResource($this->whenLoaded('category')),
            'brand' => $this->whenLoaded('brand', fn () => $this->brand ? [
                'id' => $this->brand->id,
                'name' => $this->brand->name,
                'slug' => $this->brand->slug,
            ] : null),
            'attributes' => $this->whenLoaded('attributeValues', function () {
                return $this->attributeValues
                    ->filter(fn ($av) => $av->relationLoaded('attribute') && $av->attribute !== null)
                    ->map(fn ($av) => [
                        'id' => $av->id,
                        'attribute_id' => $av->attribute_id,
                        'attribute_name' => $av->attribute->name,
                        'attribute_slug' => $av->attribute->slug,
                        'attribute_type' => $av->attribute->type,
                        'value' => $av->value,
                        'slug' => $av->slug,
                    ])
                    ->values();
            }),
            'images' => $images,
            'variations' => ProductVariationResource::collection($this->whenLoaded('variations')),
            'reviews' => ReviewResource::collection($this->whenLoaded('reviews')),
            'tags' => $this->whenLoaded('tags', fn () => $this->tags->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
            ])),
        ];
    }
}
