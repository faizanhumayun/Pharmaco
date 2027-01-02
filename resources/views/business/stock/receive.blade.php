{{--
    Recording a delivery that never had an order form.

    Pick who it came from, tick through what was in the van, and put the
    invoice on it. Behind the scenes this is an ordinary order marked sent and
    received at once — the order was placed, just on the telephone — so the
    goods, the invoice and the trail are identical to every other delivery.
--}}
{{-- Laid out like the till — a screen stood at and worked through — but in
     blue (mode="receiving"), so stock coming in never looks like a sale. --}}
@php($label = 'font-mono text-[11px] uppercase tracking-widest')
@php($many = $business->sellsLoose() ? 'packs' : $business->unit()->many())
@php($cols = $business->sellsAtMrp()
    ? 'grid-cols-[minmax(9rem,1fr)_5rem_4.5rem_9.5rem_6rem_6rem_6rem_1.75rem]'
    : 'grid-cols-[minmax(9rem,1fr)_5rem_4.5rem_9.5rem_6rem_5.5rem_6rem_6rem_1.75rem]')
{{-- The product's name always keeps room to be read (9rem at least); on a
     window too narrow for every column the lines scroll sideways inside
     their panel instead of crushing the name to nothing. --}}
<x-pos-layout :business="$business" title="Receive stock" mode="receiving">
    <div class="flex h-full flex-col" x-data="delivery({
        products: @js($products),
    })" x-on:keydown.window.f2.prevent="$refs.search?.focus()" x-on:keydown.window.f9.prevent="leavingTo || save()"
       x-on:keydown.window.escape="leavingTo = ''"
       x-on:product-added.window="productAdded($event.detail)"
       x-on:company-added.window="companyAdded($event.detail)">

        <header class="flex shrink-0 flex-wrap items-center justify-between gap-x-6 gap-y-2 bg-slate-900 md:flex-nowrap px-4 py-3 text-white sm:px-6">
            <div class="flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-emerald-600 text-sm font-bold text-white">In</span>
                <div>
                    <p class="text-lg font-semibold leading-tight">{{ $business->name }}</p>
                    <p class="text-xs text-slate-400">Receiving stock · {{ auth()->user()->name }}</p>
                </div>
            </div>

            <div class="text-center">
                <p class="{{ $label }} text-slate-400">{{ $today->format('D d M Y') }}</p>
                <p class="font-mono text-xl font-semibold leading-tight tabular-nums" x-text="clock">&nbsp;</p>
            </div>

            <div class="text-center">
                <p class="{{ $label }} text-slate-400">This delivery</p>
                <p class="font-mono text-xl font-semibold leading-tight tabular-nums"
                   x-text="lines.length + (lines.length === 1 ? ' item' : ' items') + ' · ' + totalPacks + ' {{ $many }}'"></p>
            </div>

            <p class="line-clamp-2 hidden min-w-0 max-w-sm flex-1 text-xs leading-snug text-slate-400 md:block">
                Use this for goods received without an order. They are added to stock and to today's entry as an invoice.
            </p>

            <div class="flex shrink-0 items-center gap-3 whitespace-nowrap">
                @can('verifyStock', $business)
                    <a href="{{ route('businesses.stock.index', $business) }}" x-on:click="askLeave($event)"
                       class="rounded-lg border border-slate-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">
                        Back to stock
                    </a>
                @endcan
                <a href="{{ route('businesses.show', $business) }}" x-on:click="askLeave($event)"
                   class="rounded-lg border border-slate-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">
                    Exit
                </a>
            </div>
        </header>

        @if ($dayClosed)
            <div class="shrink-0 bg-red-600 px-4 py-2 text-center text-sm font-medium text-white sm:px-6">
                {{ $today->format('l j F Y') }} is closed. An invoice cannot be added to it. Reopen the day from its closing page first.
            </div>
        @endif

        {{-- An unfinished delivery brought back, and entries just cleared,
             which can still be put back. --}}
        <div x-show="mayBeSaved" x-cloak role="alert"
             class="flex shrink-0 flex-wrap items-center justify-center gap-x-4 gap-y-1 bg-red-600 px-4 py-2 text-sm font-medium text-white sm:px-6">
            <span x-text="'This delivery was being saved when the page closed. Check Orders for invoice ' + (invoiceNo || '(no number)') + ' before saving it again, so it is not added to stock twice.'"></span>
            <button type="button" x-on:click="mayBeSaved = false"
                    class="rounded-md bg-white px-2.5 py-1 text-xs font-semibold text-red-700 hover:bg-red-50">I have checked</button>
        </div>
        <div x-show="notice" x-cloak role="status"
             class="flex shrink-0 flex-wrap items-center justify-center gap-x-4 gap-y-1 border-b border-emerald-300 bg-emerald-50 px-4 py-2 text-sm font-medium text-emerald-900 sm:px-6">
            <span x-text="notice"></span>
            <button type="button" x-on:click="notice = ''"
                    class="rounded-md border border-emerald-700 px-2.5 py-1 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">OK</button>
        </div>
        <div x-show="removed" x-cloak role="status"
             class="flex shrink-0 flex-wrap items-center justify-center gap-x-4 gap-y-1 border-b border-amber-300 bg-amber-50 px-4 py-2 text-sm font-medium text-amber-900 sm:px-6">
            <span x-text="removed ? removed.lines.length + (removed.lines.length === 1 ? ' item was' : ' items were') + ' removed' + removed.why + '.' : ''"></span>
            <button type="button" x-on:click="putBack()"
                    class="rounded-md bg-amber-700 px-2.5 py-1 text-xs font-semibold text-white hover:bg-amber-800">Put them back</button>
            <button type="button" x-on:click="removed = null"
                    class="text-xs font-semibold underline">Dismiss</button>
        </div>

        {{-- The company was changed with items on the screen. They stay with the
             company they were entered under, unless that was the mistake. --}}
        <div x-show="moved && lines.length === 0" x-cloak role="status"
             class="flex shrink-0 flex-wrap items-center justify-center gap-x-4 gap-y-1 border-b border-amber-300 bg-amber-50 px-4 py-2 text-sm font-medium text-amber-900 sm:px-6">
            <span x-text="moved ? count(moved.items) + ' kept for later under ' + moved.company + '.' : ''"></span>
            <button type="button" x-on:click="moveHere()"
                    class="rounded-md bg-amber-700 px-2.5 py-1 text-xs font-semibold text-white hover:bg-amber-800">Wrong company? Move them here</button>
            <button type="button" x-on:click="moved = null"
                    class="text-xs font-semibold underline">Dismiss</button>
        </div>
        {{-- Somebody else has begun one for this company: perhaps the same bill. --}}
        <template x-for="other in others.filter(o => companyId && o.companyId === String(companyId))" :key="other.id">
            <div role="status" class="shrink-0 border-b border-amber-300 bg-amber-50 px-4 py-2 text-center text-sm font-medium text-amber-900 sm:px-6"
                 x-text="other.name + ' has an unfinished delivery for this company, ' + count(other.items) + '. Check that it is not the same bill.'"></div>
        </template>

        {{-- "Put into stock", or why it was refused, as a toast. --}}
        <x-flash any />

        <form method="POST" action="{{ route('businesses.stock.receive.store', $business) }}"
              class="flex min-h-0 flex-1 flex-col" x-ref="form" x-on:submit.prevent="save()">
            @csrf

            <div class="till-panes grid min-h-0 flex-1 grid-cols-1 gap-4 p-4 md:grid-cols-[minmax(0,3.2fr)_minmax(0,8fr)] sm:px-6">

                {{-- The whole catalogue, browsable the way the order form's is: you
                     check a delivery against a list, not by remembering names. --}}
                <section class="flex min-h-0 flex-col overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                    <div class="shrink-0 space-y-3 border-b border-slate-200 p-4">
                        {{-- Who it came from: their products head the list below. --}}
                        <div class="flex items-center gap-3">
                            <label for="company_id" class="{{ $label }} shrink-0 text-slate-500">Company</label>
                            <div class="min-w-0 flex-1">
                                <select id="company_id" name="company_id" x-ref="company" x-model="companyId" required data-search
                                        class="block w-full rounded-lg border-slate-300 py-2.5 text-base font-semibold text-slate-900 focus:border-emerald-700 focus:ring-emerald-600">
                                    <option value="">Select company…</option>
                                    @foreach ($companies as $company)
                                        <option value="{{ $company->id }}" @selected((string) $company->id === (string) old('company_id', $companyId))>{{ $company->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            {{-- A supplier not in the list yet: added here, and chosen. --}}
                            @can('configure', $business)
                                <button type="button" x-on:click="$dispatch('add-company')" title="Add a company that is not in the list"
                                        class="shrink-0 rounded-lg border border-emerald-700 px-3 py-2.5 text-sm font-medium text-emerald-700 hover:bg-emerald-50">
                                    Add company
                                </button>
                            @endcan
                        </div>

                        <div class="relative">
                            <svg class="pointer-events-none absolute left-4 top-1/2 h-5 w-5 -translate-y-1/2 text-slate-500"
                                 viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <circle cx="9" cy="9" r="6" /><path d="M14 14l4 4" stroke-linecap="round" />
                            </svg>
                            <input x-ref="search" x-model="query" type="text" autocomplete="off" :disabled="! companyId"
                                   x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                                   x-on:focus="$el.select()"
                                   x-on:keydown.enter.prevent="addHighlighted()" x-on:keydown.escape="query = ''"
                                   placeholder="Search by brand, generic or code"
                                   class="block w-full rounded-lg border-2 border-emerald-700 py-3 pl-12 pr-16 text-base placeholder:text-slate-400 focus:border-emerald-700 focus:ring-2 focus:ring-emerald-600/30 disabled:border-slate-300 disabled:bg-slate-50">
                            <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 rounded border border-slate-300 px-1.5 py-0.5 font-mono text-xs text-slate-500">F2</span>
                        </div>

                        <p class="flex items-center justify-between text-sm text-slate-600">
                            <span x-show="companyId" x-cloak>
                                <span x-text="found.all.length.toLocaleString('en-US')"></span> products
                                <span x-text="'· ' + found.own.toLocaleString('en-US') + ' from this company'"></span>
                            </span>
                            <span x-show="! companyId">Products</span>
                            <button type="button" x-show="companyId" x-cloak x-on:click="openNew()"
                                    class="font-medium text-emerald-700 hover:text-emerald-800">
                                Add new product
                            </button>
                        </p>
                    </div>

                    <div class="till-rows min-h-0 flex-1 overflow-y-auto" x-ref="list">
                        <p x-show="! companyId" class="px-4 py-10 text-center text-sm text-slate-500">
                            Select a company to see the products.
                        </p>

                        {{-- Up and Down in the search box move the lit row; Enter
                             puts it on the delivery, as on the till. --}}
                        <template x-for="(product, i) in shown" :key="product.id">
                            <div data-row x-on:mouseenter="highlight = i" :class="highlight === i ? 'bg-emerald-50' : ''"
                                 class="grid w-full grid-cols-[minmax(0,1fr)_auto_6rem_2.75rem] items-center gap-3 border-b border-slate-200 px-4 py-2.5 last:border-0">
                                <button type="button" x-on:click="add(product)" class="min-w-0 text-left">
                                    <span class="block break-words text-base font-medium leading-snug text-slate-900" x-text="product.name"></span>
                                    <span x-show="product.generic" x-cloak class="block truncate text-xs italic text-slate-600" x-text="product.generic"></span>
                                    <span class="block truncate font-mono text-xs text-slate-500" x-text="product.code || '—'"></span>
                                    {{-- Filed under another company: the same goods,
                                         bought here this time. --}}
                                    <span x-show="! ownProduct(product)" x-cloak
                                          class="block text-xs text-slate-500"
                                          x-text="'Usual supplier: ' + (product.company || 'another company')"></span>
                                </button>
                                <span class="{{ $label }} font-semibold text-emerald-700" x-show="onDelivery(product.id)" x-cloak
                                      x-text="onDelivery(product.id) + ' on delivery'"></span>
                                <span x-show="! onDelivery(product.id)"></span>
                                <button type="button" x-on:click="add(product)" title="Last cost"
                                        class="text-right font-mono text-sm font-semibold tabular-nums text-slate-900"
                                        x-text="'Rs. ' + money(product.rate)"></button>
                                <button type="button" x-on:click="add(product)" :title="'Add ' + product.name"
                                        class="flex h-11 w-11 items-center justify-center justify-self-end rounded-lg bg-emerald-700 text-xl font-semibold leading-none text-white hover:bg-emerald-800">+</button>
                            </div>
                        </template>

                        <p x-show="found.all.length > shown.length" x-cloak class="px-4 py-4 text-center text-sm text-slate-500">
                            Showing the first <span x-text="shown.length"></span>. Search to find the others.
                        </p>

                        <p x-show="companyId && shown.length === 0" x-cloak class="px-4 py-10 text-center text-sm text-slate-500">
                            No products found.
                            <button type="button" x-on:click="openNew()"
                                    class="font-medium text-emerald-700 hover:text-emerald-800">Add as a new product</button>
                        </p>
                    </div>
                </section>

                {{-- What is going into stock. --}}
                <section class="flex min-h-0 flex-col overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                    {{-- The invoice it arrived on. --}}
                    <div class="flex shrink-0 flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3 md:flex-nowrap">
                        <p class="flex shrink-0 items-baseline gap-3 whitespace-nowrap">
                            <span class="{{ $label }} text-slate-500">Delivery</span>
                            <span class="font-mono text-xl font-semibold tabular-nums text-emerald-700">{{ $today->format('d M Y') }}</span>
                        </p>
                        <label class="ml-auto flex min-w-0 max-w-sm flex-1 items-center gap-3">
                            <span class="{{ $label }} shrink-0 whitespace-nowrap text-slate-500">Invoice no.</span>
                            <input id="invoice_no" name="invoice_no" type="text" x-model="invoiceNo" x-ref="invoice" :required="! opening"
                                   :placeholder="opening ? 'Optional for opening stock' : 'Required. On supplier bill'" title="As printed on the supplier bill" maxlength="60"
                                   :class="tried && needsInvoice ? 'border-red-500 bg-red-50' : (lines.length > 0 && needsInvoice ? 'border-amber-400 bg-amber-50' : 'border-slate-300')"
                                   :aria-invalid="tried && needsInvoice"
                                   class="block w-full min-w-0 rounded-lg py-2 font-mono text-sm placeholder:font-sans focus:border-emerald-700 focus:ring-emerald-600">
                        </label>
                        <label class="flex min-w-0 max-w-sm flex-1 items-center gap-3">
                            <span class="{{ $label }} shrink-0 text-slate-500">Note</span>
                            <input id="notes" name="notes" type="text" x-model="notes" placeholder="e.g. Ordered by phone" maxlength="255"
                                   class="block w-full min-w-0 rounded-lg border-slate-300 py-2 text-sm focus:border-emerald-700 focus:ring-emerald-600">
                        </label>
                    </div>

                    {{-- The column headings and the lines move sideways together
                         when the window is too narrow for all of them. --}}
                    <div class="flex min-h-0 flex-1 flex-col overflow-x-auto">
                    <div class="flex min-h-0 flex-1 flex-col {{ $business->sellsAtMrp() ? 'min-w-[56rem]' : 'min-w-[62rem]' }}">
                    <div class="{{ $label }} {{ $cols }} grid shrink-0 items-center gap-3 border-y border-slate-200 bg-slate-50 px-4 py-2.5 text-slate-600">
                        <span>Product</span>
                        <span>Pack size</span>
                        <span class="text-center">Qty</span>
                        <span>Expiry · batch</span>
                        <span class="text-right">Cost</span>
                        @unless ($business->sellsAtMrp())
                            <span class="text-right">{{ $sellLabel }}</span>
                        @endunless
                        <span class="text-right">MRP</span>
                        <span class="text-right">Total</span>
                        <span></span>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto" x-ref="delivery">
                        {{-- One row per batch. A product that came in two batches
                             has two rows: the first carries its name and pack;
                             the ones under it carry their own quantity, expiry
                             and batch number, and their own prices where those
                             differ from the first. --}}
                        <template x-for="(line, i) in lines" :key="line.key">
                            {{-- The line just added is scrolled to and held in
                                 colour for a moment, as on the till, so a long
                                 delivery never swallows what was just picked. --}}
                            {{-- Enter walks the row: pack → packs → expiry → batch →
                                 rate → MRP, then back to the search. --}}
                            <div :data-line="line.key" :class="[flash === line.key ? 'bg-emerald-50' : '', line.extra ? 'bg-slate-50/70' : '']"
                                 x-on:keydown.enter="nextField($event)"
                                 class="{{ $cols }} grid items-center gap-3 border-b border-slate-200 px-4 py-2.5 transition-colors duration-500">
                                <span class="min-w-0">
                                    <template x-if="! line.extra">
                                        <span>
                                            <span class="block break-words text-base font-medium leading-snug text-slate-900" x-text="line.name"></span>
                                            <span x-show="line.other" x-cloak class="block text-xs text-slate-500" x-text="'Usual supplier: ' + line.other"></span>
                                            <template x-if="priceMove(line)">
                                                <span class="text-xs font-medium" :class="priceMove(line).up ? 'text-red-700' : 'text-emerald-700'"
                                                      x-text="(priceMove(line).up ? '▲ ' : '▼ ') + priceMove(line).percent.toFixed(0) + '% from last cost of ' + priceMove(line).was.toFixed(2)"></span>
                                            </template>
                                        </span>
                                    </template>
                                    <template x-if="line.extra">
                                        <span class="block pl-4 text-sm text-slate-500">↳ Another batch of this product</span>
                                    </template>
                                    <input type="hidden" :name="`lines[${i}][company_product_id]`" :value="line.id">
                                </span>

                                {{-- The pack on file, to check against the carton
                                     and correct here if it differs. --}}
                                <span>
                                    <template x-if="! line.extra">
                                        <span>
                                            {{-- "Nos" from the old system says nothing about the
                                                 pack, so it shows as 0 and asks for the real size.
                                                 Left at 0, the product is not changed. --}}
                                            <input type="text" x-model="line.pack" :name="`lines[${i}][pack_size]`" data-step
                                                   x-on:focus="$el.select()"
                                                   placeholder="10/10" maxlength="60" title="Pack size. Change it if the carton shows a different size."
                                                   :class="String(line.pack).trim() === '0' ? 'border-amber-400 bg-amber-50' : 'border-slate-300'"
                                                   class="block w-full rounded-lg px-2 py-2 text-center font-mono text-sm focus:border-emerald-700 focus:ring-emerald-600">
                                            <span class="mt-0.5 block text-center text-[0.6875rem] leading-tight text-amber-700"
                                                  x-show="String(line.pack).trim() === '0'" x-cloak>Enter pack size</span>
                                            @if ($business->sellsLoose())
                                                <span class="mt-0.5 block text-center text-[11px] leading-tight text-slate-500"
                                                      x-show="piecesFromPack(line.pack) > 1" x-text="piecesFromPack(line.pack) + ' per pack'"></span>
                                            @endif
                                        </span>
                                    </template>
                                    <template x-if="line.extra">
                                        <input type="hidden" :name="`lines[${i}][pack_size]`" :value="mainOf(line).pack">
                                    </template>
                                </span>

                                {{-- Packs. Part of one is allowed where packs are opened:
                                     0.5 of a pack of 30 is 15 pieces, and it says so. --}}
                                <span class="block">
                                    <input type="text" inputmode="decimal" x-model="line.packs" :name="`lines[${i}][packs]`" data-step data-qty
                                           x-on:focus="$el.select()"
                                           :class="tried && lineProblem(line) ? 'border-red-500 bg-red-50' : 'border-slate-300'"
                                           class="w-full rounded-lg py-2 text-center font-mono text-lg font-semibold tabular-nums focus:border-emerald-700 focus:ring-emerald-600">
                                    <span class="mt-0.5 block text-center text-[0.6875rem] leading-tight"
                                          x-show="isPart(line)" x-cloak
                                          :class="perOf(line) > 1 ? 'text-emerald-700' : 'text-red-600'"
                                          x-text="perOf(line) > 1 ? '= ' + piecesOf(line) + (piecesOf(line) === 1 ? ' piece' : ' pieces') : 'Enter pack size'"></span>
                                </span>

                                {{-- The date on the carton, taken while it is still in
                                     someone's hands. It has to be given: stock with no
                                     date can never be warned about. Under it, the batch
                                     number printed beside it. The + adds a row for
                                     another batch of the same product. --}}
                                <span class="flex items-center gap-1.5">
                                    <span class="min-w-0 flex-1 space-y-1 rounded-lg"
                                          :class="tried && ! line.expires_on ? 'ring-2 ring-red-500 ring-offset-2' : ''">
                                        {{-- Drawn as a box to type "08/27" into, whose month calendar
                                             opens as soon as it gets the cursor (date-fields.js). --}}
                                        <input type="month" data-must data-step x-model="line.expires_on" :name="`lines[${i}][expires_on]`"
                                               class="block w-full rounded-lg px-2 py-1 text-sm">
                                        <input type="text" x-model="line.batch_no" :name="`lines[${i}][batch_no]`" data-step x-on:focus="$el.select()"
                                               placeholder="Batch no." maxlength="60"
                                               class="block w-full rounded-lg border-slate-300 px-2 py-1 font-mono text-sm uppercase placeholder:font-sans placeholder:normal-case focus:border-emerald-700 focus:ring-emerald-600">
                                        {{-- More than ten years off: asked about, and saved once confirmed. --}}
                                        <span x-show="farLine(line)" x-cloak role="alert" class="block rounded-md bg-amber-50 px-2 py-1 text-xs font-medium text-amber-900 ring-1 ring-amber-300">
                                            <span x-text="farLine(line) + ' is more than 10 years away. Check the pack.'"></span>
                                            <button type="button" x-on:click="line.expiry_ok = line.expires_on" class="block font-semibold underline">Yes, it is correct</button>
                                        </span>
                                    </span>
                                    <button type="button" x-on:click="addBatch(line)" title="Add another batch of this product with its own expiry date"
                                            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-emerald-700 text-lg font-semibold leading-none text-emerald-700 hover:bg-emerald-50">+</button>
                                </span>

                                <span>
                                    <template x-if="! line.extra">
                                        <input type="text" inputmode="decimal" x-model.number="line.rate" :name="`lines[${i}][rate]`" data-step x-on:focus="$el.select()"
                                               class="w-full rounded-lg border-slate-300 py-2 text-right font-mono text-sm tabular-nums focus:border-emerald-700 focus:ring-emerald-600">
                                    </template>
                                    <template x-if="line.extra">
                                        {{-- A batch can have prices of its own. Left empty it
                                             takes the first batch's, shown in grey. --}}
                                        <span>
                                            <input type="text" inputmode="decimal" x-model="line.rate" data-step x-on:focus="$el.select()"
                                                   :placeholder="money(mainOf(line).rate)" title="Leave empty to use the same as the first batch"
                                                   class="w-full rounded-lg border-slate-300 py-2 text-right font-mono text-sm tabular-nums focus:border-emerald-700 focus:ring-emerald-600">
                                            <input type="hidden" :name="`lines[${i}][rate]`" :value="priceOf(line, 'rate')">
                                        </span>
                                    </template>
                                </span>

                                {{-- What a distributor sells it for. A pharmacy sells
                                     at the MRP in the next column. --}}
                                @unless ($business->sellsAtMrp())
                                    <span>
                                        <template x-if="! line.extra">
                                            <input type="text" inputmode="decimal" x-model.number="line.trade" :name="`lines[${i}][trade]`" placeholder="—" data-step x-on:focus="$el.select()"
                                                   class="w-full rounded-lg border-slate-300 py-2 text-right font-mono text-sm tabular-nums focus:border-emerald-700 focus:ring-emerald-600">
                                        </template>
                                        <template x-if="line.extra">
                                            <span>
                                            <input type="text" inputmode="decimal" x-model="line.trade" data-step x-on:focus="$el.select()"
                                                   :placeholder="Number(mainOf(line).trade) > 0 ? money(mainOf(line).trade) : '—'" title="Leave empty to use the same as the first batch"
                                                   class="w-full rounded-lg border-slate-300 py-2 text-right font-mono text-sm tabular-nums focus:border-emerald-700 focus:ring-emerald-600">
                                            <input type="hidden" :name="`lines[${i}][trade]`" :value="priceOf(line, 'trade')">
                                            </span>
                                        </template>
                                    </span>
                                @endunless

                                {{-- Printed on the pack. --}}
                                <span>
                                    <template x-if="! line.extra">
                                        <input type="text" inputmode="decimal" x-model.number="line.mrp" :name="`lines[${i}][mrp]`" data-step x-on:focus="$el.select()"
                                               placeholder="{{ $sellRequired ? 'Required' : '—' }}"
                                               :class="{{ $sellRequired ? 'true' : 'false' }} && ! (Number(line.mrp) > 0) ? 'border-amber-400 bg-amber-50' : 'border-slate-300'"
                                               class="w-full rounded-lg py-2 text-right font-mono text-sm tabular-nums focus:border-emerald-700 focus:ring-emerald-600">
                                    </template>
                                    <template x-if="line.extra">
                                        <span>
                                            <input type="text" inputmode="decimal" x-model="line.mrp" data-step x-on:focus="$el.select()"
                                                   :placeholder="Number(mainOf(line).mrp) > 0 ? money(mainOf(line).mrp) : '—'" title="Leave empty to use the same as the first batch"
                                                   class="w-full rounded-lg border-slate-300 py-2 text-right font-mono text-sm tabular-nums focus:border-emerald-700 focus:ring-emerald-600">
                                            <input type="hidden" :name="`lines[${i}][mrp]`" :value="priceOf(line, 'mrp')">
                                        </span>
                                    </template>
                                </span>

                                <span class="text-right font-mono text-sm font-bold tabular-nums text-slate-900"
                                      x-text="money(qty(line) * (Number(priceOf(line, 'rate')) || 0))"></span>

                                <button type="button" x-on:click="remove(line)"
                                        class="justify-self-end rounded-lg p-1 text-lg leading-none text-slate-500 hover:bg-red-50 hover:text-red-700"
                                        :title="line.extra ? 'Remove this batch' : 'Remove this product'">&times;</button>
                            </div>
                        </template>

                        <div x-show="lines.length === 0" class="flex min-h-full flex-col items-center justify-center gap-6 px-4 py-8 text-center">
                            <div class="space-y-1">
                                <p class="text-lg font-medium text-slate-400">No items added yet</p>
                                <p class="text-sm text-slate-400">Select the company, then add products from the list on the left.</p>
                            </div>

                            {{-- Begun earlier and left: one for each company. --}}
                            <div x-show="unfinished.length > 0" x-cloak class="w-full max-w-2xl text-left">
                                <p class="text-sm font-semibold text-slate-900">Your unfinished deliveries</p>
                                <p class="text-sm text-slate-500">Not in stock until you press Save stock.</p>
                                <ul class="mt-2 divide-y divide-slate-200 rounded-lg border border-slate-200">
                                    <template x-for="one in unfinished" :key="one.companyId">
                                        <li class="flex items-center justify-between gap-4 px-4 py-3">
                                            <span class="min-w-0">
                                                <span class="block truncate font-medium text-slate-900" x-text="one.company"></span>
                                                <span class="block text-sm text-slate-500" x-text="count(one.items) + (one.invoiceNo ? ' · Invoice ' + one.invoiceNo : '') + ' · ' + when(one.at)"></span>
                                            </span>
                                            <span class="flex shrink-0 items-center gap-2">
                                                <button type="button" x-on:click="sure === one.companyId ? discard(one.companyId) : sure = one.companyId"
                                                        class="rounded-md px-3 py-1.5 text-sm font-medium"
                                                        :class="sure === one.companyId ? 'bg-red-600 text-white hover:bg-red-700' : 'text-slate-600 hover:bg-slate-100'"
                                                        x-text="sure === one.companyId ? 'Yes, discard' : 'Discard'"></button>
                                                <button type="button" x-on:click="open(one.companyId)"
                                                        class="rounded-md bg-emerald-700 px-3 py-1.5 text-sm font-semibold text-white hover:bg-emerald-800">Continue</button>
                                            </span>
                                        </li>
                                    </template>
                                </ul>
                            </div>

                            @if ($mayDiscardOthers)
                                <div x-show="others.length > 0" x-cloak class="w-full max-w-2xl text-left">
                                    <p class="text-sm font-semibold text-slate-900">Started by others</p>
                                    <p class="text-sm text-slate-500">Only the person who started one can continue it.</p>
                                    <ul class="mt-2 divide-y divide-slate-200 rounded-lg border border-slate-200">
                                        <template x-for="other in others" :key="other.id">
                                            <li class="flex items-center justify-between gap-4 px-4 py-3">
                                                <span class="min-w-0">
                                                    <span class="block truncate font-medium text-slate-900" x-text="other.company"></span>
                                                    <span class="block text-sm text-slate-500" x-text="other.name + ' · ' + count(other.items) + ' · ' + when(other.at)"></span>
                                                </span>
                                                <button type="button" x-on:click="sure === 'o' + other.id ? discardOther(other) : sure = 'o' + other.id"
                                                        class="shrink-0 rounded-md px-3 py-1.5 text-sm font-medium"
                                                        :class="sure === 'o' + other.id ? 'bg-red-600 text-white hover:bg-red-700' : 'text-slate-600 hover:bg-slate-100'"
                                                        x-text="sure === 'o' + other.id ? 'Yes, discard' : 'Discard'"></button>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                            @endif
                        </div>
                    </div>
                    </div>
                    </div>

                    <div class="flex shrink-0 flex-wrap items-center justify-between gap-x-6 gap-y-2 border-t border-slate-200 px-4 py-3">
                        <p class="flex items-center gap-3 text-sm text-slate-600">
                            <span x-text="lines.length + (lines.length === 1 ? ' item' : ' items') + ' · ' + totalPacks + ' {{ $many }}'"></span>
                            <button type="button" x-on:click="clearLines('')" x-show="lines.length > 0" x-cloak
                                    class="font-medium text-slate-500 underline hover:text-red-700">Clear</button>
                            <span x-show="lines.length > 0" x-cloak :class="keeping === 'failed' ? 'font-medium text-amber-700' : 'text-slate-500'" x-text="keptText"></span>
                        </p>
                        {{-- Tax printed on the supplier's bill, if there is any:
                             part of what is owed and of what the goods cost. --}}
                        <div class="flex items-center gap-3">
                            <span class="{{ $label }} text-slate-500">Tax <span class="font-normal normal-case tracking-normal">(optional)</span></span>
                            <x-percent-or-amount model="tax" by="taxBy" label="Tax on this bill" />
                            <input type="hidden" name="tax" :value="tax">
                            <input type="hidden" name="tax_type" :value="taxBy">
                            <span class="min-w-[5rem] whitespace-nowrap font-mono text-sm tabular-nums" :class="taxAmount > 0 ? 'text-slate-900' : 'text-slate-300'"
                                  :title="'Goods Rs. ' + money(goods)" x-text="'+ ' + money(taxAmount)"></span>
                        </div>
                        <p class="text-sm" :class="missingSellPrice > 0 || missingExpiry > 0 ? 'font-medium text-amber-700' : 'text-slate-500'"
                           x-text="lines.length > 0 && needsInvoice ? 'Invoice number is required' : missingSellPrice > 0
                               ? missingSellPrice + ' ' + (missingSellPrice === 1 ? 'item needs' : 'items need') + ' an MRP'
                               : (missingExpiry > 0
                                   ? missingExpiry + ' ' + (missingExpiry === 1 ? 'item needs' : 'items need') + ' an expiry date'
                                   : @js('Delivery date: ' . $today->format('j M Y')))"></p>
                    </div>
                </section>
            </div>

            {{-- The foot of the screen: the total bill, what is paid
                 now, what stays pending with the supplier, and the button that
                 finishes it. --}}
            <footer class="till-foot flex shrink-0 flex-wrap items-end justify-between gap-x-6 gap-y-3 lg:grid lg:grid-cols-[auto_auto_auto_minmax(0,1fr)] border-t border-slate-300 bg-white px-4 py-5 sm:px-6">
                {{-- The figure everything else is measured against, so it
                     stands on a block of its own. --}}
                <div class="rounded-xl bg-slate-900 px-5 py-3">
                    <p class="{{ $label }} text-slate-300">Total bill</p>
                    <p class="till-total mt-1 whitespace-nowrap font-mono text-5xl font-bold leading-none tabular-nums text-white" x-text="'Rs. ' + money(total)"></p>
                </div>

                {{-- What is handed over now. The two usual answers come
                     first, one press each; the box is for anything between. --}}
                <div class="rounded-xl px-4 py-3" :class="opening ? 'bg-slate-700' : 'bg-emerald-700'">
                    <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1">
                        <p class="{{ $label }} text-white" x-text="opening ? 'Opening stock' : 'Paid now'">Paid now</p>
                        <span class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm font-medium text-white">
                            {{-- Stock from before the business started here: the
                                 owner's investment, not a purchase. Ticked by
                                 itself until the first sale. --}}
                            @if ($openingAllowed)
                                <label class="flex cursor-pointer items-center gap-2" title="Stock you already had when you started here">
                                    <input type="checkbox" x-model="opening" class="rounded border-white text-emerald-900 focus:ring-white/60"> Opening stock
                                </label>
                            @endif
                            @if ($ownerCanPay)
                                <label class="flex cursor-pointer items-center gap-2" x-show="! opening" title="The owner's own money, not the shop's cash">
                                    <input type="checkbox" x-model="byOwner" class="rounded border-white text-emerald-900 focus:ring-white/60"> Paid by owner
                                </label>
                            @endif
                        </span>
                    </div>
                    <input type="hidden" name="opening_stock" :value="opening ? 1 : 0">
                    <input type="hidden" name="paid_by" :value="byOwner && ! opening ? 'owner' : 'shop'">
                    <p x-show="opening" x-cloak class="mt-1 max-w-sm text-sm leading-snug text-slate-100">
                        This stock is the owner's investment. No cash is paid and nothing is owed. If some of it is still unpaid, add that on the company's page.
                    </p>
                    <div x-show="! opening" class="mt-1 flex flex-wrap items-stretch gap-2">
                        <button type="button" x-on:click="paid = total.toFixed(2)"
                                class="rounded-lg bg-white px-4 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-50"
                                title="The full bill is paid now">In full</button>
                        <button type="button" x-on:click="paid = ''"
                                class="rounded-lg bg-emerald-900 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-950"
                                title="No payment now. The full bill stays pending with the supplier.">On account</button>
                        <input id="paid" name="paid" x-model="paid" type="text" inputmode="decimal" placeholder="0.00"
                               class="block w-36 rounded-lg border-2 border-white bg-white py-2 text-right font-mono text-2xl font-semibold tabular-nums text-slate-900 focus:border-white focus:ring-2 focus:ring-white/60">
                    </div>
                </div>

                <div>
                    <p class="{{ $label }}" :class="onAccount > 0 ? 'text-amber-700' : 'text-slate-500'">Pending supplier bill</p>
                    <p class="till-figure mt-1 whitespace-nowrap font-mono text-3xl font-semibold leading-tight tabular-nums"
                       :class="onAccount > 0 ? 'text-amber-700' : 'text-slate-300'"
                       x-text="'Rs. ' + money(onAccount)"></p>
                    <p class="mt-0.5 max-w-[12rem] text-xs leading-tight text-slate-500">Amount still to pay the supplier for this bill</p>
                </div>

                {{-- Always there to be pressed. If something is missing it
                     says what, rather than sitting greyed out with no reason. --}}
                <div class="flex flex-col items-end gap-2">
                    {{-- Everything in the way of saving, all at once, and
                         nothing typed is lost: the page is never reloaded. --}}
                    <ul x-show="tried && problems.length > 0" x-cloak role="alert"
                        class="max-h-24 max-w-md list-disc space-y-0.5 overflow-y-auto rounded-md border border-red-200 bg-red-50 py-1.5 pl-7 pr-3 text-sm font-semibold text-red-700">
                        <template x-for="(message, n) in problems" :key="n">
                            <li x-text="message"></li>
                        </template>
                    </ul>
                    <button type="button" x-on:click="save()" :disabled="saving" :class="saving ? 'opacity-60' : ''"
                            class="till-save flex items-center gap-3 whitespace-nowrap rounded-xl bg-emerald-700 px-10 py-4 text-xl font-bold text-white shadow-sm hover:bg-emerald-800">
                        <span x-text="saving ? 'Saving…' : 'Save stock'">Save stock</span>
                        <span class="rounded border border-white/60 px-1.5 py-0.5 font-mono text-xs font-semibold">F9</span>
                    </button>
                </div>
            </footer>
        </form>

        {{-- Leaving with items on the screen. The window's own X cannot show
             this: a browser allows only its own question there. --}}
        <div x-show="leavingTo" x-cloak role="dialog" aria-modal="true" aria-labelledby="leave-title"
             class="fixed inset-0 z-[70] flex items-center justify-center bg-slate-900/70 p-4">
            <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
                <p id="leave-title" class="text-lg font-semibold text-slate-900">This delivery is not in stock yet</p>
                <p class="mt-2 text-sm text-slate-600"
                   x-text="count(lines.length) + ' from ' + (companies[companyId] ?? 'this company') + '. Save it for later and it will be here when you choose this company again.'"></p>
                <p x-show="leaveProblem" x-cloak role="alert" class="mt-3 rounded-md bg-red-50 px-3 py-2 text-sm font-medium text-red-700" x-text="leaveProblem"></p>
                <div class="mt-6 flex flex-wrap items-center justify-between gap-3">
                    <button type="button" x-on:click="sure === 'leave' ? discardAndLeave() : sure = 'leave'" :disabled="leaveBusy"
                            class="rounded-lg px-4 py-2 text-sm font-semibold"
                            :class="sure === 'leave' ? 'bg-red-600 text-white hover:bg-red-700' : 'text-red-700 hover:bg-red-50'"
                            x-text="sure === 'leave' ? 'Yes, discard ' + count(lines.length) : 'Discard'"></button>
                    <span class="flex items-center gap-3">
                        <button type="button" x-on:click="leavingTo = ''"
                                class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Keep working</button>
                        <button type="button" x-ref="later" x-on:click="saveForLater()" :disabled="leaveBusy"
                                class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800"
                                x-text="leaveBusy ? 'Saving…' : 'Save for later'"></button>
                    </span>
                </div>
            </div>
        </div>

        {{-- A product the price list never had. It joins the catalogue, because
             a line with no product behind it reaches the invoice but never the
             stock count. The dialog is the one every screen uses; here what it
             adds goes straight onto the delivery. --}}
        <x-add-product :business="$business" :reload="false" />
        @can('configure', $business)
            <x-add-company :business="$business" :reload="false" />
        @endcan
    </div>

    @push('scripts')
        @include('partials.far-expiry-script')
        <script>
            /* How many pieces a printed pack size means. The same rule as
               App\Support\PackSize and the product form; keep them in step. */
            function piecesFromPack(text) {
                const t = String(text || '').trim().toLowerCase();
                let m = t.match(/^(\d+)\s*[\/\\x×*]\s*(\d+)/);
                if (m) return Math.max(1, Number(m[1]) * Number(m[2]));
                m = t.match(/^(\d+)\s*('s|s\b|tab|cap|pcs|pieces?)/);
                if (m) return Math.max(1, Number(m[1]));
                return 1;
            }

            function delivery({ products }) {
                return {
                    products,
                    companyId: @js(old('company_id', $companyId)),
                    query: '',
                    paid: '',
                    // Whose stock and whose money: see App\Domain\Opening\OpeningStock.
                    mayOpen: @js($openingAllowed),
                    opening: @js($openingAllowed && $openingDefault),
                    byOwner: false,
                    /** The bill's own number, which stock from before may not have. */
                    get needsInvoice() {
                        return ! this.opening && ! this.invoiceNo.trim();
                    },
                    notes: '',
                    lines: [],

                    /* The whole catalogue, narrowed by the search: the same
                       medicine is bought wherever it is in stock, so a product
                       filed under one company can arrive from another. The
                       chosen company's own come first, then everyone else's. */
                    get found() {
                        if (! this.companyId) return { all: [], own: 0 };

                        const q = this.query.trim().toLowerCase();
                        const hit = p => q === '' || p.name.toLowerCase().includes(q) || (p.code || '').toLowerCase().includes(q) || (p.generic || '').toLowerCase().includes(q);
                        const own = [], others = [];

                        for (const p of this.products) {
                            if (hit(p)) (this.ownProduct(p) ? own : others).push(p);
                        }

                        return { all: own.concat(others), own: own.length };
                    },

                    /* Only the first of them are drawn; the search reaches the rest. */
                    get shown() {
                        return this.found.all.slice(0, 100);
                    },
                    /** Back to the top of the list, for a new search or company. */
                    fromTop() {
                        this.highlight = 0;
                        if (this.$refs.list) this.$refs.list.scrollTop = 0;
                    },

                    /** Whether a product sits in the chosen company's own catalogue. */
                    ownProduct(product) {
                        return String(product.company_id) === String(this.companyId)
                            || (product.from || []).some(id => String(id) === String(this.companyId));
                    },

                    // The row the arrow keys are on; Enter adds it.
                    highlight: 0,
                    move(step) {
                        if (this.shown.length === 0) return;

                        this.highlight = (this.highlight + step + this.shown.length) % this.shown.length;
                        this.$refs.list.querySelectorAll('[data-row]')[this.highlight]?.scrollIntoView({ block: 'nearest' });
                    },
                    addHighlighted() {
                        const product = this.shown[this.highlight] ?? this.shown[0];

                        if (product) this.add(product);
                    },

                    /** How many of this one are already on the delivery. */
                    onDelivery(id) {
                        return this.lines.filter(l => l.id === id).reduce((n, l) => n + (Number(l.packs) || 0), 0);
                    },

                    /** The first row of a product: the one that holds its pack and prices. */
                    mainOf(line) {
                        return line.extra ? (this.lines.find(l => l.id === line.id && ! l.extra) ?? line) : line;
                    },

                    /** A row's own price, or the first row's where it has none. */
                    priceOf(line, field) {
                        const own = line.extra ? String(line[field] ?? '').trim() : '';

                        return own !== '' ? own : this.mainOf(line)[field];
                    },

                    /** Another batch of the same product, under the rows it already has. */
                    addBatch(line) {
                        const last = this.lines.map(l => l.id).lastIndexOf(line.id);
                        const batch = {
                            key: line.id + '-' + (++this.batchSeq), id: line.id, name: line.name, extra: true,
                            packs: 1, expires_on: '', batch_no: '', rate: '', trade: '', mrp: '',
                        };

                        this.lines.splice(last + 1, 0, batch);
                        this.flashOn(batch.key);
                        this.focusRow(batch.key, '[data-qty]');
                    },
                    batchSeq: 0,

                    /** Taking a product off takes its other batches with it; a batch goes alone. */
                    remove(line) {
                        this.lines = line.extra
                            ? this.lines.filter(l => l !== line)
                            : this.lines.filter(l => l.id !== line.id);
                    },

                    /** Puts the cursor in a row's field, its text selected. */
                    focusRow(key, which) {
                        this.$nextTick(() => {
                            const field = this.$refs.delivery?.querySelector('[data-line="' + key + '"] ' + which);
                            field?.focus();
                            field?.select?.();
                        });
                    },

                    /*
                     * Enter in a row: the next field of the row, in the order
                     * they stand; after the last, back to the search with what
                     * was typed selected, so the next word replaces it.
                     */
                    nextField(event) {
                        const here = event.target;

                        if (! here.matches?.('[data-step]')) return;

                        event.preventDefault();

                        const row = here.closest('[data-line]');
                        const steps = [...row.querySelectorAll('[data-step]')].filter(f => f.offsetParent !== null && ! f.disabled);
                        const next = steps[steps.indexOf(here) + 1];

                        if (! next) {
                            this.$refs.search?.focus();
                            this.$refs.search?.select();

                            return;
                        }

                        // The expiry box opens its month calendar as it gets the cursor.
                        next.focus();
                        next.select?.();
                    },

                    flashOn(key) {
                        this.flash = key;
                        clearTimeout(this.flashTimer);
                        this.flashTimer = setTimeout(() => { this.flash = null; }, 1200);
                        this.$nextTick(() => {
                            this.$refs.delivery
                                ?.querySelector('[data-line="' + key + '"]')
                                ?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                        });
                    },

                    /** A company just added in its window: into the list, and chosen. */
                    companyAdded(company) {
                        const select = this.$refs.company;

                        if (! select || ! company?.id) return;

                        if (! [...select.options].some(o => o.value === String(company.id))) {
                            select.add(new Option(company.name, company.id));
                        }

                        this.companies[company.id] = company.name;
                        this.companyId = String(company.id);
                        this.$nextTick(() => {
                            select._kebabSync?.();
                            this.$refs.search?.focus();
                        });
                    },

                    openNew() {
                        this.$dispatch('add-product', { company_id: this.companyId, name: this.query.trim() });
                    },

                    /*
                     * A new product joins the catalogue before it joins the
                     * delivery. A line with no product behind it would reach
                     * the invoice and never the stock count, which is the one
                     * outcome this whole screen exists to avoid.
                     */
                    productAdded(product) {
                        // Into the list on screen as well, so it behaves
                        // exactly like one that came from a price list.
                        if (! this.products.some(p => p.id === product.id)) {
                            this.products.push(product);
                        }

                        this.query = '';
                        this.add(product);
                    },

                    add(product) {
                        const line = this.lines.find(l => l.id === product.id && ! l.extra);

                        if (line) {
                            line.packs = (Number(line.packs) || 0) + 1;
                        } else {
                            this.lines.push({
                                key: String(product.id), id: product.id, name: product.name, packs: 1, extra: false,
                                rate: product.rate,
                                // Confirmed rather than retyped where they exist.
                                mrp: product.mrp ?? '',
                                trade: product.trade ?? '',
                                expires_on: '',
                                batch_no: '',
                                // As on file; sent back only to be compared.
                                // "Nos" is no pack size at all: shown as 0, to be filled in.
                                pack: /^nos\.?$/i.test(String(product.pack ?? '').trim()) ? '0' : (product.pack ?? ''),
                                // Whose catalogue it sits in, when not this company's.
                                other: this.ownProduct(product) ? '' : (product.company || 'another company'),
                                // What it cost before this delivery, so a rate
                                // typed differently shows as a change.
                                list_rate: product.rate,
                            });
                        }

                        // Seen arriving: scrolled into view and held in colour briefly.
                        this.flashOn(String(product.id));

                        // Into the row, ready to confirm: a new product starts
                        // at its pack size, one added again at its quantity.
                        // Enter then walks the row and ends back at the search.
                        this.focusRow(String(product.id), line ? '[data-qty]' : '[data-step]');
                    },

                    flash: null,
                    flashTimer: null,
                    invoiceNo: @js(old('invoice_no', '')),

                    // Tax on the bill as typed, and whether that is a percentage or rupees.
                    tax: '',
                    taxBy: 'percent',

                    /** The goods at their rates, before tax; each line to the paisa, as it is saved. */
                    get goods() {
                        return this.lines.reduce((n, l) => n + Math.round(this.qty(l) * (Number(this.priceOf(l, 'rate')) || 0) * 100 + 1e-6), 0) / 100;
                    },

                    get taxTyped() {
                        return String(this.tax ?? '').replace(/[,\s]/g, '');
                    },

                    get taxAmount() {
                        const typed = Number(this.taxTyped);

                        if (! (typed > 0)) return 0;

                        return this.taxBy === 'percent'
                            ? Math.floor(Math.round(this.goods * 100) * typed / 100 + 0.5 + 1e-7) / 100
                            : Math.floor(typed * 100 + 1e-6) / 100;
                    },

                    /** What is wrong with the tax, in words; empty when nothing is. */
                    get taxProblem() {
                        if (this.taxTyped === '') return '';
                        if (! /^(\d+(\.\d{0,3})?|\.\d{1,3})$/.test(this.taxTyped)) return 'Enter the tax as a number, such as 18 or 1250.50.';
                        if (this.taxBy === 'percent' && Number(this.taxTyped) > 100) return 'The tax cannot be more than 100%. To enter it in rupees, choose Rs.';
                        if (this.lines.length > 0 && this.taxAmount > this.goods + 0.001) return 'The tax is more than the goods. Check it.';

                        return '';
                    },

                    get total() {
                        return Math.round((this.goods + this.taxAmount) * 100) / 100;
                    },

                    get totalPacks() {
                        return this.lines.reduce((n, l) => n + (Number(l.packs) || 0), 0);
                    },

                    /**
                     * This delivery's rate against what the product cost before.
                     * Read from the buyer's side: paying less is the good way,
                     * so it is green and points down.
                     */
                    priceMove(line) {
                        const was = Number(line.list_rate);
                        const now = Number(line.rate);

                        if (! was || ! now || was === now) return null;

                        const delta = now - was;

                        return { up: delta > 0, delta: Math.abs(delta), percent: Math.abs(delta / was) * 100, was };
                    },

                    /** Lines a pharmacy may not save without an MRP — the price it sells at. */
                    get missingSellPrice() {
                        @if ($sellRequired)
                            return this.lines.filter(l => ! l.extra && ! (Number(l.mrp) > 0)).length;
                        @else
                            return 0;
                        @endif
                    },

                    /** Within six months, which is when it stops being worth buying. */
                    expiresSoon(month) {
                        if (! month) return false;

                        const [y, m] = month.split('-').map(Number);
                        const limit = new Date();
                        limit.setMonth(limit.getMonth() + 6);

                        return new Date(y, m - 1, 1) <= limit;
                    },

                    /** Lines where nobody has said when the goods go out of date. */
                    get missingExpiry() {
                        return this.lines.filter(l => ! l.expires_on).length;
                    },

                    /** An expiry too far off to be likely, until somebody says it is right. */
                    farLine(line) {
                        return line.expiry_ok === line.expires_on ? '' : window.farExpiry(line.expires_on);
                    },

                    get onAccount() {
                        return this.opening ? 0 : Math.max(0, this.total - (Number(this.paid) || 0));
                    },

                    money(v) {
                        return (Number(v) || 0).toLocaleString('en-US', {
                            minimumFractionDigits: 2, maximumFractionDigits: 2,
                        });
                    },

                    /*
                     * UNFINISHED DELIVERIES
                     *
                     * Nothing reaches the books until Save stock. Until then what
                     * has been entered is kept in Pharmaco as it is typed, one
                     * delivery per person and company, so it can be left and
                     * continued later, on any computer they sign in on.
                     *
                     * It is written to this browser first, at once, and to
                     * Pharmaco a moment later. The browser's copy matters only
                     * when the second did not happen: a power cut, or the server
                     * out of reach.
                     */
                    draftKey: 'pharmaco-delivery-' + @js($business->id) + '-' + @js(auth()->id()),
                    companies: @js((object) $companies->pluck('name', 'id')->all()),
                    others: @js($othersUnfinished),
                    drafts: @js((object) $unfinished),  // by company, as last kept
                    ids: {},            // by company, what Pharmaco calls it
                    kept: '',           // the draft as last written or read
                    keeping: 'saved',   // saved, waiting or failed
                    queue: Promise.resolve(true),
                    finished: false,    // saved: nothing more is kept
                    mayBeSaved: false,  // the page closed while it was saving
                    notice: '',
                    removed: null,      // lines just cleared, and why
                    moved: null,        // lines left behind under another company
                    linesFor: '',       // the company the lines were entered under
                    sure: '',           // which Discard has been pressed once
                    leavingTo: '',      // where Exit or Back to stock was going
                    leaveBusy: false,
                    leaveProblem: '',

                    count(n) {
                        return n + (n === 1 ? ' item' : ' items');
                    },

                    when(at) {
                        return new Date(at).toLocaleString('en-GB', {
                            timeZone: @js($business->timezone), day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true,
                        });
                    },

                    get keptText() {
                        return { saved: 'Kept for later', waiting: 'Keeping…', failed: 'Kept on this computer only. Trying again…' }[this.keeping];
                    },

                    /** This person's others, newest first. */
                    get unfinished() {
                        return Object.entries(this.drafts)
                            .filter(([id, d]) => id !== String(this.companyId) && (d.lines ?? []).length > 0)
                            .map(([id, d]) => ({ companyId: id, company: this.companies[id], items: d.lines.length, invoiceNo: d.invoiceNo, at: d.at }))
                            .sort((a, b) => b.at - a.at);
                    },

                    get draft() {
                        return JSON.stringify({
                            companyId: this.companyId, invoiceNo: this.invoiceNo, notes: this.notes, paid: this.paid, tax: this.tax, taxBy: this.taxBy, opening: this.opening, byOwner: this.byOwner,
                            lines: this.lines, removed: this.removed, mayBeSaved: this.mayBeSaved,
                        });
                    },

                    localKey(company) {
                        return this.draftKey + '-' + company;
                    },
                    toBrowser(company) {
                        try { localStorage.setItem(this.localKey(company), JSON.stringify(this.drafts[company])); } catch (e) { /* A browser that keeps nothing: Pharmaco still does. */ }
                    },
                    offBrowser(company) {
                        try { localStorage.removeItem(this.localKey(company)); } catch (e) { /* nothing was kept */ }
                    },

                    /** What Pharmaco has, and whatever this browser has that never reached it. */
                    gatherDrafts() {
                        for (const [company, d] of Object.entries(this.drafts)) this.ids[company] = d.id;

                        try {
                            // Kept by an earlier version: one delivery, whatever the company.
                            const old = JSON.parse(localStorage.getItem(this.draftKey));
                            if (old?.companyId && ! localStorage.getItem(this.localKey(old.companyId))) {
                                localStorage.setItem(this.localKey(old.companyId), JSON.stringify({ ...old, unsent: true }));
                            }
                            localStorage.removeItem(this.draftKey);

                            const keys = Object.keys(localStorage).filter(k => k.startsWith(this.draftKey + '-'));

                            for (const key of keys) {
                                const company = key.slice(this.draftKey.length + 1);
                                const mine = JSON.parse(localStorage.getItem(key));
                                const theirs = this.drafts[company];

                                if (! this.companies[company] || ! mine) continue;

                                if (mine.sending || (mine.unsent && ! (theirs?.at > mine.at))) {
                                    this.drafts[company] = { ...mine, unsent: true };
                                } else {
                                    this.offBrowser(company);
                                }
                            }
                        } catch (e) { /* unreadable: what Pharmaco has is used */ }

                        this.pushAll();
                    },

                    /** Keeps the screen as it stands: here now, in Pharmaco in a moment. */
                    keepDraft(sending = false) {
                        const company = String(this.companyId);

                        if (this.finished || ! company || company !== String(this.linesFor)) return;

                        this.kept = this.draft;

                        if (this.lines.length === 0 && ! this.removed && ! this.invoiceNo.trim()) {
                            if (this.drafts[company]) this.drop(company);

                            return;
                        }

                        this.drafts[company] = { ...JSON.parse(this.kept), sending, at: Date.now(), unsent: true };
                        this.toBrowser(company);
                        this.pushSoon();
                    },

                    pushTimer: null,
                    pushSoon(wait = 700) {
                        clearTimeout(this.pushTimer);
                        if (this.keeping !== 'failed') this.keeping = 'waiting';
                        this.pushTimer = setTimeout(() => this.pushAll(), wait);
                    },

                    get unsent() {
                        return Object.keys(this.drafts).filter(company => this.drafts[company].unsent);
                    },

                    /** Sends whatever has not been sent, one at a time and in order. True once all of it is in. */
                    pushAll() {
                        clearTimeout(this.pushTimer);

                        return this.queue = this.queue.then(async () => {
                            // Being saved as a delivery: there is nothing to keep beside it.
                            if (this.saving || this.finished) return false;

                            let all = true;
                            for (const company of this.unsent) {
                                // Thrown away while the one before it was being sent.
                                if (this.drafts[company]) all = await this.push(company) && all;
                            }

                            this.keeping = this.unsent.length === 0 ? 'saved' : (all ? 'waiting' : 'failed');
                            if (! all) this.pushSoon(10000);

                            return all;
                        });
                    },

                    async push(company) {
                        const { id, unsent, sending, ...screen } = this.drafts[company];
                        const answer = await window.sendKept('PUT', @js(route('businesses.stock.receive.unfinished.keep', $business)), {
                            company_id: Number(company), payload: JSON.stringify(screen),
                        });

                        if (! answer) return false;

                        this.ids[company] = answer.id;

                        // Typed into meanwhile: the newer one is still to be sent.
                        if (this.drafts[company]?.at === screen.at) {
                            this.drafts[company].unsent = false;
                            this.drafts[company].id = answer.id;
                            this.toBrowser(company);
                        }

                        return true;
                    },

                    /** Throws a company's unfinished delivery away. False when Pharmaco still has it. */
                    drop(company) {
                        const before = this.drafts[company];
                        delete this.drafts[company];
                        this.offBrowser(company);

                        return this.queue = this.queue.then(async () => {
                            if (! this.ids[company]) return true;

                            if (! await window.sendKept('DELETE', this.discardUrl(this.ids[company]))) {
                                // Still there, so it is shown again rather than coming back by itself later.
                                if (before && ! this.drafts[company]) {
                                    this.drafts[company] = before;
                                    this.toBrowser(company);
                                }

                                return false;
                            }

                            delete this.ids[company];

                            return true;
                        });
                    },
                    discardUrl(id) {
                        return @js(route('businesses.stock.receive.unfinished.discard', [$business, 0])).replace(/0$/, id);
                    },

                    async discard(company) {
                        this.sure = '';
                        if (! await this.drop(company)) this.notice = 'Could not discard the delivery. Please try again.';
                    },

                    async discardOther(other) {
                        this.sure = '';

                        if (await window.sendKept('DELETE', this.discardUrl(other.id))) {
                            this.others = this.others.filter(o => o.id !== other.id);
                        } else {
                            this.notice = 'Could not discard the delivery. Please try again.';
                        }
                    },

                    dropDraft() {
                        this.finished = true;
                        this.offBrowser(this.companyId);
                    },

                    /** A kept draft, back on the screen. Products since removed from the catalogue are left out. */
                    useDraft(draft) {
                        const known = new Set(this.products.map(p => p.id));
                        const lines = (draft.lines ?? []).filter(l => known.has(l.id));

                        this.linesFor = this.companyId = String(draft.companyId ?? '');
                        this.invoiceNo = draft.invoiceNo ?? '';
                        this.notes = draft.notes ?? '';
                        this.paid = draft.paid ?? '';
                        this.tax = draft.tax ?? '';
                        this.taxBy = draft.taxBy === 'amount' ? 'amount' : 'percent';
                        this.opening = this.mayOpen && (draft.opening ?? @js($openingDefault));
                        this.byOwner = @js($ownerCanPay) && !! draft.byOwner;
                        // A copy of its own, so typing here never changes what was kept.
                        this.lines = JSON.parse(JSON.stringify(lines));
                        this.removed = draft.removed ?? null;
                        this.mayBeSaved = !! (draft.mayBeSaved || draft.sending);
                        this.tried = false;
                        this.refused = [];
                        // A new batch row must not take the key of one brought back.
                        this.batchSeq = Math.max(this.batchSeq, ...lines.filter(l => l.extra).map(l => Number(String(l.key).split('-').pop()) || 0));
                        this.kept = this.draft;
                        this.syncFields();

                        return (draft.lines ?? []).length - lines.length;
                    },

                    /** The company box and the expiry boxes are drawn by script. */
                    syncFields() {
                        this.$nextTick(() => {
                            this.$refs.company?._kebabSync?.();
                            this.$refs.delivery?.querySelectorAll('[data-date-field]').forEach(f => f._dateSync?.());
                        });
                    },

                    /** The chosen company's unfinished delivery, if there is one. */
                    bringBack() {
                        const draft = this.drafts[this.companyId];

                        this.notice = '';

                        if (! draft) return false;

                        const missing = this.useDraft({ ...draft, companyId: this.companyId });

                        if (this.lines.length > 0) {
                            this.notice = 'Your unfinished delivery from ' + this.when(draft.at) + ' is back. It is not in stock until you press Save stock.'
                                + (missing > 0 ? ' ' + missing + (missing === 1 ? ' item is' : ' items are') + ' no longer in the catalogue and left out.' : '');
                        }

                        return true;
                    },

                    open(company) {
                        this.companyId = company;
                        this.syncFields();
                    },

                    changeCompany() {
                        const from = String(this.linesFor), to = String(this.companyId);

                        if (from === to) return;

                        const left = this.lines.length;

                        if (! this.bringBack()) {
                            // The bill's details typed before the company was chosen belong to it.
                            this.useDraft(from === ''
                                ? { companyId: to, invoiceNo: this.invoiceNo, notes: this.notes, paid: this.paid, tax: this.tax, taxBy: this.taxBy, opening: this.opening, byOwner: this.byOwner }
                                : { companyId: to });
                            if (from === '') this.keepDraft();
                        }

                        this.moved = from && to && left > 0 ? { companyId: from, company: this.companies[from], items: left } : null;
                        this.sure = '';
                        this.query = '';
                        this.fromTop();
                        if (this.unsent.length > 0) this.pushAll();

                        // So that a refresh comes back to the same company.
                        const here = new URL(window.location);
                        to ? here.searchParams.set('company', to) : here.searchParams.delete('company');
                        window.history.replaceState(null, '', here);
                    },

                    /** Only the company was chosen wrongly: its items, under this one instead. */
                    moveHere() {
                        const { companyId: from } = this.moved;
                        const draft = this.drafts[from];

                        this.moved = null;
                        if (! draft) return;

                        this.useDraft({ ...draft, companyId: this.companyId });
                        this.refileLines();
                        this.keepDraft();
                        this.drop(from);
                    },

                    /** Says again whose catalogue each line is from, for the company now chosen. */
                    refileLines() {
                        this.lines.forEach(l => {
                            const product = this.products.find(p => p.id === l.id);
                            if (product) l.other = this.ownProduct(product) ? '' : (product.company || 'another company');
                        });
                    },

                    /** The same screen open in two windows shows one delivery, so it cannot be saved from both. */
                    followOtherTab(event) {
                        if (! event.key?.startsWith(this.draftKey + '-') || this.finished || this.saving) return;

                        const company = event.key.slice(this.draftKey.length + 1);
                        const here = company === String(this.companyId);

                        if (event.newValue === null) {
                            delete this.drafts[company];
                            delete this.ids[company];

                            if (here) {
                                const had = this.lines.length > 0;
                                this.useDraft({ companyId: this.companyId });
                                if (had) this.notice = 'This delivery was saved or cleared in another window.';
                            }

                            return;
                        }

                        try {
                            const theirs = JSON.parse(event.newValue);
                            const newer = ! (this.drafts[company]?.at >= theirs.at);

                            // That window sends it; this one only shows it.
                            if (newer) this.drafts[company] = { ...theirs, sending: false, unsent: false };
                            if (theirs.id) this.ids[company] = theirs.id;
                            if (newer && here) this.useDraft(this.drafts[company]);
                        } catch (e) { /* not ours */ }
                    },

                    /** Exit and Back to stock ask first when there are items on the screen. */
                    askLeave(event) {
                        if (event.ctrlKey || event.metaKey || event.shiftKey || this.lines.length === 0) return;

                        event.preventDefault();
                        if (this.saving) return;

                        this.leavingTo = event.currentTarget.href;
                        this.$nextTick(() => this.$refs.later.focus());
                    },

                    async saveForLater() {
                        const to = this.leavingTo;

                        this.leaveBusy = true;
                        const kept = await this.pushAll();
                        this.leaveBusy = false;

                        if (! kept) {
                            this.leaveProblem = 'Could not connect to Pharmaco, so this is not saved for later yet. Please try again.';
                        } else if (this.leavingTo) {
                            window.location = to;
                        }
                    },

                    async discardAndLeave() {
                        const to = this.leavingTo;

                        this.leaveBusy = true;
                        const gone = await this.drop(String(this.companyId));
                        this.leaveBusy = false;

                        if (! gone) {
                            this.leaveProblem = 'Could not discard the delivery. Please try again.';
                            this.sure = '';

                            return;
                        }

                        this.finished = true;
                        window.location = to;
                    },

                    /** The window's own X, or a refresh: asked only while something is not kept yet. */
                    closing(event) {
                        if (this.finished || (! this.saving && this.unsent.length === 0)) return;

                        if (! this.saving) this.pushAll();
                        event.preventDefault();
                        event.returnValue = '';
                    },

                    /** Takes every line off, and keeps them to be put back. */
                    clearLines(why) {
                        if (this.lines.length === 0) return;

                        this.removed = { lines: this.lines, why };
                        this.lines = [];
                    },

                    putBack() {
                        const back = this.removed.lines;
                        const ids = new Set(back.map(l => l.id));

                        this.lines = back.concat(this.lines.filter(l => ! ids.has(l.id)));
                        this.refileLines();
                        this.removed = null;
                    },

                    // Each company has a delivery of its own. Changing company puts
                    // this one away and brings back the other's, if there is one.
                    init() {
                        this.linesFor = this.companyId;
                        this.gatherDrafts();
                        this.bringBack();

                        this.$watch('companyId', () => this.changeCompany());
                        this.$watch('draft', () => { if (this.draft !== this.kept) this.keepDraft(this.saving); });
                        this.$watch('leavingTo', () => { this.sure = ''; this.leaveProblem = ''; });
                        window.addEventListener('storage', event => this.followOtherTab(event));
                        window.addEventListener('beforeunload', event => this.closing(event));
                        window.addEventListener('pagehide', () => { if (! this.saving) this.pushAll(); });
                        // Come back to with the browser's Back button: started afresh.
                        window.addEventListener('pageshow', event => { if (event.persisted) window.location.reload(); });

                        // A new search starts from the top of what it found.
                        this.$watch('query', () => this.fromTop());

                        // The screen's own clock, in the business's timezone.
                        const tick = () => {
                            this.clock = new Date().toLocaleTimeString('en-US', {
                                timeZone: @js($business->timezone),
                                hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true,
                            });
                        };
                        tick();
                        setInterval(tick, 1000);
                    },

                    clock: '',

                    /** The pack's pieces, as its size on this delivery says. */
                    perOf(line) {
                        return piecesFromPack(this.mainOf(line).pack);
                    },

                    /** Whether the quantity typed is part of a pack rather than whole ones. */
                    isPart(line) {
                        const q = Number(line.packs);

                        return Number.isFinite(q) && q > 0 && ! Number.isInteger(q);
                    },

                    /** Part of a pack, counted in pieces to the nearest whole one. */
                    piecesOf(line) {
                        return Math.round((Number(line.packs) || 0) * this.perOf(line));
                    },

                    /** The quantity in packs that will actually be recorded. */
                    qty(line) {
                        const q = Number(line.packs) || 0;

                        return this.isPart(line) && this.perOf(line) > 1 ? this.piecesOf(line) / this.perOf(line) : q;
                    },

                    /** What is wrong with one line's quantity, in words; empty when nothing is. */
                    lineProblem(line) {
                        const q = Number(String(line.packs).trim());

                        for (const [field, what] of [['rate', 'cost'], ['trade', 'trade price'], ['mrp', 'MRP']]) {
                            const typed = line.extra ? String(line[field] ?? '').trim() : '';
                            if (typed !== '' && ! (Number(typed) > 0)) return line.name + ': enter the ' + what + ' as a number.';
                        }

                        if (String(line.packs).trim() === '' || ! Number.isFinite(q) || q <= 0) return line.name + ': enter a quantity.';

                        if (this.isPart(line)) {
                            if (! @js($business->sellsLoose())) return line.name + ': the quantity must be whole packs.';
                            if (this.perOf(line) < 2) return line.name + ': enter a pack size such as 3x10 for a part pack, or enter whole packs.';
                            if (this.piecesOf(line) < 1) return line.name + ': the quantity is less than one piece.';
                        }

                        return '';
                    },

                    /** Whether the delivery can be put into stock as it stands. */
                    get canSave() {
                        return this.problems.length === 0;
                    },

                    /** Everything standing in the way of saving, in words. */
                    get problems() {
                        const found = [];

                        if (@js($dayClosed)) found.push('Today is closed. Reopen the day before saving a delivery.');
                        if (! this.companyId) found.push('Select the company first.');
                        if (this.lines.length === 0) found.push('Add at least one product.');
                        if (this.needsInvoice) found.push('Invoice number is required.');
                        if (this.missingSellPrice > 0) {
                            found.push(this.missingSellPrice + ' ' + (this.missingSellPrice === 1 ? 'item needs' : 'items need') + ' an MRP.');
                        }

                        if (this.taxProblem) found.push(this.taxProblem);
                        this.lines.forEach(line => { const p = this.lineProblem(line); if (p) found.push(p); });
                        // One line for all of them: the rows themselves are
                        // marked in red, so the names are not listed again here.
                        const noExpiry = this.lines.filter(line => ! line.expires_on);

                        if (noExpiry.length === 1) {
                            found.push(noExpiry[0].name + ': enter the expiry date.');
                        } else if (noExpiry.length > 1) {
                            found.push(noExpiry.length + ' products need an expiry date. They are marked in red.');
                        }

                        this.lines.filter(line => this.farLine(line)).forEach(line => found.push(
                            line.name + ': expiry ' + this.farLine(line) + ' is more than 10 years away. Correct it, or confirm it on the row.'));

                        // What the server refused last time, until something is changed.
                        return found.length > 0 ? found : this.refused;
                    },

                    /** The first of them: kept for anything that shows only one. */
                    get problem() {
                        return this.problems[0] ?? '';
                    },

                    // Whether saving has been asked for: what is missing is
                    // only pointed out once somebody has tried.
                    tried: false,
                    saving: false,
                    refused: [],

                    /**
                     * Saves without leaving the page. Whatever is refused is
                     * listed, and every line typed is still there to correct.
                     */
                    async save() {
                        if (this.saving) return;

                        this.tried = true;
                        this.refused = [];

                        if (this.problems.length > 0) {
                            if (this.companyId && this.lines.length > 0 && this.needsInvoice) this.$refs.invoice.focus();

                            // Brought into view: the first row that still needs something.
                            const first = this.lines.find(l => ! l.expires_on || this.farLine(l) || this.lineProblem(l));
                            if (first) this.flashOn(first.key);

                            return;
                        }

                        this.saving = true;
                        // Marked as on its way, so a page closed now says so when reopened.
                        this.keepDraft(true);
                        // A copy still being sent must not arrive after the delivery is
                        // saved, or it would come back as unfinished.
                        await this.queue;

                        try {
                            const response = await fetch(this.$refs.form.action, {
                                method: 'POST',
                                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                                body: new FormData(this.$refs.form),
                                credentials: 'same-origin',
                            });

                            const answer = await response.json().catch(() => ({}));

                            if (response.ok && answer.redirect) {
                                this.dropDraft();
                                window.location = answer.redirect;

                                return;
                            }

                            // Answered, and not saved.
                            this.saving = false;
                            this.keepDraft();

                            if (response.status === 422) {
                                this.refused = [...new Set(Object.values(answer.errors ?? {}).flat())];
                            } else if (response.status === 419 || response.status === 401) {
                                this.refused = ['You have been signed out. Sign in again in another tab, then save here. Your entries are not lost.'];
                            } else {
                                this.refused = [answer.message || 'Could not save. Your entries are not lost. Please try again.'];
                            }

                            if (this.refused.length === 0) this.refused = ['Could not save. Your entries are not lost. Please try again.'];
                        } catch (e) {
                            this.refused = ['Could not connect to Pharmaco. Your entries are not lost. Check the connection and save again.'];
                        }

                        this.saving = false;
                        if (this.unsent.length > 0) this.pushSoon();
                    },
                };
            }
        </script>
    @endpush
</x-pos-layout>
