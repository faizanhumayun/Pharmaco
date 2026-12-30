<?php

namespace App\Domain\Opening\Actions;

use App\Domain\Ledger\BalanceService;
use App\Domain\Ledger\ChartOfAccounts;
use App\Enums\AccountCode;
use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Business;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The App Owner says what a business's cash, receivables and payables really
 * are, and each is brought to that figure.
 *
 * No balance is overwritten: the difference is posted as a correction of the
 * opening balance. Its other side is an account of its own, so neither stock,
 * nor the owner's investment, nor what the owner is shown to have drawn moves.
 */
class CorrectNetPosition
{
    public function __construct(
        private readonly BalanceService $balances,
        private readonly CorrectOpeningBalance $correction,
        private readonly ChartOfAccounts $chart,
    ) {}

    /**
     * The accounts whose figure may be typed: cash, and each customer's and
     * company's own account (or the one total, where none is named).
     *
     * @return Collection<string, array{of: AccountCode, name: string, balance: Money}> by account code
     */
    public function figures(Business $business): Collection
    {
        $balances = $this->balances->all($business);
        $accounts = Account::query()->forBusiness($business)->with('parent')->orderBy('name')->get();
        $open = [AccountCode::Cash, AccountCode::MarketReceivables, AccountCode::CompanyPayables];

        return $accounts
            ->filter(fn (Account $a) => $a->is_postable)
            ->mapWithKeys(function (Account $a) use ($balances, $open) {
                $of = AccountCode::tryFrom($a->parent?->code ?? $a->code);

                return in_array($of, $open, true)
                    ? [$a->code => ['of' => $of, 'name' => $a->name, 'balance' => $balances[$a->code]]]
                    : [];
            });
    }

    /**
     * @param  array<string, string>  $figures  what each should be, by account code
     * @param  array<string, string>  $seen  what each was when the page was opened
     * @return int how many figures changed
     */
    public function handle(Business $business, array $figures, array $seen, string $reason, User $by): int
    {
        $opening = $business->openingBalance
            ?? throw new LedgerException('This business has no opening balance yet. Enter that first.');

        if ($business->isDayClosed($this->correction->openPeriodDate($business))) {
            throw new LedgerException('Today is already closed for this business. Reopen today first, or correct the figures tomorrow.');
        }

        return DB::transaction(function () use ($business, $opening, $figures, $seen, $reason, $by) {
            Business::whereKey($business->id)->lockForUpdate()->first();

            $this->chart->ensure($business, AccountCode::OwnerCorrections);

            $now = $this->figures($business);
            $changed = [];

            foreach ($figures as $code => $figure) {
                $code = (string) $code;
                $row = $now->get($code) ?? throw new LedgerException('This figure cannot be changed here.');
                $target = Money::of($figure);

                // A sale made while the page was open would be wiped out by
                // the figure typed before it.
                if (! isset($seen[$code]) || ! $row['balance']->equals($seen[$code])) {
                    throw new LedgerException($row['name'].' has changed since this page was opened. Nothing was corrected. Check the new figures and try again.');
                }

                if ($target->equals($row['balance'])) {
                    continue;
                }

                if ($target->isNegative()) {
                    throw new LedgerException($row['of'] === AccountCode::Cash || ! str_ends_with($code, '-000')
                        ? $row['name'].' cannot be less than 0.'
                        : 'The total is less than the names under it add up to. Lower the amounts of those names instead.');
                }

                $this->correction->handle($opening, $row['of'], $target->minus($row['balance']), $reason, $by, $code, AccountCode::OwnerCorrections);
                $changed[] = ['name' => $row['name'], 'from' => $row['balance']->toDecimal(), 'to' => $target->toDecimal()];
            }

            if ($changed === []) {
                throw new LedgerException('No figure was changed.');
            }

            activity()
                ->performedOn($business)
                ->causedBy($by)
                ->withProperties(['reason' => $reason, 'count' => count($changed), 'corrections' => $changed])
                // The back office has no current business, so it is named here:
                // the correction belongs in this business's own history.
                ->tap(fn ($activity) => $activity->business_id = $business->id)
                ->event('figures.corrected')
                ->log('Figures corrected by the back office');

            return count($changed);
        });
    }
}
