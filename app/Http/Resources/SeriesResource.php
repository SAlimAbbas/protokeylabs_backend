<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SeriesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'accent_color' => $this->accent_color,
            'description' => $this->description,
            'cover_image' => $this->cover_image,
            'banner_image' => $this->banner_image ?? $this->cover_image,
            'products_count' => $this->whenCounted('products'),
        ];
    }
}
