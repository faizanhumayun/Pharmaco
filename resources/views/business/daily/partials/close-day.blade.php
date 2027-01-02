{{--
    The Close day window, opened from the button at the top of the Daily Log.

    Three columns: the day's result, today's cash with the count, and the month
    so far. The one figure the app cannot work out for itself is what is in the
    drawer, so that is the only thing to type. The business wallet adds the
    count to the cash from earlier days once it matches, or once a difference
    is explained. Close the day saves the count and closes in one step.

    When the day waits on earlier ones, or nothing was recorded on the day due,
    the window asks about that first (close-day-waiting).

    Profit, the wallet and the month show only with viewReports; purchases and
    stock at cost only with viewCosts as well.

    Also the Reopen day window for the latest closed day.

    Needs: $business, $day, $isToday, $close, $closeState, $seesProfit.
--}}
@php
    ['figures' => $figures, 'closing' => $closing, 'checks' => $checks, 'drawer' => $drawer] = $close;
    $rs = fn ($m) => ($m->isNegative() ? '−' : '') . $m->absolute()->format();
    // A figure taken off the one above it; turned round if it is itself negative.
    $less = fn ($m) => $m->isZero() ? '0.00' : ($m->isNegative() ? '+ ' : '− ') . $m->absolute()->format();
    $due = $closeState['due'];

    $carried = $figures['closing_cash']->minus($drawer['total']);
    $drawerCounted = $closing?->status === 'draft' ? $closing->counted_cash?->minus($carried) : null;

    // The count is made in this window, so it is not something to do first.
    $before = collect($checks)->reject(fn ($c) => $c['count'] ?? false);
    $todo = $before->filter(fn ($c) => $c['blocking'] && ! $c['ok']);
    $notes = $before->filter(fn ($c) => ! $c['blocking'] && ! $c['ok']);
    $mayClose = auth()->user()->can('finalize', [App\Models\DailyClosing::class, $business]);
    $mayCount = auth()->user()->can('reconcile', [App\Models\DailyClosing::class, $business]);

    $countErrors = $errors->hasAny(['counted_cash', 'variance_reason', 'status']);
    $asksFirst = $mayClose && ($closeState['dueLater'] || $close['holidays'])
        && ! $countErrors && session('closeDay') !== 'count' && request('close') !== 'count';

    $monthName = $isToday ? 'This month' : $day->format('F');
@endphp

