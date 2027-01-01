<?php

namespace App\Domain\Companies\Actions;

use App\Domain\Daily\DayWriter;
use App\Domain\Ledger\BalanceService;
use App\Exceptions\LedgerException;
use App\Models\Business;
use App\Models\Company;
use App\Models\DailyEntry;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Corrects or removes a payment entered wrongly for a company.
 *
 * On the day it was made, through the day's entry: the day's old postings are
 * reversed and written again, so the wrong figure stays on the record.
 *
 * The payment is named by its day, amount and reference, not by a row's id:
 * every bill rung up rewrites the day's rows, so an id on an open page would
 * already be gone. Two payments alike in all three are interchangeable.
 */
class ChangeCompanyPayment
{
    public function __construct(
        private readonly DayWriter $day,
        private readonly BalanceService $balances,
    ) {}

    /** @param  ?Money  $amount  null takes the payment off */
    public function handle(
        Business $business,
        Company $company,
        Carbon $date,
        Money $was,
        string $wasReference,
        ?Money $amount,
        ?string $reference,
        User $by,
    ): DailyEntry {
        if ($company->business_id !== $business->id) {
            throw new LedgerException('This company belongs to another business.');
        }

        if ($amount !== null && ! $amount->isPositive()) {
            throw new LedgerException('Enter the amount paid, or remove the payment.');
        }

        return DB::transaction(function () use ($business, $company, $date, $was, $wasReference, $amount, $reference, $by) {
            Business::whereKey($business->id)->lockForUpdate()->first();

            // What is owed with this payment put back is the most it can become.
            $most = $this->balances->asAt($business, $company->account->code)->plus($was);

            if ($amount !== null && $amount->greaterThan($was) && $amount->greaterThan($most)) {
                throw new LedgerException(sprintf(
                    'Only Rs. %s was owed to %s before this payment. It cannot be more than that.',
                    $most->isPositive() ? $most->format() : '0.00', $company->name,
                ));
            }

            return $this->day->write($business, $date, function (array $data) use ($company, $was, $wasReference, $amount, $reference) {
                foreach ($data['purchases'] as $i => $row) {
                    if (mb_strtolower($row['company']) !== mb_strtolower($company->name)
                        || ! empty($row['order_id'])
                        || ! Money::of($row['amount'])->isZero()
                        || ! Money::of($row['paid'])->equals($was)
                        || (string) $row['invoice_no'] !== $wasReference) {
                        continue;
                    }

                    if ($amount === null) {
                        unset($data['purchases'][$i]);
                        $data['purchases'] = array_values($data['purchases']);

                        // With no rows left the day would keep its old totals.
                        if ($data['purchases'] === []) {
                            $data['purchase_total'] = $data['purchase_paid'] = '0.00';
                        }
                    } else {
                        $reference = trim((string) $reference);
                        $data['purchases'][$i]['paid'] = $amount->toDecimal();
                        $data['purchases'][$i]['invoice_no'] = $reference !== '' ? mb_substr($reference, 0, 60) : 'Payment';
                    }

                    return $data;
                }

                throw new LedgerException('This payment has changed since the page was opened. Reload the page and try again.');
            }, $by);
        });
    }
}
