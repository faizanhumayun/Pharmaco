{{--
    Month end: what the owner can take out and still leave the business level.
    The walk from the month's net profit to the money that can be taken, then
    what has to stay in the business, then the three balances that say whether
    the month ended level. Figures from App\Domain\Reporting\MonthEndDraw.

    Needs: $business, $draw.
--}}
@php
    $rs = fn ($m) => ($m->isNegative() ? '−' : '') . $m->absolute()->format();
    $month = $draw['from']->format('F Y');
    $through = $draw['to']->isSameDay($draw['to']->copy()->endOfMonth()) ? 'end of ' . $draw['to']->format('F') : $draw['to']->format('d M');

    // The walk: [words, amount, sign, explanation]. Lines that are nought are left out.
    $walk = array_values(array_filter([
        ['Net profit this month', $draw['netProfit'], '', 'Sales, less what the goods cost, less expenses'],
        $draw['inStock']->isZero() ? null : ['Profit put into more stock', $draw['inStock'], '−', 'Stock went up: this profit is on the shelves, not in hand'],
        $draw['notCollected']->isZero() ? null : ['Profit still with the market', $draw['notCollected'], '−', 'Market credit went up: sold, but not collected yet'],
        $draw['paidOld']->isZero() ? null : ['Profit used to pay old company bills', $draw['paidOld'], '−', 'Companies are owed less than at the start of the month'],
        ['Profit that came in as money', $draw['profitAsMoney'], '=', null],
        // Put the month back level before taking anything.
        $draw['restock']->isZero() ? null : ['Restock (suggested)', $draw['restock'], '−', 'Stock went down by this much: buy it back so the shelves are as full as when the month began'],
        $draw['payCompanies']->isZero() ? null : ['Pay companies (suggested)', $draw['payCompanies'], '−', 'Companies are owed this much more than at the start: pay it so the month ends level'],
        $draw['taken']->isZero() ? null : ['Already taken out this month', $draw['taken'], '−', 'Owner withdrawals recorded in ' . $draw['from']->format('F')],
    ]));

    $keep = array_values(array_filter([
        $draw['collectedOld']->isZero() ? null : ['Old market credit collected', $draw['collectedOld'], 'Money from earlier months came in. It is the business\'s own money coming back, not this month\'s profit, so it stays.'],
    ]));

    // Is the month level? [label, move, up is good]
    $level = [
        ['Stock', $draw['stock'], true],
        ['Market credit', $draw['market'], false],
        ['Companies owed', $draw['companies'], false],
    ];
@endphp

