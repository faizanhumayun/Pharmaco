<?php

namespace App\Http\Requests\Business;

use App\Models\DailyClosing;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;

/** Closing a day, with the drawer's count when it was not saved before. */
class CloseDayRequest extends FormRequest
{
    public function authorize(): bool
    {
        $business = $this->route('business');

        return $this->user()->can('finalize', [DailyClosing::class, $business])
            && (! $this->has('counted_cash') || $this->user()->can('reconcile', [DailyClosing::class, $business]));
    }

    public function rules(): array
    {
        return [
            // Below zero when the drawer paid out more than it held.
            'counted_cash' => ['sometimes', 'required', 'string', 'regex:/^-?[\d,]*\d[\d,]*(\.\d{1,2})?$/'],
            'variance_reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'counted_cash.required' => 'Count the cash and enter the total.',
            'counted_cash.regex' => 'Enter the cash as an amount, such as 36,150 or 36,150.50.',
        ];
    }

    public function counted(): ?Money
    {
        $counted = $this->validated('counted_cash');

        return $counted === null ? null : Money::of(str_replace(',', '', $counted));
    }
}
