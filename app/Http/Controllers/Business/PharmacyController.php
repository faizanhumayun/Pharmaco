<?php

namespace App\Http\Controllers\Business;

use App\Domain\Ledger\BalanceService;
use App\Domain\Market\Actions\RecordCustomerOpening;
use App\Domain\Market\Outstanding;
use App\Exceptions\LedgerException;
use App\Http\Requests\Business\StoreCustomerOpeningRequest;
use App\Domain\Pharmacies\Actions\CreatePharmacy;
use App\Domain\Pharmacies\Actions\UpdatePharmacy;
use App\Enums\AccountCode;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\LedgerEntry;
use App\Models\Pharmacy;
use App\Models\PosBill;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The selling side of CompanyController, deliberately identical in shape.
 *
 * The only real difference is which way the balance runs: a pharmacy owes the
 * distributor, so its ledger is debit-normal.
 */
class PharmacyController extends Controller
{
    public function index(Request $request, Business $business, BalanceService $balances): View
    {
        $this->authorize('configure', $business);

        // Name, phone or code in one box; the area in another.
        $search = trim((string) $request->string('q'));
        $area = trim((string) $request->string('area'));
        $show = $request->query('show') === 'pending' ? 'pending' : 'all';

        $matching = Pharmacy::forBusiness($business)
            ->with('account')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('phone', 'like', '%'.$search.'%')
                ->orWhere('code', 'like', '%'.$search.'%')))
            ->when($area !== '', fn ($q) => $q->where('area', 'like', '%'.$area.'%'))
            ->orderBy('name')
            ->get();

        /*
         * Every customer's balance in one query. Asking the balance service per
         * customer is a query each — fine for a handful, and a page that never
         * finishes once a real customer list is imported.
         */
        $owed = LedgerEntry::query()
            ->where('business_id', $business->id)
            ->whereIn('account_id', Pharmacy::forBusiness($business)->pluck('account_id')->filter())
            ->selectRaw('account_id, COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as balance')
            ->groupBy('account_id')
            ->pluck('balance', 'account_id');

        $owedBy = $matching->mapWithKeys(fn (Pharmacy $p) => [
            $p->id => Money::of($owed[$p->account_id] ?? 0),
        ]);

        // The second list: only those with something still to pay, largest first.
        $withPending = $matching->filter(fn (Pharmacy $p) => $owedBy[$p->id]->isPositive())
            ->sortByDesc(fn (Pharmacy $p) => (float) $owedBy[$p->id]->toDecimal())
            ->values();

        $listed = $show === 'pending' ? $withPending : $matching;
        $page = max(1, (int) $request->query('page', 1));
        $pharmacies = new LengthAwarePaginator(
            $listed->forPage($page, 50)->values(), $listed->count(), 50, $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        $total = $balances->asAt($business, AccountCode::MarketReceivables);

        // The figure under every customer's name, not only this page's.
        $sum = Money::sum($owed->map(fn ($balance) => Money::of($balance)));

        return view('business.pharmacies.index', [
            'business' => $business,
            'pharmacies' => $pharmacies,
            'balances' => $owedBy,
            'total' => $total,
            'search' => $search,
            'area' => $area,
            'show' => $show,
            'customerCount' => $matching->count(),
            'pendingCount' => $withPending->count(),
            'listedPending' => Money::sum($listed->map(fn (Pharmacy $p) => $owedBy[$p->id])->filter(fn ($m) => $m->isPositive())),
            // Stated as a fact, not maintained as a figure.
            'unallocated' => $total->minus($sum),
            'reconciles' => $balances->controlReconciles($business, AccountCode::MarketReceivables),
        ]);
    }

    public function store(Request $request, Business $business, CreatePharmacy $action, RecordCustomerOpening $opening): RedirectResponse|JsonResponse
    {
        $this->authorize('configure', $business);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'code' => ['nullable', 'string', 'max:40'],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'contact' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'area' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'drug_licence_no' => ['nullable', 'string', 'max:60'],
            // What they already owed before they were entered here.
            'pending_amount' => ['nullable', 'string', 'max:20', 'regex:/^\s*\d[\d,]*(\.\d{1,2})?\s*$/'],
            'pending_how' => ['nullable', 'in:add,named'],
        ], [
            'pending_amount.regex' => 'Enter the pending amount as a number, such as 5000 or 5000.50.',
        ]);

        $pending = Money::of(str_replace([',', ' '], '', (string) ($validated['pending_amount'] ?? '')));

        // It goes onto the owner's investment, so it is the owner's to enter.
        if ($pending->isPositive()) {
            $this->authorize('recordOwnerEquity', $business);
        }

        try {
            // Together: a pending amount refused leaves no customer behind it.
            $pharmacy = DB::transaction(function () use ($business, $validated, $pending, $request, $action, $opening) {
                $pharmacy = $action->handle($business, $validated, $request->user());

                if ($pending->isPositive()) {
                    $opening->handle($business, $pharmacy, $pending, $validated['pending_how'] ?? 'add', $request->user());
                }

                return $pharmacy;
            });
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['pending_amount' => $e->getMessage()]);
        }

        // The counter adds a customer in the middle of a bill: it needs the new
        // customer back, not a page, or the bill on screen would be lost.
        if ($request->expectsJson()) {
            return response()->json([
                'id' => $pharmacy->id,
                'name' => $pharmacy->name,
                'area' => $pharmacy->area,
                'phone' => $pharmacy->phone,
                'owes' => (float) $pending->toDecimal(),
            ], 201);
        }

        return back()->with('status', "{$pharmacy->name} added with its own ledger ({$pharmacy->account->code}).");
    }

    /**
     * A customer's own details: how to reach them and what prints under
     * "Bill to". Not the name: bills and the ledger know them by it.
     */
    public function update(Request $request, Business $business, Pharmacy $pharmacy, UpdatePharmacy $action): RedirectResponse
    {
        $this->authorize('configure', $business);

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:40'],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'contact' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'area' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'drug_licence_no' => ['nullable', 'string', 'max:60'],
        ]);

        $action->handle($pharmacy, $validated, $request->user());

        return back()->with('status', "{$pharmacy->name}'s details saved.");
    }

    /** What the customer already owed when the business started here. */
    public function openingDue(StoreCustomerOpeningRequest $request, Business $business, Pharmacy $pharmacy, RecordCustomerOpening $action): RedirectResponse
    {
        abort_if($pharmacy->business_id !== $business->id, 404);

        $amount = Money::of(str_replace(',', '', $request->validated('due_amount')) ?: '0');
        $how = $request->validated('due_how');

        try {
            $action->handle($business, $pharmacy, $amount, $how, $request->user(), $request->validated('due_note'));
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(['due_amount' => $e->getMessage()], 'openingDue');
        }

        return back()->with('status', sprintf(
            $how === 'reduce' ? 'Rs. %s taken off what %s owes.' : 'Rs. %s added to what %s owes.',
            $amount->format(), $pharmacy->name,
        ));
    }

    public function show(
        Request $request,
        Business $business,
        Pharmacy $pharmacy,
        BalanceService $balances,
        Outstanding $outstanding,
    ): View {
        $this->authorize('configure', $business);

        abort_if($pharmacy->business_id !== $business->id, 403);

        $today = $business->today();

        /*
         * A statement is read a period at a time — "what happened last month" —
         * so the default is the last ninety days rather than everything since
         * the business opened. Whatever came before is one line: brought
         * forward. That line is what makes a partial statement still add up.
         */
        $from = $request->date('from') ?? $today->copy()->subDays(90);
        $to = $request->date('to') ?? $today;

        if ($request->query('period') === 'all' && $business->opening_date !== null) {
            $from = $business->opening_date->copy();
        }

        $broughtForward = $pharmacy->account
            ? $balances->asAt($business, $pharmacy->account->code, $from->copy()->subDay())
            : Money::zero();

        /*
         * A day is amended by reversing every posting and writing them again,
         * so a busy day leaves the same invoice on this account five times
         * over, each cancelled by a reversal. True, and unreadable: a customer
         * statement showing one sale six times is worse than no statement.
         *
         * So by default this shows the postings that still stand. Nothing is
         * hidden for good — "show corrections" puts the whole trail back, and
         * the Activity log has it regardless.
         */
        $showReversals = $request->boolean('corrections');

        $entries = $pharmacy->account
            ? LedgerEntry::forBusiness($business)
                ->where('account_id', $pharmacy->account_id)
                ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
                ->unless($showReversals, fn ($q) => $q->whereHas(
                    'transaction',
                    fn ($t) => $t->whereNull('reversal_of_id')->whereNull('reversed_by_id')
                ))
                ->with(['transaction.creator'])
                ->orderBy('business_date')->orderBy('id')
                ->paginate(100)
                ->withQueryString()
            : null;

        /*
         * The running balance has to continue from what came before this page,
         * not restart at zero — otherwise page two of a statement reads as a
         * different customer. One aggregate for everything earlier in the
         * period, rather than fetching those rows again.
         */
        $running = $broughtForward->plus($this->earlierInPeriod($business, $pharmacy, $from, $entries, $showReversals));

        $rows = collect($entries?->items() ?? [])->map(function (LedgerEntry $entry) use (&$running) {
            // Receivables are debit-normal: a debit raises what is owed to us.
            $running = $running->plus($entry->debit)->minus($entry->credit);

            return ['entry' => $entry, 'running' => $running];
        });

        // What makes up the balance right now, and how long it has waited.
        $collected = $outstanding->collectedByBill($business);
        $open = $outstanding->bills($business, $pharmacy)
            ->each(fn ($bill) => $bill->setAttribute('collected', $collected[$bill->id] ?? Money::zero()))
            ->filter(fn ($bill) => $outstanding->onBill($bill)->isPositive())
            ->map(fn ($bill) => [
                'bill' => $bill,
                'owed' => $outstanding->onBill($bill),
                'age' => $outstanding->ageOf($bill, $today),
            ])
            ->values();

        $balance = $pharmacy->account
            ? $balances->asAt($business, $pharmacy->account->code)
            : Money::zero();

        // Pending from before their first bill here.
        $before = $outstanding->beforeBills($business, $pharmacy, $open->pluck('bill'));

        // Every bill of theirs, newest first, with what is still owing on
        // each — the same list the bill page shows beside one of them.
        $bills = PosBill::forBusiness($business)
            ->where('pharmacy_id', $pharmacy->id)
            ->with('returns')
            ->withCount('lines')
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->get()
            ->each(function ($bill) use ($outstanding, $collected) {
                $bill->setAttribute('collected', $collected[$bill->id] ?? Money::zero());
                $bill->setAttribute('owing', $outstanding->onBill($bill));
            });

        return view('business.pharmacies.show', [
            'business' => $business,
            'pharmacy' => $pharmacy,
            'bills' => $bills,
            'bought' => Money::sum($bills->pluck('total')),
            'owingOnBills' => Money::sum($bills->pluck('owing')),
            'rows' => $rows,
            'entries' => $entries,
            'broughtForward' => $broughtForward,
            'balance' => $balance,
            'from' => $from,
            'to' => $to,
            'today' => $today,
            'period' => $request->query('period'),
            'showReversals' => $showReversals,
            'open' => $open,
            'before' => $before,
            'openingDue' => app(RecordCustomerOpening::class)->recorded($pharmacy),
            'unnamedDue' => app(RecordCustomerOpening::class)->unnamed($business),
            // Past the credit days agreed with them, which is the figure worth
            // chasing rather than the whole balance.
            'overdue' => Money::sum($open->filter(
                fn ($row) => $row['age'] > (int) ($pharmacy->credit_days ?? 0)
            )->pluck('owed')),
            'ageing' => $open->groupBy(fn ($row) => $outstanding->bandFor($row['age']))
                ->map(fn ($rows) => Money::sum($rows->pluck('owed'))),
            'lastPaid' => $pharmacy->account
                ? LedgerEntry::forBusiness($business)
                    ->where('account_id', $pharmacy->account_id)
                    ->where('credit', '>', 0)
                    ->orderByDesc('business_date')->orderByDesc('id')
                    ->first()
                : null,
            'dayClosed' => $business->isDayClosed($today),
            // The customer payload the collect dialog needs.
            'collectable' => [
                'pharmacy_id' => $pharmacy->id,
                'name' => $pharmacy->name,
                'owed' => (float) Money::sum($open->pluck('owed'))->plus($before)->toDecimal(),
                'old' => (float) $before->toDecimal(),
                'bills' => $open->map(fn ($row) => [
                    'id' => $row['bill']->id,
                    'ref' => $row['bill']->reference(),
                    'owed' => (float) $row['owed']->toDecimal(),
                    'age' => $row['age'],
                ])->all(),
            ],
        ]);
    }

    /**
     * The movement inside the period that comes before the page being shown.
     *
     * @param  LengthAwarePaginator|null  $entries
     */
    private function earlierInPeriod(Business $business, Pharmacy $pharmacy, Carbon $from, $entries, bool $showReversals = false): Money
    {
        $first = collect($entries?->items() ?? [])->first();

        if ($first === null || $entries->currentPage() === 1) {
            return Money::zero();
        }

        $totals = LedgerEntry::forBusiness($business)
            ->where('account_id', $pharmacy->account_id)
            ->where('business_date', '>=', $from->toDateString())
            ->where('id', '<', $first->id)
            ->unless($showReversals, fn ($q) => $q->whereHas(
                'transaction',
                fn ($t) => $t->whereNull('reversal_of_id')->whereNull('reversed_by_id')
            ))
            ->selectRaw('COALESCE(SUM(debit), 0) as debits, COALESCE(SUM(credit), 0) as credits')
            ->first();

        return Money::of($totals->debits)->minus(Money::of($totals->credits));
    }
}
