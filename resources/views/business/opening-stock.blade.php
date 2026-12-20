{{-- Deliveries entered as purchases that were the business's opening stock.
     The owner says which; their days are written again with the owner's money
     in place of the shop's. The stock itself does not change. --}}
<x-workspace-layout :business="$business">
    <x-slot name="header">
        <h1 class="text-xl font-semibold text-gray-900">Opening stock</h1>
        <p class="mt-1 text-sm text-gray-500">
            Stock you already had when you started here is your investment. It is not paid from the shop's cash and not owed to the company.
        </p>
    </x-slot>

    @php
        $open = $rows->where('blocked', null);
        $chosen = old('move', $open->mapWithKeys(fn ($r) => [$r['line']->order_id => $r['before'] ? 'all' : ''])->all());
        $signed = fn ($m) => ($m->isNegative() ? '−' : '').$m->absolute()->format();
    @endphp

    <div class="w-full px-4 py-6 sm:px-6 lg:px-8"
         x-data="{
            move: @js((object) $chosen),
            bills: @js((object) $open->mapWithKeys(fn ($r) => [$r['line']->order_id => ['paid' => (float) $r['line']->paid->toDecimal(), 'left' => (float) $r['line']->pending()->toDecimal()]])->all()),
            now: @js(array_map(fn ($m) => (float) $m->toDecimal(), $now)),
            sum(of) { return Object.entries(this.move).reduce((n, [id, how]) => n + (how && this.bills[id] ? (of === 'paid' ? this.bills[id].paid : (how === 'all' ? this.bills[id].left : 0)) : 0), 0); },
            get count() { return Object.entries(this.move).filter(([id, how]) => how && this.bills[id]).length; },
            money(n) { n = Math.abs(n) < 0.005 ? 0 : n; return (n < 0 ? '−' : '') + Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
         }">
        <x-flash />

        @error('move')
            <div class="mb-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">{{ $message }}</div>
        @enderror

        <x-panel class="mb-6">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            @foreach (['', 'Cash', 'Owed to companies', 'Owner\'s investment', 'Net position'] as $h)
                                <th class="whitespace-nowrap px-4 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 {{ $loop->first ? 'text-left sm:px-6' : 'text-right' }}">{{ $h }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr>
                            <th class="px-4 py-2 text-left font-medium text-gray-600 sm:px-6">Now</th>
                            @foreach ($now as $figure)
                                <td class="whitespace-nowrap px-4 py-2 text-right font-mono tabular-nums {{ $figure->isNegative() ? 'text-red-700' : 'text-gray-900' }}">{{ $signed($figure) }}</td>
                            @endforeach
                        </tr>
                        <tr class="font-semibold">
                            <th class="px-4 py-2 text-left text-gray-900 sm:px-6">After moving</th>
                            @foreach (['now.cash + sum(\'paid\')', 'now.owed - sum(\'left\')', 'now.investment + sum(\'paid\') + sum(\'left\')', 'now.position + sum(\'paid\') + sum(\'left\')'] as $after)
                                <td class="whitespace-nowrap px-4 py-2 text-right font-mono tabular-nums text-gray-900" x-text="money({{ $after }})"></td>
                            @endforeach
                        </tr>
                    </tbody>
                </table>
            </div>
        </x-panel>

        <form method="POST" action="{{ route('businesses.opening-stock.store', $business) }}">
            @csrf
            <x-panel title="Deliveries entered as purchases"
                     :description="$firstSale ? 'The first sale was on '.$firstSale->timezone($business->timezone)->format('j M Y, g:i A').'. Deliveries from before it are already chosen. Check each one.' : 'Nothing has been sold yet, so all of them are already chosen. Check each one.'">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                @foreach ([['Date', 'left'], ['Company', 'left'], ['Invoice', 'left'], ['Bill', 'right'], ['Paid by the shop', 'right'], ['Not paid', 'right'], ['Move to investment', 'left']] as [$h, $align])
                                    <th class="whitespace-nowrap px-4 py-2 text-{{ $align }} text-xs font-semibold uppercase tracking-wide text-gray-500 {{ $loop->first ? 'sm:px-6' : '' }}">{{ $h }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($rows as $row)
                                @php($line = $row['line'])
                                <tr>
                                    <td class="whitespace-nowrap px-4 py-2 text-gray-600 sm:px-6">
                                        {{ $line->dailyEntry->business_date->format('j M Y') }}
                                        @unless ($row['before']) <span class="block text-xs text-gray-400">after the first sale</span> @endunless
                                    </td>
                                    <td class="px-4 py-2 text-gray-900">{{ $line->company?->name ?? $line->company_name ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-4 py-2">
                                        <a href="{{ route('businesses.orders.show', [$business, $line->order_id]) }}" target="_blank" class="font-mono text-xs text-emerald-700 hover:underline">{{ $line->invoice_no ?: $line->order->reference }}</a>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-2 text-right font-mono tabular-nums text-gray-900">{{ $line->amount->format() }}</td>
                                    <td class="whitespace-nowrap px-4 py-2 text-right font-mono tabular-nums text-gray-600">{{ $line->paid->format() }}</td>
                                    <td class="whitespace-nowrap px-4 py-2 text-right font-mono tabular-nums {{ $line->pending()->isPositive() ? 'text-amber-700' : 'text-gray-400' }}">{{ $line->pending()->format() }}</td>
                                    <td class="px-4 py-2">
                                        @if ($row['blocked'])
                                            <span class="text-xs text-gray-600">{{ $row['blocked'] }}</span>
                                        @else
                                            <select name="move[{{ $line->order_id }}]" x-model="move['{{ $line->order_id }}']" aria-label="What to move of this bill"
                                                    class="block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                                <option value="">Leave as a purchase</option>
                                                <option value="all">Whole bill</option>
                                                @if ($line->paid->isPositive() && $line->pending()->isPositive())
                                                    <option value="paid">Paid part only, the rest is still owed</option>
                                                @endif
                                            </select>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="px-6 py-10 text-center text-gray-500">No deliveries to move.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($open->isNotEmpty())
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 px-4 py-3 sm:px-6">
                        <p class="text-sm text-gray-500">The earlier entries stay on record, marked as corrected. Your stock does not change.</p>
                        <button type="submit" :disabled="count === 0"
                                class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-40"
                                x-text="'Move ' + count + (count === 1 ? ' delivery' : ' deliveries')">Move deliveries</button>
                    </div>
                @endif
            </x-panel>
        </form>
    </div>
</x-workspace-layout>
