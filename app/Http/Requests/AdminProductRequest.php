<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $productId = $this->route('id');

        return [
            'name' => ['required', 'string', 'max:255'],
            'series_id' => ['nullable', 'integer', 'exists:series,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'price' => ['required_without:price_inr', 'nullable', 'numeric', 'min:0', 'max:999999'],
            'compare_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'price_inr' => ['required_without:price', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'compare_price_inr' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'sku' => ['nullable', 'string', 'max:64', Rule::unique('products', 'sku')->withoutTrashed()->ignore($productId)],
            'short_description' => ['required', 'string', 'max:500'],
            'description' => ['required', 'string', 'max:25000'],
            'materials_and_finish' => ['nullable', 'string', 'max:20000'],
            'stock_qty' => ['required', 'integer', 'min:0', 'max:100000'],
            'estimated_weeks_min' => ['nullable', 'integer', 'min:1', 'max:52'],
            'estimated_weeks_max' => ['nullable', 'integer', 'min:1', 'max:52', 'gte:estimated_weeks_min'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'height_cm' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'material' => ['nullable', 'string', 'max:150'],
            'has_scales' => ['nullable', 'boolean'],
            'custom_fields' => ['nullable', 'array', 'max:20'],
            'custom_fields.*.label' => ['required_with:custom_fields', 'string', 'max:80'],
            'custom_fields.*.value' => ['required_with:custom_fields', 'string', 'max:250'],
            'is_active' => ['boolean'],
            'is_featured' => ['boolean'],
            'is_new_arrival' => ['boolean'],
            'images' => ['nullable', 'array', 'max:20'],
            'images.*.url' => ['required_with:images', 'string', 'max:1000', 'regex:/^https:\/\/.+/i'],
            'images.*.media_type' => ['nullable', 'in:image,video'],
            'images.*.thumbnail_url' => ['nullable', 'string', 'max:1000', 'regex:/^https:\/\/.+/i'],
            'images.*.is_primary' => ['nullable', 'boolean'],
            'variations' => ['nullable', 'array', 'max:100'],
            'variations.*.id' => ['nullable', 'integer'],
            'variations.*.scale' => ['nullable', 'string', 'max:50'],
            'variations.*.scale_label' => ['nullable', 'string', 'max:120'],
            'variations.*.version' => ['nullable', 'string', 'max:120'],
            'variations.*.version_extra_inr' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'variations.*.height_cm' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'variations.*.price' => ['required_without:variations.*.price_inr', 'nullable', 'numeric', 'min:0', 'max:999999'],
            'variations.*.compare_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'variations.*.price_inr' => ['required_without:variations.*.price', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'variations.*.compare_price_inr' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'variations.*.sku' => ['nullable', 'string', 'max:64'],
            'variations.*.stock_qty' => ['required_with:variations', 'integer', 'min:0', 'max:100000'],
            'variations.*.is_default' => ['nullable', 'boolean'],
            'variations.*.image_urls' => ['nullable', 'array', 'max:20'],
            'variations.*.image_urls.*' => ['required', 'string', 'max:1000', 'regex:/^https:\/\/.+/i'],
        ];
    }
}
