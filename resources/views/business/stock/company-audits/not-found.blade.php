{{--
    Not found yet: the records hold it, its own company's rack was counted,
    and it was not there. It is on another rack or it is missing.

    A product leaves this list by itself when it is counted, on any company's
    audit or from its own page. What no rack turns up, the owner writes off;
    until then its stock is unchanged and it can be sold.
--}}
<x-workspace-layout :business="$business">
    <div class="w-full px-4 py-5 sm:px-6 lg:px-8">
        <x-flash :keys="['audit', 'products', 'reason']" />

        <div class="mb-4 rounded-lg bg-gray-200 px-4 py-2.5 ring-1 ring-gray-300">
            <x-back-link :href="route('businesses.company-audits.index', $business)" label="Company stock audit" />
            <h1 class="text-lg font-semibold text-gray-900">Not found yet</h1>
            <p class="text-sm text-gray-600">
                The computer says you have these, but they were not on their company's rack when it was counted. You can still sell them.
                If you find one on another rack, open that company's audit and press Product found on the rack.
            </p>
        </div>

        @if ($total > 0 && $racksLeft > 0)
            <p class="mb-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-900">
                {{ $racksLeft }} company {{ Str::plural('rack', $racksLeft) }} still to be counted this month. These goods may be on {{ $racksLeft === 1 ? 'it' : 'one of them' }}, so count those first, before removing anything.
            </p>
        @endif

        <x-filter-bar submit="Search" :active="$search !== '' || $company" clear="{{ route('businesses.company-audits.not-found', $business) }}" class="mb-3">
            <x-slot name="count">{{ $rows->count() }} of {{ $total }} {{ Str::plural('product', $total) }} · {{ $value->format() }} at cost</x-slot>
            <div>
                <x-input-label for="q" value="Product" />
                <x-text-input id="q" name="q" type="search" class="mt-1 block text-sm" :value="$search" placeholder="Name or code" />
            </div>
            <div>
                <x-input-label for="company" value="Company" />
                <select id="company" name="company" class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                    <option value="">All companies</option>
                    @foreach ($companies as $c)
                        <option value="{{ $c->id }}" @selected($c->id === $company)>{{ $c->name }}</option>
                    @endforeach
                </select>
            </div>
        </x-filter-bar>

        <form method="POST" action="{{ route('businesses.company-audits.write-off', $business) }}"
              x-data="{ picked: [], all: @js($rows->where('delivered_since', false)->map(fn ($r) => (string) $r['product']->id)->values()), sure: false }"
              x-on:keydown.enter="$event.target.matches('input') && $event.preventDefault()">
            @csrf
            <x-panel>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                @if ($canDecide)
                                    <th class="w-10 px-4 py-2 text-left sm:pl-6">
                                        <input type="checkbox" aria-label="Tick every product shown" :checked="all.length > 0 && picked.length === all.length" :disabled="all.length === 0"
                                               x-on:change="picked = $event.target.checked ? [...all] : []; sure = false"
                                               class="rounded border-gray-300 text-emerald-700 focus:ring-emerald-600">
                                    </th>
                                @endif
                                <th class="px-4 py-2 text-left">Product</th>
                                <th class="px-4 py-2 text-left">Company</th>
                                <th class="whitespace-nowrap px-4 py-2 text-left">Rack counted</th>
                                <th class="whitespace-nowrap px-4 py-2 text-right">In records</th>
                                <th class="whitespace-nowrap px-4 py-2 text-right sm:pr-6">Value at cost</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($rows as $r)
                                <tr>
                                    @if ($canDecide)
                                        <td class="px-4 py-2.5 sm:pl-6">
                                            <input type="checkbox" name="products[]" value="{{ $r['product']->id }}" x-model="picked" x-on:change="sure = false"
                                                   aria-label="{{ $r['product']->label() }}" @disabled($r['delivered_since'])
                                                   class="rounded border-gray-300 text-emerald-700 focus:ring-emerald-600 disabled:opacity-40">
                                        </td>
                                    @endif
                                    <td class="min-w-[15rem] px-4 py-2.5">
                                        <a href="{{ route('businesses.products.show', [$business, $r['product']]) }}" class="font-medium text-gray-900 hover:text-emerald-800">{{ $r['product']->label() }}</a>
                                        <span class="block text-xs text-gray-500">{{ $r['product']->pack_size }} · <span class="font-mono">{{ $r['product']->code }}</span></span>
                                        @if ($r['delivered_since'])
                                            <span class="block text-xs text-amber-700">Delivered again since. Count it from its own page.</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2.5 text-gray-700">{{ $r['product']->company?->name }}</td>
                                    <td class="whitespace-nowrap px-4 py-2.5">
                                        <a href="{{ route('businesses.company-audits.show', [$business, $r['audit']]) }}" class="text-emerald-700 hover:text-emerald-800">{{ $r['audit']->business_date->format('j M Y') }}</a>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono tabular-nums">{{ $r['held'] }}</td>
                                    <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono tabular-nums sm:pr-6">{{ $r['value']->format() }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ $canDecide ? 6 : 5 }}" class="px-6 py-10 text-center text-gray-500">
                                    {{ $total > 0 ? 'No product matches.' : 'Nothing is missing. Every product was found on the racks counted so far.' }}
                                </td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-panel>

            @if ($canDecide && $rows->isNotEmpty())
                <div class="mt-4 rounded-md border border-gray-300 bg-gray-50 px-4 py-3">
                    <p class="text-sm text-gray-800">
                        <span class="font-semibold">Looked everywhere and still cannot find them?</span>
                        Tick the missing products and remove them. Their stock becomes 0, and what you paid for them is counted as a loss today.
                    </p>
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <input type="text" name="reason" maxlength="255" value="{{ old('reason') }}" placeholder="What happened? (optional), e.g. lost, broken, stolen" aria-label="What happened"
                               class="min-w-[14rem] flex-1 rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                        <button type="button" x-show="! sure" :disabled="picked.length === 0" x-on:click="sure = true"
                                class="rounded-md border border-red-300 bg-white px-3 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-40"
                                x-text="picked.length ? `Remove ${picked.length} missing ${picked.length === 1 ? 'product' : 'products'} from stock` : 'Remove missing products from stock'"></button>
                        <span x-show="sure" x-cloak class="inline-flex items-center gap-2">
                            <button class="rounded-md bg-red-700 px-3 py-2 text-sm font-semibold text-white hover:bg-red-800"
                                    x-text="`Yes, ${picked.length === 1 ? 'it is' : 'they are'} lost. Remove from stock`"></button>
                            <button type="button" x-on:click="sure = false" class="text-sm text-gray-500 hover:text-gray-800">Cancel</button>
                        </span>
                    </div>
                </div>
            @endif
        </form>
    </div>
</x-workspace-layout>
