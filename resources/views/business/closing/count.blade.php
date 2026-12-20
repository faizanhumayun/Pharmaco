{{-- The cashier's drawer count: today's cash, and no other figure of the business's. --}}
@php($rs = fn ($m) => ($m->isNegative() ? '−' : '') . $m->absolute()->format())
<x-workspace-layout :business="$business">
    <x-slot name="header">
        <h1 class="text-xl font-semibold text-gray-900">Count the drawer</h1>
        <p class="mt-1 text-sm text-gray-500">{{ $day->format('l j F Y') }}</p>
    </x-slot>

    <div class="w-full space-y-6 px-4 py-8 sm:px-6 lg:px-8">
        <x-flash />

        @if ($closed)
            <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
                Today is closed, so the count cannot be changed.
            </div>
        @else
            <x-panel>
                <div class="max-w-xl p-4 sm:p-6">
                    @include('business.daily.partials.count-drawer', ['heading' => 'Today\'s cash', 'showsOwnerCash' => false])
                </div>
            </x-panel>
        @endif
    </div>
</x-workspace-layout>