@if (! $closeState['isClosed'] && $closeState['closable'])
    <x-modal name="close-day" :maxWidth="$seesProfit && ! $asksFirst ? '6xl' : '2xl'"
             :show="session('closeDay') || request()->filled('close') || $countErrors || $errors->has('to')">
        <div>
            <div class="flex items-start justify-between gap-4 border-b border-line px-6 pb-3 pt-4">
                <div>
                    <h2 class="font-display text-xl font-semibold text-gray-900">Close {{ $day->format('l, j F Y') }}</h2>
                    @if ($closeState['dueLater'])
                        <p class="mt-0.5 text-sm font-medium text-amber-800">{{ $due->format('D d M') }} is still open. Days are closed in order.</p>
                    @elseif ($asksFirst)
                        <p class="mt-0.5 text-sm text-gray-600">Nothing is recorded on this day.</p>
                    @elseif ($todo->isNotEmpty())
                        <p class="mt-0.5 text-sm font-medium text-amber-800">Not ready to close yet.</p>
                    @else
                        <details class="group mt-0.5 text-sm text-gray-600">
                            <summary class="cursor-pointer list-none [&::-webkit-details-marker]:hidden">
                                <span class="font-semibold text-emerald-700">✓ Ready to close.</span> Everything for this day is posted.
                                <span class="text-emerald-700 underline group-open:hidden">Show the list</span>
                                <span class="hidden text-emerald-700 underline group-open:inline">Hide the list</span>
                            </summary>
                            <ul class="mt-1.5 flex flex-wrap gap-x-6 gap-y-1">
                                @foreach ($before->where('ok', true) as $check)
                                    <li title="{{ $check['detail'] }}">✓ {{ $check['label'] }}</li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
                <button type="button" x-on:click="$dispatch('close')" aria-label="Close this window"
                        class="-mr-2 rounded-md px-3 py-1.5 text-xl leading-none text-gray-500 hover:bg-gray-100 hover:text-gray-700">×</button>
            </div>

            @if ((session('closeDay') && session('status')) || $errors->has('status'))
                <div class="px-6 pt-4">
                    <x-input-error :messages="$errors->get('status')" />
                    @if (session('closeDay') && session('status'))
                        <div class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-900">{{ session('status') }}</div>
                    @endif
                </div>
            @endif

            @if ($asksFirst)
                @include('business.daily.partials.close-day-waiting')
            @else
            <form method="POST" action="{{ route('businesses.closing.reconcile', [$business, $day->toDateString()]) }}"
                  x-data="{
                      expected: {{ $drawer['total']->toDecimal() }},
                      carried: {{ $seesProfit ? $carried->toDecimal() : 0 }},
                      counted: @js(old('counted_cash', $drawerCounted?->toDecimal() ?? '')),
                      reason: @js(old('variance_reason', $closing?->status === 'draft' ? $closing->variance_reason : null) ?? ''),
                      ready: @js($todo->isEmpty()),
                      get amount() { const t = String(this.counted ?? '').replace(/[,\s]/g, ''); return /^-?\d+(\.\d{0,2})?$/.test(t) ? parseFloat(t) : null; },
                      get diff() { return this.amount === null ? null : Math.round((this.amount - this.expected) * 100) / 100; },
                      get confirmed() { return this.amount !== null && (this.diff === 0 || this.reason.trim() !== ''); },
                      fmt(v) { return (v < 0 ? '−' : '') + Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
                  }">
                @csrf

                @if ($todo->isNotEmpty() || $notes->isNotEmpty())
                    <ul class="space-y-2 px-6 pt-4 text-sm">
                        @foreach ($todo as $check)
                            <li class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-amber-900"><strong class="font-semibold">{{ $check['label'] }}:</strong> {{ $check['detail'] }}</li>
                        @endforeach
                        @foreach ($notes as $check)
                            <li class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-sky-900"><strong class="font-semibold">{{ $check['label'] }}:</strong> {{ $check['detail'] }} You can still close the day.</li>
                        @endforeach
                    </ul>
                @endif

                <div @class(['grid divide-y divide-line', 'lg:grid-cols-[minmax(0,1fr)_minmax(0,1.35fr)_minmax(0,1fr)] lg:divide-x lg:divide-y-0' => $seesProfit])>
                    @if ($seesProfit)
                        @include('business.daily.partials.close-day-result', [
                            'title' => $isToday ? 'Today' : 'This day', 'sub' => $day->format('l, j F'),
                            'profit' => $close['today'], 'total' => $isToday ? 'Today\'s net' : 'The day\'s net',
                            'buying' => $close['buying']['today'], 'when' => $isToday ? 'today' : 'this day', 'stock' => null,
                            'order' => 'order-2 lg:order-1',
                        ])
                    @endif

                    {{-- Today's cash, the count, and the wallet. First on a narrow screen. --}}
                    <div class="order-1 flex flex-col gap-3 px-6 py-4 lg:order-2">
                        <div class="text-sm">
                            <h3 class="text-base font-semibold text-gray-900">{{ $isToday ? 'Today\'s cash' : 'The day\'s cash' }}</h3>
                            <dl class="mt-1">
                                @foreach (array_filter([
                                    ['Received', $rs($drawer['received'])],
                                    ['Paid out', $less($drawer['paid'])],
                                    $drawer['owner']->isZero() ? null : ['Taken out by the owner', $less($drawer['owner'])],
                                    $drawer['other']->isZero() ? null : ['Count difference and corrections', ($drawer['other']->isPositive() ? '+ ' : '') . $rs($drawer['other'])],
                                ]) as [$label, $value])
                                    <div class="flex justify-between gap-3 py-1">
                                        <dt class="text-gray-600">{{ $label }}</dt>
                                        <dd class="whitespace-nowrap font-mono tabular-nums text-gray-900">{{ $value }}</dd>
                                    </div>
                                @endforeach
                                <div class="mt-1 flex items-baseline justify-between gap-3 border-t border-line pt-2">
                                    <dt class="font-semibold text-gray-900">Should be in the drawer</dt>
                                    <dd class="whitespace-nowrap font-mono text-xl font-semibold tabular-nums {{ $drawer['total']->isNegative() ? 'text-red-700' : 'text-gray-900' }}">{{ $rs($drawer['total']) }}</dd>
                                </div>
                            </dl>
                            @if ($drawer['total']->isNegative())
                                <p class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-amber-900">More cash was paid out than came in; the rest came from the owner's cash. Enter the count with a minus sign.</p>
                            @endif
                        </div>

                        @if ($mayCount)
                            <div>
                                <label for="counted_cash" class="block text-sm font-semibold text-gray-900">{{ $isToday ? 'Cash you counted today' : 'Cash you counted for this day' }}</label>
                                <div class="mt-1.5 flex gap-2">
                                    <input id="counted_cash" name="counted_cash" type="text" inputmode="decimal" autocomplete="off" required
                                           x-model="counted" placeholder="0.00"
                                           class="block h-12 w-full min-w-0 rounded-md border-2 border-emerald-700 text-right font-mono text-xl font-semibold tabular-nums text-gray-900 focus:border-emerald-700 focus:ring-emerald-600">
                                    <button type="button" x-on:click="counted = expected.toFixed(2)"
                                            title="Use only after counting. Fills in the amount that should be there."
                                            class="shrink-0 whitespace-nowrap rounded-md border border-emerald-700 px-4 text-sm font-semibold text-emerald-700 hover:bg-emerald-50">It matches</button>
                                </div>
                                <x-input-error :messages="$errors->get('counted_cash')" class="mt-2" />
                            </div>

                            <p x-show="diff === 0" x-cloak class="rounded-md bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-800">✓ The drawer matches the books.</p>

                            {{-- Only asked for when there is something to explain. --}}
                            <div x-show="diff !== null && diff !== 0" x-cloak
                                 class="rounded-md px-3 pb-3 pt-2 text-sm" :class="diff < 0 ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800'">
                                <label for="variance_reason" class="block font-semibold">
                                    <span x-text="(diff < 0 ? 'Short by Rs. ' : 'Over by Rs. ') + fmt(Math.abs(diff ?? 0))"></span>. What is the reason?
                                </label>
                                <x-text-input id="variance_reason" name="variance_reason" type="text" maxlength="500" class="mt-1.5 block w-full text-gray-900"
                                              x-model="reason" placeholder="Owner took 2,000 for fuel" />
                                <x-input-error :messages="$errors->get('variance_reason')" class="mt-2" />
                            </div>
                            @if ($drawerCounted !== null && $closing->hasCashVariance())
                                <p class="text-xs text-gray-600">Last saved count: Rs. {{ $rs($drawerCounted) }}, {{ $closing->cash_variance->isNegative() ? 'short' : 'over' }} by {{ $closing->cash_variance->absolute()->format() }}. That difference is already in the books.</p>
                            @endif
                        @endif

                        @if ($seesProfit)
                            <div class="mt-auto rounded-md bg-emerald-50 px-4 py-3 text-sm">
                                <h3 class="text-base font-semibold text-gray-900">Business wallet</h3>
                                <dl class="mt-1">
                                    <div class="flex justify-between gap-3 py-1">
                                        <dt class="text-gray-600">Cash in hand before {{ $isToday ? 'today' : $day->format('j M') }}</dt>
                                        <dd class="whitespace-nowrap font-mono tabular-nums {{ $carried->isNegative() ? 'text-red-700' : 'text-gray-900' }}">{{ $rs($carried) }}</dd>
                                    </div>
                                    <div class="flex justify-between gap-3 py-1">
                                        <dt class="text-gray-600">{{ $isToday ? 'Today\'s' : 'The day\'s' }} counted cash</dt>
                                        <dd class="whitespace-nowrap font-mono tabular-nums text-gray-900"
                                            x-text="confirmed ? (amount >= 0 ? '+ ' : '') + fmt(amount) : (amount === null ? 'Not counted yet' : 'Reason needed')">Not counted yet</dd>
                                    </div>
                                    <div class="mt-1 flex items-baseline justify-between gap-3 border-t border-emerald-200 pt-2">
                                        <dt class="font-semibold text-gray-900">In the wallet {{ $isToday ? 'now' : 'after this day' }}</dt>
                                        <dd class="whitespace-nowrap font-mono text-xl font-semibold tabular-nums"
                                            :class="carried + (confirmed ? amount : 0) < 0 ? 'text-red-700' : 'text-emerald-800'"
                                            x-text="fmt(carried + (confirmed ? amount : 0))">{{ $rs($carried) }}</dd>
                                    </div>
                                </dl>
                            </div>
                        @endif
                    </div>

                    @if ($seesProfit)
                        @include('business.daily.partials.close-day-result', [
                            'title' => $monthName . ' so far', 'sub' => $day->day === 1 ? $day->format('j F') : '1 to ' . $day->format('j F'),
                            'profit' => $close['month'], 'total' => 'Month\'s net',
                            'buying' => $close['buying']['month'], 'when' => $isToday ? 'this month' : 'in ' . $day->format('F'),
                            'stock' => $figures['closing_stock'], 'order' => 'order-3',
                        ])
                    @endif
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-6 py-3">
                    @if ($mayClose)
                        <p class="max-w-md flex-1 text-sm text-gray-600"
                           x-text="! ready ? @js($closeState['dueLater'] ? 'Close ' . $due->format('d M') . ' first. You can still save this count.' : 'Finish what is listed above to close the day.')
                                : amount === null ? 'Enter the count to close the day.'
                                : ! confirmed ? 'Give the reason for the difference to close the day.'
                                : @js('Nothing can be posted on or before ' . $day->format('j M') . ' after this, unless the day is reopened.')"></p>
                    @else
                        <p class="max-w-md flex-1 text-sm text-gray-600">The owner or an admin closes the day after the cash is counted.</p>
                    @endif
                    <div class="flex shrink-0 gap-2">
                        @if ($mayCount)
                            {{-- First in the form, so Enter saves the count and never closes the day by accident. --}}
                            <button :disabled="! confirmed"
                                    @class(['rounded-md px-4 py-2 text-sm disabled:cursor-not-allowed disabled:opacity-60',
                                            'border border-gray-300 bg-white font-medium text-gray-700 hover:bg-gray-50' => $mayClose,
                                            'bg-emerald-700 font-semibold text-white hover:bg-emerald-800' => ! $mayClose])>{{ $mayClose ? 'Save count only' : 'Save cash count' }}</button>
                        @endif
                        @if ($mayClose)
                            <button formaction="{{ route('businesses.closing.finalize', [$business, $day->toDateString()]) }}"
                                    :disabled="! ready || ! confirmed"
                                    class="rounded-md bg-emerald-700 px-6 py-2 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500">Close the day</button>
                        @endif
                    </div>
                </div>
            </form>
            @endif
        </div>
    </x-modal>
@endif

{{-- Reopening is deliberate: it asks why, and says what it will do. --}}
@if ($closeState['canReopen'])
    <x-modal name="reopen-day" :show="$errors->has('reason')" maxWidth="md">
        <form method="POST" action="{{ route('businesses.closing.reopen', [$business, $day->toDateString()]) }}" class="p-6">
            @csrf
            <h2 class="text-lg font-semibold text-gray-900">Reopen {{ $day->format('D d M Y') }}?</h2>
            <p class="mt-2 text-sm text-gray-600">
                The day will be unlocked so its entries can be changed. The figures are not final until the
                day is closed again, and the cash must be counted again. The previous closing and your
                reason are kept on record.
            </p>
            <div class="mt-4">
                <x-input-label for="reason" value="Reason for reopening" />
                <x-text-input id="reason" name="reason" type="text" class="mt-1 block w-full"
                              :value="old('reason')" placeholder="Company invoice for this day arrived late"
                              required minlength="5" />
                <x-input-error :messages="$errors->get('reason')" class="mt-2" />
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" x-on:click="$dispatch('close')"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                <button class="rounded-md bg-amber-600 px-3 py-2 text-sm font-semibold text-white hover:bg-amber-700">Reopen day</button>
            </div>
        </form>
    </x-modal>
@endif
