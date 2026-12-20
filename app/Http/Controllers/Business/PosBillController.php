<?php

namespace App\Http\Controllers\Business;

use App\Domain\Ledger\BalanceService;
use App\Domain\Market\Outstanding;
use App\Domain\Pos\Actions\EditPosBill;
use App\Domain\Pos\Actions\RecordPosReturn;
use App\Domain\Pos\Actions\SetBillPrintDetails;
use App\Domain\Stock\BillBatches;
use App\Enums\ReceiptFormat;
use App\Exceptions\LedgerException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessPaymentMethod;
use App\Models\Pharmacy;
use App\Models\PosBill;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * What happens to a bill after it is saved: corrections and returns.
 *
 * Authorizes, delegates to an action, redirects. The rules — what can still be
 * edited, how a return is settled — live in the actions.
 */
class PosBillController extends Controller
{
    /** The bill to read: what is on it and its history. Corrections are made at the till. */
    public function edit(Business $business, PosBill $posBill, Outstanding $outstanding, BalanceService $balances): View
    {
        $this->authorize('sellAtPos', $business);

        $posBill->load(['lines', 'creator', 'paymentMethod.method', 'returns.lines', 'returns.creator', 'revisions.editor']);

        $canEdit = request()->user()->can('editPosBills', $business);
        $blocked = match (true) {
            $business->isDayClosed($posBill->business_date) => $posBill->business_date->format('D d M Y').' is closed. Reopen it on its closing page to change this bill.',
            $posBill->returns->isNotEmpty() => 'Items have been returned against this bill, so it cannot be edited.',
            default => null,
        };

        // The customer's other bills, newest first, when the bill has a
        // customer on it: by their account where there is one, by the name
        // typed otherwise. A walk-in bill has no history to show.
        $customerBills = collect();

        if ($posBill->pharmacy_id !== null || filled($posBill->customer_name)) {
            $customerBills = PosBill::forBusiness($business)
                ->when(
                    $posBill->pharmacy_id !== null,
                    fn ($q) => $q->where('pharmacy_id', $posBill->pharmacy_id),
                    fn ($q) => $q->whereNull('pharmacy_id')->where('customer_name', $posBill->customer_name),
                )
                ->with('returns')
                ->withCount('lines')
                ->orderByDesc('business_date')
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->each(fn (PosBill $b) => $b->setAttribute('owing', $outstanding->onBill($b)));
        }

        // The bill is drawn the way it prints: on this business's paper, as
        // the bill it was rung up as. A sheet is addressed to somebody and
        // says what their account stands at; a till slip is not.
        // Shown the way it went out, unless the switch above it asks for
        // another of the three: the A4 invoice, the net bill or the till slip.
        $format = $business->receiptFormat();
        $net = $business->offersNetBill() && $posBill->as_net_bill;

        $show = (string) request()->query('show');

        if ($show === 'net' && $business->offersNetBill()) {
            [$format, $net] = [ReceiptFormat::A4, true];
        } elseif ($asked = ReceiptFormat::tryFrom($show)) {
            [$format, $net] = [$asked, false];
        }

        $customer = null;
        $owed = null;

        if ($posBill->customer_name !== null) {
            $customer = Pharmacy::forBusiness($business)->where('name', $posBill->customer_name)->with('account')->first();

            if ($customer?->account !== null) {
                $owed = $balances->directBalance($business, $customer->account->code);
            }
        }

        return view('business.pos.bill', [
            'business' => $business,
            'bill' => $posBill,
            'format' => $format,
            'net' => $net,
            'customer' => $customer,
            'owed' => $owed,
            'customerBills' => $customerBills,
            'canEdit' => $canEdit,
            'blocked' => $blocked,
            'collected' => $outstanding->collectedOn($posBill),
            'owing' => $outstanding->onBill($posBill),
        ]);
    }

    /**
     * What the invoice prints besides the money: who booked the order and
     * which batch each line went out of. Neither is a figure in the books, so
     * they can be put right on a bill whose day is closed.
     */
    public function printDetails(Request $request, Business $business, PosBill $posBill, SetBillPrintDetails $action): RedirectResponse
    {
        $this->authorize('sellAtPos', $business);

        $data = $request->validate([
            'booker' => ['nullable', 'string', 'max:80'],
            'batches' => ['nullable', 'array', 'max:200'],
            'batches.*' => ['nullable', 'string', 'max:40'],
        ]);

        $action->handle($posBill, $data['booker'] ?? null, $data['batches'] ?? [], $request->user());

        return back()->with('status', 'Invoice details saved.');
    }

