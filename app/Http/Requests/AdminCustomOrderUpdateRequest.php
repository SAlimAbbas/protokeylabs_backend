<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdminCustomOrderUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:new,reviewing,quoted,in_production,completed,cancelled'],
            'quoted_price_inr' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'quoted_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'admin_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
