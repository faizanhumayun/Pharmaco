{{--
    The A4 bill: a document, not a wider till slip.

    A pharmacy files this, matches it against its own purchases and pays
    against it, so it carries what a document needs and a slip does not: both
    drug licences, who it is addressed to, the batch and form of every item,
    what the account stood at before this bill and after it, the warranty the
    Drugs Act asks for, and somewhere to sign.

    The same sheet prints the net bill ($asNet), a distributor's picture of
    the same sale: each item at its MRP less the trade discount (15%), with
    its code run together with the trade price it was sold at. Those amounts
    are for the eye only. What the customer owes, what the books record and
    every total below the table is the bill itself, at trade price: shown
    beside the item count as the amount receivable.
--}}
{{-- Everything set up in one block. A run of inline php directives followed
     by a block of them is mis-parsed. --}}
@php
    $rs = fn ($m) => $m->format();
    $customer = $customer ?? null;
    $owed = $owed ?? null;
    $asNet = $asNet ?? false;
    $percent = \App\Enums\ReceiptFormat::TRADE_DISCOUNT_PERCENT;

    $bill->loadMissing(['lines.product', 'creator', 'paymentMethod.method', 'returns']);

    // The optional columns this business prints (Settings, Bills & printing).
    // The net bill keeps its own fixed set apart from batch, expiry and form.
    $shows = fn (string $column) => $business->invoiceShows($column);
    // Batch and expiry share one column, the expiry under the number. Either
    // can be left off; with both off there is no column.
    $batchCol = $shows('batch') || $shows('expiry');
    // A line that came out of several batches prints a row for each, with its
    // own quantity and amount.
    $batches = $batchCol ? app(\App\Domain\Stock\BillBatches::class)->printed($bill) : [];

    /*
     * Net, for the eye: the product's MRP, less the trade discount, per line.
     * A product with no MRP on file is quoted at the rate that less the
     * discount comes to its trade price. None of it is what is charged.
     */
    $rows = $bill->lines->flatMap(function ($line) use ($percent, $batches) {
        $mrp = $line->product?->mrp ?? $line->unit_price->beforeDiscount($percent);
        $gross = $mrp->times($line->quantity)
            ->plus(\App\Models\PosBillLine::piece($mrp, max(1, (int) $line->units_per_pack))->times($line->loose_quantity));
        $off = $gross->percent($percent);

        $parts = $batches[$line->id] ?? [];
        $row = ['line' => $line, 'first' => true, 'batch' => $parts[0] ?? null, 'qty' => $line->quantityLabel(),
            'rate' => $mrp, 'gross' => $gross, 'off' => $off, 'amount' => $gross->minus($off)];

        if (count($parts) < 2) {
            return [$row];
        }

        // Batch by batch; the last takes what rounding leaves, so the rows
        // come to the line.
        $size = max(1, (int) $line->units_per_pack);
        [$grossLeft, $offLeft, $split] = [$gross, $off, []];

        foreach ($parts as $n => $part) {
            $last = $n === array_key_last($parts);
            $g = $last ? $grossLeft : $mrp->times(intdiv($part['pieces'], $size))
                ->plus(\App\Models\PosBillLine::piece($mrp, $size)->times($part['pieces'] % $size));
            $o = $last ? $offLeft : $g->percent($percent);
            [$grossLeft, $offLeft] = [$grossLeft->minus($g), $offLeft->minus($o)];
            $split[] = ['first' => $n === 0, 'batch' => $part, 'qty' => $part['quantity'], 'gross' => $g, 'off' => $o, 'amount' => $g->minus($o)] + $row;
        }

        return $split;
    });

    $subTotal = $bill->total->plus($bill->discount);
    $pending = app(\App\Domain\Market\Outstanding::class)->onBill($bill);
    $paidBy = $bill->received->isPositive() ? ($bill->paymentMethod?->label() ?? 'Cash') : null;
    $address = $customer?->address ?: $customer?->area;
    $units = $bill->lines->sum('quantity');

    // Columns between Qty and Total on the plain invoice, for the
    // "Sub total" cell under them.
    // MRP beside the trade price is a distributor's column: a pharmacy's
    // price is the MRP already.
    $showsMrp = ! $business->sellsAtMrp() && $shows('mrp');
    $priceCols = count(array_filter(['tp_rate', 'disc_rs', 'disc_pct', 'rate'], $shows)) + ($showsMrp ? 1 : 0);

    // A price written the way a code is: five figures wide, zeros in front.
    $padded = function ($money) {
        [$rupees, $paisa] = explode('.', $money->toDecimal());

        return str_pad($rupees, 5, '0', STR_PAD_LEFT).($paisa === '00' ? '' : '.'.$paisa);
    };
