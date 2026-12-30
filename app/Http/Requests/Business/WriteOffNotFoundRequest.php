<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;

/** Products found on no rack, chosen by the owner to come off the books. */
class WriteOffNotFoundRequest extends FormRequest
{
    public function authorize(): bool
    {
        $business = $this->route('business');

        return $this->user()->can('verifyStock', $business) && $this->user()->can('configure', $business);
    }

    public function rules(): array
    {
        return [
            // Checked against the business's own list by the action.
            'products' => ['required', 'array', 'min:1', 'max:2000'],
            'products.*' => ['integer'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return ['products.required' => 'Tick at least one missing product to remove.'];
    }

    /** @return list<int> */
    public function productIds(): array
    {
        return array_map('intval', array_values($this->validated('products')));
    }
}
