{{--
    A generic name box that suggests the ones already in the catalogue as it
    is typed: Amox… offers Amoxicillin, and how many products carry it. Pick
    one with the mouse or Up/Down and Enter, or go on typing a new one.

    In a plain form, give it a name and a value:
        <x-generic-name-input :business="$business" id="generic_name" name="generic_name" :value="$product->generic_name" />

    Inside another Alpine component, bind it like an input instead:
        <x-generic-name-input :business="$business" id="new_product_generic" x-model="draft.generic_name" />
--}}
@props(['business', 'id', 'name' => null, 'value' => '', 'placeholder' => 'e.g. Amoxicillin',
    // The id of the strength box on the same form: picking "Amoxicillin · 250mg" fills it.
    'strengthField' => null])

<div x-data="genericName({ url: @js(route('businesses.products.generic-names', $business)), value: @js((string) $value), strengthField: @js($strengthField) })"
     x-modelable="value" {{ $attributes->whereStartsWith('x-model') }}
     class="relative" x-on:click.outside="open = false">
    <input id="{{ $id }}" @if ($name) name="{{ $name }}" @endif x-ref="box" type="text" autocomplete="off" maxlength="255"
           x-model="value" x-on:input="lookUp()" x-on:focus="lookUp()"
           x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
           x-on:keydown.enter="if (open && at >= 0) { $event.preventDefault(); pick(found[at]) }"
           x-on:keydown.escape="open = false" x-on:keydown.tab="open = false"
           placeholder="{{ $placeholder }}" role="combobox" :aria-expanded="open" aria-autocomplete="list" aria-controls="{{ $id }}-list"
           {{ $attributes->whereDoesntStartWith('x-model')->merge(['class' => 'mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-600 focus:ring-emerald-600']) }}>

    <ul id="{{ $id }}-list" x-show="open && found.length > 0" x-cloak role="listbox"
        class="absolute z-[70] mt-1 max-h-64 w-full overflow-y-auto rounded-md border border-gray-200 bg-white py-1 text-sm shadow-lg">
        <template x-for="(item, i) in found" :key="item.name + '|' + (item.strength || '')">
            <li role="option" :aria-selected="at === i" x-on:mousedown.prevent="pick(item)" x-on:mouseenter="at = i"
                :class="at === i ? 'bg-emerald-50 text-emerald-900' : 'text-gray-900'"
                class="flex cursor-pointer items-baseline justify-between gap-3 px-3 py-1.5">
                <span class="truncate"><span x-text="item.name"></span><span x-show="item.strength" class="font-medium text-emerald-800" x-text="' · ' + item.strength"></span></span>
                <span class="shrink-0 text-xs text-gray-500" x-text="item.products + (item.products === 1 ? ' product' : ' products')"></span>
            </li>
        </template>
    </ul>
</div>

@once
    @push('scripts')
        <script>
            function genericName({ url, value, strengthField }) {
                return {
                    value,
                    found: [],
                    open: false,
                    at: -1,
                    timer: null,
                    asked: 0,

                    /** Asks once typing pauses; only the latest answer is kept. */
                    lookUp() {
                        clearTimeout(this.timer);
                        const typed = String(this.value || '').trim();

                        if (typed === '') {
                            this.found = [];
                            this.open = false;
                            return;
                        }

                        this.timer = setTimeout(async () => {
                            const ticket = ++this.asked;

                            try {
                                const response = await fetch(url + '?q=' + encodeURIComponent(typed), {
                                    headers: { 'Accept': 'application/json' },
                                    credentials: 'same-origin',
                                });
                                const names = response.ok ? await response.json() : [];

                                if (ticket !== this.asked) return;

                                // Nothing to offer when what is typed is already the one name.
                                this.found = names.filter(n => n.name.toLowerCase() !== typed.toLowerCase() || names.length > 1 || n.strength);
                                this.at = -1;
                                this.open = document.activeElement === this.$refs.box;
                            } catch {
                                this.found = [];
                            }
                        }, 200);
                    },

                    move(step) {
                        if (! this.open || this.found.length === 0) return;
                        this.at = (this.at + step + this.found.length) % this.found.length;
                    },

                    pick(item) {
                        this.value = item.name;

                        // The strength goes in its own box, where the form reads it.
                        const box = strengthField && document.getElementById(strengthField);
                        if (box && item.strength) {
                            box.value = item.strength;
                            box.dispatchEvent(new Event('input', { bubbles: true }));
                        }

                        this.open = false;
                        this.at = -1;
                    },
                };
            }
        </script>
    @endpush
@endonce
