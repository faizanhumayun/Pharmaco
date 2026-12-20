{{--
    Moving a business in from its old POS: the preview.

    Everything the file would bring across, row by row, before anything is
    written. Each row says whether it is new, already here, or left out and
    why; the totals at the top are for what is new. Importing carries out
    exactly this — it is planned again from the file at that moment.
--}}
@php($t = $plan['totals'])
@php($rs = fn ($v) => $v === null ? '—' : \App\Support\Money::of($v)->format())
@php($badge = [
    'new' => ['New', 'bg-emerald-50 text-emerald-800 ring-emerald-600/20'],
    'exists' => ['Already exists', 'bg-gray-100 text-gray-600 ring-gray-500/20'],
    'skipped' => ['Skipped', 'bg-amber-50 text-amber-800 ring-amber-600/20'],
])
@php($trade = ! $business->sellsAtMrp())
{{-- Where each company sits in the list of choices, for the rows below. --}}
@php($at = array_flip(array_map(fn ($c) => mb_strtolower($c['name']), $choices)))
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-semibold text-gray-900">Preview — {{ $import->original_name }}</h1>
                <p class="mt-1 text-sm text-gray-500">
                    Importing into {{ $business->name }} ({{ $business->business_type->label() }}). Nothing has been imported yet.
                </p>
            </div>
            <form method="POST" action="{{ route('admin.businesses.import.destroy', [$business, $import]) }}">
                @csrf
                @method('DELETE')
                <button class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Discard this upload
                </button>
            </form>
        </div>
    </x-slot>

    <div class="w-full space-y-6 px-4 py-8 sm:px-6 lg:px-8" x-data="oldPosImport(@js($choices), @js(json_decode((string) old('left_out', '[]'), true) ?: []))">
        <x-flash />

        {{-- What is going to be imported, and the choice of how much of it. --}}
        <form method="POST" action="{{ route('admin.businesses.import.commit', [$business, $import]) }}"
              x-on:submit="sending = true">
            @csrf
            <input type="hidden" name="left_out" :value="JSON.stringify(leftOut())" value="[]">
            <x-panel title="Data to import"
                     description="Untick anything you do not want to import. Rows that already exist in the business are not changed or added again.">
                @php($later = $plan['balances_possible'] ? '' : ' Saved until the opening balance is finalized.')
                <div class="grid gap-px bg-gray-100 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
                    @foreach ([
                        ['companies', 'Companies', number_format($t['companies_new']).' new', $t['companies_exist'] ? number_format($t['companies_exist']).' already exist' : 'Each gets its own account', true],
                        ['customers', 'Customers', number_format($t['customers_new']).' new', $t['customers_exist'] ? number_format($t['customers_exist']).' already exist' : 'Each gets its own account', true],
                        ['products', 'Products', number_format($t['products_new']).' new', trim(($t['products_exist'] ? number_format($t['products_exist']).' already exist' : '').($t['products_skipped'] ? ' · '.number_format($t['products_skipped']).' skipped' : ''), ' ·') ?: ($trade ? 'Trade price and MRP' : 'MRP only. A pharmacy has no trade price'), true],
                        ['stock', 'Stock', number_format($t['stock_packs']).' packs'.($t['stock_loose'] ? ' + '.number_format($t['stock_loose']).' loose' : ''), 'At cost, with expiry and batch', true],
                        ['customer_balances', 'Pending from customers', 'Rs. '.$rs($t['owed_by_customers']), number_format($t['customer_balances']).' customers with a balance. Leave unticked to import the names only.'.$later, true],
                        ['company_balances', 'Pending to companies', 'Rs. '.$rs($t['owed_to_companies']), 'Leave unticked to import the names only.'.$later, true],
                    ] as [$key, $title, $figure, $note, $possible])
                        <label @class(['flex items-start gap-3 bg-white px-4 py-4', 'cursor-pointer' => $possible, 'opacity-60' => ! $possible])>
                            <input type="hidden" name="{{ $key }}" value="0">
                            <input type="checkbox" name="{{ $key }}" value="1" @checked($possible && ! str_ends_with($key, '_balances')) @disabled(! $possible)
                                   @if ($key === 'companies') x-model="companies" @endif
                                   @if ($key === 'products') x-model="products" @endif
                                   @if ($key === 'company_balances') x-model="owed" @endif
                                   @if ($key === 'stock') :disabled="! products" @endif
                                   class="mt-1 h-4 w-4 rounded border-gray-300 text-emerald-700 focus:ring-emerald-600">
                            <span class="min-w-0">
                                <span class="block text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $title }}</span>
                                <span class="block text-lg font-semibold tabular-nums text-gray-900"
                                      @if (in_array($key, ['companies', 'products', 'stock', 'company_balances'])) x-text="figure('{{ $key }}')" @endif>{{ $figure }}</span>
                                <span class="block text-xs leading-snug text-gray-500">{{ $note }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>

                {{-- Which companies. Two spellings of one company sit side by side. --}}
                <div x-show="companies || products || owed" class="border-t border-gray-200 px-4 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-sm font-semibold text-gray-900">Choose companies</h3>
                            <p class="text-xs text-gray-500">
                                <span x-text="picked().length + ' of ' + list.length + ' ticked.'">{{ count($choices) }} of {{ count($choices) }} ticked.</span>
                                An unticked company is not imported, and neither are its products, stock or pending balance.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <input type="search" x-model="find" x-on:keydown.enter.prevent placeholder="Find a company" aria-label="Find a company"
                                   class="rounded-md border-gray-300 py-1.5 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                            <button type="button" x-on:click="tickAll(true)"
                                    class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                    x-text="find.trim() ? 'Tick shown' : 'Tick all'">Tick all</button>
                            <button type="button" x-on:click="tickAll(false)"
                                    class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                    x-text="find.trim() ? 'Untick shown' : 'Untick all'">Untick all</button>
                        </div>
                    </div>

                    <div class="mt-3 grid max-h-96 gap-x-6 overflow-auto rounded-md border border-gray-200 p-3 sm:grid-cols-2 xl:grid-cols-3">
                        <template x-for="(c, i) in list" :key="i">
                            <label x-show="matches(c)" class="flex cursor-pointer items-start gap-2 rounded px-2 py-1.5 text-sm hover:bg-gray-50">
                                <input type="checkbox" x-model="ticked[i]"
                                       class="mt-0.5 h-4 w-4 rounded border-gray-300 text-emerald-700 focus:ring-emerald-600">
                                <span class="min-w-0">
                                    <span class="block font-medium" :class="ticked[i] ? 'text-gray-900' : 'text-gray-400 line-through'" x-text="c.name"></span>
                                    <span class="block text-xs text-gray-500"
                                          x-text="count(c.products) + (c.products === 1 ? ' new product' : ' new products') + (c.owed ? ' · Rs. ' + rupees(c.owed) + ' pending' : '') + (c.isNew ? '' : ' · already exists')"></span>
                                </span>
                            </label>
                        </template>
                        <p x-show="! list.some((c) => matches(c))" x-cloak class="px-2 py-1.5 text-sm text-gray-500">No company matches.</p>
                    </div>

                    <p x-show="products && leftOutProducts() > 0" x-cloak
                       class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        <span x-text="count(leftOutProducts())"></span> new products belong to unticked companies and will not be imported.
                    </p>
                    <p x-show="products && ! companies && unfiled() > 0" x-cloak
                       class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        “Companies” is unticked, so no company names are imported.
                        <span x-text="count(unfiled())"></span> new products will be placed under one company,
                        “{{ \App\Domain\Migration\OldPosPlan::NO_SUPPLIER }}”. Products of a company that already exists stay with that company.
                    </p>
                    <p x-show="owed && ! companies" x-cloak
                       class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        Without its name, a new company has no account for its pending balance. Only balances of companies that already exist are placed on their accounts.
                    </p>
                </div>

                <div class="space-y-2 border-t border-gray-200 px-4 py-3 text-sm sm:px-6">
                    <p class="text-gray-600">
                        <strong class="text-gray-900">Balances are not ticked by default, so only the names are imported.</strong>
                        Balances in an old system are often out of date. Tick “Pending from customers” or
                        “Pending to companies” only after checking that total against statements. Each can be
                        imported without the other. If unticked, the balances are not imported: nothing is posted, nothing
                        is saved for later and the opening balance draft is not filled in with them.
                    </p>
                    @if ($plan['balances_possible'])
                        <p class="text-gray-600">
                            If ticked, each balance moves from “Unallocated” to that customer's or company's own
                            account. The pending totals and the net position do not change.
                        </p>
                    @else
                        <p class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-amber-900">
                            This business has no finalized opening balance, so nothing can be posted to its accounts yet.
                            Balances you tick are saved by name, their totals are added to the opening balance draft, and
                            they are imported when the opening balance is finalized.
                        </p>
                    @endif
                    <p class="text-gray-600">
                        Where the old system priced and counted by the tablet, each product is imported as a pack:
                        the pack price, the units per pack, and stock as whole packs plus loose units.
                    </p>
                    <p class="text-gray-600">
                        Stock is imported as a quantity only. Its value (Rs. <span x-text="rupees(total('value'))">{{ $rs($t['stock_value']) }}</span> at cost) must be entered in the opening balance.
                    </p>
                </div>

                <div class="flex flex-wrap items-center justify-end gap-3 border-t border-gray-200 px-4 py-3 sm:px-6">
                    <span class="text-xs text-gray-500">The uploaded file is removed from the server after the import.</span>
                    <button :disabled="sending"
                            class="rounded-md bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-wait disabled:opacity-60">
                        <span x-text="sending ? 'Importing…' : 'Import into {{ $business->name }}'">Import into {{ $business->name }}</span>
                    </button>
                </div>
            </x-panel>
        </form>

        {{-- Row by row. --}}
        <x-panel>
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 sm:px-6">
                <div class="flex gap-1">
                    @foreach (['products' => 'Products · '.number_format(count($plan['products'])), 'companies' => 'Companies · '.number_format(count($plan['companies'])), 'customers' => 'Customers · '.number_format(count($plan['customers']))] as $key => $label)
                        <button type="button" x-on:click="tab = '{{ $key }}'"
                                :class="tab === '{{ $key }}' ? 'bg-gray-900 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'"
                                class="rounded-md px-3 py-1.5 text-sm font-medium">{{ $label }}</button>
                    @endforeach
                </div>
                <div class="flex items-center gap-1 text-sm">
                    <span class="mr-1 text-gray-500">Show</span>
                    @foreach (['all' => 'All', 'new' => 'New', 'exists' => 'Already exists', 'notes' => 'With a note'] as $key => $label)
                        <button type="button" x-on:click="only = '{{ $key }}'"
                                :class="only === '{{ $key }}' ? 'border-emerald-700 text-emerald-800 font-semibold' : 'border-gray-300 text-gray-600 hover:border-gray-400'"
                                class="rounded-md border bg-white px-2.5 py-1 text-xs">{{ $label }}</button>
                    @endforeach
                </div>
            </div>

            {{-- Products --}}
            <div x-show="tab === 'products'" class="max-h-[65vh] overflow-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="sticky top-0 bg-gray-50">
                        <tr>
                            @foreach (array_filter(['Product', 'Barcode', 'Pack', 'Company', 'Purchase', $trade ? 'Trade' : null, 'MRP', 'Stock', 'Expiry · batch', '']) as $h)
                                <th class="whitespace-nowrap px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 {{ in_array($h, ['Purchase', 'Trade', 'MRP', 'Stock']) ? 'text-right' : 'text-left' }} {{ $loop->first ? 'sm:px-6' : '' }}">{{ $h }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($plan['products'] as $p)
                            <tr x-show="only === 'all' || only === '{{ $p['status'] }}' || (only === 'notes' && {{ $p['notes'] ? 'true' : 'false' }})"
                                :class="ticked[{{ $at[mb_strtolower($p['company'])] }}] || 'opacity-40'">
                                <td class="px-3 py-2 sm:px-6">
                                    <span class="font-medium text-gray-900">{{ $p['name'] ?: '—' }}</span>
                                    @if ($p['form']) <span class="text-xs text-gray-500">{{ $p['form'] }}</span> @endif
                                    @foreach ($p['notes'] as $note)
                                        <span class="block text-xs text-amber-700">{{ $note }}</span>
                                    @endforeach
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-gray-600">{{ $p['code'] ?? '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-gray-600">
                                    {{ $p['pack'] ?? '—' }}
                                    @if ($p['units'] > 1) <span class="block text-xs text-gray-400">{{ number_format($p['units']) }} per pack</span> @endif
                                </td>
                                <td class="px-3 py-2 text-gray-600">{{ $p['company'] }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums text-gray-900">{{ $rs($p['cost']) }}</td>
                                @if ($trade)
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums {{ $p['trade'] === null ? 'text-gray-400' : 'text-gray-900' }}">{{ $p['trade'] === null ? 'empty' : $rs($p['trade']) }}</td>
                                @endif
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums text-gray-900">{{ $rs($p['mrp']) }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums {{ $p['qty'] > 0 || $p['loose'] > 0 ? 'text-gray-900' : 'text-gray-400' }}">
                                    {{ number_format($p['qty']) }}
                                    @if ($p['loose'] > 0) <span class="block text-xs text-gray-500">+ {{ number_format($p['loose']) }} loose</span> @endif
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 text-xs text-gray-600">
                                    {{ $p['expires_on'] ? \Illuminate\Support\Carbon::parse($p['expires_on'])->format('M Y') : '—' }}
                                    @if ($p['batch_no']) · <span class="font-mono">{{ $p['batch_no'] }}</span> @endif
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 text-right sm:px-6"><x-badge :classes="$badge[$p['status']][1]">{{ $badge[$p['status']][0] }}</x-badge></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Companies and customers share a shape. --}}
            @foreach (['companies' => 'Pending to company', 'customers' => 'Pending from customer'] as $list => $heading)
                <div x-show="tab === '{{ $list }}'" x-cloak class="max-h-[65vh] overflow-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="sticky top-0 bg-gray-50">
                            <tr>
                                @foreach (['Name', 'Phone', 'Area', $heading, 'Balance', ''] as $h)
                                    <th class="whitespace-nowrap px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 {{ $h === $heading ? 'text-right' : 'text-left' }} {{ $loop->first ? 'sm:px-6' : '' }}">{{ $h }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($plan[$list] as $row)
                                <tr x-show="only === 'all' || only === '{{ $row['status'] }}' || (only === 'notes' && {{ $row['balance_note'] ? 'true' : 'false' }})"
                                    @if ($list === 'companies') :class="ticked[{{ $at[mb_strtolower($row['name'])] }}] || 'opacity-40'" @endif>
                                    <td class="px-3 py-2 font-medium text-gray-900 sm:px-6">{{ $row['name'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-600">{{ $row['phone'] ?? '—' }}</td>
                                    <td class="px-3 py-2 text-gray-600">{{ $row['area'] ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums {{ \App\Support\Money::of($row['balance'])->isZero() ? 'text-gray-400' : 'text-gray-900' }}">{{ $rs($row['balance']) }}</td>
                                    <td class="px-3 py-2 text-xs">
                                        @if ($row['balance_importable'])
                                            <span class="font-medium text-emerald-700">Can be imported</span>
                                        @elseif ($row['balance_note'])
                                            <span class="text-amber-700">{{ $row['balance_note'] }}</span>
                                        @else
                                            <span class="text-gray-400">No pending amount</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right sm:px-6"><x-badge :classes="$badge[$row['status']][1]">{{ $badge[$row['status']][0] }}</x-badge></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        </x-panel>
    </div>

    @push('scripts')
        <script>
            function oldPosImport(list, leftOut) {
                const out = new Set(leftOut);

                return {
                    tab: 'products',
                    only: 'all',
                    companies: true,
                    products: true,
                    owed: false,
                    sending: false,
                    find: '',
                    list,
                    ticked: list.map((c) => ! out.has(c.name)),

                    picked() { return this.list.filter((c, i) => this.ticked[i]); },
                    leftOut() { return this.list.filter((c, i) => ! this.ticked[i]).map((c) => c.name); },
                    leftOutProducts() { return this.list.reduce((t, c, i) => t + (this.ticked[i] ? 0 : c.products), 0); },
                    /* New products whose company is not here and is not being added. */
                    unfiled() { return this.picked().reduce((t, c) => t + (c.isNew ? c.products : 0), 0); },
                    matches(c) { return c.name.toLowerCase().includes(this.find.trim().toLowerCase()); },
                    tickAll(on) { this.list.forEach((c, i) => { if (this.matches(c)) this.ticked[i] = on; }); },

                    total(key) { return this.picked().reduce((t, c) => t + c[key], 0); },
                    count(n) { return n.toLocaleString('en-US'); },
                    /* Money arrives in paisa: whole numbers, so adding is exact. */
                    rupees(paisa) {
                        return Math.floor(paisa / 100).toLocaleString('en-US') + '.' + String(paisa % 100).padStart(2, '0');
                    },
                    figure(key) {
                        if (key === 'companies' && ! this.companies) return 'None';
                        if (key === 'companies') return this.count(this.picked().filter((c) => c.isNew).length) + ' new';
                        if (key === 'products') return this.count(this.total('products')) + ' new';
                        if (key === 'company_balances') return 'Rs. ' + this.rupees(this.total('owed'));

                        const loose = this.total('loose');
                        return this.count(this.total('packs')) + ' packs' + (loose ? ' + ' + this.count(loose) + ' loose' : '');
                    },
                };
            }
        </script>
    @endpush
</x-app-layout>
