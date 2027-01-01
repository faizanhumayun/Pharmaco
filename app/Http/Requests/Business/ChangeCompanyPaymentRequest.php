<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;

class ChangeCompanyPaymentRequest extends FormRequest
{
    /** Its own error bag, so it does not open the Pay window beside it. */
    protected $errorBag = 'payment';

    public function authorize(): bool
    {
        return $this->user()->can('payCompanies', $this->route('business'));
    }

    public function rules(): array
    {
        return [
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'was_amount' => ['required', 'decimal:0,2'],
            'was_reference' => ['nullable', 'string', 'max:60'],
            'remove' => ['nullable', 'boolean'],
            'new_amount' => ['required_unless:remove,1', 'nullable', 'string', 'regex:/^[\d,]{1,20}(\.\d{1,2})?$/'],
            'new_reference' => ['nullable', 'string', 'max:60'],
        ];
    }

    public function messages(): array
    {
        return [
            'new_amount.required_unless' => 'Enter the amount paid.',
            'new_amount.regex' => 'Enter a plain amount, for example 5000 or 5000.50.',
        ];
    }
}
