<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rating' => (int) $this->rating,
            'title' => $this->title,
            'body' => $this->body,
            'image_url' => $this->image_url,
            'is_verified_buyer' => $this->order_id !== null,
            'admin_reply' => $this->admin_reply,
            'admin_replied_at' => $this->admin_replied_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'user' => [
                'name' => $this->user?->name ?? 'Collector',
                'avatar' => $this->user?->avatar,
            ],
        ];
    }
}
