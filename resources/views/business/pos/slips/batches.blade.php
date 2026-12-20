{{-- The batch a row of the bill went out of: the number, its expiry under it. --}}
@if ($shows('batch'))
    <span class="block font-mono">{{ $part['batch_no'] ?? '—' }}</span>
@endif
@if ($shows('expiry'))
    <span class="block whitespace-nowrap">{{ ($part['expires_on'] ?? null)?->format('M Y') ?? ($shows('batch') ? '' : '—') }}</span>
@endif
