<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StartFreshRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('correctFigures', $this->route('business'));
    }

    public function rules(): array
    {
        return ['fresh_reason' => ['required', 'string', 'min:5', 'max:255']];
    }

    public function messages(): array
    {
        return [
            'fresh_reason.required' => 'Write why you are starting fresh. It is kept on record.',
            'fresh_reason.min' => 'Write a little more about why you are starting fresh.',
        ];
    }
}
