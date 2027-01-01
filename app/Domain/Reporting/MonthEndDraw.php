<?php

namespace App\Domain\Reporting;

use App\Domain\Ledger\BalanceService;
use App\Enums\AccountCode;
use App\Enums\TransactionType;
use App\Models\Business;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * What the owner can take out at the end of a month and still leave the
 * business level: stock no lower, companies owed no more, market credit no
 * higher than when the month began.
 *
 * Profit is not cash. The month's net profit can be taken only where it
 * ended up as money: profit that went into extra stock is on the shelves,
 * profit still owed by the market has not come in, and profit used to pay
 * old company bills is gone. What is left is the most that can be taken.
 *
 * Stock sold down, or companies owed more, has to be put right before
 * anything is taken: the restock and the payment are suggested and come off
 * the amount, so that what is left can be taken with the month still level.
 *
 * Every figure is read through BalanceService; nothing here is stored.
 */
class MonthEndDraw
{
    public function __construct(private readonly BalanceService $balances) {}

    /** @return array<string, mixed> */
    public function for(Business $business, Carbon $from, Carbon $to): array
    {
        $before = $from->copy()->subDay()->toDateString();
        $end = $to->toDateString();
        $at = fn (AccountCode $code, string $date) => $this->balances->asAt($business, $code, $date);
        $move = fn (AccountCode $code) => $at($code, $end)->minus($at($code, $before));
        $up = fn (Money $m) => $m->isPositive() ? $m : Money::zero();
        $down = fn (Money $m) => $m->isNegative() ? $m->absolute() : Money::zero();

        $position = $this->balances->position($business, $end);
        $earlier = $this->balances->position($business, $before);
        $netProfit = $position->retainedProfit()->minus($earlier->retainedProfit());

        $stock = $move(AccountCode::Stock);
        // Old amounts put in this month were owed before it: not this month's doing.
        $old = fn (AccountCode $code, TransactionType $type) => $this->balances->movement(
            $business, $code, $from->toDateString(), $end, [$type]);
        $market = $move(AccountCode::MarketReceivables)->minus($old(AccountCode::MarketReceivables, TransactionType::CustomerOpening));
        $companies = $move(AccountCode::CompanyPayables)->minus($old(AccountCode::CompanyPayables, TransactionType::CompanyOpening));

        // Profit that did not become money this month.
        $inStock = $up($stock);
        $notCollected = $up($market);
        $paidOld = $down($companies);
        $profitAsMoney = $netProfit->minus($inStock)->minus($notCollected)->minus($paidOld);

        // Money there now that is not profit: kept to put the month back level.
        $restock = $down($stock);
        $payCompanies = $up($companies);
        $collectedOld = $down($market);

        $money = $at(AccountCode::Cash, $end)->plus($at(AccountCode::Bank, $end));
        $taken = $this->balances->movement($business, AccountCode::OwnerDrawings, $from->toDateString(), $end);
        $spare = $money->minus($restock)->minus($payCompanies);

        // Put the month back level first: buy back what the stock went down
        // by, pay what the companies are owed over the start. Then take.
        $canTake = $profitAsMoney->minus($restock)->minus($payCompanies)->minus($taken);
        $canTake = $canTake->isNegative() ? Money::zero() : $canTake;
        // Never more than the money actually there once the month is made level.
        $limitedByMoney = $spare->lessThan($canTake);
        $canTake = $limitedByMoney ? ($spare->isNegative() ? Money::zero() : $spare) : $canTake;

        return compact(
            'from', 'to', 'netProfit', 'stock', 'market', 'companies',
            'inStock', 'notCollected', 'paidOld', 'profitAsMoney',
            'restock', 'payCompanies', 'collectedOld', 'money', 'taken', 'spare', 'canTake', 'limitedByMoney',
        );
    }
}
