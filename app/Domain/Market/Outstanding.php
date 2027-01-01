<?php

namespace App\Domain\Market;

use App\Domain\Ledger\BalanceService;
use App\Models\Business;
use App\Models\CollectionAllocation;
use App\Models\Pharmacy;
use App\Models\PosBill;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the market still owes, bill by bill.
 *
 * A bill's own figures never change, so what is still owed on it is what went
 * unpaid at the counter less everything collected against it since. Derived,
 * never stored — the same rule the ledger follows, for the same reason: a
 * stored "outstanding" column drifts the moment anything is amended.
 */
class Outstanding
{
    public function __construct(private readonly BalanceService $balances) {}

    /** Bills with something still owing, oldest first. */
    public function billsFor(Business $business, Pharmacy $pharmacy): Collection
    {
        return $this->bills($business, $pharmacy)
            ->filter(fn (PosBill $bill) => $this->onBill($bill)->isPositive())
            ->values();
    }

    /** Every bill of this customer's that began life owing something. */
    public function bills(Business $business, ?Pharmacy $pharmacy = null): Collection
    {
        return PosBill::forBusiness($business)
            ->when($pharmacy !== null, fn ($q) => $q->where('pharmacy_id', $pharmacy->id))
            ->with('returns')
            ->whereRaw('total > received')
            ->orderBy('business_date')
            ->orderBy('id')
            ->get()
            ->each(fn (PosBill $bill) => $bill->setAttribute('collected', $this->collectedOn($bill)));
    }

    /**
     * What a customer owes that is on no bill: pending from before the
     * business started here. What is on their account, less their open bills.
     *
     * @param  ?Collection<int, PosBill>  $open  their open bills, when already read
     */
    public function beforeBills(Business $business, Pharmacy $pharmacy, ?Collection $open = null): Money
    {
        if ($pharmacy->account === null) {
            return Money::zero();
        }

        $open ??= $this->billsFor($business, $pharmacy);
        $left = $this->balances->asAt($business, $pharmacy->account->code)
            ->minus(Money::sum($open->map(fn (PosBill $bill) => $this->onBill($bill))));

        return $left->isPositive() ? $left : Money::zero();
    }

    /** What is still owed on one bill. */
    public function onBill(PosBill $bill): Money
    {
        $collected = $bill->getAttribute('collected') ?? $this->collectedOn($bill);

        // Goods that came back and were taken off the account are no longer owed.
        $owed = $bill->credit()->minus($collected)->minus($bill->returnedOnAccount());

        return $owed->isNegative() ? Money::zero() : $owed;
    }

    /**
     * What a set of bills came to, and how much of it has come in: paid at the
     * sale (change given back is not kept), plus collected on them since, less
     * what was refunded. Every way of paying counts, not only notes.
     *
     * @param  Collection<int, PosBill>  $bills
     * @return array{sold: Money, received: Money, returned: Money, pending: Money}
     */
    public function takings(Collection $bills): array
    {
        $collected = CollectionAllocation::query()
            ->whereIn('pos_bill_id', $bills->pluck('id'))
            ->get(['pos_bill_id', 'amount'])
            ->groupBy('pos_bill_id')
            ->map(fn ($rows) => Money::sum($rows->pluck('amount')));

        $in = fn (PosBill $bill) => $bill->received->minus($bill->change())
            ->plus($collected[$bill->id] ?? Money::zero())
            ->minus(Money::sum($bill->returns->pluck('refunded')));

        $owed = function (PosBill $bill) use ($collected) {
            $left = $bill->credit()
                ->minus($collected[$bill->id] ?? Money::zero())
                ->minus($bill->returnedOnAccount());

            return $left->isNegative() ? Money::zero() : $left;
        };

        return [
            'sold' => Money::sum($bills->pluck('total')),
            'received' => Money::sum($bills->map($in)),
            'returned' => Money::sum($bills->map(fn (PosBill $bill) => $bill->returned())),
            'pending' => Money::sum($bills->map($owed)),
        ];
    }

    /** What has been brought in against one bill since it was rung up. */
    public function collectedOn(PosBill $bill): Money
    {
        return Money::sum(
            CollectionAllocation::query()->where('pos_bill_id', $bill->id)->pluck('amount')
        );
    }

    /**
     * Every collection allocation in one query, keyed by bill.
     *
     * The list screen shows hundreds of bills, and asking per bill is how a
     * page that opened in 80ms starts taking thirty seconds.
     *
     * @return \Illuminate\Support\Collection<int, Money>
     */
    public function collectedByBill(Business $business): Collection
    {
        return CollectionAllocation::query()
            ->join('pos_bills', 'pos_bills.id', '=', 'collection_allocations.pos_bill_id')
            ->where('pos_bills.business_id', $business->id)
            ->selectRaw('pos_bill_id, SUM(collection_allocations.amount) as total')
            ->groupBy('pos_bill_id')
            ->pluck('total', 'pos_bill_id')
            ->map(fn ($total) => Money::of($total));
    }

    /** How long a bill has been waiting, in days. */
    public function ageOf(PosBill $bill, Carbon $today): int
    {
        return (int) $bill->business_date->startOfDay()->diffInDays($today->copy()->startOfDay());
    }

    /** The bucket a waiting bill falls in. */
    public function bandFor(int $days): string
    {
        return match (true) {
            $days <= 7 => 'This week',
            $days <= 30 => '8–30 days',
            default => 'Over 30 days',
        };
    }
}
