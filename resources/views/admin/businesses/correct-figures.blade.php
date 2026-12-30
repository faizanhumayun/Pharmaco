{{--
    Correct figures: the net position as the dashboard shows it, with cash,
    receivables and payables typed as they really are. Stock and the owner's
    investment are shown and cannot be typed; starting fresh sets the investment.

    A total is made of its customers or companies, so it opens into them. Only
    what was changed is sent. Amounts are kept in paisa here, so they add up.
--}}
<?php
    use App\Enums\AccountCode;

    $locked = $business->isReadOnlyCopy();
    $paisa = fn ($m) => (int) str_replace('.', '', $m->toDecimal());
    $groups = [
        'cash' => [AccountCode::Cash, 'Cash', 'Money in the shop\'s drawer', null],
        'receivables' => [AccountCode::MarketReceivables, 'Receivables', 'Money customers have to give the shop', 'customer'],
        'payables' => [AccountCode::CompanyPayables, 'Payables', 'Money the shop has to give companies', 'company'],
    ];
    $rows = [];
    foreach ($groups as $key => [$code]) {
        foreach ($figures->filter(fn ($f) => $f['of'] === $code) as $account => $f) {
            $loose = in_array((string) $account, [$code->value, $code->value . '-000'], true);
            $rows[] = [
                'code' => (string) $account, 'group' => $key, 'loose' => $loose,
                'name' => $loose ? 'No name given' : $f['name'],
                'was' => $paisa($f['balance']), 'now' => $paisa($f['balance']),
            ];
        }
    }
