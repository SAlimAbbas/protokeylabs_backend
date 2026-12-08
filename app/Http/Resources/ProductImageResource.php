<?php

namespace App\Http\Resources;

use App\Services\CloudinaryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductImageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $cld = $request->is('api/admin/*') ? null : app(CloudinaryService::class);

        return [
            'id' => $this->id,
            'url' => $cld ? $cld->applyWatermarkToUrl($this->url) : $this->url,
            'media_type' => $this->media_type ?? 'image',
            'thumbnail_url' => $cld ? $cld->applyWatermarkToUrl($this->thumbnail_url) : $this->thumbnail_url,
            'is_primary' => (bool) $this->is_primary,
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
