<?php

namespace App\Domain\Closing\Actions;

use App\Domain\Closing\DailyClosingCalculator;
use App\Models\Business;
use App\Models\DailyClosing;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Counts the drawer and closes the day, as one step.
 *
 * Both or neither: if the day cannot be closed, the count and any difference
 * it posted are taken back with it.
 */
class CloseDay
{
    public function __construct(
        private readonly ReconcileCash $reconcile,
        private readonly FinalizeDailyClosing $finalize,
        private readonly DailyClosingCalculator $calculator,
    ) {}

    public function handle(Business $business, Carbon $date, Money $drawerCounted, ?string $reason, User $by): DailyClosing
    {
        return DB::transaction(function () use ($business, $date, $drawerCounted, $reason, $by) {
            if (! $this->alreadyCounted($business, $date, $drawerCounted)) {
                $this->reconcile->handle($business, $date, $drawerCounted, $reason, $by, drawerOnly: true);
            }

            return $this->finalize->handle($business, $date, $by);
        });
    }

    /**
     * The same count, saved earlier, with no cash moved since. Counting it
     * again would find no difference and lose the one already explained.
     */
    private function alreadyCounted(Business $business, Carbon $date, Money $drawerCounted): bool
    {
        $saved = DailyClosing::forBusiness($business)->where('business_date', $date->toDateString())->first();

        if ($saved?->status !== 'draft' || $saved->counted_cash === null) {
            return false;
        }

        return $saved->counted_cash->equals($drawerCounted->plus($this->calculator->carriedCash($business, $date)))
            && $saved->counted_cash->equals($this->calculator->compute($business, $date)['closing_cash']);
    }
}
