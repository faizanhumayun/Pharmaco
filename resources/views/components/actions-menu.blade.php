@props(['label' => 'More actions'])

{{--
    Three dots that open a short list of actions, for a row of a list or the
    band of a page:

        <x-actions-menu>
            <a href="…" role="menuitem" class="block px-3 py-2 text-sm …">Import price list</a>
            <form method="POST" action="…">@csrf <button role="menuitem" …>Mark as inactive</button></form>
        </x-actions-menu>

    The menu is placed against the button with fixed positioning, so a table
    that scrolls sideways does not cut it off; it opens upward when the foot
    of the window is nearer than the menu is tall, and closes on a click
    elsewhere, Escape, or the page scrolling. The dots are the dropdowns' own
    (resources/js/kebab-select.js), so the two read as one thing.
--}}
<div class="relative inline-block text-left"
     x-data="{
        open: false,
        top: 0,
        left: 0,
        toggle() {
            if (this.open) return this.open = false;
            this.open = true;
            this.$nextTick(() => {
                const at = this.$refs.button.getBoundingClientRect();
                const menu = this.$refs.menu;
                const up = window.innerHeight - at.bottom < menu.offsetHeight + 12 && at.top > menu.offsetHeight;
                this.top = up ? at.top - menu.offsetHeight - 4 : at.bottom + 4;
                this.left = Math.max(8, Math.min(at.right - menu.offsetWidth, window.innerWidth - menu.offsetWidth - 8));
            });
        },
     }"
     x-on:click.outside="open = false"
     x-on:keydown.escape.window="open = false"
     x-on:scroll.window="open = false">
    <button type="button" x-ref="button" x-on:click="toggle()" aria-haspopup="menu" :aria-expanded="open"
            title="{{ $label }}" aria-label="{{ $label }}"
            class="rounded-md p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-900 focus:outline-none focus:ring-1 focus:ring-emerald-600">
        <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <circle cx="10" cy="4" r="1.6" /><circle cx="10" cy="10" r="1.6" /><circle cx="10" cy="16" r="1.6" />
        </svg>
    </button>

    <div x-ref="menu" x-show="open" x-cloak role="menu" x-on:click="open = false"
         :style="`top: ${top}px; left: ${left}px`"
         class="fixed z-[90] min-w-[12rem] overflow-hidden rounded-lg border border-gray-200 bg-white py-1 text-left shadow-lg">
        {{ $slot }}
    </div>
</div>
