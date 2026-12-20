<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The Add stock screen as it stands. Nothing in it is checked as a delivery:
 * it is half typed by definition, and is checked in full when it is saved.
 */
class KeepUnfinishedDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manageOrders', $this->route('business'));
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'integer', Rule::exists('companies', 'id')->where('business_id', $this->route('business')->id)],
            // Sent as text, so an empty box in it stays an empty box.
            'payload' => ['required', 'string', 'max:2000000', 'json'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isEmpty() && ! is_array($this->screen()['lines'] ?? null)) {
                $validator->errors()->add('payload', 'This delivery could not be read.');
            }
        }];
    }

    /** @return array<string, mixed> */
    public function screen(): array
    {
        $screen = json_decode((string) $this->input('payload'), true);

        return is_array($screen) ? $screen : [];
    }
}
