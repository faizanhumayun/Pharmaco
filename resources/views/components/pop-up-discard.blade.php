{{-- Asked before an entry window with something typed in it is closed.
     Used inside the window's own component, which holds `discarding`. --}}
<div x-show="discarding" x-cloak role="alert"
     class="flex flex-wrap items-center justify-between gap-3 border-t border-amber-200 bg-amber-50 px-5 py-3">
    <p class="text-sm font-medium text-amber-900">Close without saving? What you typed will be lost.</p>
    <div class="flex items-center gap-2">
        <button type="button" x-ref="keep" x-on:click="keepTyping()"
                class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">Keep typing</button>
        <button type="button" x-on:click="close()"
                class="rounded-md bg-red-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-red-700">Close</button>
    </div>
</div>
