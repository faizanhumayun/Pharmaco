{{--
    Counting the drawer: what should be in it, what was counted, and why they
    differ. On the cashier's own page; the Close day window has its own.

    Needs: $business, $day, $figures, $closing, $drawerCash, $drawerCounted,
    $rs, $heading.
--}}
<form method="POST" action="{{ route('businesses.closing.reconcile', [$business, $day->toDateString()]) }}"
      class="space-y-3"
      x-data="{
          expected: {{ $drawerCash->toDecimal() }},
          counted: @js(old('counted_cash', $drawerCounted?->toDecimal() ?? '')),
          n(v) { const p = parseFloat(String(v ?? '').replace(/,/g, '')); return isNaN(p) ? null : p; },
          get diff() { const c = this.n(this.counted); return c === null ? null : Math.round((c - this.expected) * 100) / 100; },
          fmt(v) { return Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
      }">
    @csrf
    <h3 class="text-sm font-semibold text-gray-900">{{ $heading }}</h3>

    <div class="rounded-md bg-gray-50 px-4 py-3">
        <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Should be in the drawer today</p>
        <p class="mt-1 font-mono text-2xl font-semibold tabular-nums {{ $drawerCash->isNegative() ? 'text-red-700' : 'text-gray-900' }}">
            Rs. {{ $rs($drawerCash) }}
        </p>
        <p class="mt-1 text-xs text-gray-500">
            Today's cash only: received {{ $rs($figures['cash_sales']->plus($figures['collections'])) }},
            paid out {{ $rs($figures['purchases_paid']->plus($figures['company_payments'])->plus($figures['expenses'])) }}.
        </p>
    </div>

    @if ($drawerCash->isNegative())
        <div class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
            <strong>More cash was paid out today than came in.</strong>
            The rest came from the owner's cash. You can still close the day. Enter the count with a minus sign.
        </div>
    @endif

    <div>
        <x-input-label for="counted_cash" value="Cash counted in the drawer" />
        <div class="mt-1 flex gap-2">
            <x-text-input id="counted_cash" name="counted_cash" type="text" inputmode="decimal"
                          class="block w-full text-right font-mono tabular-nums"
                          x-model="counted" placeholder="0.00" required />
            <button type="button" x-on:click="counted = expected.toFixed(2)"
                    class="shrink-0 whitespace-nowrap rounded-md border border-emerald-600 px-3 text-sm font-medium text-emerald-800 hover:bg-emerald-50"
                    title="Use only after counting. Fills in the expected amount.">
                Counted, it matches
            </button>
        </div>
        <x-input-error :messages="$errors->get('counted_cash')" class="mt-2" />

        <p class="mt-2 text-sm" x-show="diff !== null" x-cloak>
            <span x-show="diff === 0" class="font-medium text-emerald-700">✓ Matches exactly.</span>
            <span x-show="diff < 0" class="font-medium text-red-700">▼ Short by Rs. <span x-text="fmt(diff)"></span>. Less cash than expected.</span>
            <span x-show="diff > 0" class="font-medium text-amber-700">▲ Over by Rs. <span x-text="fmt(diff)"></span>. More cash than expected.</span>
        </p>
    </div>

    @if ($drawerCounted !== null)
        <div class="rounded-md {{ $closing->hasCashVariance() ? 'bg-amber-50 text-amber-900' : 'bg-emerald-50 text-emerald-900' }} px-3 py-2 text-sm">
            Last saved count: Rs. {{ $rs($drawerCounted) }}
            {{ $closing->hasCashVariance() ? '· Difference ' . $rs($closing->cash_variance) : '✓ Matched' }}
        </div>
    @endif

    {{-- Only asked for when there is something to explain. --}}
    <div x-show="diff !== null && diff !== 0" x-cloak>
        <x-input-label for="variance_reason" value="Reason for the difference" />
        <x-text-input id="variance_reason" name="variance_reason" type="text" class="mt-1 block w-full"
                      :value="old('variance_reason', $closing?->variance_reason)"
                      placeholder="Owner took 2,000 for fuel" />
        <x-input-error :messages="$errors->get('variance_reason')" class="mt-2" />
    </div>

    <button class="w-full rounded-md border border-emerald-700 bg-white px-3 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-50">
        Save cash count
    </button>
</form>
