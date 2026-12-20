<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;

class StoreOpeningDueRequest extends FormRequest
{
    /** Its own error bag, so it does not open the Pay window beside it. */
    protected $errorBag = 'openingDue';

    public function authorize(): bool
    {
        return $this->user()->can('recordOwnerEquity', $this->route('business'));
    }

    public function rules(): array
    {
        return [
            'due_amount' => ['required', 'string', 'regex:/^[\d,]{1,20}(\.\d{1,2})?$/'],
            'due_how' => ['required', 'in:add,reduce,named'],
            'due_note' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return [
            'due_amount.required' => 'Enter the pending amount.',
            'due_amount.regex' => 'Enter a plain amount, for example 5000 or 5000.50.',
        ];
    }
}
