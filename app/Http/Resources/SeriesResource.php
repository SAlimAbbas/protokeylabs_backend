<?php

namespace App\Http\Resources;

use App\Services\CloudinaryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SeriesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $cld = $request->is('api/admin/*') ? null : app(CloudinaryService::class);
        $bannerImg = $this->banner_image ?? $this->cover_image;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'accent_color' => $this->accent_color,
            'description' => $this->description,
            'cover_image' => $cld ? $cld->applyWatermarkToUrl($this->cover_image) : $this->cover_image,
            'banner_image' => $cld ? $cld->applyWatermarkToUrl($bannerImg) : $bannerImg,
            'products_count' => $this->whenCounted('products'),
        ];
    }
}
