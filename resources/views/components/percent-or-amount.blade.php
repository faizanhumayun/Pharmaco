{{--
    One box for a figure that can be typed as a percentage or in rupees, with
    the two choices beside it. Changing the choice keeps what was typed: it is
    usually noticed after the number, not before.

    model and by are Alpine names on the page: the text typed, and 'percent'
    or 'amount'. changed runs after either of them changes.
--}}
@props(['model', 'by', 'changed' => '', 'label', 'id' => null])

<span {{ $attributes->merge(['class' => 'inline-flex items-stretch overflow-hidden rounded-lg border border-slate-300 bg-white focus-within:border-emerald-700 focus-within:ring-1 focus-within:ring-emerald-600']) }}>
    <input @if ($id) id="{{ $id }}" @endif x-model="{{ $model }}" x-on:input="{{ $changed }}" type="text" inputmode="decimal" placeholder="0" aria-label="{{ $label }}"
           class="block w-24 border-0 bg-transparent px-2 py-2 text-right font-mono text-base tabular-nums text-slate-900 focus:ring-0">
    @foreach (['percent' => ['%', 'As a percentage'], 'amount' => ['Rs.', 'As an amount in rupees']] as $value => [$sign, $title])
        <button type="button" x-on:click="{{ $by }} = '{{ $value }}'; {{ $changed }}" title="{{ $title }}"
                :aria-pressed="{{ $by }} === '{{ $value }}'"
                :class="{{ $by }} === '{{ $value }}' ? 'bg-emerald-700 text-white' : 'bg-slate-50 text-slate-600 hover:bg-slate-100'"
                class="border-l border-slate-300 px-2.5 font-mono text-sm font-semibold">{{ $sign }}</button>
    @endforeach
</span>
