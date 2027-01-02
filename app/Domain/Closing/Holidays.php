<?php

namespace App\Domain\Closing;

use App\Enums\DocumentStatus;
use App\Enums\StockMovementType;
use App\Enums\TransactionType;
use App\Models\Business;
use App\Models\DailyEntry;
use App\Models\StockMovement;
use App\Models\Transaction;
use Illuminate\Support\Carbon;

/**
 * Days the business was shut, still waiting to be closed.
 *
 * Days close in order, so they are taken from the day due onwards and stop at
 * the first one on which anything was traded: that day is closed the ordinary
 * way, with its cash counted.
 */
class Holidays
{
    /** What makes a day a working one. Opening amounts and corrections do not. */
    private const TRADING = [
        TransactionType::PurchaseCredit, TransactionType::PurchaseCash, TransactionType::PurchaseReturn,
        TransactionType::PurchaseByOwner, TransactionType::OpeningStock,
        TransactionType::SaleCash, TransactionType::SaleCredit, TransactionType::SalesReturn, TransactionType::CostOfGoodsSold,
        TransactionType::Collection, TransactionType::DiscountAllowed,
        TransactionType::CompanyPayment, TransactionType::DiscountReceived,
        TransactionType::Expense,
    ];

    /** The next day to be closed; null before the opening balance is set. */
    public function due(Business $business): ?Carbon
    {
        $after = $business->locked_through_date ?? $business->opening_date;

        return $after === null ? null : Carbon::parse($after->toDateString())->addDay();
    }

    /**
     * The days that can be marked now, or null when the day due was traded on.
     *
     * @return array{from: Carbon, to: Carbon, days: int}|null
     */
    public function available(Business $business): ?array
    {
        $from = $this->due($business);
        $last = Carbon::parse($business->today()->toDateString());

        if ($from === null || $from->greaterThan($last)) {
            return null;
        }

        $traded = $this->firstTradingDay($business, $from, $last);
        $to = $traded === null ? $last : $traded->copy()->subDay();

        return $to->lessThan($from) ? null : ['from' => $from, 'to' => $to, 'days' => (int) round($from->diffInDays($to)) + 1];
    }

    public function firstTradingDay(Business $business, Carbon $from, Carbon $to): ?Carbon
    {
        $between = [$from->toDateString(), $to->toDateString()];

        $first = collect([
            // Only what still stands: a bill entered and cancelled is no trade.
            Transaction::forBusiness($business)->whereBetween('business_date', $between)
                ->where(fn ($q) => $q->where('status', 'draft')
                    ->orWhere(fn ($w) => $w->whereIn('type', self::TRADING)->whereNull('reversed_by_id')))
                ->min('business_date'),
            DailyEntry::forBusiness($business)->whereBetween('business_date', $between)
                ->where('status', DocumentStatus::Draft)->min('business_date'),
            // Goods that came or went, whether or not their bill is in yet.
            StockMovement::forBusiness($business)->whereBetween('business_date', $between)
                ->whereIn('type', [StockMovementType::Delivery, StockMovementType::Sale, StockMovementType::SaleReturn])
                ->min('business_date'),
        ])->filter()->map(fn ($d) => Carbon::parse($d)->toDateString())->min();

        return $first === null ? null : Carbon::parse($first);
    }
}
