<?php

namespace App\Domain\Opening;

use App\Enums\DocumentStatus;
use App\Enums\TransactionType;
use App\Models\Business;
use App\Models\DailyClosing;
use App\Models\PurchaseLine;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Stock the business already had when it started here.
 *
 * It is put in through Add stock like any delivery, but it was not bought
 * from the drawer and is not owed for: it is the owner's investment. Until the
 * first sale everything added is taken to be that, unless said otherwise.
 * After it, only the owner can say so, for old stock still being entered.
 */
class OpeningStock
{
    private const SALES = [TransactionType::SaleCash, TransactionType::SaleCredit];

    /** When the business first sold anything. Reversed sales count: it had opened. */
    public function firstSaleAt(Business $business): ?Carbon
    {
        $at = Transaction::forBusiness($business)->whereIn('type', self::SALES)->min('posted_at');

        return $at === null ? null : Carbon::parse($at);
    }

    /** Whether new stock is taken as opening stock unless unticked. */
    public function isDefault(Business $business): bool
    {
        return ! Transaction::forBusiness($business)->whereIn('type', self::SALES)->exists();
    }

    public function allowedFor(User $user, Business $business): bool
    {
        return $user->can('recordOwnerEquity', $business)
            || ($user->can('manageOrders', $business) && $this->isDefault($business));
    }

    /**
     * Deliveries booked as ordinary purchases that may have been opening
     * stock, oldest first, each with why it cannot be moved if it cannot.
     *
     * @return Collection<int, array{line: PurchaseLine, before: bool, blocked: ?string}>
     */
    public function candidates(Business $business): Collection
    {
        $first = $this->firstSaleAt($business);
        // Days on which a count found more or less cash than the books said.
        $counted = DailyClosing::forBusiness($business)->where('cash_variance', '!=', 0)->max('business_date');
        $counted = $counted === null ? null : Carbon::parse($counted);

        return PurchaseLine::query()
            ->whereHas('dailyEntry', fn ($q) => $q->forBusiness($business)->where('status', DocumentStatus::Posted))
            ->whereNotNull('order_id')
            ->where('amount', '>', 0)
            ->where('is_opening', false)
            ->where('owner_paid', 0)
            ->with(['company.account', 'dailyEntry', 'order'])
            ->get()
            ->sortBy(fn (PurchaseLine $l) => $l->dailyEntry->business_date->toDateString().'|'.str_pad((string) $l->order_id, 20, '0', STR_PAD_LEFT))
            ->map(fn (PurchaseLine $line) => [
                'line' => $line,
                'before' => $first === null || $line->order->created_at->lessThan($first),
                'blocked' => match (true) {
                    $business->isDayClosed($line->dailyEntry->business_date) => 'This day is closed. Reopen it first.',
                    $line->paid->greaterThan($line->amount) => 'More than the bill was paid. Correct the delivery first.',
                    $line->paid->isPositive() && $counted !== null && $counted->greaterThanOrEqualTo($line->dailyEntry->business_date) => 'A cash count on '.$counted->format('j M Y').' already put the cash right. Moving this would count the money twice.',
                    default => null,
                },
            ])
            ->values();
    }
}
