<?php

namespace App\Http\Controllers\Business;

use App\Domain\Companies\Actions\CreateCompany;
use App\Domain\Companies\Actions\ChangeCompanyPayment;
use App\Domain\Companies\Actions\RecordCompanyPayment;
use App\Domain\Companies\Actions\RecordOpeningDue;
use App\Domain\Companies\Actions\SetCompanyActive;
use App\Domain\Companies\CompanyPurchases;
use App\Domain\Companies\CompanySales;
use App\Domain\Ledger\BalanceService;
use App\Domain\Stock\Audits\CompanyAuditReport;
use App\Domain\Stock\CompanyStock;
use App\Domain\Stock\StockLedger;
use App\Enums\AccountCode;
use App\Enums\TransactionType;
use App\Exceptions\LedgerException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\SetCompanyActiveRequest;
use App\Http\Requests\Business\ChangeCompanyPaymentRequest;
use App\Http\Requests\Business\StoreOpeningDueRequest;
use App\Models\Business;
use App\Models\Company;
use App\Models\CompanyAudit;
use App\Models\CompanyProduct;
use App\Models\DailyEntry;
use App\Models\LedgerEntry;
use App\Models\PurchaseLine;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

class CompanyController extends Controller
{
    public function index(Request $request, Business $business, BalanceService $balances, CompanyPurchases $purchases): View
    {
        $this->authorize('configure', $business);

        // Name or code, whichever the reader has to hand.
        $search = trim((string) $request->string('q'));
        // Active companies unless asked otherwise: an inactive one is kept for
        // its history, not for the day's work.
        $status = in_array($request->string('status')->toString(), ['active', 'inactive', 'all'], true)
            ? $request->string('status')->toString()
            : 'active';

        $companies = Company::forBusiness($business)
            ->with('account')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('code', 'like', '%'.$search.'%')))
            ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->get();

        // One query for the page rather than one per company.
        // The days the purchases are counted over; none means all of them.
        $dates = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $from = $dates['from'] ?? null;
        $to = $dates['to'] ?? null;

        $totals = $purchases->totals($business, $from, $to);

        // One query for every company's balance, not one query each.
        $ledgerTotals = LedgerEntry::query()
            ->where('business_id', $business->id)
            ->whereIn('account_id', $companies->pluck('account_id')->filter())
            ->selectRaw('account_id, COALESCE(SUM(credit), 0) - COALESCE(SUM(debit), 0) as balance')
            ->groupBy('account_id')
            ->pluck('balance', 'account_id');

        $owed = $companies->mapWithKeys(fn (Company $c) => [
            $c->id => Money::of($ledgerTotals[$c->account_id] ?? 0),
        ]);

        $total = $balances->asAt($business, AccountCode::CompanyPayables);
        // What no company's ledger holds is read against every company, not
        // only those listed: a hidden inactive company is still linked.
        $every = $balances->all($business);
        $sum = Money::sum(Company::forBusiness($business)->with('account:id,code')->get()
            ->map(fn (Company $c) => $c->account ? $every->get($c->account->code, Money::zero()) : Money::zero()));

        // Each company's goods in hand at purchase price: what it delivered,
        // whoever's catalogue the product sits in.
        $held = app(CompanyStock::class)->byCompany($business);
        $stockValues = $held->map(fn ($rows) => ['value' => Money::sum($rows->pluck('value')->filter()), 'products' => $rows->count()]);
        $stockOf = fn (Company $c) => $stockValues->get($c->id, ['value' => Money::zero(), 'products' => 0]);

        // How many each of the two lists holds, before one is chosen.
        $allCount = $companies->count();
        $pendingCount = $companies->filter(fn (Company $c) => ! $owed[$c->id]->isZero())->count();

        // Only those still owed something, when that is what is being looked for.
        if ($request->boolean('owing')) {
            $companies = $companies->filter(fn (Company $c) => ! $owed[$c->id]->isZero())->values();
        }

        $sort = in_array($request->string('sort')->toString(), ['owed', 'purchased', 'stock'], true)
            ? $request->string('sort')->toString()
            : 'name';

        $companies = match ($sort) {
            'owed' => $companies->sortByDesc(fn (Company $c) => (float) $owed[$c->id]->toDecimal())->values(),
            'purchased' => $companies->sortByDesc(fn (Company $c) => (float) $totals->get($c->id, CompanyPurchases::none())['billed']->toDecimal())->values(),
            'stock' => $companies->sortByDesc(fn (Company $c) => (float) $stockOf($c)['value']->toDecimal())->values(),
            default => $companies,
        };

        $shownOwed = Money::sum($companies->map(fn (Company $c) => $owed[$c->id]));

        // What the companies listed were billed and paid over those days.
        $listedTotals = $companies->map(fn (Company $c) => $totals->get($c->id, CompanyPurchases::none()));
        $listedBilled = Money::sum($listedTotals->pluck('billed'));
        $listedPaid = Money::sum($listedTotals->pluck('paid'));
        $listedInvoices = (int) $listedTotals->sum('invoices');
        $listedStock = Money::sum($companies->map(fn (Company $c) => $stockOf($c)['value']));
        $listedStockProducts = $companies->flatMap(fn (Company $c) => $held->get($c->id, collect())->keys())->unique()->count();
        $listedWithStock = $companies->filter(fn (Company $c) => $stockOf($c)['products'] > 0)->count();

        // A page at a time, once the list outgrows a screen.
        $page = LengthAwarePaginator::resolveCurrentPage();
        $companies = new LengthAwarePaginator(
            $companies->forPage($page, 50)->values(),
            $companies->count(),
            50,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return view('business.companies.index', [
            'business' => $business,
            'companies' => $companies,
            'search' => $search,
            'status' => $status,
            'owing' => $request->boolean('owing'),
            'sort' => $sort,
            'shownOwed' => $shownOwed,
            'from' => $from,
            'to' => $to,
            'listedBilled' => $listedBilled,
            'listedPaid' => $listedPaid,
            'listedInvoices' => $listedInvoices,
            'listedStock' => $listedStock,
            'listedStockProducts' => $listedStockProducts,
            'listedWithStock' => $listedWithStock,
            'stock' => $companies->mapWithKeys(fn (Company $c) => [$c->id => $stockOf($c)]),
            'allCount' => $allCount,
            'pendingCount' => $pendingCount,
            'balances' => $companies->mapWithKeys(fn (Company $c) => [
                $c->id => $owed[$c->id],
            ]),
            'purchases' => $companies->mapWithKeys(fn (Company $c) => [
                $c->id => $totals->get($c->id, CompanyPurchases::none()),
            ]),
            'billedTotal' => $listedBilled,
            'paidTotal' => $listedPaid,
            'total' => $total,
            // The reconciliation the specification asked for, shown as a fact
            // rather than as something the system maintains.
            'unallocated' => $total->minus($sum),
            'reconciles' => $balances->controlReconciles($business, AccountCode::CompanyPayables),
        ]);
    }

    public function store(Request $request, Business $business, CreateCompany $action): RedirectResponse|JsonResponse
    {
        $this->authorize('configure', $business);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'contact' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);

        $company = $action->handle($business, $validated, $request->user());

        // From the Add a company window, which stays on the page it was opened on.
        if ($request->wantsJson()) {
            // A page that reloads to show it comes back with it already chosen.
            session()->flash('created_company_id', $company->id);
            session()->flash('status', "{$company->name} ({$company->code}) added with its own ledger ({$company->account->code}).");

            return response()->json(['id' => $company->id, 'name' => $company->name, 'code' => $company->code, 'account' => $company->account->code]);
        }

        return back()
            // So a company added from the import screen comes back already
            // chosen, rather than leaving you to find it in the list again.
            ->with('created_company_id', $company->id)
            ->with('status', "{$company->name} ({$company->code}) added with its own ledger ({$company->account->code}).");
    }

    /**
     * What is held of this company's goods, and what it is worth.
     *
     * The company page grew up as the money side — what was bought and what is
     * owed — and said nothing about the goods themselves, which is half of what
     * a supplier relationship is. Its goods are the batches it delivered; the
     * same product from another company is on that company's page.
     *
     * @return array<string, mixed>
     */
    private function stockOf(Business $business, Company $company, StockLedger $stock): array
    {
        $held = app(CompanyStock::class)->byCompany($business)->get($company->id, collect());
        $pieces = $stock->piecesByProduct($business);

        $listed = CompanyProduct::forBusiness($business)
            ->suppliedBy($company)
            ->where('is_active', true)
            ->orderBy('brand_name')
            ->get();

        // Out of stock only where nobody's is left: one whose stock all came
        // from another company is not missing.
        $out = $listed->filter(fn (CompanyProduct $p) => (int) ($pieces[$p->id] ?? 0) === 0)
            ->map(fn (CompanyProduct $p) => ['product' => $p, 'packs' => 0, 'loose' => 0, 'value' => Money::zero(), 'batches' => []]);

        $rows = $held->values()->concat($out)->map(fn (array $row) => [...$row, 'value' => $row['value'] ?? Money::zero()]);

        return [
            'rows' => $rows->sortByDesc(fn ($row) => (float) $row['value']->toDecimal())->take(12)->values(),
            'products' => $listed->pluck('id')->merge($held->keys())->unique()->count(),
            'packs' => $rows->sum(fn ($row) => max(0, $row['packs'])),
            'value' => Money::sum($rows->pluck('value')),
            'out' => $out->count(),
            'below' => $held->filter(fn ($row) => $row['pieces'] < 0)->count(),
        ];
    }

    /** Switched off or back on. Nothing is removed; see SetCompanyActive. */
    public function setActive(
        SetCompanyActiveRequest $request,
        Business $business,
        Company $company,
        SetCompanyActive $action,
    ): RedirectResponse {
        abort_if($company->business_id !== $business->id, 404);

        $active = $request->boolean('active');
        $action->handle($company, $active, $request->user());

        return back()->with('status', $active
            ? "{$company->name} is active again."
            : "{$company->name} is now inactive. Its products, stock, bills and balance are kept, and its products can still be counted in any company's stock audit. Show inactive companies with the Status filter.");
    }

    /**
     * A payment to this company against what is owed to it.
     *
     * Written onto today's entry, like a payment typed there: the bills
     * themselves are never changed.
     */
    public function pay(
        Request $request,
        Business $business,
        Company $company,
        RecordCompanyPayment $action,
    ): RedirectResponse {
        $this->authorize('payCompanies', $business);

        abort_if($company->business_id !== $business->id, 403);

        $data = $request->validate([
            'amount' => ['required', 'string', 'regex:/^[\d,]*\.?\d{0,2}$/'],
            'reference' => ['nullable', 'string', 'max:60'],
        ], [
            'amount.required' => 'Enter the amount paid.',
            'amount.regex' => 'Enter a plain amount, for example 5000 or 5000.50.',
        ]);

        try {
            $entry = $action->handle(
                $business,
                $company,
                Money::of(str_replace([',', ' '], '', $data['amount']) ?: '0'),
                $request->user(),
                $data['reference'] ?? null,
            );
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()->with('status', sprintf(
            'Paid Rs. %s to %s. It is on the daily entry for %s.',
            Money::of(str_replace([',', ' '], '', $data['amount']))->format(),
            $company->name,
            $entry->business_date->format('j M Y'),
        ));
    }

    /** A payment entered wrongly: put right, or taken off, on the day it was made. */
    public function changePayment(
        ChangeCompanyPaymentRequest $request,
        Business $business,
        Company $company,
        ChangeCompanyPayment $action,
    ): RedirectResponse {
        abort_if($company->business_id !== $business->id, 404);

        $data = $request->validated();
        $remove = $request->boolean('remove');
        $amount = $remove ? null : Money::of(str_replace(',', '', $data['new_amount']) ?: '0');

        try {
            $action->handle(
                $business, $company, Carbon::parse($data['paid_on']),
                Money::of($data['was_amount']), (string) ($data['was_reference'] ?? ''),
                $amount, $data['new_reference'] ?? null, $request->user(),
            );
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(['new_amount' => $e->getMessage()], 'payment');
        }

        return back()->with('status', $remove
            ? 'Payment of Rs. '.Money::of($data['was_amount'])->format().' removed. It is owed to '.$company->name.' again.'
            : 'Payment corrected to Rs. '.$amount->format().'.');
    }

    /** What the company was already owed when the business started here. */
    public function openingDue(StoreOpeningDueRequest $request, Business $business, Company $company, RecordOpeningDue $action): RedirectResponse
    {
        abort_if($company->business_id !== $business->id, 404);

        $amount = Money::of(str_replace(',', '', $request->validated('due_amount')) ?: '0');
        $how = $request->validated('due_how');

        try {
            $action->handle($business, $company, $amount, $how, $request->user(), $request->validated('due_note'));
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(['due_amount' => $e->getMessage()], 'openingDue');
        }

        return back()->with('status', sprintf(
            $how === 'reduce' ? 'Rs. %s taken off what is owed to %s.' : 'Rs. %s added to what is owed to %s.',
            $amount->format(), $company->name,
        ));
    }

    public function show(Request $request, Business $business, Company $company, BalanceService $balances, StockLedger $stock): View
    {
        $this->authorize('configure', $business);

        abort_if($company->business_id !== $business->id, 403);

        /*
         * A correction is a reversal and a replacement. On a statement that
         * reads as the same purchase over and over — a day saved a hundred
         * times shows one invoice two hundred times. The cancelled entry and
         * its reversal are hidden, which leaves the running balance exactly
         * as it was, since the two always cancel. "Show corrections" puts
         * the whole trail back, and the Activity page has it regardless.
         */
        $showReversals = $request->boolean('corrections');

        $entries = $company->account
            ? LedgerEntry::forBusiness($business)
                ->where('account_id', $company->account_id)
                ->unless($showReversals, fn ($q) => $q->whereHas(
                    'transaction',
                    fn ($t) => $t->whereNull('reversal_of_id')->whereNull('reversed_by_id')
                ))
                ->with(['transaction.creator'])
                ->orderBy('business_date')->orderBy('id')->get()
            : collect();

        $bills = $this->billsFor($company, $entries);

        $running = Money::zero();

        $rows = $entries->map(function (LedgerEntry $entry) use (&$running, $bills, $business) {
            // Payables are credit-normal: a credit raises what is owed.
            $running = $running->plus($entry->credit)->minus($entry->debit);

            $line = $bills($entry);
            // A payment made on its own is a row of the day with nothing bought.
            $payment = $line !== null && $line->order_id === null && $line->amount->isZero() && $line->paid->isPositive();
            $t = $entry->transaction;

            return [
                'entry' => $entry,
                'running' => $running,
                'bill' => $payment ? null : $line,
                'isPayment' => $entry->debit->isPositive() && in_array($t->type, [TransactionType::CompanyPayment, TransactionType::OwnerCapital], true)
                    && $t->reversed_by_id === null,
                // What it takes to correct it; nothing once its day is closed.
                'change' => $payment && $t->reversed_by_id === null && ! $business->isDayClosed($entry->business_date) ? [
                    'on' => $entry->business_date->toDateString(),
                    'date' => $entry->business_date->format('j M Y'),
                    'amount' => $line->paid->toDecimal(),
                    'reference' => (string) $line->invoice_no,
                ] : null,
            ];
        });

        // Newest first on the screen. The running balance was worked out oldest
        // first, as it has to be, so each row still shows the balance as it
        // stood after that entry.
        $rows = $rows->reverse()->values();

        $payments = $rows->where('isPayment', true);
        $onlyPayments = $request->query('show') === 'payments';

        return view('business.companies.show', [
            'purchases' => app(CompanyPurchases::class)->totals($business)
                ->get($company->id, CompanyPurchases::none()),
            // What their goods have sold for at the counter, returns taken off.
            'sales' => app(CompanySales::class)->for($business, $company),
            // Its last finished audit, and what that did to the stock value.
            'lastAudit' => ($last = CompanyAudit::forBusiness($business)
                ->where('company_id', $company->id)->done()->latest('id')->first())
                ? ['audit' => $last, 'change' => app(CompanyAuditReport::class)->change($last)]
                : null,
            'productCount' => CompanyProduct::forBusiness($business)->suppliedBy($company)->active()->count(),
            // A list read but not yet applied is easy to forget about, so the
            // company's own page says so until it is dealt with.
            'draftImport' => $company->productImports()->drafts()->first(),
            'business' => $business,
            'company' => $company,
            'rows' => $onlyPayments ? $payments->values() : $rows,
            'onlyPayments' => $onlyPayments,
            'paymentCount' => $payments->count(),
            'paymentTotal' => Money::sum($payments->map(fn ($row) => $row['entry']->debit)),
            'showReversals' => $showReversals,
            'openingDue' => app(RecordOpeningDue::class)->recorded($company),
            'unnamedDue' => app(RecordOpeningDue::class)->unnamed($business),
            'dayClosed' => $business->isDayClosed($business->today()),
            'stock' => $this->stockOf($business, $company, $stock),
            'balance' => $company->account
                ? $balances->asAt($business, $company->account->code)
                : Money::zero(),
        ]);
    }

    /**
     * One bill from this company: the invoice as it was entered on its day,
     * and the goods it was for when it came in as a delivery.
     */
    public function bill(Request $request, Business $business, Company $company, PurchaseLine $purchaseLine): View
    {
        // The one page for a supply, ordered or not: whoever may see
        // deliveries may see this, as they could the delivery page it stands for.
        $this->authorize('viewOrders', $business);

        abort_if($company->business_id !== $business->id, 403);
        abort_if($purchaseLine->company_id !== $company->id, 404);

        $purchaseLine->load(['dailyEntry', 'order.receiptLines', 'order.creator', 'order.receiver']);

        abort_if($purchaseLine->dailyEntry?->business_id !== $business->id, 404);

        $order = $purchaseLine->order?->loadLines();
        $hasForm = $order !== null && $order->lines->isNotEmpty();

        /*
         * One row per product. Against an order form, each ordered line with
         * what came for it, then anything sent unasked; without one, simply
         * what arrived, in the order it was checked in.
         */
        $rows = match (true) {
            $order === null => collect(),
            $hasForm => $order->delivery(),
            default => $order->receiptLines->sortBy('position')->values()->map(fn ($r) => [
                'line' => null, 'receipt' => $r, 'ordered' => null, 'received' => $r->packs, 'difference' => 0,
            ]),
        };

        return view('business.companies.bill', [
            'business' => $business,
            'company' => $company,
            'bill' => $purchaseLine,
            'order' => $order,
            'hasForm' => $hasForm,
            'rows' => $rows,
            'canManage' => $request->user()->can('manageOrders', $business),
        ]);
    }

    /**
     * Finds the bill behind a statement entry.
     *
     * A purchase posts from its day's entry, one transaction per invoice, and
     * names the invoice in its narration. So the day's bills from this company
     * are looked up once, and an entry is matched to the one its narration
     * names — or to the only one, when the day had just the one.
     *
     * @return \Closure(LedgerEntry): ?PurchaseLine
     */
    private function billsFor(Company $company, $entries): \Closure
    {
        $dayIds = $entries
            ->map(fn (LedgerEntry $e) => $e->transaction)
            ->filter(fn ($t) => $t->source_type === (new DailyEntry)->getMorphClass())
            ->pluck('source_id')->unique()->values();

        $lines = $dayIds->isEmpty()
            ? collect()
            : PurchaseLine::where('company_id', $company->id)
                ->whereIn('daily_entry_id', $dayIds)
                ->with('company')
                ->get()
                ->groupBy('daily_entry_id');

        $types = [TransactionType::PurchaseCredit, TransactionType::PurchaseCash, TransactionType::CompanyPayment];

        return function (LedgerEntry $entry) use ($lines, $types): ?PurchaseLine {
            $t = $entry->transaction;

            if (! in_array($t->type, $types, true) || $t->source_type !== (new DailyEntry)->getMorphClass()) {
                return null;
            }

            $day = $lines->get($t->source_id);

            if ($day === null) {
                return null;
            }

            $named = trim((string) str($t->narration)->after(' — '));

            // Two payments of one day can carry the same words; the amount tells them apart.
            return ($t->type === TransactionType::CompanyPayment
                    ? $day->first(fn (PurchaseLine $l) => $l->label() === $named && $l->amount->isZero() && $l->paid->equals($entry->debit))
                    : null)
                ?? $day->first(fn (PurchaseLine $l) => $l->label() === $named)
                ?? ($day->count() === 1 ? $day->first() : null);
        };
    }
}