<x-panel title="Month end: what you can take out · {{ $month }}"
         description="How much of the month's profit the owner can take and still leave the business level: stock no lower, market credit and money owed to companies no higher than when the month began.">
    <div class="grid gap-0 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)]">
        {{-- From profit to what can be taken. --}}
        <div class="border-b border-gray-100 lg:border-b-0 lg:border-r">
            <dl class="divide-y divide-gray-100">
                @foreach ($walk as [$label, $amount, $sign, $about])
                    <div @class(['flex items-baseline justify-between gap-4 px-4 py-3 sm:px-6', 'bg-gray-50 font-semibold' => $sign === '='])>
                        <dt>
                            <span class="text-gray-900"><span class="inline-block w-4 text-gray-400">{{ $sign }}</span>{{ $label }}</span>
                            @if ($about)
                                <span class="block pl-4 text-xs font-normal text-gray-500">{{ $about }}</span>
                            @endif
                        </dt>
                        <dd @class(['whitespace-nowrap font-mono tabular-nums', 'text-red-700' => $amount->isNegative(), 'text-gray-900' => ! $amount->isNegative()])>{{ $rs($amount) }}</dd>
                    </div>
                @endforeach

                <div class="flex flex-wrap items-center justify-between gap-4 border-t-2 border-gray-900 px-4 py-4 sm:px-6">
                    <dt>
                        <span class="text-base font-semibold text-gray-900">You can take out</span>
                        <span class="block text-xs text-gray-500">
                            @if ($draw['netProfit']->isNegative() || $draw['netProfit']->isZero())
                                There was no profit this month, so nothing should be taken out.
                            @elseif (! $draw['profitAsMoney']->minus($draw['restock'])->minus($draw['payCompanies'])->minus($draw['taken'])->isPositive())
                                The month's profit is all in stock, with the market, needed to restock and pay companies, or already taken.
                            @elseif ($draw['limitedByMoney'])
                                Held back to the money in hand ({{ $rs($draw['money']) }} cash and bank) after restocking and paying companies.
                            @else
                                After restocking and paying companies, as at the {{ $through }}. The month ends level.
                            @endif
                        </span>
                    </dt>
                    <dd class="flex items-center gap-3">
                        <span @class(['font-mono text-2xl font-semibold tabular-nums', 'text-emerald-800' => $draw['canTake']->isPositive(), 'text-gray-500' => ! $draw['canTake']->isPositive()])>{{ $rs($draw['canTake']) }}</span>
                        @if ($draw['canTake']->isPositive())
                            @can('recordOwnerEquity', $business)
                                <button type="button" x-data x-on:click="$dispatch('open-drawer', 'add-expense')"
                                        class="rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800">
                                    Record withdrawal
                                </button>
                            @endcan
                        @endif
                    </dd>
                </div>
            </dl>
        </div>

        {{-- What stays, and whether the month is level. --}}
        <div>
            <div class="px-4 py-3 sm:px-6">
                <h3 class="text-sm font-semibold text-gray-900">Did the month end level?</h3>
                <p class="text-xs text-gray-500">From the start of {{ $draw['from']->format('d M') }} to the {{ $through }}. Green is good for the business, red is not.</p>
            </div>
            <dl class="divide-y divide-gray-100 border-t border-gray-100">
                @foreach ($level as [$label, $moved, $upIsGood])
                    <div class="flex items-baseline justify-between gap-4 px-4 py-2.5 sm:px-6">
                        <dt class="text-sm text-gray-700">{{ $label }}</dt>
                        <dd @class(['whitespace-nowrap font-mono text-sm font-semibold tabular-nums',
                                'text-gray-500' => $moved->isZero(),
                                'text-emerald-700' => ! $moved->isZero() && $moved->isPositive() === $upIsGood,
                                'text-red-700' => ! $moved->isZero() && $moved->isPositive() !== $upIsGood])>
                            @if ($moved->isZero()) Level @else {{ $moved->isPositive() ? '▲' : '▼' }} {{ $moved->absolute()->format() }} @endif
                        </dd>
                    </div>
                @endforeach
            </dl>

            @if ($keep !== [])
                <div class="border-t border-gray-200 px-4 py-3 sm:px-6">
                    <h3 class="text-sm font-semibold text-gray-900">Keep in the business</h3>
                    <p class="text-xs text-gray-500">Money in hand that is not profit. Not part of what you can take.</p>
                </div>
                <dl class="divide-y divide-gray-100 border-t border-gray-100">
                    @foreach ($keep as [$label, $amount, $about])
                        <div class="flex items-baseline justify-between gap-4 px-4 py-2.5 sm:px-6">
                            <dt>
                                <span class="text-sm text-gray-900">{{ $label }}</span>
                                <span class="block text-xs text-gray-500">{{ $about }}</span>
                            </dt>
                            <dd class="whitespace-nowrap font-mono text-sm tabular-nums text-gray-900">{{ $rs($amount) }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </div>
    </div>
</x-panel>

@can('recordOwnerEquity', $business)
    @if ($draw['canTake']->isPositive())
        <x-add-expense-drawer :business="$business" kind="withdrawal"
                              :amount="$draw['canTake']->toDecimal()" :date="$draw['to']->toDateString()" />
    @endif
@endcan
