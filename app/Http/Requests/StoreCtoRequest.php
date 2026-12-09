<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreCtoRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'type' => 'required|in:earned,used',
            'office_order_id' => 'required_if:type,earned|nullable|uuid|exists:office_orders,id',
            'date' => 'required|date',
            'hours' => 'required|numeric|min:0.5|max:24',
            'reason' => 'required|string|max:500',
            'auto_allocate' => 'nullable|boolean',
            'allocations' => 'nullable|array|min:1|max:50',
            'allocations.*.office_order_id' => 'required_with:allocations|uuid|exists:office_orders,id',
            'allocations.*.hours' => 'required_with:allocations|numeric|min:0.5|max:24',
        ];

        if ($this->input('type') === 'earned') {
            $rules['date'] .= '|before_or_equal:today';
        }

        return $rules;
    }
}
