<?php

namespace App\Domain\Companies\Actions;

use App\Domain\Ledger\BalanceService;
use App\Domain\Ledger\LedgerPoster;
use App\Domain\Ledger\PostingLine;
use App\Domain\Ledger\PostingSpec;
use App\Domain\Opening\Actions\CorrectOpeningBalance;
use App\Enums\AccountCode;
use App\Enums\TransactionType;
use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Business;
use App\Models\Company;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * What a company was already owed when the business started here.
 *
 * Opening stock goes in as the owner's investment. Where some of it had not
 * been paid for, this puts the unpaid part on the company's account and takes
 * it off the investment. No cash moves and no bill is made up for it.
 *
 * Where the opening balance already gave a total owed to companies, naming a
 * company's part of it only moves it out of "Unallocated".
 */
class RecordOpeningDue
{
    public function __construct(
        private readonly LedgerPoster $poster,
        private readonly BalanceService $balances,
        private readonly CorrectOpeningBalance $opening,
    ) {}

    /** @param  string  $how  'add', 'reduce' (one entered too high), or 'named' (part of the opening total) */
    public function handle(Business $business, Company $company, Money $amount, string $how, User $by, ?string $note = null): Transaction
    {
        if ($company->business_id !== $business->id) {
            throw new LedgerException('This company belongs to another business.');
        }

        if (! $amount->isPositive()) {
            throw new LedgerException('Enter the pending amount.');
        }

        $account = $company->account ?? throw new LedgerException('This company has no account.');
        $note = trim((string) $note);

        return DB::transaction(function () use ($business, $amount, $how, $by, $note, $account, $company) {
            Business::whereKey($business->id)->lockForUpdate()->first();

            if ($how === 'reduce' && $amount->greaterThan($left = $this->recorded($company))) {
                throw new LedgerException('Only Rs. '.$left->format().' was added here as a starting balance, so no more than that can be taken off.');
            }

            if ($how === 'reduce' && $amount->greaterThan($owed = $this->balances->asAt($business, $account->code))) {
                throw new LedgerException('Only Rs. '.($owed->isPositive() ? $owed->format() : '0.00').' is still owed to this company, so no more than that can be taken off.');
            }

            if ($how === 'named' && $amount->greaterThan($unnamed = $this->unnamed($business))) {
                throw new LedgerException('Only Rs. '.$unnamed->format().' of the opening balance has no company name.');
            }

            $other = $how === 'named' ? AccountCode::CompanyPayables->value.'-000' : AccountCode::OwnerCapital;

            return $this->poster->post(new PostingSpec(
                business: $business,
                date: $this->opening->openPeriodDate($business),
                type: TransactionType::CompanyOpening,
                lines: $how === 'reduce'
                    ? [PostingLine::debit($account->code, $amount), PostingLine::credit($other, $amount)]
                    : [PostingLine::debit($other, $amount), PostingLine::credit($account->code, $amount)],
                createdBy: $by,
                narration: ($how === 'reduce' ? 'Starting balance reduced' : 'Already owed when the business started here')
                    .($note !== '' ? ' — '.$note : ''),
                source: $company,
            ));
        });
    }

    /** What has been added for this company as a starting balance, less what was taken off. */
    public function recorded(Company $company): Money
    {
        return Transaction::forBusiness($company->business_id)
            ->where('type', TransactionType::CompanyOpening)
            ->where('source_type', $company->getMorphClass())
            ->where('source_id', $company->id)
            ->whereNull('reversed_by_id')
            ->with('lines')
            ->get()
            ->reduce(fn (Money $sum, Transaction $t) => $t->lines
                ->where('account_id', $company->account_id)
                ->reduce(fn (Money $s, $l) => $s->plus($l->credit)->minus($l->debit), $sum), Money::zero());
    }

    /** Owed to companies since the opening balance, with no company's name on it. */
    public function unnamed(Business $business): Money
    {
        $code = AccountCode::CompanyPayables->value.'-000';

        if (! Account::forBusiness($business)->where('code', $code)->exists()) {
            return Money::zero();
        }

        $balance = $this->balances->asAt($business, $code);

        return $balance->isPositive() ? $balance : Money::zero();
    }
}
