<?php

namespace App\Http\Resources;

use App\Services\CloudinaryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $imageUrl = $request->is('api/admin/*')
            ? $this->image_url
            : app(CloudinaryService::class)->applyWatermarkToUrl($this->image_url);

        return [
            'id' => $this->id,
            'rating' => (int) $this->rating,
            'title' => $this->title,
            'body' => $this->body,
            'image_url' => $imageUrl,
            'is_verified_buyer' => $this->order_id !== null || (bool) $this->is_verified,
            'admin_reply' => $this->admin_reply,
            'admin_replied_at' => $this->admin_replied_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'user' => [
                'name' => $this->author_name ?: ($this->user?->name ?? 'Collector'),
                'avatar' => $this->user?->avatar,
            ],
        ];
    }
}
