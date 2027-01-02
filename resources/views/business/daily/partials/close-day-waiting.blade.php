{{--
    Asked before the count, when this day waits on earlier ones or nothing was
    recorded on the day due: was the business closed? Shut days are marked
    together, from the day due to the one chosen.

    Needs: $business, $day, $close, $closeState, $due. The other button
    opens the window again at the count (close=count).
--}}
@php
    $holidays = $close['holidays'];
    // Today is offered but never chosen by itself: marking it stops today's sales.
    $todayKey = $business->today()->toDateString();
    $upTo = $holidays['to'] ?? null;
    if ($holidays && $upTo->toDateString() === $todayKey && $holidays['days'] > 1) {
        $upTo = $upTo->copy()->subDay();
    }
    $countOn = fn ($date) => route('businesses.daily.day', [$business, $date->toDateString(), 'section' => 'standing', 'close' => 'count']);
    $goToDue = $countOn($due);
    $plain = 'inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50';
    $main = 'inline-flex items-center rounded-md bg-emerald-700 px-6 py-2 text-sm font-semibold text-white hover:bg-emerald-800';
@endphp
@if ($holidays)
    <form method="POST" action="{{ route('businesses.closing.holiday', $business) }}"
          x-data="{ from: '{{ $holidays['from']->toDateString() }}', to: '{{ old('to', $upTo->toDateString()) }}',
                    get days() { return Math.round((Date.parse(this.to) - Date.parse(this.from)) / 86400000) + 1; } }">
        @csrf
        <div class="space-y-4 px-6 py-5 text-sm">
            <div>
                <h3 class="text-lg font-semibold text-gray-900">Was the business closed {{ $holidays['days'] === 1 ? 'on this day' : 'on these days' }}?</h3>
                <p class="mt-1 text-gray-600">
                    @if ($holidays['days'] === 1)
                        Nothing was recorded on {{ $holidays['from']->format('D d M Y') }}. Mark it as a holiday.
                    @else
                        Nothing was recorded from {{ $holidays['from']->format('D d M') }} to {{ $holidays['to']->format('D d M Y') }}. Mark them as holidays together.
                    @endif
                    No cash count is needed.
                </p>
            </div>
            @if ($holidays['days'] > 1)
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <p class="font-medium text-gray-700">From</p>
                        <p class="mt-1 py-2 font-semibold text-gray-900">{{ $holidays['from']->format('D d M Y') }}</p>
                    </div>
                    <div>
                        <x-input-label for="holiday_to" value="Up to" />
                        <input id="holiday_to" name="to" type="date" x-model="to" required
                               min="{{ $holidays['from']->toDateString() }}" max="{{ $holidays['to']->toDateString() }}"
                               class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                    </div>
                </div>
            @else
                <input type="hidden" name="to" value="{{ $holidays['from']->toDateString() }}">
            @endif
            <div>
                <x-input-label for="holiday_reason" value="Reason (optional)" />
                <x-text-input id="holiday_reason" name="holiday_reason" type="text" maxlength="120" class="mt-1 block w-full"
                              :value="old('holiday_reason')" placeholder="Eid, Friday, shop under repair" />
            </div>
            <p class="font-medium text-amber-800" x-show="to === '{{ $todayKey }}'" x-cloak>This includes today. Nothing more can be sold or entered today unless the day is reopened.</p>
            <x-input-error :messages="$errors->get('to')" />
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-6 py-3">
            @if ($closeState['dueLater'])
                <a href="{{ $goToDue }}" class="{{ $plain }}">We were open. Go to {{ $due->format('d M') }}</a>
            @else
                <a href="{{ $countOn($day) }}" class="{{ $plain }}">We were open. Count the cash</a>
            @endif
            <button class="{{ $main }}" x-text="days > 1 ? 'Mark ' + days + ' days as holiday' : 'Mark as holiday'">Mark as holiday</button>
        </div>
    </form>
@else
    <div class="px-6 py-5 text-sm">
        <h3 class="text-lg font-semibold text-gray-900">Close {{ $due->format('l, j F') }} first</h3>
        <p class="mt-1 text-gray-600">It has records on it, so its cash must be counted and the day closed before this one.</p>
    </div>
    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-6 py-3">
        <a href="{{ $countOn($day) }}" class="{{ $plain }}">Only count this day's cash</a>
        <a href="{{ $goToDue }}" class="{{ $main }}">Go to {{ $due->format('d M') }}</a>
    </div>
@endif
