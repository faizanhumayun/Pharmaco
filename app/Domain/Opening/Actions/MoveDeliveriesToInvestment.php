<?php

namespace App\Domain\Opening\Actions;

use App\Domain\Daily\DayWriter;
use App\Domain\Ledger\BalanceService;
use App\Domain\Opening\OpeningStock;
use App\Exceptions\LedgerException;
use App\Models\Business;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deliveries entered as purchases that were really opening stock.
 *
 * Each day they are on is amended through the one writer: what it posted is
 * reversed and posted again with the owner's money in place of the drawer's.
 * The stock itself is not touched.
 */
class MoveDeliveriesToInvestment
{
    public function __construct(
        private readonly OpeningStock $opening,
        private readonly DayWriter $days,
        private readonly BalanceService $balances,
    ) {}

    /**
     * @param  array<int, string>  $choices  by order id: 'all', or 'paid' to leave the unpaid part owed
     * @return int how many were moved
     */
    public function handle(Business $business, array $choices, User $by): int
    {
        $choices = array_filter($choices, fn ($how) => in_array($how, ['all', 'paid'], true));

        if ($choices === []) {
            throw new LedgerException('Choose at least one delivery.');
        }

        return DB::transaction(function () use ($business, $choices, $by) {
            // Two people pressing the button must not both amend the days.
            Business::whereKey($business->id)->lockForUpdate()->first();

            $rows = $this->opening->candidates($business)->keyBy(fn ($row) => $row['line']->order_id);
            $days = [];
            $released = [];

            foreach ($choices as $orderId => $how) {
                $row = $rows->get($orderId) ?? throw new LedgerException('One of these deliveries has changed. Open the page again.');
                $line = $row['line'];

                if ($row['blocked'] !== null) {
                    throw new LedgerException($line->label().': '.$row['blocked']);
                }

                if ($how === 'paid' && $line->paid->isZero()) {
                    throw new LedgerException($line->label().': nothing was paid on this bill, so there is no paid part to move.');
                }

                $days[$line->dailyEntry->business_date->toDateString()][$orderId] = $how === 'all' ? $line->amount : $line->paid;

                if ($how === 'all' && $line->company !== null) {
                    $released[$line->company_id] ??= ['company' => $line->company, 'amount' => Money::zero()];
                    $released[$line->company_id]['amount'] = $released[$line->company_id]['amount']->plus($line->pending());
                }
            }

            // A bill paid later from the company's page is no longer owed: the
            // whole of it cannot come off what the company is owed again.
            foreach ($released as ['company' => $company, 'amount' => $amount]) {
                $owed = $company->account ? $this->balances->asAt($business, $company->account->code) : Money::zero();

                if ($amount->greaterThan($owed)) {
                    throw new LedgerException(sprintf(
                        '%s is owed Rs. %s now, less than the Rs. %s unpaid on these bills, because some of it has been paid since. Choose "Paid part only" for its bills.',
                        $company->name, $owed->format(), $amount->format(),
                    ));
                }
            }

            ksort($days);

            foreach ($days as $date => $orders) {
                $this->days->write($business, Carbon::parse($date), function (array $data) use ($orders) {
                    foreach ($data['purchases'] as &$purchase) {
                        if (isset($orders[(int) $purchase['order_id']])) {
                            $purchase = [...$purchase, 'paid' => '0.00', 'owner_paid' => $orders[(int) $purchase['order_id']]->toDecimal(), 'is_opening' => true];
                        }
                    }

                    return $data;
                }, $by);
            }

            activity()
                ->performedOn($business)
                ->causedBy($by)
                ->withProperties([
                    'deliveries' => collect($choices)->map(fn ($how, $orderId) => [
                        'delivery' => $rows[$orderId]['line']->order->reference,
                        'bill' => $rows[$orderId]['line']->label(),
                        'amount' => ($how === 'all' ? $rows[$orderId]['line']->amount : $rows[$orderId]['line']->paid)->toDecimal(),
                    ])->values()->all(),
                ])
                ->event('opening_stock.moved')
                ->log('Deliveries moved to the owner\'s investment');

            return count($choices);
        });
    }
}
