<?php

namespace App\Http\Requests\Business;

use App\Enums\BusinessRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeamMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manageMembers', $this->route('business'));
    }

    public function rules(): array
    {
        return [
            // A role not built yet cannot be given; someone who already has one
            // keeps it when only their access is changed.
            'role' => ['required', Rule::enum(BusinessRole::class)->only([
                ...BusinessRole::available(),
                $this->route('member')->pivot?->role ?? $this->route('member')->roleIn($this->route('business')),
            ])],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
