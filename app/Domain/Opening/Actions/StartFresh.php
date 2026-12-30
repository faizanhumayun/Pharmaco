<?php

namespace App\Domain\Opening\Actions;

use App\Domain\Ledger\BalanceService;
use App\Domain\Ledger\ChartOfAccounts;
use App\Domain\Ledger\LedgerPoster;
use App\Domain\Ledger\PostingLine;
use App\Domain\Ledger\PostingSpec;
use App\Enums\AccountCode;
use App\Enums\TransactionType;
use App\Exceptions\LedgerException;
use App\Models\Business;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Makes the owner's investment what the business has today, so that profit
 * left in it counts from nothing again.
 *
 * One posting inside the owner's side of the books. Sales, costs, expenses
 * and drawings are not posted to, so every report of an earlier day stays.
 */
class StartFresh
{
    public function __construct(
        private readonly BalanceService $balances,
        private readonly ChartOfAccounts $chart,
        private readonly LedgerPoster $poster,
    ) {}

    /** @return Money the investment as it now stands */
    public function handle(Business $business, string $reason, User $by): Money
    {
        $today = $business->today();

        if ($business->isDayClosed($today)) {
            throw new LedgerException('Today is already closed for this business. Reopen today first, or start fresh tomorrow.');
        }

        return DB::transaction(function () use ($business, $today, $reason, $by) {
            Business::whereKey($business->id)->lockForUpdate()->first();
            $this->chart->ensure($business, AccountCode::OwnerCorrections);

            $position = $this->balances->position($business, $today);
            $net = $position->netPosition();
            $investment = $position->balance(AccountCode::OwnerCapital->value)
                ->plus($position->balance(AccountCode::OpeningBalanceEquity->value));
            $move = $net->minus($investment);

            if ($net->isNegative()) {
                throw new LedgerException('The net position is less than 0. Correct the figures first.');
            }

            if ($move->isZero()) {
                throw new LedgerException('The investment is already what the business has today.');
            }

            $size = $move->absolute();

            $this->poster->post(new PostingSpec(
                business: $business,
                date: $today,
                type: TransactionType::Adjustment,
                lines: $move->isPositive()
                    ? [PostingLine::debit(AccountCode::OwnerCorrections, $size), PostingLine::credit(AccountCode::OwnerCapital, $size)]
                    : [PostingLine::debit(AccountCode::OwnerCapital, $size), PostingLine::credit(AccountCode::OwnerCorrections, $size)],
                createdBy: $by,
                narration: 'Started fresh: the investment is what the business has today',
                reason: $reason,
            ));

            activity()
                ->performedOn($business)
                ->causedBy($by)
                ->withProperties(['reason' => $reason, 'from' => $investment->toDecimal(), 'to' => $net->toDecimal()])
                // The back office has no current business, so it is named here.
                ->tap(fn ($activity) => $activity->business_id = $business->id)
                ->event('figures.fresh_start')
                ->log('Started fresh by the back office');

            return $net;
        });
    }
}
