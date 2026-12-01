<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $primaryImg = $this->whenLoaded('primaryImage', fn () => $this->primaryImage?->url);
        if ($primaryImg === null && $this->relationLoaded('images')) {
            $primaryImg = $this->images->firstWhere('is_primary', true)?->url ?? $this->images->first()?->url;
        }

        return [
            'id' => $this->id,
            'series_id' => $this->series_id,
            'category_id' => $this->category_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'short_description' => $this->short_description,
            'description' => $this->when($this->relationLoaded('reviews'), $this->description),
            'price' => (float) $this->price,
            'compare_price' => $this->compare_price !== null ? (float) $this->compare_price : null,
            'sku' => $this->sku,
            'weight_kg' => $this->weight_kg !== null ? (float) $this->weight_kg : null,
            'height_cm' => $this->height_cm !== null ? (float) $this->height_cm : null,
            'material' => $this->material,
            'stock_qty' => (int) $this->stock_qty,
            'is_active' => (bool) $this->is_active,
            'is_featured' => (bool) $this->is_featured,
            'is_new_arrival' => (bool) $this->is_new_arrival,
            'primary_image_url' => $primaryImg,
            'series' => new SeriesResource($this->whenLoaded('series')),
            'category' => new CategoryResource($this->whenLoaded('category')),
            'images' => ProductImageResource::collection($this->whenLoaded('images')),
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
