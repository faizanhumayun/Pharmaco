<?php

namespace App\Http\Requests\Business;

use App\Models\DailyEntry;
use Illuminate\Foundation\Http\FormRequest;

/**
 * One expense added from the Expenses page. The same limits as the daily form:
 * a day that has happened, after the opening, and not closed.
 */
class StoreExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Taking money out is the owner's to record, nobody else's.
        if ($this->input('kind') === 'withdrawal') {
            return $this->user()->can('recordOwnerEquity', $this->route('business'));
        }

        return $this->user()->can('create', [DailyEntry::class, $this->route('business')]);
    }

    public function rules(): array
    {
        $business = $this->route('business');

        $earliest = collect([
            $business->locked_through_date?->copy()->addDay(),
            // The opening date itself is a working day: the opening
            // position is taken when the business starts on the system,
            // and the till, deliveries and closing all count that day.
            $business->opening_date?->copy(),
        ])->filter()->max();

        return [
            'business_date' => array_values(array_filter([
                'required', 'date',
                'before_or_equal:'.$business->today()->toDateString(),
                $earliest ? 'after_or_equal:'.$earliest->toDateString() : null,
            ])),
            'kind' => ['nullable', 'in:expense,withdrawal'],
            'category' => ['required_unless:kind,withdrawal', 'nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'string', 'regex:/^[\d,]*\.?\d*$/', 'not_in:0,0.00,0.0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['amount' => str_replace([',', ' '], '', (string) $this->input('amount'))]);
    }

    public function messages(): array
    {
        return [
            'business_date.before_or_equal' => 'The date cannot be in the future.',
            'business_date.after_or_equal' => 'This day is closed, or is before the opening date. Reopen it first.',
            'category.required_unless' => 'Choose the expense head.',
            'amount.not_in' => 'Enter the amount spent.',
            'amount.regex' => 'Enter a plain amount, for example 1500 or 1,500.00',
        ];
    }
}
