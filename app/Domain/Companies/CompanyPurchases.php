<?php

namespace App\Domain\Companies;

use App\Enums\DocumentStatus;
use App\Models\Business;
use App\Models\PurchaseLine;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * What each company has billed and been paid, from the invoices themselves.
 *
 * Posted days only. A draft day has not reached the ledger, so counting it here
 * would put these figures and the company's balance on different footings and
 * invite the reader to subtract one from the other.
 *
 * These are not a second source of truth for what is owed — that is the
 * company's sub-ledger, which also carries opening balances and any payment
 * made without an invoice against it. This says what the invoices say.
 */
class CompanyPurchases
{
    /**
     * Keyed by company id. With dates, only the invoices of those days.
     *
     * @return Collection<int, array{invoices: int, billed: Money, paid: Money, outstanding: Money, opening: Money, last: ?string}>
     */
    public function totals(Business $business, ?string $from = null, ?string $to = null): Collection
    {
        return PurchaseLine::query()
            // Between two days when asked: what was bought in a month, a week.
            ->whereHas('dailyEntry', fn ($q) => $q->forBusiness($business)
                ->where('status', DocumentStatus::Posted)
                ->when($from !== null, fn ($d) => $d->whereDate('business_date', '>=', $from))
                ->when($to !== null, fn ($d) => $d->whereDate('business_date', '<=', $to)))
            ->whereNotNull('company_id')
            ->with('dailyEntry:id,business_date')
            ->get()
            ->groupBy('company_id')
            ->map(function (Collection $lines) {
                // Opening stock was not bought through the shop: only what was
                // still owed on it counts as a bill here.
                $opening = Money::sum($lines->where('is_opening', true)->pluck('owner_paid'));
                $billed = Money::sum($lines->pluck('amount'))->minus($opening);
                $paid = Money::sum($lines->map(fn (PurchaseLine $l) => $l->settled()))->minus($opening);
                $lines = $lines->reject(fn (PurchaseLine $l) => $l->is_opening && ! $l->pending()->isPositive());

                return [
                    'invoices' => $lines->count(),
                    'billed' => $billed,
                    'paid' => $paid,
                    'outstanding' => $billed->minus($paid),
                    'opening' => $opening,
                    'last' => $lines
                        ->map(fn (PurchaseLine $l) => $l->dailyEntry?->business_date)
                        ->filter()
                        ->max()?->format('j M Y'),
                ];
            });
    }

    /** An empty row, so a company with no invoices still reads as figures. */
    public static function none(): array
    {
        return [
            'invoices' => 0,
            'billed' => Money::zero(),
            'paid' => Money::zero(),
            'outstanding' => Money::zero(),
            'opening' => Money::zero(),
            'last' => null,
        ];
    }
}
