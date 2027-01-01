{{--
    One customer's account.

    Three questions in order: what do they owe, what is it made of, and how did
    it get there. The statement at the bottom is the ledger itself — every entry
    on their own account, never a summary of one.
--}}
@php($rs = fn ($m) => $m->format())

<x-workspace-layout :business="$business">
    @push('scripts')
        @include('business.collections.partials.script')
    @endpush

    <x-slot name="header">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <x-back-link :href="route('businesses.pharmacies.index', $business)" :label="'All customers'" />
                <h1 class="text-xl font-semibold text-gray-900">{{ $pharmacy->name }}</h1>
                <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-gray-500">
                    <span class="font-mono text-xs">{{ $pharmacy->account?->code ?? 'No ledger' }}</span>
                    @if ($pharmacy->area) <span>{{ $pharmacy->area }}</span> @endif
                    @if ($pharmacy->phone) <span>{{ $pharmacy->phone }}</span> @endif
                    @if ($pharmacy->contact_person) <span>{{ $pharmacy->contact_person }}</span> @endif
                    <span>{{ $pharmacy->credit_days ? $pharmacy->credit_days . ' days credit' : 'No credit days set' }}</span>
                </p>
                @if ($pharmacy->address || $pharmacy->drug_licence_no)
                    <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-gray-500">
                        @if ($pharmacy->address) <span>{{ $pharmacy->address }}</span> @endif
                        @if ($pharmacy->drug_licence_no) <span>Licence no. <span class="font-mono text-xs text-gray-700">{{ $pharmacy->drug_licence_no }}</span></span> @endif
                    </p>
                @endif
            </div>
            <div class="flex items-center gap-2">
                @can('configure', $business)
                    <button type="button" x-data x-on:click="$dispatch('open-drawer', 'edit-pharmacy')"
                            class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        Edit details
                    </button>
                @endcan
                {{-- Already owed when the business started here. --}}
                @can('recordOwnerEquity', $business)
                    @if ($pharmacy->account)
                        <button type="button" x-data x-on:click="$dispatch('open-modal', 'opening-due')"
                                title="What this customer already owed you when you started here"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                            Add pending amount
                        </button>
                    @endif
                @endcan
                @if ($open->isNotEmpty() || $before->isPositive())
                    <button type="button" @disabled($dayClosed) x-data
                            x-on:click="$dispatch('collect-from', @js($collectable))"
                            class="rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-40">
                        Collect
                    </button>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="w-full px-4 py-8 sm:px-6 lg:px-8" x-data="collections()"
         x-on:collect-from.window="collect($event.detail)">
        <x-flash />

        {{-- Where they stand: what they have bought, what has come back in,
             what is still out — amber while anything is — and how much of
             that is late. --}}
        @php($owes = $balance->isPositive())
        <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <x-stat label="Total sales" :value="'Rs. '.$rs($bought)" :hint="$bills->count().' '.Str::plural('bill', $bills->count())" />
            <x-stat label="Total paid" :value="'Rs. '.$rs($bought->minus($owingOnBills))" hint="Against this customer's bills" />

            <div @class(['rounded-lg border px-4 py-4', 'border-amber-300 bg-amber-50' => $owes, 'border-line bg-white' => ! $owes])>
                <dt @class(['text-xs font-medium uppercase tracking-wide', 'text-amber-800' => $owes, 'text-gray-500' => ! $owes])>Pending amount</dt>
                <dd @class(['mt-1 text-xl font-semibold tabular-nums xl:text-2xl', 'text-amber-700' => $owes, 'text-emerald-800' => $balance->isNegative(), 'text-gray-900' => $balance->isZero()])>Rs. {{ $rs($balance) }}</dd>
                <p @class(['mt-1 text-xs', 'font-medium text-amber-700' => $owes, 'text-gray-500' => ! $owes])>
                    @if ($balance->isNegative())
                        Paid in advance. This is credit for the customer.
                    @elseif ($open->isEmpty())
                        {{ $owes ? 'Old amount, from before these bills' : 'No pending amount' }}
                    @else
                        {{ $open->count() }} unpaid {{ Str::plural('bill', $open->count()) }} · oldest {{ $open->max('age') }} {{ Str::plural('day', $open->max('age')) }}
                        @if ($before->isPositive()) <span class="block">Includes old amount {{ $rs($before) }}</span> @endif
                    @endif
                </p>
            </div>

            <div @class(['rounded-lg border px-4 py-4', 'border-red-200 bg-red-50' => $overdue->isPositive(), 'border-line bg-white' => ! $overdue->isPositive()])>
                <dt @class(['text-xs font-medium uppercase tracking-wide', 'text-red-700' => $overdue->isPositive(), 'text-gray-500' => ! $overdue->isPositive()])>Overdue</dt>
                <dd @class(['mt-1 text-xl font-semibold tabular-nums xl:text-2xl', 'text-red-800' => $overdue->isPositive(), 'text-gray-400' => ! $overdue->isPositive()])>Rs. {{ $rs($overdue) }}</dd>
                <p @class(['mt-1 text-xs', 'text-red-700' => $overdue->isPositive(), 'text-gray-500' => ! $overdue->isPositive()])>
                    Past {{ $pharmacy->credit_days ? $pharmacy->credit_days . ' days' : 'the date of sale' }}
                </p>
            </div>

            <x-stat label="Last payment" :value="$lastPaid ? 'Rs. '.$rs($lastPaid->credit) : '—'"
                    :hint="$lastPaid ? $lastPaid->business_date->format('j M Y') : 'No payment yet'" />
        </div>

        <div class="grid gap-6 xl:grid-cols-5">
            {{-- What the balance is made of. --}}
            <div class="xl:col-span-2">
                <x-panel title="This customer's bills" description="All bills, newest first. Pending amounts are shown in amber.">
                    @if ($ageing->isNotEmpty())
                        <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-gray-100 px-4 py-3 text-sm sm:px-6">
                            @foreach (['This week', '8–30 days', 'Over 30 days'] as $band)
                                @if ($ageing->has($band))
                                    <div>
                                        <p class="text-xs uppercase tracking-wide {{ $band === 'Over 30 days' ? 'text-red-600' : 'text-gray-400' }}">{{ $band }}</p>
                                        <p class="font-mono text-sm font-semibold tabular-nums text-gray-900">{{ $rs($ageing[$band]) }}</p>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    @endif

                    {{-- Ten bills high; the rest scroll inside. --}}
                    <div class="max-h-[25.25rem] overflow-y-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="sticky top-0 bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 sm:px-6">Bill</th>
                                    <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Date</th>
                                    <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">Items</th>
                                    <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">Total</th>
                                    <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-gray-500 sm:px-6">Pending</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                {{-- On no bill here: owed from before. What is collected
                                     against it comes off by itself. --}}
                                @if ($before->isPositive())
                                    <tr class="bg-amber-50/40">
                                        <td colspan="4" class="px-4 py-2 font-medium text-gray-900 sm:px-6">Old pending amount
                                            <span class="block text-xs font-normal text-gray-500">From before these bills</span>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2 text-right font-mono font-semibold tabular-nums text-amber-700 sm:px-6">{{ $rs($before) }}</td>
                                    </tr>
                                @endif
                                @forelse ($bills as $bill)
                                    <tr class="hover:bg-gray-50">
                                        <td class="whitespace-nowrap px-4 py-2 sm:px-6">
                                            <a href="{{ route('businesses.pos.bills.edit', [$business, $bill]) }}"
                                               class="font-mono font-medium text-gray-900 hover:text-emerald-700">{{ $bill->reference() }}</a>
                                            @if ($bill->returns->isNotEmpty())
                                                <span class="ml-1 text-xs text-gray-500">returned</span>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2 text-gray-600">{{ $bill->business_date->format('j M Y') }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-600">{{ $bill->lines_count }}</td>
                                        <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums text-gray-900">{{ $rs($bill->total) }}</td>
                                        <td @class(['whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums sm:px-6', 'font-semibold text-amber-700' => $bill->owing->isPositive(), 'text-gray-400' => ! $bill->owing->isPositive()])>
                                            {{ $bill->owing->isPositive() ? $rs($bill->owing) : 'Paid' }}
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="px-6 py-8 text-center text-sm text-gray-500">
                                            No bills yet.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </x-panel>
            </div>

            {{-- And how it got there. --}}
            <div class="xl:col-span-3">
                <x-panel>
                    {{-- The heading on its own line, the dates under it across
                         the whole width: side by side they crushed each other.
                         From and To become one calendar, as on every list. --}}
                    <div class="border-b border-gray-100 px-4 py-3 sm:px-6">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                            <h2 class="text-sm font-semibold text-gray-900">Statement</h2>
                            <p class="whitespace-nowrap text-sm text-gray-600">
                                {{ $period === 'all' ? 'All entries, ' : '' }}{{ $from->format('j M Y') }} to {{ $to->format('j M Y') }}
                            </p>
                        </div>

                        <x-filter-bar submit="Show" class="mt-3">
                            <div>
                                <x-input-label for="statement_from" value="From" />
                                <input id="statement_from" type="date" name="from" value="{{ $from->toDateString() }}"
                                       class="mt-1 rounded-md border-gray-300 text-sm shadow-sm">
                            </div>
                            <div>
                                <x-input-label for="statement_to" value="To" />
                                <input id="statement_to" type="date" name="to" value="{{ $to->toDateString() }}"
                                       class="mt-1 rounded-md border-gray-300 text-sm shadow-sm">
                            </div>
                            <div class="flex !min-w-0 !flex-none items-center gap-2">
                                <a href="{{ route('businesses.pharmacies.show', [$business, $pharmacy, 'period' => 'all']) }}"
                                   class="rounded-md border px-3 py-2 text-sm font-medium {{ $period === 'all' ? 'border-emerald-700 bg-emerald-50 text-emerald-800' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50' }}">All entries</a>
                                {{-- Corrections are hidden, not deleted: a day amended five
                                     times would otherwise show the same sale five times. --}}
                                <a href="{{ route('businesses.pharmacies.show', array_filter([
                                        'business' => $business, 'pharmacy' => $pharmacy,
                                        'from' => $from->toDateString(), 'to' => $to->toDateString(),
                                        'period' => $period, 'corrections' => $showReversals ? null : 1,
                                   ])) }}"
                                   class="rounded-md border px-3 py-2 text-sm font-medium {{ $showReversals ? 'border-emerald-700 bg-emerald-50 text-emerald-800' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50' }}">
                                    {{ $showReversals ? 'Hide corrections' : 'Show corrections' }}
                                </a>
                            </div>
                        </x-filter-bar>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50">
                                <tr>
                                    @foreach (['Date', 'Details', 'Charged', 'Paid', 'Balance'] as $h)
                                        <th class="px-4 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 {{ in_array($h, ['Date','Details']) ? 'text-left' : 'text-right' }} {{ $loop->first || $loop->last ? 'sm:px-6' : '' }}">{{ $h }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                {{-- Everything before this period, in one line. Without it a
                                     statement of one month reads as the whole account. --}}
                                <tr class="bg-gray-50/70">
                                    <td class="whitespace-nowrap px-4 py-2 text-gray-500 sm:px-6">{{ $from->copy()->subDay()->format('d M Y') }}</td>
                                    <td class="px-4 py-2 font-medium text-gray-600">Balance brought forward</td>
                                    <td class="px-4 py-2"></td>
                                    <td class="px-4 py-2"></td>
                                    <td class="px-4 py-2 text-right font-mono font-semibold tabular-nums text-gray-700 sm:px-6">{{ $rs($broughtForward) }}</td>
                                </tr>

                                @forelse ($rows as $row)
                                    @php($entry = $row['entry'])
                                    <tr>
                                        <td class="whitespace-nowrap px-4 py-2 text-gray-600 sm:px-6">{{ $entry->business_date->format('d M Y') }}</td>
                                        <td class="px-4 py-2">
                                            <span class="font-medium text-gray-900">
                                                {{ $entry->transaction->narration ?: $entry->transaction->type->label() }}
                                            </span>
                                            <p class="text-xs text-gray-500">
                                                {{ $entry->transaction->type->label() }} · #{{ $entry->transaction->id }}
                                                · {{ $entry->transaction->creator->name }}
                                                @if ($entry->transaction->reversal_of_id)
                                                    <span class="font-medium text-red-700">· reversal</span>
                                                @elseif ($entry->transaction->reversed_by_id)
                                                    <span class="font-medium text-amber-700">· later reversed</span>
                                                @endif
                                            </p>
                                        </td>
                                        {{-- Charged and Paid rather than Debit and Credit: the
                                             people reading this are shopkeepers, not bookkeepers. --}}
                                        <td class="px-4 py-2 text-right font-mono tabular-nums text-gray-900">{{ $entry->debit->isZero() ? '' : $rs($entry->debit) }}</td>
                                        <td class="px-4 py-2 text-right font-mono tabular-nums text-emerald-800">{{ $entry->credit->isZero() ? '' : $rs($entry->credit) }}</td>
                                        <td class="px-4 py-2 text-right font-mono font-semibold tabular-nums sm:px-6">{{ $rs($row['running']) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="px-6 py-8 text-center text-gray-500">
                                            No entries on this account between these dates.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($entries?->hasPages())
                        <div class="border-t border-gray-100 px-4 py-3 sm:px-6">{{ $entries->links() }}</div>
                    @endif
                </x-panel>
            </div>
        </div>

        @include('business.collections.partials.collect')
    </div>
    @can('recordOwnerEquity', $business)
        @if ($pharmacy->account) @include('business.pharmacies.partials.opening-due') @endif
    @endcan

    @can('configure', $business)
        {{-- What prints under "Bill to", and how to reach them. The name stays:
             bills and the ledger know the customer by it. --}}
        <x-drawer name="edit-pharmacy" :show="$errors->hasAny(['address', 'drug_licence_no', 'area', 'phone', 'contact', 'credit_days', 'code'])" title="Edit {{ $pharmacy->name }}" subtitle="The licence number prints on every bill, the address on the A4 invoice.">
            <form id="edit-pharmacy-form" method="POST" action="{{ route('businesses.pharmacies.update', [$business, $pharmacy]) }}" class="space-y-4">
                @csrf
                @method('PUT')
                <div>
                    <x-input-label for="e_address" value="Address" />
                    <x-text-input id="e_address" name="address" type="text" class="mt-1 block w-full" maxlength="255"
                                  :value="old('address', $pharmacy->address)" placeholder="Shop, market, town" />
                    <x-input-error :messages="$errors->get('address')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="e_licence" value="Licence number" />
                    <x-text-input id="e_licence" name="drug_licence_no" type="text" class="mt-1 block w-full" maxlength="60"
                                  :value="old('drug_licence_no', $pharmacy->drug_licence_no)" placeholder="01-374-0006-1004839" />
                    <x-input-error :messages="$errors->get('drug_licence_no')" class="mt-1" />
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label for="e_area" value="Area" />
                        <x-text-input id="e_area" name="area" type="text" class="mt-1 block w-full" maxlength="120" :value="old('area', $pharmacy->area)" />
                    </div>
                    <div>
                        <x-input-label for="e_phone" value="Phone" />
                        <x-text-input id="e_phone" name="phone" type="text" class="mt-1 block w-full" maxlength="40" :value="old('phone', $pharmacy->phone)" />
                    </div>
                    <div>
                        <x-input-label for="e_contact" value="Contact person" />
                        <x-text-input id="e_contact" name="contact" type="text" class="mt-1 block w-full" maxlength="120" :value="old('contact', $pharmacy->contact)" />
                    </div>
                    <div>
                        <x-input-label for="e_credit" value="Credit days" />
                        <x-text-input id="e_credit" name="credit_days" type="number" min="0" max="365" class="mt-1 block w-full" :value="old('credit_days', $pharmacy->credit_days)" />
                    </div>
                </div>
                <div>
                    <x-input-label for="e_code" value="Code" />
                    <x-text-input id="e_code" name="code" type="text" class="mt-1 block w-full" maxlength="40" :value="old('code', $pharmacy->code)" />
                </div>
            </form>
            <x-slot name="footer">
                <div class="flex items-center justify-end gap-3">
                    <button type="button" x-on:click="$dispatch('close')"
                            class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" form="edit-pharmacy-form"
                            class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Save details</button>
                </div>
            </x-slot>
        </x-drawer>
    @endcan
</x-workspace-layout>
