@props([
    // 'green': the green tile, for light backgrounds. 'white': a white tile,
    // for the till's dark header and anything else dark.
    'tone' => 'green',
])

{{--
    Pharmaco's mark: a P for the pharmacy, a cross in its bowl, and the double
    rule a bookkeeper draws under a total that is closed. Size it with a
    class (h-8 w-8); it is square.

        <x-logo-mark class="h-8 w-8" />
        <x-logo-mark tone="white" class="h-10 w-10" />

    The same picture is in public/icons/pharmaco-mark.svg and is what the
    favicon, the app icons and the shop kits' icons are drawn from
    (marketing/logo). Colours are the brand's own variables.
--}}
@php
    [$tile, $letter, $cross] = $tone === 'white'
        ? ['rgb(var(--surface-rgb))', 'rgb(var(--pharmacy-rgb))', 'rgb(var(--pharmacy-rgb))']
        : ['rgb(var(--pharmacy-rgb))', 'rgb(var(--surface-rgb))', 'rgb(var(--pharmacy-tint-rgb))'];
@endphp
<svg {{ $attributes->merge(['class' => 'shrink-0']) }} viewBox="0 0 120 120" role="img" aria-label="Pharmaco">
    <rect width="120" height="120" rx="28" style="fill: {{ $tile }}" />
    <g style="fill: {{ $letter }}">
        <rect x="33" y="20" width="15" height="64" rx="7.5" />
        <path d="M40.5 20 H64 a25 25 0 0 1 0 50 H40.5 v-13 H64 a12 12 0 0 0 0 -24 H40.5 Z" />
        <rect x="27" y="92" width="66" height="5" rx="2.5" />
        <rect x="27" y="101" width="66" height="5" rx="2.5" />
    </g>
    <g style="fill: {{ $cross }}">
        <rect x="58.5" y="38" width="5" height="14" rx="1.2" />
        <rect x="54" y="42.5" width="14" height="5" rx="1.2" />
    </g>
</svg>