    public function update(Request $request, Business $business, PosBill $posBill, EditPosBill $action): RedirectResponse
    {
        $this->authorize('editPosBills', $business);

        $money = ['nullable', 'string', 'regex:/^[\d,]*\.?\d{0,2}$/'];

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'items.*.loose' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'items.*.batch' => ['nullable', 'string', 'max:120'],
            // Which price, where its batches sell at more than one.
            'items.*.price_key' => ['nullable', 'string', 'max:60'],
            'items.*.unit_price' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'discount' => $money,
            'received' => $money,
            'customer_name' => ['nullable', 'string', 'max:120'],
            'via' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:255'],
            'booker' => ['nullable', 'string', 'max:80'],
        ], [
            'items.required' => 'A bill must have at least one item. To cancel a whole sale, record a return for all its items.',
            'reason.required' => 'Enter the reason for changing this bill.',
        ]);

        $clean = fn (?string $v) => Money::of(str_replace([',', ' '], '', (string) $v) ?: '0');

        try {
            $bill = $action->handle(
                $posBill,
                array_values($data['items']),
                $clean($data['discount'] ?? null),
                $clean($data['received'] ?? null),
                $data['customer_name'] ?? null,
                ! empty($data['via'])
                    ? BusinessPaymentMethod::forBusiness($business)->active()->find((int) $data['via'])
                    : null,
                $data['reason'],
                $request->user(),
            );
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        // The booker comes from the till too; it is printed matter, not part
        // of the correction itself.
        if ($request->has('booker')) {
            app(SetBillPrintDetails::class)->handle($bill, $data['booker'] ?? null, [], $request->user());
        }

        // Corrected at the till: back to the till, ready for the next customer.
        if ($request->input('from') === 'pos') {
            return redirect()
                ->route('businesses.pos.index', $business)
                ->with('status', "Bill {$bill->reference()} corrected. The change is recorded in the bill's history.");
        }

        return redirect()
            ->route('businesses.pos.bills.edit', [$business, $bill])
            ->with('status', "Bill {$bill->reference()} corrected. The change is recorded in the history below.");
    }

    public function returnForm(Business $business, PosBill $posBill, Outstanding $outstanding, BillBatches $batches): View
    {
        $this->authorize('returnAtPos', $business);

        $posBill->load(['lines', 'returns.lines', 'pharmacy']);

        $back = $posBill->returns->flatMap->lines->groupBy('pos_bill_line_id')
            ->map(fn ($lines) => $lines->sum(fn ($l) => $l->pieces()));

        [$sold, $returned] = [$batches->soldOn($posBill), $batches->returnedOn($posBill)];

        return view('business.pos.return', [
            'business' => $business,
            'bill' => $posBill,
            'back' => $back,
            // What can still come back into each batch, for lines sold from several.
            'batches' => $posBill->lines->mapWithKeys(fn ($l) => [$l->id => $batches->stillOut($posBill, $l, $sold, $returned)]),
            'owing' => $outstanding->onBill($posBill),
            'dayClosed' => $business->isDayClosed($business->today()),
        ]);
    }

    public function storeReturn(Request $request, Business $business, PosBill $posBill, RecordPosReturn $action): RedirectResponse
    {
        $this->authorize('returnAtPos', $business);

        $data = $request->validate([
            'items' => ['required', 'array'],
            'items.*.line_id' => ['required', 'integer'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'items.*.loose' => ['nullable', 'integer', 'min:0', 'max:100000'],
            // Which batch came back, where the line went out of several.
            'items.*.batch' => ['nullable', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $return = $action->handle($posBill, array_values($data['items']), $data['reason'] ?? null, $request->user());
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        $settled = collect([
            $return->refunded->isPositive() ? 'Rs. '.$return->refunded->format().' to refund in cash' : null,
            $return->onAccount()->isPositive() ? 'Rs. '.$return->onAccount()->format().' deducted from the account' : null,
        ])->filter()->implode(', ');

        return redirect()
            ->route('businesses.pos.bills.edit', [$business, $posBill])
            ->with('status', "Return {$return->reference()} recorded — Rs. {$return->total->format()}: {$settled}. The items have been added back to stock.");
    }
}
