{{--
    What this business decides for itself, laid out as the Daily Log is: the
    sections down the side, one shown at a time. The section is in the link
    (?section=…), so a reload, a save or a shared link opens the same one.

    The details, printing, colour and expiry sections are one form with one
    save, so nothing typed in one section is lost by moving to another before
    saving. Payment methods keep their own form and their own save.
--}}
@php
    $mainSections = ['details', 'printing', 'colour', 'expiry'];
    $enabledMethods = $mine->where('is_active', true)->count();

    $sections = [
        'details' => ['Business details', null],
        'printing' => ['Bills & printing', null],
        'colour' => ['Colour', null],
        'expiry' => ['Expiry warning', null],
        'payments' => ['Payment methods', $enabledMethods],
        'fixed' => ['Set in the back office', null],
    ];

    // A refused save names a field that may sit in another section: open
    // that one, and mark every section that has something to fix.
    $fieldSection = [
        'logo' => 'details', 'address' => 'details', 'phone' => 'details', 'email' => 'details', 'ntn' => 'details', 'drug_licence_no' => 'details', 'drug_licence_expires_on' => 'details',
        'receipt_format' => 'printing', 'receipt_footer' => 'printing', 'invoice_warranty' => 'printing', 'invoice_columns' => 'printing', 'bill_show_generic' => 'printing',
        'pos_net_bill' => 'printing', 'pos_print' => 'printing', 'pos_balance' => 'printing',
        'accent' => 'colour', 'expiry_alert_months' => 'expiry',
    ];
    $withErrors = collect($errors->keys())->map(fn ($k) => $fieldSection[$k] ?? null)->filter()->unique()->values();
    if ($withErrors->isNotEmpty() && ! $withErrors->contains($section)) {
        $section = $withErrors->first();
    }
    $go = fn (string $key) => route('businesses.settings.edit', [$business, 'section' => $key]);
@endphp

