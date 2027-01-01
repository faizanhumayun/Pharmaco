{{-- The business's logo on a bill, or its initials where none is uploaded. --}}
@if ($image = $business->logo?->image)
    <img src="{{ $image }}" alt="{{ $business->name }}" decoding="sync" class="slip-logo">
@else
    <span class="slip-initials" aria-hidden="true">{{ $business->initials() }}</span>
@endif
