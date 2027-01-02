{{--
    One side of the Close day window: what a run of days earned, then what was
    bought and paid. The day on the left and the month on the right are this
    same list, so they can be read across.

    Needs: $title, $sub, $profit (profitBetween), $total, $buying
    (buyingBetween), $when, $stock (Money, or null to leave out), $order, $rs, $less.
--}}
@php
    $loss = $profit['net_profit']->isNegative();
    $lines = array_filter([
        ['Sales', $rs($profit['sales']), false],
        ['Cost of goods sold', $less($profit['cogs']), false],
        ['Gross profit', $rs($profit['gross_profit']), true],
        ['Expenses', $less($profit['expenses']), false],
        // Stock short on counts and bad debts come off; stock found comes back.
        $profit['written_off']->isZero() ? null
            : [$profit['written_off']->isPositive() ? 'Stock short and debts written off' : 'Stock found on counts', $less($profit['written_off']), false],
    ]);
    $bought = array_filter([
        ['Purchased ' . $when, $rs($buying['purchases']), false],
        ['Paid to suppliers ' . $when, $rs($buying['paid']), false],
        $buying['by_owner']->isZero() ? null : ['Paid by the owner ' . $when, $rs($buying['by_owner']), false],
        $stock === null ? null : ['Total stock available', $rs($stock), true],
    ]);
    $row = fn (bool $strong) => 'flex justify-between gap-3 py-1' . ($strong ? ' border-t border-line font-semibold text-gray-900' : ' text-gray-600');
@endphp
<div class="{{ $order }} px-6 py-4 text-sm">
    <h3 class="text-base font-semibold text-gray-900">{{ $title }}</h3>
    <p class="text-gray-500">{{ $sub }}</p>
    <dl class="mt-2">
        @foreach ($lines as [$label, $value, $strong])
            <div class="{{ $row($strong) }}"><dt>{{ $label }}</dt><dd class="whitespace-nowrap font-mono tabular-nums text-gray-900">{{ $value }}</dd></div>
        @endforeach
        <div class="mt-2 border-t-2 border-gray-900 pt-2">
            <dt class="font-semibold text-gray-900">{{ $total }} {{ $loss ? 'loss' : 'profit' }}</dt>
            <dd class="font-mono text-2xl font-semibold tabular-nums {{ $loss ? 'text-red-700' : 'text-emerald-800' }}">{{ $rs($profit['net_profit']) }}</dd>
        </div>
    </dl>
    @can('viewCosts', $business)
        <h4 class="mt-3 border-t border-line pt-2 font-semibold text-gray-900">{{ $stock === null ? 'Purchases' : 'Purchases and stock' }}</h4>
        <dl>
            @foreach ($bought as [$label, $value, $strong])
                <div class="{{ $row($strong) }}"><dt>{{ $label }}</dt><dd class="whitespace-nowrap font-mono tabular-nums text-gray-900">{{ $value }}</dd></div>
            @endforeach
        </dl>
    @endcan
</div>
