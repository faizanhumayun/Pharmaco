<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;

class MoveDeliveriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('recordOwnerEquity', $this->route('business'));
    }

    public function rules(): array
    {
        return [
            // By delivery: the whole bill, only what was paid of it, or left as it is.
            'move' => ['required', 'array'],
            'move.*' => ['nullable', 'in:all,paid'],
        ];
    }

    public function messages(): array
    {
        return ['move.required' => 'Choose at least one delivery.'];
    }
}
