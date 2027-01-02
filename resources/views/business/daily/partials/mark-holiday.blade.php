{{--
    Days the business was shut: marked together, from the day due to the one
    chosen. Shown only when nothing was sold, received, paid or spent on the
    day due. Needs: $business, $holidays (from, to, days).
--}}
@php
    // Today is offered but never chosen by itself: marking it stops today's sales.
    $todayKey = $business->today()->toDateString();
    $upTo = $holidays['to'];
    if ($upTo->toDateString() === $todayKey && $holidays['days'] > 1) {
        $upTo = $upTo->copy()->subDay();
    }
@endphp
<form method="POST" action="{{ route('businesses.closing.holiday', $business) }}"
      class="rounded-lg border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900"
      x-data="{ from: '{{ $holidays['from']->toDateString() }}', to: '{{ old('to', $upTo->toDateString()) }}',
                get days() { return Math.round((Date.parse(this.to) - Date.parse(this.from)) / 86400000) + 1; } }">
    @csrf
    <p class="font-semibold">Was the business closed?</p>
    <p class="mt-0.5">
        @if ($holidays['days'] === 1)
            Nothing was recorded on {{ $holidays['from']->format('D d M Y') }}.
        @else
            Nothing was recorded from {{ $holidays['from']->format('D d M') }} to {{ $holidays['to']->format('D d M Y') }}.
        @endif
        Mark it as a holiday. No cash count is needed.
    </p>
    <div class="mt-3 flex flex-wrap items-end gap-3">
        @if ($holidays['days'] > 1)
            <div>
                <p class="text-sm font-medium text-gray-700">From</p>
                <p class="mt-1 py-2 font-medium">{{ $holidays['from']->format('D d M Y') }}</p>
            </div>
            <div>
                <x-input-label for="holiday_to" value="Up to" />
                <input id="holiday_to" name="to" type="date" x-model="to" required
                       min="{{ $holidays['from']->toDateString() }}" max="{{ $holidays['to']->toDateString() }}"
                       class="mt-1 block rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
            </div>
        @else
            <input type="hidden" name="to" value="{{ $holidays['from']->toDateString() }}">
        @endif
        <div class="min-w-[12rem] flex-1">
            <x-input-label for="holiday_reason" value="Reason (optional)" />
            <x-text-input id="holiday_reason" name="holiday_reason" type="text" maxlength="120" class="mt-1 block w-full"
                          :value="old('holiday_reason')" placeholder="Eid, Friday, shop under repair" />
        </div>
        <button class="rounded-md bg-sky-700 px-3 py-2 text-sm font-semibold text-white hover:bg-sky-800"
                x-text="days > 1 ? 'Mark ' + days + ' days as holiday' : 'Mark as holiday'">Mark as holiday</button>
    </div>
    <p class="mt-2 font-medium text-amber-800" x-show="to === '{{ $todayKey }}'" x-cloak>This includes today. Nothing more can be sold or entered today unless the day is reopened.</p>
    <x-input-error :messages="$errors->get('to')" class="mt-2" />
</form>
