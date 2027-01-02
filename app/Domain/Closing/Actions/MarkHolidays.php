<?php

namespace App\Domain\Closing\Actions;

use App\Domain\Closing\DailyClosingCalculator;
use App\Domain\Closing\Holidays;
use App\Exceptions\LedgerException;
use App\Models\Business;
use App\Models\DailyClosing;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Closes the days the business was shut, from the day due up to a chosen one.
 *
 * Nothing posts. Each day gets a closing of its own with the figures the
 * ledger gives for it, so the chain has no gap; the only thing left out is the
 * cash count, because no cash moved.
 */
class MarkHolidays
{
    public function __construct(
        private readonly Holidays $holidays,
        private readonly DailyClosingCalculator $calculator,
    ) {}

    /** @return int how many days were marked */
    public function handle(Business $business, Carbon $to, ?string $reason, User $by): int
    {
        $reason = mb_substr(trim((string) $reason), 0, 120) ?: 'Business closed';

        return DB::transaction(function () use ($business, $to, $reason, $by) {
            // Held, so a bill cannot be saved on a day while it is being marked.
            $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $to = Carbon::parse($to->toDateString());
            $due = $this->holidays->due($business) ?? throw new LedgerException('Enter the opening balance first.');

            if ($to->toDateString() > $business->today()->toDateString()) {
                throw new LedgerException($to->format('D d M Y').' has not started yet. Mark it when the day comes.');
            }

            if ($to->lessThan($due)) {
                throw new LedgerException($to->format('D d M Y').' is already closed.');
            }

            if ($traded = $this->holidays->firstTradingDay($business, $due, $to)) {
                throw new LedgerException($traded->format('D d M Y').' has records on it, so it cannot be a holiday. Count the cash and close it as usual.');
            }

            $days = 0;

            for ($day = $due->copy(); $day->lessThanOrEqualTo($to); $day->addDay()) {
                $figures = array_map(fn (Money $m) => $m->toDecimal(), $this->calculator->compute($business, $day->copy()));

                $closing = DailyClosing::updateOrCreate(
                    ['business_id' => $business->id, 'business_date' => $day->toDateString()],
                    [
                        ...$figures,
                        'status' => 'finalized',
                        'holiday' => $reason,
                        'counted_cash' => null,
                        'cash_variance' => null,
                        'variance_reason' => null,
                        'finalized_by' => $by->id,
                        'finalized_at' => now(),
                        'built_at' => now(),
                    ]
                );

                activity()
                    ->performedOn($closing)
                    ->causedBy($by)
                    ->withProperties(['date' => $day->toDateString(), 'holiday' => $reason])
                    ->event('closing.holiday')
                    ->log('Marked as a holiday');

                $days++;
            }

            $business->forceFill(['locked_through_date' => $to->toDateString()])->save();

            return $days;
        });
    }
}
