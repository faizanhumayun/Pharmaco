<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;

/** One bill from the counter: what was sold, and what was taken for it. */
class StorePosSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('sellAtPos', $this->route('business'));
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
            // Pieces out of an opened pack, where the product allows it.
            'items.*.loose' => ['nullable', 'integer', 'min:0', 'max:100000'],
            // The batch the counter chose, by its key; the till's own choice when left out.
            'items.*.batch' => ['nullable', 'string', 'max:120'],
            // Which price, where its batches sell at more than one.
            'items.*.price_key' => ['nullable', 'string', 'max:60'],
            // One of this business's payment methods; empty is cash.
            'via' => ['nullable', 'integer'],
            'items.*.unit_price' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],

            'received' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'discount' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            // Taken at the till when a new customer is given credit.
            'customer_phone' => ['nullable', 'string', 'max:40'],
            // Who booked the order: printed on the A4 invoice.
            'booker' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['received', 'discount'] as $field) {
            if ($this->has($field)) {
                $this->merge([$field => str_replace([',', ' '], '', (string) $this->input($field))]);
            }
        }
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one item to the bill.',
            'items.*.unit_price.regex' => 'Enter a plain price, for example 120 or 120.50',
        ];
    }
}
