<?php

namespace App\Http\Controllers\Business;

use App\Domain\Ledger\BalanceService;
use App\Domain\Market\Outstanding;
use App\Domain\Pos\Actions\RecordPosSale;
use App\Domain\Pos\BillLines;
use App\Domain\Pos\LastSold;
use App\Domain\Pos\UnfinishedBills;
use App\Domain\Products\ProductLabel;
use App\Domain\Stock\BatchPrices;
use App\Domain\Stock\BatchAllocator;
use App\Domain\Stock\BillBatches;
use App\Domain\Stock\ExpiryWatch;
use App\Domain\Stock\StockLedger;
use App\Enums\ReceiptFormat;
use App\Exceptions\LedgerException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\StorePosSaleRequest;
use App\Models\Business;
use App\Models\BusinessPaymentMethod;
use App\Models\CompanyProduct;
use App\Models\LedgerEntry;
use App\Models\Pharmacy;
use App\Models\PosBill;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The counter.
 *
 * Everything the till needs is sent with the page: searching 600 products has
 * to answer as fast as a barcode scanner types, and the counter cannot wait on
 * a round trip for each keystroke.
 */
class PosController extends Controller
{
    public function index(
        Request $request,
        Business $business,
        StockLedger $stock,
        BalanceService $balances,
        ExpiryWatch $expiry,
        BatchAllocator $allocator,
        BillBatches $batches,
        BatchPrices $prices,
        BillLines $billLines,
    ): View|RedirectResponse {
        $this->authorize('sellAtPos', $business);

        /*
         * Correcting a saved bill happens on the same screen it was rung up
         * on: ?edit= loads the bill back onto the till. A bill that can no
         * longer be changed goes to its own page, which says why.
         */
        $editing = null;

        if ($request->filled('edit')) {
            $this->authorize('editPosBills', $business);

            $editing = PosBill::forBusiness($business)->with(['lines', 'returns', 'pharmacy'])->findOrFail((int) $request->query('edit'));

            if ($business->isDayClosed($editing->business_date) || $editing->returns->isNotEmpty()) {
                return redirect()->route('businesses.pos.bills.edit', [$business, $editing]);
            }
        }

        // What the bill being corrected took is free to it again, in pieces.
        $own = $editing
            ? $editing->lines->groupBy('company_product_id')->map(fn ($lines) => $lines->sum(fn ($l) => $l->pieces()))
            : collect();

        $onHand = $stock->onHandByProduct($business);
        $looseOnHand = $stock->looseByProduct($business);

        // What is in stock batch by batch, in the order it is sold: the till
        // shows which batch a line comes out of, and takes the next when one
        // runs out. The server works it out again when the bill is saved.
        $day = ($editing?->business_date ?? $business->today())->toDateString();
        $inStock = $expiry->batchesInStock($business, null, $editing)
            ->map(fn (array $batches) => $allocator->order($batches, $day));
        $held = $inStock->map(fn (array $batches) => array_map(fn (array $b) => [
                'key' => $b['key'],
                'no' => $b['batch_no'],
                'exp' => $b['expires_on']?->format('M Y'),
                'date' => $b['expires_on']?->toDateString(),
                'state' => $expiry->stateFor($business, $b['expires_on']),
                'pieces' => $b['pieces'],
            ], $batches));
        $taken = $editing ? $batches->takenBy($editing) : [];
        $priceKeys = $editing ? $billLines->priceKeys($business, $editing) : [];
        $catalogue = collect();

        $products = CompanyProduct::forBusiness($business)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $own->keys()))
            ->with('company:id,name')
            ->orderBy('brand_name')
            ->get()
            ->each(fn (CompanyProduct $p) => $catalogue->put($p->id, $p))
            ->map(fn (CompanyProduct $p) => [
                // The row's own name on the till; the product it is of.
                'id' => $p->id,
                'product_id' => $p->id,
                'price_key' => '',
                'split' => false,
                'name' => $p->label(),
                // The list shows the name and, beside it, the type in a chip
                // of its own. 'name' keeps the type in it: that is what goes
                // on the bill and what the search reads.
                'short' => ProductLabel::make($p->brand_name, $p->strength),
                'form' => ($form = trim((string) $p->dosage_form)) === ''
                    ? null
                    : ($p->dosageForm()?->label() ?? Str::title(mb_strtolower($form))),
                'code' => $p->code,
                'company' => $p->company?->name,
                // What this business sells at: the MRP for a pharmacy, the
                // trade price for a distributor (see Business::sellsAtMrp()).
                'price' => (float) ($p->sellingPriceFor($business)?->toDecimal() ?? 0),
                'trade' => (float) ($p->trade_price?->toDecimal() ?? 0),
                'mrp' => (float) ($p->mrp?->toDecimal() ?? 0),
                'cost' => (float) ($p->purchase_rate?->toDecimal() ?? 0),
                'stock' => (int) ($onHand[$p->id] ?? 0),
                // Pieces in a pack, and the opened pack's pieces on the shelf.
                'per' => max(1, (int) $p->units_per_pack),
                'pack' => trim((string) $p->pack_size),
                'loose_stock' => (int) ($looseOnHand[$p->id] ?? 0),
                'batches' => $held[$p->id] ?? [],
                // The row is marked by the soonest date still on the shelf.
                'expires_label' => ($e = collect($held[$p->id] ?? [])->whereNotNull('date')->sortBy('date')->first())['exp'] ?? null,
                'expiry_state' => $e['state'] ?? null,
            ])
            ->map(function (array $p) use ($own) {
                if ($back = (int) ($own[$p['id']] ?? 0)) {
                    $pieces = $p['stock'] * $p['per'] + $p['loose_stock'] + $back;
                    $p['stock'] = intdiv($pieces, $p['per']);
                    $p['loose_stock'] = $pieces % $p['per'];
                }

                return $p;
            })
            /*
             * One product whose batches sell at different prices is a row for
             * each price, with the stock that sells at it: what is picked up
             * from the shelf is then what is picked on the till.
             */
            ->flatMap(function (array $p) use ($business, $prices, $catalogue, $inStock) {
                $groups = $prices->groups($business, $catalogue[$p['id']], $inStock[$p['id']] ?? []);

                if ($groups->isEmpty()) {
                    return [$p];
                }

                return $groups->values()->map(function (array $g, int $i) use ($p, $groups) {
                    $keys = array_column($g['batches'], 'key');
                    $batches = array_values(array_filter($p['batches'], fn ($b) => in_array($b['key'], $keys, true)));
                    $soonest = collect($batches)->whereNotNull('date')->sortBy('date')->first();

                    return [
                        'id' => $i === 0 ? $p['id'] : $p['id'].':'.$g['key'],
                        'price_key' => $g['key'],
                        'split' => $groups->count() > 1,
                        'price' => (float) ($g['price']?->toDecimal() ?? 0),
                        'trade' => (float) ($g['trade']?->toDecimal() ?? 0),
                        'mrp' => (float) ($g['mrp']?->toDecimal() ?? 0),
                        // The till only asks it how low a price may go.
                        'cost' => (float) ($g['floor']?->toDecimal() ?? 0),
                        'batches' => $batches,
                        'expires_label' => $soonest['exp'] ?? null,
                        'expiry_state' => $soonest['state'] ?? null,
                    ] + ($groups->count() > 1 ? [
                        'stock' => intdiv($g['pieces'], $p['per']),
                        'loose_stock' => $g['pieces'] % $p['per'],
                    ] : []) + $p;
                })->all();
            })
            ->values();

        /*
         * Who the bill is for. A distributor sells to pharmacies it knows by
         * name, and what each already owes decides whether more credit is
         * wise — so the balance comes with the name. One query for all of
         * them, not one per customer.
         */
        $owed = LedgerEntry::query()
            ->where('business_id', $business->id)
            ->selectRaw('account_id, COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as balance')
            ->groupBy('account_id')
            ->pluck('balance', 'account_id');

        $customers = Pharmacy::forBusiness($business)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'area' => $p->area,
                'phone' => $p->phone,
                'owes' => (float) ($owed[$p->account_id] ?? 0),
            ])
            ->values();

        return view('business.pos.index', [
            'editing' => $editing,
            // Names booked under before, offered as the booker is typed.
            'bookers' => PosBill::forBusiness($business)->whereNotNull('booker')
                ->distinct()->orderBy('booker')->limit(50)->pluck('booker'),
            // The bill as it stands, for the till to start from.
            'editingLines' => $editing?->lines->map(fn ($l) => [
                'id' => $l->company_product_id,
                'price_key' => $priceKeys[$l->id] ?? null,
                'qty' => (int) $l->quantity,
                'loose' => (int) $l->loose_quantity,
                'price' => (float) $l->unit_price->toDecimal(),
                // What it went out of, which it keeps where it still can.
                'was' => (object) ($taken[$l->company_product_id] ?? []),
            ])->values() ?? collect(),
            'customers' => $customers,
            // Ways of paying other than cash that this business has switched on.
            'methods' => BusinessPaymentMethod::forBusiness($business)->active()->with('method')->get(),
            'saved' => $this->justSaved($business, $balances),
            // Rung up earlier and not saved. A correction starts from its bill.
            'unfinished' => $editing ? null : app(UnfinishedBills::class)->of($business, $request->user()),
            'justSold' => (bool) session('saved_bill.id'),
            'format' => $business->receiptFormat(),
            // Shown on the screen before the sale is saved, so the counter and
            // the customer are looking at the same bill number.
            'billReference' => PosBill::referenceFor($business->today(), PosBill::nextDailyNo($business, $business->today())),
            'business' => $business,
            'products' => $products,
            'today' => $business->today(),
            // A bill being corrected belongs to its own day, which is open
            // or it would not have loaded.
            'dayClosed' => $editing ? false : $business->isDayClosed($business->today()),
            'expiryMonths' => $business->expiryAlertMonths(),
            'recent' => PosBill::forBusiness($business)
                ->with('creator')
                ->latest('id')
                ->limit(10)
                ->get(),
            // Today's bills, newest first — the list behind the header figure,
            // and what the counter reaches for when a customer comes back.
            'soldToday' => $soldToday = PosBill::forBusiness($business)
                ->whereDate('business_date', $business->today()->toDateString())
                ->with(['creator', 'returns'])
                ->withCount('lines')
                ->orderByDesc('id')
                ->get(),
            // What those bills came to, and how much of it is in hand.
            'takings' => app(Outstanding::class)->takings($soldToday),
            'statementFor' => $this->statementsFor($request, $business, $soldToday),
            // What is still to come in on each of today's unpaid bills, after
            // anything already brought back or returned — so the history can
            // take the rest in one press.
            'stillOwed' => $this->stillOwed($business, $soldToday),
        ]);
    }

    /** What this customer was last charged, by product: asked when one is chosen on a distributor's till. */
    public function lastSold(Request $request, Business $business, Pharmacy $pharmacy, LastSold $last): JsonResponse
    {
        $this->authorize('sellAtPos', $business);
        abort_if($business->sellsAtMrp(), 404);

        $editing = $request->filled('edit')
            ? PosBill::forBusiness($business)->findOrFail($request->integer('edit'))
            : null;

        return response()->json(['products' => (object) $last->to($business, $pharmacy, $editing)]);
    }

    /**
     * What each of these bills still has owing on it, by bill id.
     *
     * Only bills that went on a customer's account and are not yet settled
     * are in it, each with whose account the money goes to.
     *
     * @return array<int, array{owed: Money, pharmacy_id: int}>
     */
    private function stillOwed(Business $business, $bills): array
    {
        $unpaid = $bills->filter(fn (PosBill $bill) => $bill->pharmacy_id !== null && $bill->credit()->isPositive());

        if ($unpaid->isEmpty()) {
            return [];
        }

        $unpaid->loadMissing('returns');

        $outstanding = app(Outstanding::class);
        $collected = $outstanding->collectedByBill($business);
        $rows = [];

        foreach ($unpaid as $bill) {
            $bill->setAttribute('collected', $collected[$bill->id] ?? Money::zero());
            $owed = $outstanding->onBill($bill);
            // Read only for the sum above; not part of the bill.
            $bill->offsetUnset('collected');

            if ($owed->isPositive()) {
                $rows[$bill->id] = ['owed' => $owed, 'pharmacy_id' => (int) $bill->pharmacy_id];
            }
        }

        return $rows;
    }

    /**
     * Which of today's buyers have a statement to open, by name.
     *
     * A bill carries the customer's name, not their id, so the name is looked
     * up once for the whole list. Empty for anyone who cannot read statements:
     * the history offers only what the statement page will let them see.
     *
     * @return array<string, int>
     */
    private function statementsFor(Request $request, Business $business, $bills): array
    {
        if (! $request->user()->can('configure', $business)) {
            return [];
        }

        $names = $bills->pluck('customer_name')->filter()->unique()->values();

        if ($names->isEmpty()) {
            return [];
        }

        return Pharmacy::forBusiness($business)
            ->whereIn('name', $names)
            ->pluck('id', 'name')
            ->all();
    }

    public function store(StorePosSaleRequest $request, Business $business, RecordPosSale $action, UnfinishedBills $unfinished): RedirectResponse
    {
        try {
            $bill = DB::transaction(function () use ($business, $request, $action, $unfinished) {
                $bill = $action->handle(
                    $business,
                    $request->input('items'),
                    Money::of($request->string('received')->toString() ?: '0'),
                    $request->input('customer_name'),
                    $request->input('note'),
                    $request->user(),
                    discount: Money::of($request->string('discount')->toString() ?: '0'),
                    shownAs: [
                        'net' => $business->offersNetBill() && $request->boolean('net'),
                        'print' => $request->boolean('preview'),
                        'balance' => $request->boolean('balance'),
                    ],
                    via: $request->filled('via')
                        ? BusinessPaymentMethod::forBusiness($business)->active()->find($request->integer('via'))
                        : null,
                    booker: $request->input('booker'),
                );

                // Sold and no longer unsaved: both or neither.
                $unfinished->remove($business, $request->user());

                return $bill;
            });
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        // A customer the till has just opened an account for: the phone
        // number taken with the name goes on it. One already on file is
        // never overwritten from here.
        if ($request->filled('customer_phone') && $bill->pharmacy_id !== null) {
            Pharmacy::forBusiness($business)
                ->whereKey($bill->pharmacy_id)
                ->where(fn ($q) => $q->whereNull('phone')->orWhere('phone', ''))
                ->first()
                ?->update(['phone' => trim((string) $request->input('customer_phone'))]);
        }

        /*
         * Back to the counter, not off to the receipt: the next customer is
         * already waiting. What the operator wanted to see after a sale — the
         * bill to print, the customer's account, or neither — is carried in the
         * flash and shown there without leaving the till.
         */
        return redirect()
            ->route('businesses.pos.index', $business)
            ->with('status', "Bill {$bill->reference()} saved — Rs. {$bill->total->format()}.")
            // A booker's orders are usually entered one after another: the
            // next bill starts with the same name, to be changed or cleared.
            ->with('booker', $bill->booker)
            ->with('saved_bill', [
                'id' => $bill->id,
                'print' => $request->boolean('preview'),
                'balance' => $request->boolean('balance'),
                'net' => $business->offersNetBill() && $request->boolean('net'),
            ]);
    }

    /** The receipt, and the page that prints it. */
    /**
     * What to show about the bill just saved, if anything was asked for.
     *
     * Both switches are off to begin with, and with both off this returns null
     * — a till that stops to show something after every sale is a till that
     * slows the queue down. The flash is read once and gone.
     */
    private function justSaved(Business $business, BalanceService $balances): ?array
    {
        $flash = session('saved_bill');

        if (! is_array($flash) || (! ($flash['print'] ?? false) && ! ($flash['balance'] ?? false))) {
            return null;
        }

        $bill = PosBill::forBusiness($business)
            ->with(['lines', 'creator'])
            ->find($flash['id'] ?? 0);

        if ($bill === null) {
            return null;
        }

        return [
            'bill' => $bill,
            'print' => (bool) $flash['print'],
            // Checked here too: a bill saved a moment before the net bill was
            // withdrawn would otherwise still be shown as one.
            'net' => $business->offersNetBill() && (bool) ($flash['net'] ?? false),
            // For the bill's own print, whether or not the balance was asked for.
            'customer' => $bill->customer_name === null ? null : Pharmacy::forBusiness($business)
                ->where('name', $bill->customer_name)
                ->with('account')
                ->first(),
            'account' => ($flash['balance'] ?? false) ? $this->accountFor($business, $bill, $balances) : null,
        ];
    }

    /**
     * Where this customer's account stands, and how this bill moved it.
     *
     * The ledger only knows about days that have been posted, so a bill rung
     * up against a day still in draft is not in it yet. Saying "owes X" while
     * quietly leaving out today's credit would be the kind of half-true figure
     * this system exists to avoid, so both parts are shown and named.
     */
    private function accountFor(Business $business, PosBill $bill, BalanceService $balances): ?array
    {
        if ($bill->customer_name === null) {
            return null;
        }

        $customer = Pharmacy::forBusiness($business)
            ->where('name', $bill->customer_name)
            ->with('account')
            ->first();

        if ($customer?->account === null) {
            return null;
        }

        $posted = $balances->directBalance($business, $customer->account->code);

        // Bills on days that have not been posted — this one included, when
        // the day is still a draft.
        $unposted = Money::zero();

        foreach (PosBill::forBusiness($business)
            ->where('customer_name', $bill->customer_name)
            ->with('dailyEntry')
            ->get() as $other) {
            if ($other->dailyEntry !== null && ! $other->dailyEntry->status->isEditable()) {
                continue;
            }

            $unposted = $unposted->plus($other->credit());
        }

        $owes = $posted->plus($unposted);

        return [
            'customer' => $customer,
            'posted' => $posted,
            'unposted' => $unposted,
            'owes' => $owes,
            // What the account stood at before this bill was rung up.
            'before' => $owes->minus($bill->credit()),
        ];
    }

    public function receipt(
        Request $request,
        Business $business,
        PosBill $posBill,
        BalanceService $balances,
    ): View {
        $this->authorize('sellAtPos', $business);

        /*
         * The business's own paper unless this print asks for the other one.
         * A borrowed format is not remembered: the setting belongs on the
         * business, not in whichever link someone last followed.
         */
        $format = ReceiptFormat::tryFrom((string) $request->query('format'))
            ?? $business->receiptFormat();

        // The same bill, quoted before the trade discount. A view, not a
        // different sale: the net at its foot is this bill's own total.
        /*
         * The bill it was rung up as, unless this link asks for the other one.
         * A net bill reopened as a plain one is a different document, and the
         * customer is holding the first.
         */
        $net = $business->offersNetBill()
            && ($request->has('net') ? $request->boolean('net') : $posBill->as_net_bill);

        // Who the bill is for: every paper prints their licence number, and a
        // sheet also says what their account stands at.
        $customer = null;
        $owed = null;

        if ($posBill->customer_name !== null) {
            $customer = Pharmacy::forBusiness($business)
                ->where('name', $posBill->customer_name)
                ->with('account')
                ->first();

            if ($customer?->account !== null) {
                $owed = $balances->directBalance($business, $customer->account->code);
            }
        }

        return view('business.pos.receipt', [
            'business' => $business,
            // The product with each line: the receipt names what a loose piece is.
            'bill' => $posBill->load(['lines.product', 'creator']),
            'format' => $format,
            'net' => $net,
            'customer' => $customer,
            'owed' => $owed,
        ]);
    }
}
