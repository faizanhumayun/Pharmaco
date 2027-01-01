{{-- A payment entered wrongly, put right on the day it was made. --}}
<x-modal name="change-payment" maxWidth="md" :show="$errors->payment->isNotEmpty()" focusable>
    <form method="POST" action="{{ route('businesses.companies.payments.update', [$business, $company]) }}" class="p-6"
          x-data="{
              was: @js(['on' => old('paid_on', ''), 'date' => old('paid_on') ? \Illuminate\Support\Carbon::parse(old('paid_on'))->format('j M Y') : '', 'amount' => old('was_amount', ''), 'reference' => old('was_reference', '')]),
              amount: @js(old('new_amount', '')),
              reference: @js(old('new_reference', '')),
              sure: false,
          }"
          x-on:change-payment.window="was = $event.detail; amount = was.amount; reference = was.reference === 'Payment' ? '' : was.reference; sure = false; $dispatch('open-modal', 'change-payment')">
        @csrf
        @method('PUT')
        <input type="hidden" name="paid_on" :value="was.on">
        <input type="hidden" name="was_amount" :value="was.amount">
        <input type="hidden" name="was_reference" :value="was.reference">

        <h2 class="text-lg font-semibold text-gray-900">Change a payment to {{ $company->name }}</h2>
        <p class="mt-1 text-sm text-gray-600">
            Rs. <span class="font-mono tabular-nums" x-text="Number(was.amount).toLocaleString('en-US', { minimumFractionDigits: 2 })"></span>
            paid on <span x-text="was.date"></span>
        </p>

        <div class="mt-4">
            <x-input-label for="new_amount" value="Correct amount" />
            <input id="new_amount" name="new_amount" type="text" inputmode="decimal" x-model="amount" x-on:input="sure = false" x-on:focus="$el.select()"
                   class="mt-1 block w-full rounded-md border-gray-300 text-right font-mono text-lg font-semibold tabular-nums shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
            <x-input-error :messages="$errors->payment->all()" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="new_reference" value="Reference (optional)" />
            <x-text-input id="new_reference" name="new_reference" type="text" maxlength="60" class="mt-1 block w-full" x-model="reference" />
        </div>

        <p class="mt-4 text-xs text-gray-500">
            The cash and the pending balance of that day are corrected. The old figure stays under Show corrections.
        </p>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
            {{-- Pressed twice, so a payment is not taken off by a slip. --}}
            <button x-bind:type="sure ? 'submit' : 'button'" x-bind:name="sure ? 'remove' : null" value="1"
                    x-on:click="if (! sure) { $event.preventDefault(); sure = true }"
                    class="rounded-md px-3 py-2 text-sm font-semibold"
                    :class="sure ? 'bg-red-600 text-white hover:bg-red-700' : 'text-red-700 hover:bg-red-50'"
                    x-text="sure ? 'Yes, remove it' : 'Remove payment'"></button>
            <span class="flex items-center gap-3">
                <button type="button" x-on:click="$dispatch('close-modal', 'change-payment')"
                        class="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                <button type="submit" class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Save</button>
            </span>
        </div>
    </form>
</x-modal>