<x-workspace-layout :business="$business">
    <x-slot name="header">
        <div>
            <h1 class="text-xl font-semibold text-gray-900">Settings</h1>
            <p class="mt-1 text-sm text-gray-500">
                Business details shown on bills, POS settings and payment methods.
            </p>
        </div>
    </x-slot>

    <div class="w-full px-4 py-8 sm:px-6 lg:px-8"
         x-data="{
             section: @js($section),
             show(key) {
                 this.section = key;
                 const url = new URL(window.location);
                 url.searchParams.set('section', key);
                 history.replaceState(null, '', url);
             },
         }">
        <x-flash />

        <div class="flex flex-wrap items-start gap-6">
            {{-- The sections. On a narrow screen they sit above the content. --}}
            <nav aria-label="Sections of settings"
                 class="flex w-full flex-col gap-0.5 rounded-lg border border-line bg-white p-2 lg:w-60 lg:shrink-0">
                @foreach ($sections as $key => [$label, $count])
                    <a href="{{ $go($key) }}" x-on:click.prevent="show(@js($key))"
                       :aria-current="section === @js($key) ? 'page' : null"
                       class="flex items-center justify-between gap-3 rounded-md px-3 py-2 text-sm"
                       :class="section === @js($key) ? 'bg-emerald-50 font-semibold text-emerald-800' : 'text-gray-700 hover:bg-gray-50'">
                        <span>{{ $label }}</span>
                        @if ($withErrors->contains($key))
                            <span class="h-2 w-2 rounded-full bg-red-600" title="Something here needs fixing"></span>
                        @elseif ($count !== null)
                            <span class="rounded-full px-2 py-0.5 text-xs tabular-nums"
                                  :class="section === @js($key) ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-600'">{{ $count }}</span>
                        @endif
                    </a>
                @endforeach
            </nav>

            <div class="min-w-0 flex-1">
                <form method="POST" action="{{ route('businesses.settings.update', $business) }}" enctype="multipart/form-data"
                      x-show="@js($mainSections).includes(section)" @if (! in_array($section, $mainSections, true)) x-cloak @endif>
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="section" :value="section">

                    <x-panel>
                        <div x-show="section === 'details'" @if ($section !== 'details') x-cloak @endif>
                            <div class="border-b border-gray-200 px-4 py-4 sm:px-6">
                                <h2 class="text-base font-semibold text-gray-900">Business details</h2>
                                <p class="mt-1 text-sm text-gray-500">Printed at the top of every bill and order form.</p>
                            </div>
                            <div class="grid gap-4 p-4 sm:grid-cols-2 sm:p-6">
                                {{-- Seen before it is saved. Without one the bills carry the initials. --}}
                                <div class="sm:col-span-2" x-data="{ image: @js($business->logo?->image), chosen: false, remove: false,
                                         pick(file) { if (! file) return; URL.revokeObjectURL(this.image); this.image = URL.createObjectURL(file); this.chosen = true; this.remove = false; } }">
                                    <x-input-label for="logo" value="Logo" />
                                    <p class="text-xs text-gray-500">
                                        Printed at the top of the A4 invoice and the till slip. PNG or JPG. Without a logo, the initials are printed.
                                    </p>
                                    <div class="mt-2 flex flex-wrap items-center gap-4">
                                        <span class="flex min-h-[5rem] min-w-[7rem] items-center justify-center rounded-md border border-gray-200 bg-white p-2 text-gray-900">
                                            <img x-show="image" x-cloak :src="image || ''" alt="Logo" class="slip-logo">
                                            <span x-show="! image" class="slip-initials">{{ $business->initials() }}</span>
                                        </span>
                                        <input id="logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp" x-ref="file" x-on:change="pick($event.target.files[0])"
                                               class="text-sm text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-gray-900 hover:file:bg-gray-200">
                                        <input type="hidden" name="remove_logo" :value="remove ? 1 : 0">
                                        <button type="button" x-show="image" x-cloak x-on:click="image = null; chosen = false; remove = true; $refs.file.value = ''"
                                                class="text-sm font-semibold text-red-700 hover:underline">Remove logo</button>
                                    </div>
                                    <p x-show="chosen || remove" x-cloak class="mt-1 text-xs font-medium text-amber-700">Press Save settings to keep this change.</p>
                                    <x-input-error :messages="$errors->get('logo')" class="mt-1" />
                                </div>
                                <div class="sm:col-span-2">
                                    <x-input-label for="address" value="Address" />
                                    <x-text-input id="address" name="address" type="text" class="mt-1 block w-full"
                                                  :value="old('address', $business->address)"
                                                  placeholder="Shop and street, town" maxlength="255" />
                                    <x-input-error :messages="$errors->get('address')" class="mt-1" />
                                </div>

                                <div>
                                    <x-input-label for="phone" value="Phone" />
                                    <x-text-input id="phone" name="phone" type="text" class="mt-1 block w-full"
                                                  :value="old('phone', $business->phone)" placeholder="0300 1234567" maxlength="40" />
                                    <x-input-error :messages="$errors->get('phone')" class="mt-1" />
                                </div>

                                <div>
                                    <x-input-label for="email" value="Email" />
                                    <x-text-input id="email" name="email" type="email" class="mt-1 block w-full"
                                                  :value="old('email', $business->email)" maxlength="160" />
                                    <x-input-error :messages="$errors->get('email')" class="mt-1" />
                                </div>

                                <div>
                                    <x-input-label for="ntn" value="NTN / tax number" />
                                    <x-text-input id="ntn" name="ntn" type="text" class="mt-1 block w-full"
                                                  :value="old('ntn', $business->ntn)" maxlength="40" />
                                    <x-input-error :messages="$errors->get('ntn')" class="mt-1" />
                                </div>

                                {{-- Printed on the A4 invoice beside the NTN: a pharmacy
                                     buys only from a licensed distributor and checks. --}}
                                <div>
                                    <x-input-label for="drug_licence_no" value="Drug licence no." />
                                    <x-text-input id="drug_licence_no" name="drug_licence_no" type="text" class="mt-1 block w-full"
                                                  :value="old('drug_licence_no', $business->drug_licence_no)" placeholder="01-374-0006-99376D" maxlength="60" />
                                    <x-input-error :messages="$errors->get('drug_licence_no')" class="mt-1" />
                                </div>

                                <div>
                                    <x-input-label for="drug_licence_expires_on" value="Licence valid until" />
                                    <input id="drug_licence_expires_on" name="drug_licence_expires_on" type="date"
                                           value="{{ old('drug_licence_expires_on', $business->drug_licence_expires_on?->toDateString()) }}"
                                           class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                    <x-input-error :messages="$errors->get('drug_licence_expires_on')" class="mt-1" />
                                </div>
                            </div>

                            {{-- A bill with nothing but a name on it is the thing people
                                 notice only once it has gone out. --}}
                            @unless ($business->address || $business->phone || $business->email || $business->ntn)
                                <p class="border-t border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 sm:px-6">
                                    Your bills show only the business name. Address, phone and NTN are missing.
                                </p>
                            @endunless
                        </div>

                        <div x-show="section === 'printing'" @if ($section !== 'printing') x-cloak @endif>
                            <div class="border-b border-gray-200 px-4 py-4 sm:px-6">
                                <h2 class="text-base font-semibold text-gray-900">Bills &amp; printing</h2>
                                <p class="mt-1 text-sm text-gray-500">The bill format, the slip's footer and how the till starts each bill.</p>
                            </div>
                            <div class="space-y-6 p-4 sm:p-6">
                                <div>
                                    <x-input-label value="Printer" />
                                    <p class="text-xs text-gray-500">The bill format that opens first. Both formats can be printed from any bill.</p>
                                    <div class="mt-2 grid gap-3 sm:grid-cols-2">
                                        @foreach ($formats as $format)
                                            <label class="flex cursor-pointer items-start gap-3 rounded-md border px-3 py-2.5
                                                          {{ old('receipt_format', $business->receiptFormat()->value) === $format->value
                                                              ? 'border-emerald-600 bg-emerald-50/60 ring-1 ring-emerald-600'
                                                              : 'border-gray-200 hover:border-gray-300' }}">
                                                <input type="radio" name="receipt_format" value="{{ $format->value }}"
                                                       @checked(old('receipt_format', $business->receiptFormat()->value) === $format->value)
                                                       class="mt-0.5 text-emerald-700 focus:ring-emerald-600">
                                                <span>
                                                    <span class="block text-sm font-medium text-gray-900">{{ $format->label() }}</span>
                                                    <span class="block text-xs leading-snug text-gray-500">{{ $format->description() }}</span>
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                    <x-input-error :messages="$errors->get('receipt_format')" class="mt-1" />
                                </div>

                                {{-- The foot of a till slip, in the business's own words:
                                     a small editor, shown at the width and size it prints. --}}
                                <div x-data="{
                                        html: @js(old('receipt_footer', $business->receipt_footer) ?? ''),
                                        init() { this.$refs.editor.innerHTML = this.html; },
                                        sync() { this.html = this.$refs.editor.innerHTML; },
                                        mark(command) { this.$refs.editor.focus(); document.execCommand(command, false); this.sync(); },
                                        reset() { this.$refs.editor.innerHTML = ''; this.sync(); this.$refs.editor.focus(); },
                                        get empty() { return this.html.replace(/<[^>]*>|&nbsp;|\s/g, '') === ''; },
                                     }">
                                    <x-input-label value="Bill footer" />
                                    <p class="text-xs text-gray-500">
                                        Printed at the bottom of every POS slip, for example a thank-you note, opening
                                        hours or return policy. Leave empty to use the default text.
                                    </p>

                                    <input type="hidden" name="receipt_footer" :value="html">

                                    <div class="mt-2 w-full max-w-md overflow-hidden rounded-md border border-gray-300 bg-white shadow-sm focus-within:border-emerald-600 focus-within:ring-1 focus-within:ring-emerald-600">
                                        <div class="flex items-center gap-1 border-b border-gray-200 bg-gray-50 px-2 py-1.5">
                                            @foreach (['bold' => ['B', 'font-bold', 'Bold'], 'italic' => ['I', 'italic', 'Italic'], 'underline' => ['U', 'underline', 'Underline']] as $command => [$letter, $style, $title])
                                                <button type="button" x-on:mousedown.prevent x-on:click="mark('{{ $command }}')" title="{{ $title }}"
                                                        class="flex h-7 w-7 items-center justify-center rounded text-sm text-gray-700 hover:bg-gray-200 {{ $style }}">{{ $letter }}</button>
                                            @endforeach
                                            <span class="mx-1 h-4 w-px bg-gray-300"></span>
                                            <button type="button" x-on:mousedown.prevent x-on:click="mark('insertUnorderedList')" title="Bullet points. Click again to turn off."
                                                    class="flex h-7 items-center gap-1 rounded px-2 text-xs font-medium text-gray-700 hover:bg-gray-200">
                                                <span class="text-base leading-none">•</span> Bullets
                                            </button>
                                            <button type="button" x-on:mousedown.prevent x-on:click="mark('insertLineBreak')" title="New line. The Enter key does the same."
                                                    class="flex h-7 items-center gap-1 rounded px-2 text-xs font-medium text-gray-700 hover:bg-gray-200">
                                                <span class="text-base leading-none">↵</span> New line
                                            </button>
                                            <button type="button" x-on:click="reset()"
                                                    class="ml-auto rounded px-2 py-1 text-xs font-medium text-gray-500 hover:bg-gray-200 hover:text-gray-800">Clear</button>
                                        </div>

                                        {{-- As on the slip: 80mm wide, centred, small. --}}
                                        <div class="relative bg-gray-50 px-3 py-3">
                                            <div x-ref="editor" contenteditable="true" x-on:input="sync()" x-on:blur="sync()"
                                                 x-on:paste.prevent="document.execCommand('insertText', false, $event.clipboardData.getData('text/plain')); sync()"
                                                 role="textbox" aria-multiline="true" aria-label="Bill footer"
                                                 class="slip-words mx-auto min-h-[4.5rem] w-[80mm] max-w-full bg-white px-3 py-2 text-center text-[11px] font-medium text-gray-900 shadow-sm ring-1 ring-slate-200 focus:outline-none [&_ul]:list-disc [&_ul]:pl-4 [&_ul]:text-left [&_ol]:list-decimal [&_ol]:pl-4 [&_ol]:text-left"></div>
                                            <p x-show="empty" class="pointer-events-none absolute inset-x-0 top-5 text-center text-[11px] font-medium text-gray-400">
                                                {{ \App\Models\Business::DEFAULT_RECEIPT_FOOTER }}
                                            </p>
                                        </div>
                                    </div>
                                    <x-input-error :messages="$errors->get('receipt_footer')" class="mt-1" />
                                </div>

                                {{-- Which columns the A4 invoice's item table prints. A
                                     distributor that gives no scheme or line discount
                                     can leave those columns off. --}}
                                <div>
                                    <x-input-label value="Columns on the A4 invoice" />
                                    <p class="text-xs text-gray-500">
                                        Untick a column to leave it off the A4 invoice. S#, description, quantity and total
                                        always print. On the net bill only batch, expiry and form follow this. The till slip is not affected.
                                    </p>
                                    <input type="hidden" name="invoice_columns_sent" value="1">
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        {{-- MRP beside the trade price is a distributor's column. --}}
                                        @foreach (\Illuminate\Support\Arr::except(\App\Models\Business::INVOICE_COLUMNS, $business->sellsAtMrp() ? ['mrp'] : []) as $key => $label)
                                            @php($on = old('invoice_columns_sent') ? in_array($key, old('invoice_columns', []), true) : $business->invoiceShows($key))
                                            <label class="flex cursor-pointer items-center gap-2 rounded-md border border-gray-200 px-3 py-2 text-sm hover:border-gray-300">
                                                <input type="checkbox" name="invoice_columns[]" value="{{ $key }}" @checked($on)
                                                       class="rounded border-gray-300 text-emerald-700 focus:ring-emerald-600">
                                                <span class="text-gray-900">{{ $key === 'tp_rate' && $business->sellsAtMrp() ? 'MRP' : $label }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    <x-input-error :messages="$errors->get('invoice_columns')" class="mt-1" />
                                </div>

                                {{-- The salt under the brand on every bill: Amoxil, and
                                     under it Amoxicillin. --}}
                                <label class="flex items-start gap-3 rounded-md border border-gray-200 px-3 py-2">
                                    <input type="hidden" name="bill_show_generic" value="0">
                                    <input type="checkbox" name="bill_show_generic" value="1" @checked(old('bill_show_generic', $business->bill_show_generic))
                                           class="mt-0.5 h-4 w-4 rounded border-gray-300 text-emerald-700 focus:ring-emerald-600">
                                    <span>
                                        <span class="block text-sm font-medium text-gray-900">Show generic name on bills</span>
                                        <span class="block text-xs text-gray-500">Prints each product's generic name under its name, e.g. Amoxil, then Amoxicillin. On the A4 invoice, the net bill and the till slip. Products with no generic name print as before.</span>
                                    </span>
                                </label>

                                {{-- The warranty the Drugs Act asks a distributor to give on
                                     every invoice. Printed as typed, at the foot of the A4
                                     invoice and the net bill; never on a till slip. --}}
                                <div>
                                    <x-input-label for="invoice_warranty" value="Warranty on A4 invoices" />
                                    <p class="text-xs text-gray-500">
                                        Printed at the foot of every page of an A4 invoice, for example your Form 2A warranty under the
                                        Drugs Act 1976 with the name of the person giving it. Leave empty to print none.
                                    </p>
                                    <textarea id="invoice_warranty" name="invoice_warranty" rows="5" maxlength="3000"
                                              class="mt-2 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">{{ old('invoice_warranty', $business->invoice_warranty) }}</textarea>
                                    <x-input-error :messages="$errors->get('invoice_warranty')" class="mt-1" />
                                </div>

                                {{-- How the till starts each bill. The counter can still
                                     switch any of these for one bill; the next bill starts
                                     here again. --}}
                                <div>
                                    <x-input-label value="Default options for every bill" />
                                    <p class="text-xs text-gray-500">
                                        The default POS options. The user can turn any of these on or off for a
                                        single bill with the switches at the top of the POS screen.
                                    </p>
                                    <div class="mt-2 space-y-2">
                                        @foreach ([
                                            'pos_print' => ['Print', 'After saving, show the bill ready to print.', true],
                                            'pos_net_bill' => ['Net ' . \App\Enums\ReceiptFormat::TRADE_DISCOUNT_PERCENT . '% bill', 'Show prices before the ' . \App\Enums\ReceiptFormat::TRADE_DISCOUNT_PERCENT . '% trade discount, for reference. The amount payable stays at trade price.', $business->offersNetBill()],
                                            'pos_balance' => ['Balance', 'After saving, show the customer\'s account.', true],
                                        ] as $switch => [$title, $does, $offered])
                                            @continue(! $offered)
                                            <label class="flex items-start gap-3 rounded-md border border-gray-200 px-3 py-2">
                                                <input type="hidden" name="{{ $switch }}" value="0">
                                                <input type="checkbox" name="{{ $switch }}" value="1" @checked(old($switch, $business->{$switch}))
                                                       class="mt-0.5 h-4 w-4 rounded border-gray-300 text-emerald-700 focus:ring-emerald-600">
                                                <span>
                                                    <span class="block text-sm font-medium text-gray-900">{{ $title }}</span>
                                                    <span class="block text-xs text-gray-500">{{ $does }}</span>
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div x-show="section === 'colour'" @if ($section !== 'colour') x-cloak @endif>
                            <div class="border-b border-gray-200 px-4 py-4 sm:px-6">
                                <h2 class="text-base font-semibold text-gray-900">Colour</h2>
                                <p class="mt-1 text-sm text-gray-500">The colour of this business's screens.</p>
                            </div>
                            <div class="p-4 sm:p-6">
                                {{-- The colour of this business's own screens, from a fixed
                                     set. Each swatch wears its own colour by carrying that
                                     colour's class, so no colour is written here. --}}
                                <div x-data="{ accent: @js(old('accent', $business->accentColour()->value)) }">
                                    <x-input-label value="Colour" />
                                    <p class="text-xs text-gray-500">
                                        Colour of buttons, links and highlights on all screens, including POS.
                                        Red and amber are used for warnings and blue for receiving stock, so they are not available.
                                    </p>
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        @foreach (\App\Enums\AccentColour::cases() as $colour)
                                            <label class="accent-{{ $colour->value }} cursor-pointer">
                                                <input type="radio" name="accent" value="{{ $colour->value }}" x-model="accent" class="sr-only">
                                                <span class="flex items-center gap-2 rounded-md border bg-white px-3 py-2 text-sm"
                                                      :class="accent === '{{ $colour->value }}' ? 'border-emerald-700 ring-1 ring-emerald-700 font-semibold text-emerald-800' : 'border-gray-300 text-gray-700 hover:border-gray-400'">
                                                    <span class="h-5 w-5 rounded-full bg-emerald-700"></span>
                                                    {{ $colour->label() }}
                                                    @if ($colour === \App\Enums\AccentColour::defaultFor($business->business_type))
                                                        <span class="text-xs font-normal text-gray-400">default</span>
                                                    @endif
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                    <x-input-error :messages="$errors->get('accent')" class="mt-1" />
                                </div>
                            </div>
                        </div>

                        <div x-show="section === 'expiry'" @if ($section !== 'expiry') x-cloak @endif>
                            <div class="border-b border-gray-200 px-4 py-4 sm:px-6">
                                <h2 class="text-base font-semibold text-gray-900">Expiry warning</h2>
                                <p class="mt-1 text-sm text-gray-500">How far ahead POS warns about stock running out of date.</p>
                            </div>
                            <div class="p-4 sm:p-6">
                                {{-- How much notice the counter gives before a batch is out
                                     of date. What "soon" means is a trade judgement: a
                                     distributor will not take short-dated goods at all,
                                     while a counter may only care weeks ahead. --}}
                                <div>
                                    <x-input-label for="expiry_alert_months" value="Expiry warning" />
                                    <p class="text-xs text-gray-500">
                                        Stock that expires within this period is highlighted at POS, so it is not
                                        sold by mistake.
                                    </p>
                                    <select id="expiry_alert_months" name="expiry_alert_months"
                                            class="mt-2 block w-full max-w-xs rounded-md border-gray-300 shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                        @foreach ([3 => '3 months ahead', 6 => '6 months ahead', 9 => '9 months ahead', 12 => '12 months ahead', 18 => '18 months ahead'] as $months => $label)
                                            <option value="{{ $months }}" @selected((string) old('expiry_alert_months', $business->expiryAlertMonths()) === (string) $months)>{{ $label }}</option>
                                        @endforeach
                                        <option value="" @selected(old('expiry_alert_months', $business->expiryAlertMonths()) === null)>Do not warn</option>
                                    </select>
                                    <p class="mt-1 text-xs text-gray-500">
                                        Expired stock is always shown in red.
                                    </p>
                                    <x-input-error :messages="$errors->get('expiry_alert_months')" class="mt-1" />
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center justify-end gap-3 border-t border-gray-200 px-4 py-3 sm:px-6">
                            <p class="mr-auto text-xs text-gray-500">Saves business details, bills &amp; printing, colour and expiry warning together.</p>
                            <button class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">
                                Save settings
                            </button>
                        </div>
                    </x-panel>
                </form>

                {{-- A form of its own: which ways of being paid this business uses.
                     The list is the platform's; the choice, and the account title that
                     prints for each, are this business's. --}}
                <form method="POST" action="{{ route('businesses.settings.payment-methods', $business) }}" x-show="section === 'payments'" @if ($section !== 'payments') x-cloak @endif
                      x-data="{ bank: {{ $mine->filter(fn ($m) => $m->is_active && ($paymentMethods['bank'] ?? collect())->contains('id', $m->payment_method_id))->isNotEmpty() ? 'true' : 'false' }} }">
                    @csrf
                    @method('PUT')

                    <x-panel title="Payment methods"
                             description="Payment methods other than cash. Money received this way is recorded in its own account, not in cash in hand, so the cash count stays correct.">
                        <div class="space-y-5 p-4 sm:p-6">
                            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                @foreach ($paymentMethods['wallet'] ?? [] as $method)
                                    @php($on = (bool) ($mine[$method->id]->is_active ?? false))
                                    <label class="flex items-start gap-3 rounded-md border border-gray-200 px-3 py-2.5 hover:border-gray-300">
                                        <input type="checkbox" name="methods[]" value="{{ $method->id }}" @checked($on)
                                               class="mt-1 rounded text-emerald-700 focus:ring-emerald-600">
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-sm font-medium text-gray-900">{{ $method->name }}</span>
                                            <input type="text" name="titles[{{ $method->id }}]" value="{{ $mine[$method->id]->title ?? '' }}"
                                                   placeholder="Account number (optional)" maxlength="160"
                                                   class="mt-1 block w-full rounded-md border-gray-300 py-1 text-xs shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                        </span>
                                    </label>
                                @endforeach

                                <label class="flex items-start gap-3 rounded-md border border-gray-200 px-3 py-2.5 hover:border-gray-300">
                                    <input type="checkbox" x-model="bank" class="mt-1 rounded text-emerald-700 focus:ring-emerald-600">
                                    <span>
                                        <span class="block text-sm font-medium text-gray-900">Bank transfer</span>
                                        <span class="block text-xs text-gray-500">Select the banks where you have accounts.</span>
                                    </span>
                                </label>
                            </div>

                            <div x-show="bank" x-cloak>
                                <p class="text-sm font-medium text-gray-900">Your banks</p>
                                <div class="mt-2 grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                                    @foreach ($paymentMethods['bank'] ?? [] as $method)
                                        @php($on = (bool) ($mine[$method->id]->is_active ?? false))
                                        <label class="flex items-start gap-3 rounded-md border border-gray-200 px-3 py-2 hover:border-gray-300">
                                            {{-- Unticking "Bank transfer" switches every bank off. --}}
                                            <input type="checkbox" name="methods[]" value="{{ $method->id }}" @checked($on) :disabled="! bank"
                                                   class="mt-1 rounded text-emerald-700 focus:ring-emerald-600">
                                            <span class="min-w-0 flex-1">
                                                <span class="block text-sm text-gray-900">{{ $method->name }}</span>
                                                <input type="text" name="titles[{{ $method->id }}]" value="{{ $mine[$method->id]->title ?? '' }}"
                                                       placeholder="Account title / number (optional)" maxlength="160"
                                                       class="mt-1 block w-full rounded-md border-gray-300 py-1 text-xs shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center justify-between gap-3 border-t border-gray-200 px-4 py-3 sm:px-6">
                            <p class="text-xs text-gray-500">A method that is switched off is hidden at POS. Amounts already received through it stay in the records.</p>
                            <button class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">
                                Save payment methods
                            </button>
                        </div>
                    </x-panel>
                </form>

                {{-- What this screen deliberately cannot change. --}}
                <div x-show="section === 'fixed'" @if ($section !== 'fixed') x-cloak @endif>
                    <x-panel title="Set in the back office"
                             description="These settings control how the accounts are kept. They cannot be changed here.">
                        <dl class="divide-y divide-gray-100 text-sm">
                            @foreach ([
                                'Name' => $business->name,
                                'Business type' => $business->business_type->label(),
                                // Not a choice: a distributor moves whole packs and
                                // cartons, a pharmacy breaks them open. It follows
                                // from the kind of business and nothing else.
                                'Stock counted in' => $business->unit()->many(),
                                'Currency' => $business->currency,
                                'Timezone' => $business->timezone,
                                'Opening date' => $business->opening_date?->format('j M Y') ?? 'not set',
                                'Closed through' => $business->locked_through_date?->format('j M Y') ?? '—',
                            ] as $label => $value)
                                <div class="flex items-baseline justify-between gap-3 px-4 py-2.5 sm:px-6">
                                    <dt class="text-gray-500">{{ $label }}</dt>
                                    <dd class="text-right font-medium text-gray-900">{{ $value }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        <p class="px-4 py-3 text-xs leading-relaxed text-gray-500 sm:px-6">
                            The timezone decides the date of each sale. It cannot be changed after the
                            business has records.
                        </p>
                    </x-panel>
                </div>
            </div>
        </div>
    </div>
</x-workspace-layout>
