<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The till as it stands. Nothing in it is checked as a sale: that is done in
 * full when the bill is saved.
 */
class KeepUnfinishedBillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('sellAtPos', $this->route('business'));
    }

    public function rules(): array
    {
        // Sent as text, so an empty box in it stays an empty box.
        return ['payload' => ['required', 'string', 'max:500000', 'json']];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isEmpty() && ! is_array($this->screen()['lines'] ?? null)) {
                $validator->errors()->add('payload', 'This bill could not be read.');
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
