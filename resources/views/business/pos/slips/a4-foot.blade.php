{{-- The foot of every A4 page: the warranty, in the business's own words from
     Settings, and somewhere to sign. --}}
@if (filled($business->invoice_warranty))
    <div class="border-t border-gray-300 pt-2">
        <p class="font-mono text-[11px] uppercase tracking-wider text-gray-600">Warranty</p>
        <p class="a4-warranty">{!! nl2br(e($business->invoice_warranty)) !!}</p>
    </div>
@endif

<div class="a4-sign flex items-end justify-between text-xs text-gray-600">
    {{-- Filled in when the bill runs to more than one page. --}}
    <span data-a4="page" class="font-mono"></span>
    <div class="w-56 border-t border-gray-500 pt-1 text-center">Sign / stamp — for {{ $business->name }}</div>
</div>
