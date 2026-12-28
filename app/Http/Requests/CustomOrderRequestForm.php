<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CustomOrderRequestForm extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[\d\s+\-()]{7,20}$/'],
            'character_name' => ['required', 'string', 'max:255'],
            'series_reference' => ['nullable', 'string', 'max:255'],
            'size_preference' => ['required', 'in:1/8,1/6,1/4,life_size,chibi,standard,large'],
            'budget_range' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'reference_images' => ['nullable', 'array', 'max:5'],
            'reference_images.*' => ['file', 'image', 'mimes:jpeg,png,jpg,webp', 'max:8192'],
        ];
    }
}
