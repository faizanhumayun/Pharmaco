{{-- What this company was already owed when the business started here. --}}
<x-modal name="opening-due" maxWidth="md" :show="$errors->openingDue->isNotEmpty() || request()->boolean('pending')" focusable>
    <form method="POST" action="{{ route('businesses.companies.opening-due', [$business, $company]) }}" class="p-6"
          x-data="{ how: @js(old('due_how', $unnamedDue->isPositive() ? 'named' : 'add')) }">
        @csrf
        <h2 class="text-lg font-semibold text-gray-900">Pending amount for {{ $company->name }}</h2>
        <p class="mt-1 text-sm text-gray-600">
            What you already owed this company when you started using Pharmaco. New bills are added by Add stock, not here.
        </p>

        <fieldset class="mt-4 space-y-2 text-sm text-gray-900">
            <legend class="sr-only">What to do</legend>
            @if ($unnamedDue->isPositive())
                <label class="flex items-start gap-2">
                    <input type="radio" name="due_how" value="named" x-model="how" class="mt-0.5 border-gray-300 text-emerald-700 focus:ring-emerald-600">
                    <span>It is part of the Rs. <span class="font-mono tabular-nums">{{ $unnamedDue->format() }}</span> already in the books as owed, without a company name</span>
                </label>
            @endif
            <label class="flex items-start gap-2">
                <input type="radio" name="due_how" value="add" x-model="how" class="mt-0.5 border-gray-300 text-emerald-700 focus:ring-emerald-600">
                <span>Add to what we owe</span>
            </label>
            @if ($openingDue->isPositive())
                <label class="flex items-start gap-2">
                    <input type="radio" name="due_how" value="reduce" x-model="how" class="mt-0.5 border-gray-300 text-emerald-700 focus:ring-emerald-600">
                    <span>Take off, because too much was added (Rs. <span class="font-mono tabular-nums">{{ $openingDue->format() }}</span> added so far)</span>
                </label>
            @endif
        </fieldset>

        <div class="mt-4">
            <x-input-label for="due_amount" value="Amount" />
            <input id="due_amount" name="due_amount" type="text" inputmode="decimal" required value="{{ old('due_amount') }}" placeholder="0.00"
                   class="mt-1 block w-full rounded-md border-gray-300 text-right font-mono text-lg font-semibold tabular-nums shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
            <x-input-error :messages="$errors->openingDue->get('due_amount')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="due_note" value="Note (optional)" />
            <x-text-input id="due_note" name="due_note" type="text" maxlength="120" class="mt-1 block w-full" :value="old('due_note')" placeholder="Old bill numbers" />
        </div>

        <p class="mt-4 text-xs text-gray-500" x-show="how === 'add'">It is taken off your investment. No cash moves. Pay it later with Pay this company.</p>
        <p class="mt-4 text-xs text-gray-500" x-show="how === 'reduce'" x-cloak>It goes back to your investment. No cash moves.</p>
        <p class="mt-4 text-xs text-gray-500" x-show="how === 'named'" x-cloak>The total owed does not change. This part gets the company's name.</p>

        <div class="mt-5 flex items-center justify-end gap-3">
            <button type="button" x-on:click="$dispatch('close-modal', 'opening-due')"
                    class="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
            <button type="submit" class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Save</button>
        </div>
    </form>
</x-modal>
