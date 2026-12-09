<?php

namespace App\Http\Controllers\Business;

use App\Domain\Expenses\Actions\AddExpenseToDay;
use App\Domain\Expenses\Actions\AddOwnerWithdrawal;
use App\Domain\Expenses\Actions\CreateExpenseCategory;
use App\Domain\Ledger\BalanceService;
use App\Enums\DocumentStatus;
use App\Exceptions\LedgerException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\StoreExpenseRequest;
use App\Models\Business;
use App\Models\DailyEntry;
use App\Models\ExpenseCategory;
use App\Models\ExpenseLine;
use App\Models\LedgerEntry;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The spending side of CompanyController, in the same shape.
 *
 * Expenses are cumulative rather than owed: a head's balance is everything
 * spent under it since the books opened, so the statement runs one way only.
 */
class ExpenseCategoryController extends Controller
{
    /** A page of an in-memory list, with the page links the rest of the app has. */
    private function paginate(Collection $rows, Request $request, int $perPage = 50): LengthAwarePaginator
    {
        $page = max(1, (int) $request->integer('page', 1));

        return new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );
    }

    public function index(Request $request, Business $business): View
    {
        $this->authorize('configure', $business);

        $categories = ExpenseCategory::forBusiness($business)
            ->with('account')->orderBy('sort_order')->orderBy('name')->get();

        // Filter by head — only one of this business's own, whatever the URL says.
        $head = $categories->firstWhere('id', $request->integer('head'));

        // And by when: a named range, or a custom one. Business-local dates.
        [$range, $from, $to] = $this->range($business, $request);
        $inRange = fn ($q) => $q->where('business_id', $business->id)
            ->when($from, fn ($q) => $q->where('business_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->where('business_date', '<=', $to->toDateString()));

        /*
         * Every expense as it was entered on a day, newest first. Expense lines
         * carry no business of their own; they belong to one through their day,
         * so they are only ever reached through this business's days.
         */
        $expenses = ExpenseLine::query()
            ->whereHas('dailyEntry', $inRange)
            ->when($head, fn ($q) => $q->where('expense_category_id', $head->id))
            ->with(['category', 'dailyEntry.creator'])
            ->orderByDesc(
                DailyEntry::select('business_date')->whereColumn('daily_entries.id', 'expense_lines.daily_entry_id')
            )
            ->orderByDesc('id');

        $shownTotal = Money::of((clone $expenses)->sum('amount'));

        /*
         * Per-head totals. Once heads have ledgers of their own, the ledger is
         * the authority. Until then every head shares the one expenses account
         * and its ledger total is zero, so the totals come from what was
         * entered under each head on posted days — the same figures the books
         * hold, just not yet split by account.
         */
        /*
         * Per-head totals for the chosen period, from what was entered under
         * each head on posted days — the same amounts the books hold. Heads
         * with ledgers of their own agree with those ledgers; heads still
         * sharing the one expenses account have no ledger figure of their own.
         */
        $headTotals = $categories->mapWithKeys(fn (ExpenseCategory $c) => [
            $c->id => Money::of(ExpenseLine::query()
                ->where('expense_category_id', $c->id)
                ->whereHas('dailyEntry', fn ($q) => $inRange($q)
                    ->where('status', DocumentStatus::Posted->value))
                ->sum('amount')),
        ]);

        /*
         * Money spent but never filed under a head.
         *
         * A day entered as plain totals has an expenses figure and no lines,
         * and the posting sends it to the unallocated expenses ledger. It is
         * real money and it was invisible here, because this page lists lines
         * and there are none — so the day's own figure stands in for one.
         */
        $unfiled = DailyEntry::forBusiness($business)
            ->where('expenses_cash', '>', 0)
            ->whereDoesntHave('expenseLines')
            ->when($from, fn ($q) => $q->where('business_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->where('business_date', '<=', $to->toDateString()))
            ->with('creator')
            ->orderByDesc('business_date')
            ->get();

        $unfiledTotal = Money::sum($unfiled->pluck('expenses_cash'));

        /*
         * The two are shown as one list, because to the person reading it they
         * are one thing: money spent on a day. They come from different tables
         * — a filed expense is a line, an unfiled one is only the day's own
         * figure — so they are brought to a common shape and sorted together
         * rather than joined in SQL, which would mean reaching past the scopes
         * that keep one business's days out of another's.
         */
        $filedRows = ($head !== null ? $expenses->get() : (clone $expenses)->get())->map(fn (ExpenseLine $line) => [
            'entry' => $line->dailyEntry,
            'head' => $line->category?->name,
            'what' => $line->description,
            'amount' => $line->amount,
        ]);

        $rows = $filedRows
            ->concat($head === null ? $unfiled->map(fn (DailyEntry $day) => [
                'entry' => $day,
                'head' => null,
                'what' => null,
                'amount' => $day->expenses_cash,
            ]) : [])
            ->sortByDesc(fn (array $row) => [$row['entry']->business_date->toDateString(), $row['entry']->id])
            ->values();

        return view('business.expenses.index', [
            'rows' => $this->paginate($rows, $request),
            'business' => $business,
            // Hidden when a particular head is being looked at: these belong
            // to none of them.
            'unfiled' => $head === null ? $unfiled : collect(),
            'unfiledTotal' => $head === null ? $unfiledTotal : Money::zero(),
            'categories' => $categories,
            'balances' => $headTotals,
            'expenses' => $expenses->paginate(50)->withQueryString(),
            'shownTotal' => $shownTotal,
            'head' => $head,
            'range' => $range,
            'ranges' => self::RANGES,
            'from' => $from,
            'to' => $to,
            // For the add-expense drawer: the days it may go on.
            'earliestDay' => collect([
                $business->locked_through_date?->copy()->addDay(),
                $business->opening_date?->copy()->addDay(),
            ])->filter()->max(),
        ]);
    }

    /** Named periods an owner actually asks for. */
    private const RANGES = [
        'all' => 'All time',
        'today' => 'Today',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        'month' => 'This month',
        'last_month' => 'Last month',
        'custom' => 'Custom dates',
    ];

    /** @return array{0: string, 1: ?Carbon, 2: ?Carbon} */
    private function range(Business $business, Request $request): array
    {
        $range = array_key_exists($request->string('range')->toString(), self::RANGES)
            ? $request->string('range')->toString()
            : 'all';

        $today = Carbon::parse($business->today()->toDateString());

        [$from, $to] = match ($range) {
            'today' => [$today->copy(), $today->copy()],
            '7d' => [$today->copy()->subDays(6), $today->copy()],
            '30d' => [$today->copy()->subDays(29), $today->copy()],
            'month' => [$today->copy()->startOfMonth(), $today->copy()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            'custom' => [
                $request->date('from') ? Carbon::parse($request->date('from')->toDateString()) : null,
                $request->date('to') ? Carbon::parse($request->date('to')->toDateString()) : null,
            ],
            default => [null, null],
        };

        return [$range, $from, $to];
    }

    /**
     * One expense, added to the day it belongs to — as if typed on that
     * day's entry. See AddExpenseToDay.
     */
    public function storeExpense(StoreExpenseRequest $request, Business $business, AddExpenseToDay $action, AddOwnerWithdrawal $withdrawal): RedirectResponse
    {
        // Cash the owner takes out: beside the expenses on screen, but not an
        // expense in the books, so the profit is not reduced by it.
        if ($request->input('kind') === 'withdrawal') {
            $amount = Money::of($request->string('amount')->toString());

            try {
                $entry = $withdrawal->handle(
                    $business,
                    Carbon::parse($request->string('business_date')->toString()),
                    $amount,
                    $request->input('description'),
                    $request->user(),
                );
            } catch (LedgerException $e) {
                throw ValidationException::withMessages(['business_date' => $e->getMessage()]);
            }

            return back()->with('status', 'Owner withdrawal of Rs. '.$amount->format().' recorded on '
                .$entry->business_date->format('D d M Y').'. Cash is down by it; profit is not.');
        }

        try {
            $entry = $action->handle(
                $business,
                Carbon::parse($request->string('business_date')->toString()),
                $request->string('category')->toString(),
                $request->input('description'),
                Money::of($request->string('amount')->toString()),
                $request->user(),
            );
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['business_date' => $e->getMessage()]);
        }

        return back()->with('status',
            'Rs. '.Money::of($request->string('amount')->toString())->format().' added to '
            .$entry->business_date->format('D d M Y')."'s entry"
            .($entry->isEditable() ? ' (still a draft).' : ' and posted.'));
    }

    public function store(Request $request, Business $business, CreateExpenseCategory $action): RedirectResponse
    {
        $this->authorize('configure', $business);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $category = $action->handle($business, $validated, $request->user());

        return back()->with('status', "{$category->name} added with its own ledger ({$category->account->code}).");
    }

    public function show(Business $business, ExpenseCategory $expense, BalanceService $balances): View
    {
        $this->authorize('configure', $business);

        abort_if($expense->business_id !== $business->id, 403);

        $hasOwnLedger = $expense->account && $expense->account->parent_id !== null;

        $entries = $hasOwnLedger
            ? LedgerEntry::forBusiness($business)
                ->where('account_id', $expense->account_id)
                ->with(['transaction.creator'])
                ->orderBy('business_date')->orderBy('id')->get()
            : collect();

        $running = Money::zero();

        $rows = $entries->map(function (LedgerEntry $entry) use (&$running) {
            // Expenses are debit-normal: spending raises the total.
            $running = $running->plus($entry->debit)->minus($entry->credit);

            return ['entry' => $entry, 'running' => $running];
        });

        // Newest first on the screen. The running balance was worked out oldest
        // first, as it has to be, so each row still shows the balance as it
        // stood after that entry.
        $rows = $rows->reverse()->values();

        return view('business.expenses.show', [
            'business' => $business,
            'category' => $expense,
            'rows' => $rows,
            'hasOwnLedger' => $hasOwnLedger,
            'balance' => $hasOwnLedger ? $balances->asAt($business, $expense->account->code) : Money::zero(),
        ]);
    }
}