@endphp

<div class="slip mx-auto w-full max-w-[210mm] bg-white p-8 text-[13px] leading-snug text-gray-900 shadow-sm ring-1 ring-slate-200 print:m-0 print:max-w-none print:p-0 print:shadow-none print:ring-0">

    {{-- Who is selling, under what licence. --}}
    <div class="flex items-start justify-between gap-6 border-b-2 border-gray-900 pb-3">
        <div class="min-w-0">
            <h1 class="text-2xl font-bold tracking-tight">{{ $business->name }}</h1>
            @if ($business->address)
                <p class="text-gray-600">{{ $business->address }}</p>
            @endif
            @if ($business->phone || $business->email)
                <p class="text-gray-600">
                    @if ($business->phone) Ph {{ $business->phone }} @endif
                    @if ($business->phone && $business->email) · @endif
                    @if ($business->email) {{ $business->email }} @endif
                </p>
            @endif
            @if ($business->ntn || $business->drug_licence_no)
                <p class="font-mono text-xs">
                    @if ($business->ntn) NTN {{ $business->ntn }} @endif
                    @if ($business->ntn && $business->drug_licence_no) · @endif
                    @if ($business->drug_licence_no)
                        Drug licence {{ $business->drug_licence_no }}
                        @if ($business->drug_licence_expires_on)
                            <span class="text-gray-600">(valid to {{ $business->drug_licence_expires_on->format('d/m/Y') }})</span>
                        @endif
                    @endif
                </p>
            @endif
        </div>

        <div class="shrink-0 text-right">
            <p class="font-mono text-xs font-semibold uppercase tracking-wider text-gray-600">{{ $asNet ? 'Net bill' : 'Sales invoice' }}</p>
            <p class="font-mono text-xl font-bold tabular-nums">{{ $bill->reference() }}</p>
            <p class="text-gray-600">{{ $bill->business_date->format('d M Y') }} · {{ $bill->created_at->timezone($business->timezone)->format('g:i A') }}</p>
            <p class="mt-0.5">
                <span class="inline-block rounded border border-gray-900 px-1.5 text-xs font-semibold uppercase">{{ $bill->credit()->isPositive() ? 'Credit' : ($paidBy ?? 'Cash') }}</span>
            </p>
        </div>
    </div>

    {{-- Who it is addressed to. --}}
    <div class="mt-3 flex items-start justify-between gap-6">
        <div class="min-w-0">
            <p class="font-mono text-[11px] uppercase tracking-wider text-gray-600">Bill to</p>
            <p class="text-base font-semibold">{{ $bill->customer_name ?? 'Walk-in customer' }}</p>
            @if ($address)
                <p class="text-gray-600">{{ $address }}</p>
            @endif
            @if ($customer?->drug_licence_no || $customer?->phone)
                <p class="font-mono text-xs">
                    @if ($customer?->drug_licence_no) Licence {{ $customer->drug_licence_no }} @endif
                    @if ($customer?->drug_licence_no && $customer?->phone) · @endif
                    @if ($customer?->phone) Ph {{ $customer->phone }} @endif
                </p>
            @endif
        </div>
        <dl class="grid shrink-0 grid-cols-[auto_auto] gap-x-3 gap-y-0.5">
            @if ($bill->booker)
                <dt class="text-gray-600">Booker</dt><dd class="font-semibold">{{ $bill->booker }}</dd>
            @endif
            <dt class="text-gray-600">Prepared by</dt><dd>{{ $bill->creator->name }}</dd>
            @if ($customer?->account)
                <dt class="text-gray-600">Account</dt><dd class="font-mono text-xs leading-5">{{ $customer->account->code }}</dd>
            @endif
        </dl>
    </div>

    {{-- The items. Whole packs and pieces out of a pack print as rows of their
         own on the plain invoice, each at its own rate, so quantity times rate
         is the amount beside it. --}}
    <table class="mt-3 w-full border-collapse text-xs">
        <thead>
            <tr class="border-y border-gray-900 bg-gray-50 text-left align-bottom">
                <th class="w-7 px-1 py-1.5 text-center font-semibold">S#</th>
                @if ($asNet) <th class="w-36 px-1 py-1.5 font-semibold">Code</th> @endif
                @if ($batchCol)
                    <th class="w-24 px-1 py-1.5 font-semibold">
                        @if ($shows('batch')) Batch no. @endif
                        @if ($shows('expiry')) <span class="block">Expiry</span> @endif
                    </th>
                @endif
                <th class="px-1 py-1.5 font-semibold">Description</th>
                @if ($shows('form')) <th class="w-16 px-1 py-1.5 font-semibold">Form</th> @endif
                @if ($asNet)
                    <th class="w-12 px-1 py-1.5 text-center font-semibold">Qty</th>
                    <th class="w-16 px-1 py-1.5 text-right font-semibold">MRP</th>
                    <th class="w-20 px-1 py-1.5 text-right font-semibold">Less {{ $percent }}%</th>
                @else
                    @if ($shows('scheme')) <th class="w-10 px-1 py-1.5 text-center font-semibold">Schm</th> @endif
                    <th class="w-12 px-1 py-1.5 text-center font-semibold">Qty</th>
                    @if ($showsMrp) <th class="w-16 px-1 py-1.5 text-right font-semibold">MRP</th> @endif
                    @if ($shows('tp_rate')) <th class="w-16 px-1 py-1.5 text-right font-semibold">{{ $business->sellsAtMrp() ? 'MRP' : 'T.P rate' }}</th> @endif
                    @if ($shows('disc_rs')) <th class="w-12 px-1 py-1.5 text-right font-semibold">Disc Rs</th> @endif
                    @if ($shows('disc_pct')) <th class="w-12 px-1 py-1.5 text-right font-semibold">Disc %</th> @endif
                    @if ($shows('rate')) <th class="w-16 px-1 py-1.5 text-right font-semibold">Rate</th> @endif
                @endif
                <th class="w-20 px-1 py-1.5 text-right font-semibold">{{ $asNet ? 'Amount' : 'Total' }}</th>
            </tr>
        </thead>
        <tbody>
            @if ($asNet)
                @php($serial = 0)
                @foreach ($rows as ['line' => $line, 'first' => $first, 'batch' => $part, 'qty' => $qty, 'rate' => $rate, 'off' => $off, 'amount' => $amount])
                    <tr class="border-b border-gray-200 align-top">
                        <td class="px-1 py-1 text-center tabular-nums text-gray-600">{{ $first ? ++$serial : '' }}</td>
                        {{-- The product's code run together with the trade price
                             it was sold at, five figures wide: 8512402291389 at
                             80.00 reads 851240229138900080. --}}
                        <td class="whitespace-nowrap px-1 py-1 font-mono text-[11px]">{{ ($line->product?->code ?? '') . $padded($line->unit_price) }}</td>
                        @if ($batchCol)
                            <td class="px-1 py-1 text-[11px]">
                                @include('business.pos.slips.batches', ['part' => $part])
                            </td>
                        @endif
                        <td class="px-1 py-1 font-medium">{{ $line->name }} @if ($business->bill_show_generic && filled($line->product?->generic_name)) <span class="block text-[11px] font-normal italic text-gray-600">{{ $line->product->genericLabel() }}</span> @endif</td>
                        @if ($shows('form')) <td class="px-1 py-1 text-gray-600">{{ $line->product?->dosage_form ?? '' }}</td> @endif
                        <td class="px-1 py-1 text-center tabular-nums">{{ $qty }}</td>
                        <td class="px-1 py-1 text-right tabular-nums">{{ $rs($rate) }}</td>
                        <td class="px-1 py-1 text-right tabular-nums text-gray-600">− {{ $rs($off) }}</td>
                        <td class="px-1 py-1 text-right font-medium tabular-nums">{{ $rs($amount) }}</td>
                    </tr>
                @endforeach
            @else
                @foreach ($bill->lines as $line)
                    @php($parts = $batches[$line->id] ?? [])
                    @foreach ($line->printedRows($parts) as $row)
                        {{-- A new batch is a row of its own, named again: the
                             customer checks each carton against its row. --}}
                        @php($part = $row['batch'] ?? $parts[0] ?? null)
                        @php($named = $row['first'] || ($row['batch'] ?? null) !== $before)
                        @php($before = $row['batch'] ?? null)
                        <tr @class(['align-top', 'border-b border-gray-200' => $loop->last])>
                            <td class="px-1 py-1 text-center tabular-nums text-gray-600">{{ $row['first'] ? $loop->parent->iteration : '' }}</td>
                            @if ($batchCol)
                                <td class="px-1 py-1 text-[11px]">
                                    @if ($named)
                                        @include('business.pos.slips.batches', ['part' => $part])
                                    @endif
                                </td>
                            @endif
                            <td class="px-1 py-1">
                                @if ($named) <span class="font-medium">{{ $line->name }}</span> @if ($business->bill_show_generic && filled($line->product?->generic_name)) <span class="block text-[11px] font-normal italic text-gray-600">{{ $line->product->genericLabel() }}</span> @endif @endif
                                @if ($row['unit'])
                                    <span class="block text-[11px] text-gray-500">{{ $row['unit'] }}</span>
                                @endif
                            </td>
                            @if ($shows('form')) <td class="px-1 py-1 text-gray-600">{{ $named ? ($line->product?->dosage_form ?? '') : '' }}</td> @endif
                            @if ($shows('scheme')) <td class="px-1 py-1 text-center tabular-nums">0</td> @endif
                            <td class="whitespace-nowrap px-1 py-1 text-center tabular-nums">{{ $row['qty'] }}</td>
                            @if ($showsMrp)
                                {{-- A row of pieces is quoted at the MRP of one piece. --}}
                                @php($m = $line->product?->mrp)
                                <td class="px-1 py-1 text-right tabular-nums text-gray-600">{{ $m ? $rs($row['unit'] ? \App\Models\PosBillLine::piece($m, max(1, (int) $line->units_per_pack)) : $m) : '—' }}</td>
                            @endif
                            @if ($shows('tp_rate')) <td class="px-1 py-1 text-right tabular-nums">{{ $rs($row['rate']) }}</td> @endif
                            @if ($shows('disc_rs')) <td class="px-1 py-1 text-right tabular-nums text-gray-600">0</td> @endif
                            @if ($shows('disc_pct')) <td class="px-1 py-1 text-right tabular-nums text-gray-600">0</td> @endif
                            @if ($shows('rate')) <td class="px-1 py-1 text-right tabular-nums">{{ $rs($row['rate']) }}</td> @endif
                            <td class="px-1 py-1 text-right font-medium tabular-nums">{{ $rs($row['amount']) }}</td>
                        </tr>
                    @endforeach
                @endforeach
            @endif
        </tbody>
        <tfoot>
            @if ($asNet)
                {{-- The line the customer settles against: how many items, and
                     beside them the one figure that actually changes hands —
                     the bill at trade price. The MRP amount sits apart, under
                     the column it adds up. --}}
                <tr class="border-b border-gray-900 font-semibold">
                    <td class="px-1 py-1.5"></td>
                    <td class="px-1 py-1.5" colspan="{{ 2 + ($batchCol ? 1 : 0) + ($shows('form') ? 1 : 0) }}">
                        Total items {{ $bill->lines->count() }}
                        <span class="font-normal text-gray-600">·</span>
                        Receivable <span class="text-sm font-bold tabular-nums">Rs. {{ $rs($bill->total) }}</span>
                    </td>
                    <td class="px-1 py-1.5 text-center tabular-nums">{{ $units }}</td>
                    <td class="px-1 py-1.5 text-right" colspan="2">Total amount</td>
                    <td class="px-1 py-1.5 text-right tabular-nums">{{ $rs(\App\Support\Money::sum($rows->pluck('amount'))) }}</td>
                </tr>
                <tr>
                    <td class="px-1 pb-1.5 pt-1 text-[11px] text-gray-600" colspan="{{ 7 + ($batchCol ? 1 : 0) + ($shows('form') ? 1 : 0) }}">
                        Amounts are at MRP less {{ $percent }}% and are shown for reference. The receivable beside the item
                        count is the amount of this bill.
                    </td>
                </tr>
            @else
            <tr class="border-b border-gray-900 font-semibold">
                <td class="px-1 py-1.5"></td>
                <td class="px-1 py-1.5" colspan="{{ 1 + ($batchCol ? 1 : 0) + ($shows('form') ? 1 : 0) }}">{{ $bill->lines->count() }} {{ Str::plural('item', $bill->lines->count()) }}</td>
                    @if ($shows('scheme')) <td class="px-1 py-1.5 text-center tabular-nums">0</td> @endif
                    <td class="px-1 py-1.5 text-center tabular-nums">{{ $units }}</td>
                    @if ($priceCols > 0) <td class="px-1 py-1.5 text-right" colspan="{{ $priceCols }}">Sub total</td> @endif
                <td class="px-1 py-1.5 text-right tabular-nums">{{ $rs($subTotal) }}</td>
            </tr>
            @endif
        </tfoot>
    </table>

    <div class="mt-4 flex items-start justify-between gap-6">
        <div class="min-w-0 max-w-sm space-y-2">
            <div>
                <p class="font-mono text-[11px] uppercase tracking-wider text-gray-600">Amount in words</p>
                <p class="font-semibold">{{ \App\Support\AmountInWords::rupees($bill->total) }}</p>
            </div>
            {{-- The business's own words from Settings, the same foot as the
                 till slip, or the usual line. --}}
            <div class="slip-words text-xs text-gray-600 [&_ol]:list-decimal [&_ol]:pl-4 [&_ul]:list-disc [&_ul]:pl-4">{!! $business->receiptFooter('Please quote the invoice number when paying.') !!}</div>
        </div>

        {{-- The money, top to bottom the way it is worked out. --}}
        <dl class="grid w-72 shrink-0 grid-cols-[1fr_auto] gap-y-0.5">
            <dt class="text-gray-600">{{ $asNet ? 'Bill at trade price' : 'Sub total' }}</dt>
            <dd class="text-right tabular-nums">{{ $rs($subTotal) }}</dd>
            @unless ($bill->discount->isZero())
                <dt class="text-gray-600">Extra disc.</dt>
                <dd class="text-right tabular-nums">− {{ $rs($bill->discount) }}</dd>
            @endunless
            <dt class="mt-1 border-t-2 border-gray-900 pt-1 text-base font-bold">Invoice total</dt>
            <dd class="mt-1 border-t-2 border-gray-900 pt-1 text-right text-base font-bold tabular-nums">{{ $rs($bill->total) }}</dd>
            <dt class="text-gray-600">Received{{ $paidBy ? ' · ' . $paidBy : '' }}</dt>
            <dd class="text-right tabular-nums">{{ $rs($bill->received) }}</dd>
            @unless ($bill->change()->isZero())
                <dt class="text-gray-600">Change given</dt>
                <dd class="text-right tabular-nums">{{ $rs($bill->change()) }}</dd>
            @endunless
            @unless ($bill->returned()->isZero())
                <dt class="text-gray-600">Returned since</dt>
                <dd class="text-right tabular-nums">− {{ $rs($bill->returned()) }}</dd>
            @endunless
            @if ($bill->customer_name !== null)
                <dt class="text-gray-600">Balance on this bill</dt>
                <dd class="text-right tabular-nums">{{ $rs($pending) }}</dd>
            @endif
            @if ($owed !== null)
                {{-- What the account stood at without this bill, and with it:
                     the figure the pharmacy is actually asked to settle. --}}
                <dt class="text-gray-600">Previous balance</dt>
                <dd class="text-right tabular-nums">{{ $rs($owed->minus($pending)) }}</dd>
                <dt class="mt-1 border-y border-gray-900 py-1 text-base font-bold">Grand total</dt>
                <dd class="mt-1 border-y border-gray-900 py-1 text-right text-base font-bold tabular-nums">{{ $rs($owed) }}</dd>
            @endif
        </dl>
    </div>

    {{-- The warranty, in the business's own words from Settings. --}}
    @if (filled($business->invoice_warranty))
        <div class="mt-5 border-t border-gray-300 pt-2">
            <p class="font-mono text-[11px] uppercase tracking-wider text-gray-600">Warranty</p>
            <p class="text-xs leading-relaxed">{!! nl2br(e($business->invoice_warranty)) !!}</p>
        </div>
    @endif

    <div class="mt-12 flex items-end justify-end text-xs text-gray-600">
        <div class="w-56 border-t border-gray-500 pt-1 text-center">Sign / stamp — for {{ $business->name }}</div>
    </div>
</div>
