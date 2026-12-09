<?php

namespace App\Domain\Expenses\Actions;

use App\Domain\Daily\DayWriter;
use App\Models\Business;
use App\Models\DailyEntry;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Cash the owner takes out of the business, entered beside the expenses.
 *
 * Not an expense: it does not reduce profit. It goes on the day's entry as an
 * owner drawing, which posts Owner Drawings against Cash, so the cash and the
 * net position go down and the profit stays as it was. Written through
 * DayWriter like every other part of a day.
 */
class AddOwnerWithdrawal
{
    public function __construct(private readonly DayWriter $day) {}

    public function handle(Business $business, Carbon $date, Money $amount, ?string $note, User $by): DailyEntry
    {
        $entry = $this->day->write($business, $date, function (array $data) use ($amount) {
            $data['owner_drawing'] = Money::of($data['owner_drawing'] ?? '0')->plus($amount)->toDecimal();

            return $data;
        }, $by);

        activity()
            ->performedOn($entry)
            ->causedBy($by)
            ->withProperties(['amount' => $amount->toDecimal(), 'note' => $note, 'date' => $date->toDateString()])
            ->event('owner.withdrawal')
            ->log('Owner withdrawal of Rs. '.$amount->format().($note ? " — {$note}" : ''));

        return $entry;
    }
}
