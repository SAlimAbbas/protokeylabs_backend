<?php

namespace App\Http\Requests;

use App\Services\CloudinaryService;
use App\Support\SafeLink;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $safeUrlRule = function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }
            if (!is_string($value) || !SafeLink::isValidCustomUrl($value)) {
                $fail('Must be a valid https:// URL or internal single-slash path.');
            }
        };

        return [
            'store_name' => ['sometimes', 'string', 'max:120'],
            'store_tagline' => ['sometimes', 'string', 'max:255'],
            'support_email' => ['sometimes', 'email', 'max:255'],
            'studio_origin' => ['sometimes', 'string', 'max:255'],
            'free_shipping_threshold' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'shipping_fee_standard' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'shipping_fee_express' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'cod_enabled' => ['sometimes', 'boolean'],
            'cod_charge' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'instagram_url' => ['sometimes', 'nullable', 'url', 'max:500', 'starts_with:https://'],
            'etsy_url' => ['sometimes', 'nullable', 'url', 'max:500', 'starts_with:https://'],
            'materials_and_finish' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'ship_to_unlisted_countries' => ['sometimes', 'boolean'],
            'watermark_enabled' => ['sometimes', 'boolean'],
            'watermark_logo_public_id' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_\/-]*$/'],
            'watermark_logo_url' => ['sometimes', 'nullable', 'string', 'max:500', $safeUrlRule],
            'watermark_opacity' => ['sometimes', 'integer', 'min:10', 'max:100'],
            'watermark_position' => ['sometimes', 'string', Rule::in(CloudinaryService::WATERMARK_POSITIONS)],
            'watermark_scale_pct' => ['sometimes', 'integer', 'min:8', 'max:100'],
            'home_short_video_enabled' => ['sometimes', 'boolean'],
            'home_short_video_url' => ['sometimes', 'nullable', 'string', 'max:500', $safeUrlRule],
            'home_short_video_poster' => ['sometimes', 'nullable', 'string', 'max:500', $safeUrlRule],
            'home_short_video_title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'home_short_video_cta_label' => ['sometimes', 'nullable', 'string', 'max:40'],
            'home_short_video_cta_href' => ['sometimes', 'nullable', 'string', 'max:255', $safeUrlRule],
            'home_short_video_delay_ms' => ['sometimes', 'integer', 'min:3000', 'max:15000'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'seo_description' => ['sometimes', 'nullable', 'string', 'max:320'],
            'seo_keywords' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_canonical_url' => ['sometimes', 'nullable', 'url', 'max:255', 'starts_with:https://'],
            'seo_og_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'seo_og_description' => ['sometimes', 'nullable', 'string', 'max:320'],
            'seo_og_image' => ['sometimes', 'nullable', 'string', 'max:500', $safeUrlRule],
            'seo_og_image_alt' => ['sometimes', 'nullable', 'string', 'max:160'],
            'seo_twitter_card' => ['sometimes', 'string', Rule::in(['summary_large_image', 'summary'])],
            'seo_twitter_handle' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^@?[A-Za-z0-9_]{0,15}$/'],
            'seo_favicon_url' => ['sometimes', 'nullable', 'string', 'max:500', $safeUrlRule],
            'seo_google_site_verification' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_\-]*$/'],
            'seo_robots_index' => ['sometimes', 'boolean'],
        ];
    }
}
