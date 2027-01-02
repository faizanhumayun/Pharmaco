<?php

namespace App\Domain\Market\Actions;

use App\Domain\Ledger\BalanceService;
use App\Domain\Ledger\LedgerPoster;
use App\Domain\Ledger\PostingLine;
use App\Domain\Ledger\PostingSpec;
use App\Domain\Market\Outstanding;
use App\Domain\Opening\Actions\CorrectOpeningBalance;
use App\Enums\AccountCode;
use App\Enums\TransactionType;
use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Business;
use App\Models\Pharmacy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * What a customer already owed when the business started here.
 *
 * The selling side of RecordOpeningDue. It goes on the customer's account and
 * onto the owner's investment: it was earned before these books began, so it
 * is no sale and no profit, and no cash moves until it is collected.
 *
 * Where the opening balance already gave a total owed by the market, naming a
 * customer's part of it only moves it out of "Unallocated".
 */
class RecordCustomerOpening
{
    public function __construct(
        private readonly LedgerPoster $poster,
        private readonly BalanceService $balances,
        private readonly CorrectOpeningBalance $opening,
        private readonly Outstanding $outstanding,
    ) {}

    /** @param  string  $how  'add', 'reduce' (one entered too high), or 'named' (part of the opening total) */
    public function handle(Business $business, Pharmacy $pharmacy, Money $amount, string $how, User $by, ?string $note = null): Transaction
    {
        if ($pharmacy->business_id !== $business->id) {
            throw new LedgerException('This customer belongs to another business.');
        }

        if (! $amount->isPositive()) {
            throw new LedgerException('Enter the pending amount.');
        }

        $account = $pharmacy->account ?? throw new LedgerException('This customer has no account.');
        $note = trim((string) $note);

        return DB::transaction(function () use ($business, $pharmacy, $amount, $how, $by, $note, $account) {
            Business::whereKey($business->id)->lockForUpdate()->first();

            if ($how === 'reduce' && $amount->greaterThan($added = $this->recorded($pharmacy))) {
                throw new LedgerException('Only Rs. '.$added->format().' was added here as an old pending amount, so no more than that can be taken off.');
            }

            if ($how === 'reduce' && $amount->greaterThan($left = $this->outstanding->beforeBills($business, $pharmacy))) {
                throw new LedgerException('Only Rs. '.$left->format().' of the old amount is still pending, so no more than that can be taken off.');
            }

            if ($how === 'named' && $amount->greaterThan($unnamed = $this->unnamed($business))) {
                throw new LedgerException('Only Rs. '.$unnamed->format().' of the opening balance has no customer name.');
            }

            $other = $how === 'named' ? AccountCode::MarketReceivables->value.'-000' : AccountCode::OwnerCapital;

            return $this->poster->post(new PostingSpec(
                business: $business,
                date: $this->opening->openPeriodDate($business),
                type: TransactionType::CustomerOpening,
                lines: $how === 'reduce'
                    ? [PostingLine::debit($other, $amount), PostingLine::credit($account->code, $amount)]
                    : [PostingLine::debit($account->code, $amount), PostingLine::credit($other, $amount)],
                createdBy: $by,
                narration: ($how === 'reduce' ? 'Old pending amount reduced' : 'Already pending when the business started here')
                    .($note !== '' ? ' — '.$note : ''),
                source: $pharmacy,
            ));
        });
    }

    /** What has been added for this customer as an old pending amount, less what was taken off. */
    public function recorded(Pharmacy $pharmacy): Money
    {
        return Transaction::forBusiness($pharmacy->business_id)
            ->where('type', TransactionType::CustomerOpening)
            ->where('source_type', $pharmacy->getMorphClass())
            ->where('source_id', $pharmacy->id)
            ->whereNull('reversed_by_id')
            ->with('lines')
            ->get()
            ->reduce(fn (Money $sum, Transaction $t) => $t->lines
                ->where('account_id', $pharmacy->account_id)
                ->reduce(fn (Money $s, $l) => $s->plus($l->debit)->minus($l->credit), $sum), Money::zero());
    }

    /** Owed by the market since the opening balance, with no customer's name on it. */
    public function unnamed(Business $business): Money
    {
        $code = AccountCode::MarketReceivables->value.'-000';

        // No customers yet: all of it still sits on the market account itself,
        // and moves to "Unallocated" when the first one is added.
        if (! Account::forBusiness($business)->where('code', $code)->exists()) {
            $code = AccountCode::MarketReceivables->value;
        }

        $balance = $this->balances->asAt($business, $code);

        return $balance->isPositive() ? $balance : Money::zero();
    }
}
