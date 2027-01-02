{{--
    Adding a customer, from wherever you happen to be.

    Opened by name: $dispatch('open-drawer', 'add-pharmacy'). It saves without
    leaving the page, because at the counter the page holds a half-written
    bill. When it saves it announces the new customer as a `pharmacy-added`
    event; the counter selects it, the pharmacies page reloads to show it.

    $afterAdd — 'select' (stay, announce) or 'reload' (show the new row).
--}}
@props(['afterAdd' => 'reload'])
@php($mayOwe = auth()->user()->can('recordOwnerEquity', $business))
@php($unnamedDue = $mayOwe ? app(\App\Domain\Market\Actions\RecordCustomerOpening::class)->unnamed($business) : \App\Support\Money::zero())

<x-drawer name="add-pharmacy" title="Add a customer"
          subtitle="A pharmacy or store you sell to. It gets its own ledger, so its pending amount is tracked separately.">
    <form id="add-pharmacy-form" class="space-y-4"
          x-data="addPharmacy({ url: @js(route('businesses.pharmacies.store', $business)), after: @js($afterAdd), how: @js($unnamedDue->isPositive() ? 'named' : 'add') })"
          x-on:submit.prevent="submit()">
        <div>
            <x-input-label for="pharmacy_name" value="Name" />
            <x-text-input id="pharmacy_name" x-model="form.name" type="text" class="mt-1 block w-full"
                          placeholder="e.g. AL SHIFA MEDICAL STORE" required maxlength="160" />
            <p class="mt-1 text-xs text-red-600" x-show="errors.name" x-cloak x-text="errors.name?.[0]"></p>
        </div>

        <div class="grid grid-cols-2 gap-3">
            <div>
                <x-input-label for="pharmacy_area" value="Area" />
                <x-text-input id="pharmacy_area" x-model="form.area" type="text" class="mt-1 block w-full"
                              placeholder="Bahtar" maxlength="120" />
            </div>
            <div>
                <x-input-label for="pharmacy_phone" value="Phone" />
                <x-text-input id="pharmacy_phone" x-model="form.phone" type="text" class="mt-1 block w-full"
                              placeholder="0300 1234567" maxlength="40" />
            </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
            <div>
                <x-input-label for="pharmacy_contact" value="Contact person" />
                <x-text-input id="pharmacy_contact" x-model="form.contact" type="text" class="mt-1 block w-full" maxlength="120" />
            </div>
            <div>
                <x-input-label for="pharmacy_credit_days" value="Credit days" />
                <x-text-input id="pharmacy_credit_days" x-model="form.credit_days" type="number" min="0" max="365"
                              class="mt-1 block w-full" placeholder="0" />
            </div>
        </div>

        {{-- What they owed before they were entered here. It goes onto the
             owner's investment, so only the owner is asked. --}}
        @if ($mayOwe)
            <div>
                <x-input-label for="pharmacy_pending" value="Pending amount (optional)" />
                <x-text-input id="pharmacy_pending" x-model="form.pending_amount" type="text" inputmode="decimal"
                              class="mt-1 block w-full text-right font-mono tabular-nums" placeholder="0.00" maxlength="20" />
                <p class="mt-1 text-xs text-red-600" x-show="errors.pending_amount" x-cloak x-text="errors.pending_amount?.[0]"></p>
                <p class="mt-1 text-xs text-gray-500">What this customer already owes you from before. It is not counted as a sale.</p>
                @if ($unnamedDue->isPositive())
                    <div class="mt-2 space-y-1.5 text-sm text-gray-900" x-show="form.pending_amount.trim() !== ''" x-cloak>
                        <label class="flex items-start gap-2">
                            <input type="radio" value="named" x-model="form.pending_how" class="mt-0.5 border-gray-300 text-emerald-700 focus:ring-emerald-600">
                            <span>Part of the Rs. <span class="font-mono tabular-nums">{{ $unnamedDue->format() }}</span> already in the books as pending, without a customer name</span>
                        </label>
                        <label class="flex items-start gap-2">
                            <input type="radio" value="add" x-model="form.pending_how" class="mt-0.5 border-gray-300 text-emerald-700 focus:ring-emerald-600">
                            <span>Not in the books yet. Add it</span>
                        </label>
                    </div>
                @endif
            </div>
        @endif

        {{-- Both printed under "Bill to" on the A4 invoice; the till slip prints the licence. --}}
        <div>
            <x-input-label for="pharmacy_address" value="Address" />
            <x-text-input id="pharmacy_address" x-model="form.address" type="text" class="mt-1 block w-full"
                          placeholder="Shop, market, town" maxlength="255" />
        </div>

        <div>
            <x-input-label for="pharmacy_licence" value="Licence number" />
            <x-text-input id="pharmacy_licence" x-model="form.drug_licence_no" type="text" class="mt-1 block w-full"
                          placeholder="01-374-0006-1004839" maxlength="60" />
            <p class="mt-1 text-xs text-gray-500">Printed on this customer's bills.</p>
            <p class="mt-1 text-xs text-red-600" x-show="errors.drug_licence_no" x-cloak x-text="errors.drug_licence_no?.[0]"></p>
        </div>

        <div>
            <x-input-label for="pharmacy_code" value="Code" />
            <x-text-input id="pharmacy_code" x-model="form.code" type="text" class="mt-1 block w-full"
                          placeholder="Optional. Your own reference" maxlength="40" />
        </div>

        <p class="text-xs text-gray-500">
            When the first customer is added, the existing market total is moved to an "Unallocated"
            ledger by a recorded transfer. Past records are not changed.
        </p>

        <p class="text-sm text-red-600" x-show="failed" x-cloak x-text="failed"></p>
    </form>

    <x-slot name="footer">
        <div class="flex items-center justify-end gap-3">
            <button type="button" x-on:click="$dispatch('close')"
                    class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                Cancel
            </button>
            <button type="submit" form="add-pharmacy-form"
                    class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">
                Add customer
            </button>
        </div>
    </x-slot>
</x-drawer>

@once
    @push('scripts')
        <script>
            function addPharmacy({ url, after, how }) {
                const blank = () => ({ name: '', area: '', phone: '', contact: '', credit_days: '', code: '', address: '', drug_licence_no: '', pending_amount: '', pending_how: how });

                return {
                    form: blank(),
                    errors: {},
                    failed: '',
                    saving: false,

                    async submit() {
                        if (this.saving) return;
                        this.saving = true;
                        this.errors = {};
                        this.failed = '';

                        try {
                            const response = await fetch(url, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                                },
                                body: JSON.stringify(this.form),
                            });

                            if (response.status === 422) {
                                this.errors = (await response.json()).errors ?? {};
                                return;
                            }

                            if (! response.ok) {
                                this.failed = 'The customer could not be saved. Try again.';
                                return;
                            }

                            const pharmacy = await response.json();

                            if (after === 'reload') {
                                window.location.reload();
                                return;
                            }

                            // Hand the new customer to whatever opened this.
                            window.dispatchEvent(new CustomEvent('pharmacy-added', { detail: pharmacy }));
                            this.form = blank();
                            this.$dispatch('close-drawer', 'add-pharmacy');
                        } finally {
                            this.saving = false;
                        }
                    },
                };
            }
        </script>
    @endpush
@endonce