?>
<x-app-layout>
    <x-slot name="header">
        <x-back-link :href="route('admin.businesses.show', $business)" :label="$business->name" />
        <h1 class="text-xl font-semibold text-gray-900">Correct figures</h1>
        <p class="mt-1 text-sm text-gray-500">Type what the cash, receivables and payables really are. 0 is allowed.</p>
    </x-slot>

    <div class="w-full px-4 py-6 sm:px-6 lg:px-8" x-data="correctFigures">
        <x-flash />

        @if ($locked)
            <p class="mb-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                This shop keeps its books on its own computer, and this is only a copy. Correct the figures in the back office on the shop's computer.
            </p>
        @endif
        @if ($errors->any())
            <div class="mb-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('admin.businesses.correct-figures.store', $business) }}" @submit.prevent="send($el)">
            @csrf
            <template x-for="row in changed" :key="row.code">
                <span>
                    <input type="hidden" :name="`figures[${row.code}]`" :value="plain(row.now)">
                    <input type="hidden" :name="`seen[${row.code}]`" :value="plain(row.was)">
                </span>
            </template>

            <x-panel title="Net position">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                <th class="px-4 py-2 text-left sm:px-6">Figure</th>
                                <th class="w-56 px-4 py-2 text-right">Now</th>
                                <th class="w-72 px-4 py-2 text-right sm:px-6">Should be</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr>
                                <td class="px-4 py-3 sm:px-6"><span class="font-medium text-gray-900">Stock</span><span class="block text-xs text-gray-500">Cannot be changed here</span></td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums text-gray-900">{{ $stock->format() }}</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums text-gray-500 sm:px-6">{{ $stock->format() }}</td>
                            </tr>
                            @foreach ($groups as $key => [$code, $label, $hint, $who])
                                @php($named = $who && collect($rows)->contains(fn ($r) => $r['group'] === $key && ! $r['loose']))
                                <tr>
                                    <td class="px-4 py-3 sm:px-6">
                                        <label for="total-{{ $key }}" class="font-medium text-gray-900">{{ $label }}</label>
                                        <span class="block text-xs text-gray-500">{{ $hint }}</span>
                                        @if ($named)
                                            <button type="button" @click="open.{{ $key }} = ! open.{{ $key }}" class="mt-1 text-xs font-medium text-emerald-700 hover:underline"
                                                    x-text="open.{{ $key }} ? 'Hide the list' : 'Change one {{ $who }} only'"></button>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums" :class="total('{{ $key }}', 'was') < 0 ? 'text-red-700' : 'text-gray-900'" x-text="money(total('{{ $key }}', 'was'))"></td>
                                    <td class="px-4 py-3 text-right sm:px-6">
                                        <input id="total-{{ $key }}" type="text" inputmode="decimal" autocomplete="off" @disabled($locked)
                                               :value="money(total('{{ $key }}', 'now'))" @focus="$el.select()"
                                               @change="setTotal('{{ $key }}', $el.value); $el.value = money(total('{{ $key }}', 'now'))"
                                               :class="total('{{ $key }}', 'now') !== total('{{ $key }}', 'was') ? 'border-emerald-600 bg-emerald-50' : 'border-gray-300'"
                                               class="w-full rounded-md text-right font-mono text-sm tabular-nums shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                        <p x-show="tooLow('{{ $key }}')" x-cloak class="mt-1 text-xs text-red-700">Less than the names below add up to. Lower their amounts in the list.</p>
                                    </td>
                                </tr>
                                @if ($named)
                                    <tr x-show="open.{{ $key }}" x-cloak>
                                        <td colspan="3" class="bg-gray-50 px-4 py-3 sm:px-6">
                                            <input type="search" x-model="find.{{ $key }}" placeholder="Search a {{ $who }}" aria-label="Search a {{ $who }}" @keydown.enter.prevent
                                                   class="mb-2 w-full max-w-sm rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                            <div class="max-h-96 divide-y divide-gray-200 overflow-y-auto rounded-md border border-gray-200 bg-white">
                                                <template x-for="row in listed('{{ $key }}')" :key="row.code">
                                                    <label class="flex items-center gap-4 px-4 py-2">
                                                        <span class="min-w-[9rem] flex-1 text-gray-900" x-text="row.name"></span>
                                                        <span class="w-40 text-right font-mono tabular-nums text-gray-500" x-text="money(row.was)"></span>
                                                        <input type="text" inputmode="decimal" autocomplete="off" @disabled($locked)
                                                               :value="money(row.now)" @focus="$el.select()"
                                                               @change="setRow(row, $el.value); $el.value = money(row.now)"
                                                               :class="row.now !== row.was ? 'border-emerald-600 bg-emerald-50' : 'border-gray-300'"
                                                               class="w-48 rounded-md py-1 text-right font-mono text-sm tabular-nums shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                                    </label>
                                                </template>
                                                <p x-show="listed('{{ $key }}').length === 0" class="px-4 py-3 text-gray-500">No name matches.</p>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                            <tr class="bg-gray-50 font-semibold">
                                <td class="px-4 py-3 text-gray-900 sm:px-6">Net position</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums text-gray-900">{{ $net->format() }}</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums text-gray-900 sm:px-6" x-text="money({{ $paisa($net) }} + difference)"></td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 sm:px-6"><span class="font-medium text-gray-900">Owner's investment</span><span class="block text-xs text-gray-500">Does not change when you correct a figure</span></td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums {{ $investment->isNegative() ? 'text-red-700' : 'text-gray-900' }}">{{ $investment->format() }}</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums text-gray-500 sm:px-6">{{ $investment->format() }}</td>
                            </tr>
                            <tr>
                                <td class="px-4 py-3 sm:px-6"><span class="font-medium text-gray-900">Profit left in the shop</span><span class="block text-xs text-gray-500">Profit, less what the owner took out, with your corrections. Worked out by itself</span></td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums text-gray-900">{{ $net->minus($investment)->format() }}</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums text-gray-500 sm:px-6" x-text="money({{ $paisa($net->minus($investment)) }} + difference)"></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </x-panel>

            @unless ($locked)
                <div class="mt-4 rounded-md border border-gray-300 bg-gray-50 px-4 py-3">
                    <x-input-label for="reason" value="Why are you changing this?" />
                    <div class="mt-1 flex flex-wrap items-center gap-2">
                        <input id="reason" type="text" name="reason" required minlength="5" maxlength="255" value="{{ old('reason') }}" placeholder="e.g. Old stock was entered as a new purchase"
                               class="min-w-[16rem] flex-1 rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                        <button type="submit" :disabled="changed.length === 0 || tooLow('receivables') || tooLow('payables')"
                                class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-40">Save figures</button>
                    </div>
                    <p class="mt-2 text-xs text-gray-600">Sales, bills and profit do not change. The change is kept on record with your name and reason.</p>
                </div>
            @endunless
        </form>

        @unless ($locked)
            <form method="POST" action="{{ route('admin.businesses.start-fresh', $business) }}" class="mt-6">
                @csrf
                <x-panel title="Start fresh from today" description="The owner's investment becomes what the shop has today, and profit left in the shop starts again from 0.">
                    <div class="space-y-3 px-4 py-4 text-sm sm:px-6">
                        <dl class="grid max-w-2xl gap-x-8 gap-y-1 sm:grid-cols-2">
                            <div class="flex justify-between gap-4"><dt class="text-gray-600">Owner's investment now</dt><dd class="font-mono tabular-nums">{{ $investment->format() }}</dd></div>
                            <div class="flex justify-between gap-4 font-semibold"><dt>It will become</dt><dd class="font-mono tabular-nums">{{ $net->format() }}</dd></div>
                        </dl>
                        <p class="text-xs text-gray-600">Stock, cash, receivables, payables, old bills and profit reports do not change.</p>
                        @if ($net->isNegative())
                            <p class="text-red-700">The net position is less than 0. Correct the figures above first.</p>
                        @elseif ($net->equals($investment))
                            <p class="text-gray-600">Nothing to do. The investment is already what the shop has today.</p>
                        @else
                            <div>
                                <x-input-label for="fresh_reason" value="Why are you starting fresh?" />
                                <div class="mt-1 flex flex-wrap items-center gap-2">
                                    <input id="fresh_reason" type="text" name="fresh_reason" required minlength="5" maxlength="255" value="{{ old('fresh_reason') }}" placeholder="e.g. Old figures were wrong. Stock counted and agreed with the owner"
                                           class="min-w-[16rem] flex-1 rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                    <button type="submit" :disabled="changed.length > 0"
                                            class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-40">Start fresh from today</button>
                                </div>
                                <p x-show="changed.length > 0" x-cloak class="mt-1 text-xs text-amber-700">Save the figures you changed above first.</p>
                            </div>
                        @endif
                    </div>
                </x-panel>
            </form>
        @endunless
    </div>

    <script>
        document.addEventListener('alpine:init', () => Alpine.data('correctFigures', () => ({
            rows: @js($rows),
            open: { receivables: false, payables: false },
            find: { receivables: '', payables: '' },
            cleared: {},
            init() {
                // Refused: what was typed comes back, against today's figures.
                const typed = @js((object) old('figures', []));
                this.rows.forEach((r) => { if (r.code in typed) r.now = this.read(typed[r.code]) ?? r.was; });
            },
            of(group) { return this.rows.filter((r) => r.group === group); },
            total(group, when) { return this.of(group).reduce((t, r) => t + r[when], 0); },
            get changed() { return this.rows.filter((r) => r.now !== r.was); },
            get difference() {
                const moved = (g) => this.total(g, 'now') - this.total(g, 'was');
                return moved('cash') + moved('receivables') - moved('payables');
            },
            read(text) {
                const clean = String(text).replace(/[,\s]/g, '');
                return /^-?(\d+\.?\d*|\.\d+)$/.test(clean) ? Math.round(Number(clean) * 100) : null;
            },
            setRow(row, text) { const n = this.read(text); if (n !== null) { row.now = n; this.cleared[row.group] = false; } },
            // 0 clears every name under the total. Any other total keeps the
            // names as they are, and the difference goes under no name.
            setTotal(group, text) {
                const n = this.read(text);
                if (n === null || n === this.total(group, 'now')) return;
                const rows = this.of(group);
                if (n === 0) { rows.forEach((r) => r.now = 0); this.cleared[group] = true; return; }
                if (this.cleared[group]) { rows.forEach((r) => r.now = r.was); this.cleared[group] = false; }
                const loose = rows.find((r) => r.loose);
                if (loose) loose.now += n - this.total(group, 'now');
                if (this.tooLow(group)) this.open[group] = true;
            },
            tooLow(group) { return this.of(group).some((r) => r.loose && r.now !== r.was && r.now < 0 && this.of(group).length > 1); },
            listed(group) {
                const words = this.find[group].toLowerCase().trim();
                return this.of(group).filter((r) => r.name.toLowerCase().includes(words));
            },
            plain(n) { return (n < 0 ? '-' : '') + Math.floor(Math.abs(n) / 100) + '.' + String(Math.abs(n) % 100).padStart(2, '0'); },
            money(n) { const [whole, part] = this.plain(n).split('.'); return whole.replace(/\B(?=(\d{3})+$)/g, ',') + '.' + part; },
            // The boxes sent are drawn from what changed, a moment after it does.
            send(form) { this.$nextTick(() => { if (this.changed.length) form.submit(); }); },
        })));
    </script>
</x-app-layout>
