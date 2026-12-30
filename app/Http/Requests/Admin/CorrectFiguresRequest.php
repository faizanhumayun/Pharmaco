<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class CorrectFiguresRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('correctFigures', $this->route('business'));
    }

    public function rules(): array
    {
        $money = ['required', 'string', 'regex:/^-?\d{1,15}(\.\d{1,2})?$/'];

        return [
            // Only what was changed is sent, by account code: what it should
            // be, and what it was when the page was opened.
            'figures' => ['required', 'array'],
            'figures.*' => $money,
            'seen' => ['required', 'array'],
            'seen.*' => $money,
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'figures.required' => 'Change a figure first.',
            'figures.*' => 'Write the amount in numbers, like 25000 or 0.',
            'reason.required' => 'Write why you are changing this. It is kept on record.',
            'reason.min' => 'Write a little more about why you are changing this.',
        ];
    }
}
