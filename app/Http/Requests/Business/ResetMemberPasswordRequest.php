<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/** A new password for someone on the team, set by the owner. */
class ResetMemberPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manageMembers', $this->route('business'));
    }

    /** Each person's form shows its own errors. */
    protected function prepareForValidation(): void
    {
        $this->errorBag = 'password'.$this->route('member')->id;
    }

    public function rules(): array
    {
        return ['password' => ['required', 'confirmed', Password::defaults()]];
    }

    public function messages(): array
    {
        return ['password.confirmed' => 'The two passwords do not match.'];
    }
}
