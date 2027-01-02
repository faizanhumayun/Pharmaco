# Pharmaco — working notes

A financial control layer for pharmaceutical distribution. Laravel 12, PHP, MySQL,
Blade. The full design lives in `docs/`; this file is the short version for anyone
writing code.

## Non-negotiables

These are not style preferences. Each one exists because breaking it silently
corrupts financial data.

1. **Money never touches a float.** `DECIMAL(18,2)` in MySQL, `App\Support\Money`
   in PHP (bcmath inside), `MoneyCast` on the model. Never `+` on a money attribute.
2. **No stored balances.** Balances are derived from `ledger_entries`. If you find
   yourself adding a `current_*` or `total_*` column to hold a running figure, stop.
3. **Posted records are immutable.** Enforced in the model's `saving` listener, not
   only in the controller. Corrections are new transactions.
4. **One writer, one reader.** `LedgerPoster` is the only class that writes
   `ledger_entries`; `BalanceService` is the only class that reads balances.
   Everything else asks them. Do not add a second path — the invariants are
   guaranteed by there being exactly one.
5. **Postings are synchronous**, inside the same `DB::transaction` as the document.
   Never queued — a posting that fails silently is the worst failure mode there is.
6. **`business_id` never comes from user input.** It comes from
   `CurrentBusiness`, set by `SetCurrentBusiness` middleware from the route and
   validated against membership.
7. **`business_date` is a `DATE`**, always distinct from `created_at`, and always
   derived in the business's own timezone.
8. **No soft deletes and no delete routes on financial tables.** Archive, reverse,
   or deactivate.

## Tenancy — three layers, all of them required

A leak is silent and severe, so this is defence in depth on purpose:

- `BelongsToBusiness` trait → `BusinessScope` global scope, plus `business_id`
  stamped on create.
- `Route::scopeBindings()` on the `/b/{business}` group.
- A policy check in the controller, even when the scope already filtered.

Raw SQL is banned on financial tables outside the balance service. A global scope
does not apply to `DB::table()`, and reports are exactly where people reach for it.

## Layout

```
app/Domain/Ledger/                LedgerPoster, BalanceService, ChartOfAccounts
app/Domain/<Context>/Actions/     one invokable class per business operation
app/Domain/<Context>/<Service>    the rules, testable in isolation
app/Support/                      Money, CurrentBusiness, BelongsToBusiness
app/Enums/                        BusinessType, BusinessStatus, BusinessRole, Permission
app/Http/Requests/                all validation — never in controllers
app/Policies/                     all authorization — never `if ($user->role === …)`
```

Controllers authorize, delegate to an action, and redirect. Nothing else.

## Roles

- **App Owner** — `users.is_platform_admin`. Operates the platform, is a member of
  no business. `Gate::before` grants platform abilities *only*; it is deliberately
  not a blanket bypass.
- **Business Owner / Admin / Entry Operator / Cashier** — `business_user.role`, per business, mirrored
  into Spatie roles with teams mode (`team_foreign_key = business_id`). A user may
  be owner of one business and operator of another.

Order Booker and Store Keeper are pending: listed as "Coming soon", not
assignable (`BusinessRole::isAvailable()`) until their work is built. Purchase
rates and stock at cost show only with `viewCosts`; profit and net position only
with `viewReports`.

Permissions live in `App\Enums\Permission`; roles are bundles of them, so a fourth
role later is configuration rather than code.

## Security code gate

An optional code asked for in front of the whole site, before sign-in matters:
`CheckSecurityCode` on the `web` group, `config/security-code.php` for the
default and the exemptions, codes in `security_codes`. The App Owner switches it
on and keeps the codes under Security code in the back office; that switch
(`SystemSetting` `security_code_enabled`) overrides `SECURITY_CODE_ENABLED`.
`/admin/*` and the sign-in pages are exempt on purpose, so the gate can always
be switched off. It replaces no authentication, tenancy or policy check.

## Devices

Which computer something was entered on. A browser that signs in gets a
long-lived cookie (`IdentifyDevice`) and a row in `devices`, named by the
people who use it ("Laptop POS 1") from the chip in the workspace and till
headers. `CurrentDevice` holds it for the request.

- A model that should say where it was entered uses the `RecordsDevice` trait
  and has a nullable `device_id` (bills, transactions, stock movements,
  orders, daily entries have it).
- Every audit step records `device_id`, `device_name` (as it was then) and
  `session_key`, a short fingerprint of the sign-in — never the session id.
- Work no browser did (the scheduler, an import) carries no device.
- One person in a business is signed in on one device at a time
  (`OneDeviceAtATime`, `users.signin_device`): the newest sign-in wins and
  the other device is signed out on its next request. The App Owner is exempt.

## Running in the shop, with a copy online

A shop can run the whole application on its own computer so the counter never
needs the internet. That computer holds the real books. The platform keeps a
**read-only copy** of them, which the owner opens from anywhere.

- Shop side: `mirror:push` (scheduled every five minutes) writes a snapshot of
  every table that holds the books and sends it to the platform. Offline, the
  snapshot stays on disk as a backup; unchanged books are not sent twice.
  `mirror:restore <file>` puts a snapshot back.
- Platform side: `POST /mirror/receive` (token, no session) loads a snapshot.
  By default into the platform's **own database** (`MergedImporter`): each
  shop has a block of ids (`shop id × 100,000,000`), every id and reference is
  moved into it by adding that number, people are matched by email, and the
  copy is checked against the snapshot (row counts, ledger totals) before it
  is kept. Its businesses carry `mirror_id`, which is what makes them
  read-only. Optionally into a database of the shop's own (`SnapshotImporter`),
  served by `MirrorHost` at `/copy/<slug>`.
- `MirrorReadOnly` turns away every request that would change a copy, and
  `LedgerPoster` refuses to post to one.
- **A new column that references another row must have a foreign key** (or be
  a `*_type`/`*_id` pair). `MergedImporter` stops with the column's name when
  it meets a reference it cannot classify, rather than copy a wrong number.

- **Paused for a fix.** `shop_mirrors.entry` says where a shop's books are
  entered: `shop` → `pausing` → `office` → `returning` → `shop`. The back
  office flips it (Businesses, the switch); the shop's computer asks once a
  minute (`mirror:state`) and does what it is told: lock and send its last
  entries (`ShopPause`, `ShopPaused`), or take the changes back
  (`ReturnPackage` on the platform, `ReturnApplier` in the shop) and open.
  Only in `office` is the copy writable (`Business::isReadOnlyCopy()`), and
  records made then are numbered from the shop's own block (`BlockIds`) so
  going home is the same subtraction for every row.

- **A lost shop computer.** Shop copies → Download books (`CopyExport`)
  turns a copy back into the shop's numbering as an ordinary snapshot for
  `mirror:restore`, which keeps the new computer's own back-office login.
  The token is kept encrypted (`ShopMirror::currentToken()`) so the
  replacement reuses it, and the platform refuses a snapshot with no
  businesses over a copy that has some.

A copy is writable only in `office`, when the shop's computer is locked:
one place at a time, always. Never sync in both directions at once — two places
posting to one ledger is how books stop agreeing. `Snapshot`,
`SnapshotImporter`, `MergedImporter`, `ReturnPackage`, `ReturnApplier` and `CopyExport` copy rows without their models on purpose — they are the
third documented exception to the raw-SQL rule, with the balance service and
`DeleteBusiness`. Setting a shop up: `docs/shop-computer.md`.

## Testing

`php artisan test` runs against MySQL (`pharmaco_test`), not SQLite — the schema
depends on MySQL behaviour and this is a financial system.

`tests/Feature/Tenancy/` is the isolation suite and `tests/Feature/Ledger/` is
the invariant suite. Every phase that adds a business-scoped table adds cases to
the first; every phase that posts adds cases to the second. Both must stay green.

Currently proven: every transaction balances, posted records are immutable for
every role including App Owner, a refused posting writes nothing at all, control
accounts equal the sum of their children, both derivations of net position agree,
receivable movement computed two ways agrees, drafts are excluded from every
figure, and MySQL CHECK constraints reject a bad line even when the service is
bypassed. `php artisan ledger:verify` runs the same checks against real data.

Helpers in `tests/Pest.php`: `platformAdmin()`, `businessWithMember($role)`.

## Front end

Blade + Tailwind + Alpine. No SPA, no Livewire, no Inertia. Revisit exactly once,
when invoice-level line-item grids arrive — not before. Charts (Phase 7) use
Chart.js.

### One place for the look

Every colour, font, corner and gap is defined once, in
`resources/css/pharmaco/tokens.css`. Change it there and every page follows.

- `tailwind.config.js` holds no values: `gray`/`slate`, `emerald`, `red` and the
  brand names (`paper`, `ink`, `line`…) all read CSS variables from that file.
- Never write a hex colour, an `rgb(...)` literal or a font name in a view, a
  stylesheet or the Tailwind config. Use a utility, or `var(--token)`.
- Accent scales are written `--a-50…950` and read as `--accent-50…950`, so
  **Strong colours** (`html.screen-strong`, per computer, from the device
  chip; `pharmacoScreen()` in `partials/theme-script.blade.php`) can map them
  a step darker and deepen the neutrals for dull LCDs. **High contrast**
  (`html.screen-contrast`, always together with `screen-strong`) goes further
  for old screens that show pale grey as white: pale greys and accent tints
  pulled well down. A new colour must look right in all three.
- Charts take colours from `themeColor('chart-1')` (see
  `partials/theme-script.blade.php`), which reads the same file.
- The usage rules are in `docs/brand-book.md`. The landing page's words are in
  `config/landing.php`; anything not built yet is labelled "Coming soon".

### Smaller screens

Handled once, in `resources/css/app.css` ("SMALLER SCREENS"), for a 13-inch
laptop or a Windows laptop at 125–150% scaling (about 1280 × 650):

- the root font size scales with the window's width (15px at 1280, 17px by
  about 1780), and since sizes are in rem everything follows;
- on a short window (`max-height: 820px`) page headings and page padding are
  tightened. The till's and receiving stock's rows and foot follow the height
  smoothly (`clamp(…vh…)`) instead, and those two screens have no breakpoint
  between tablet and desktop: browser zoom changes the reported size, so a
  breakpoint there makes the layout jump.

So write sizes in rem (Tailwind's own utilities, or `[9rem]`), not px, and a
new screen is compact for free. A row of fixed columns should give its text
column a minimum (`minmax(9rem,1fr)`) and scroll sideways rather than crush it.

### Lists: one search-and-filter bar

Every list filters through the `x-filter-bar` component
(`resources/views/components/filter-bar.blade.php`): fields with a label above
each, the apply button, a Clear button that shows only while something is
filtered, and the count on its own line under the bar. Do not hand-write a
`<form method="GET">` for filtering.

### Entry pop-ups

Add a product and Add a company open over the page. `resources/js/pop-ups.js`
gives an open one the keyboard (F2, F9, Escape) and knows whether the page
behind has unsaved entries; a pop-up never refreshes a page that has. They do
not close on a click outside, and ask before dropping what was typed.

### Unfinished deliveries and bills

What is typed on Add stock is kept in `unfinished_deliveries`, one per person
and company (`UnfinishedDeliveries`), until it is saved or discarded. It is not
a record: it posts nothing, counts nowhere and is not mirrored
(`mirror.skip_tables`). Only the person who started one can open it; others are
told it exists, and whoever manages the team may discard it. Saving the
delivery removes it in the same transaction. The browser's own copy is only for
what never reached the server.

The bill on the till works the same way: `unfinished_bills`, one per person
(`UnfinishedBills`), removed when it is saved or cleared. It comes back with
today's stock and prices; only a price typed at the till is kept. A correction
of a saved bill is not kept. Both screens send through `window.sendKept`
(`resources/js/keep.js`) and wait for a copy on its way before they save.

### Links that open beside the page

Write `target="_blank"` as usual. In the shop's own Pharmaco window
(`--app`, no tabs) `resources/js/app-window.js` opens those as a second bare
window, because the browser would otherwise open an ordinary one.

Exit POS goes back to the workspace window that is already open
(`window.backToWorkspace`, same file) and loads the dashboard only when there
is none. Links that open POS carry `rel="opener"` so it can close itself.

### Opening stock and the owner's money

Stock a business already had is put in through Add stock with **Opening stock**
ticked: Dr Stock, Cr Owner capital. No cash moves and nothing is owed. It is
ticked by itself until the first sale; after that only the owner may tick it
(`OpeningStock`). **Paid by owner** does the same for a later bill the owner
pays themselves. A `purchase_lines` row says which: `paid` is the drawer's
cash, `owner_paid` the owner's own money, `is_opening` stock from before. What
is settled on a bill is `settled()`, never `paid` alone.

What a company was already owed is added from its page (`RecordOpeningDue`),
off the owner's investment; what a customer already owed, from theirs
or while adding them
(`RecordCustomerOpening`), onto it. A customer's old amount is on no bill:
what is left of it is derived (`Outstanding::beforeBills()`), never stored. A
payment to a company is corrected with `ChangeCompanyPayment`, on its own day. Deliveries wrongly entered as purchases are moved
at `opening-stock` (`MoveDeliveriesToInvestment`), through `DayWriter`.
A delivery's bill is corrected on the day it is on, never on today.

**Correct figures** (back office, App Owner only, `CorrectNetPosition`): what
cash, receivables and payables really are is typed, and the difference is
posted as an opening balance correction, per customer or company, against
`OwnerCorrections` (3200): never the investment, and never Owner Drawings,
which the month-end draw reads. **Start fresh** (`StartFresh`, same page) makes
the investment equal today's net position by moving the difference out of that
same account; no sale, cost or expense is touched, so profit reports stay.

### Holidays

A day the business was shut is closed with `MarkHolidays`: no count, nothing
posts, `daily_closings.holiday` says why. `Holidays` works out which days it
may be: from the day due up to the first one with any trading on it, never a
later day on its own, so the chain keeps its order.

### Tax on a supplier's bill

Optional, typed on Add stock or Edit delivery as a percentage or in rupees
(`DeliveryTax`). Each receipt line holds its share (`order_receipt_lines.tax`),
so the bill, what is owed and the stock agree; `orders.tax_percent` is set only
when a percentage was typed. `rate` and a product's `purchase_rate` stay as the
supplier prints them, before tax; a batch costs `OrderReceiptLine::unitCost()`,
with it. A correction that does not mention tax keeps it. A figure typed as
either a percentage or an amount uses `x-percent-or-amount`, as the till's
discount does; the discount itself is always saved in rupees.

### Company audits: not found yet

A product left uncounted when its company's audit is finished is "not found
yet" (`NotFoundYet`): derived, never stored, and off by itself once any count
of it stands. It keeps its stock and can be sold. Found on another rack it is
counted there, and moved to that company only if whoever counts says so
(`MoveProductToCompany`). Only `WriteOffNotFound`, the owner's decision, takes
it off the books. The report lists what was counted and nothing else. A product
may be counted on one open audit at a time (`CompanyAuditItem::claimed()`).

### Whose stock it is

A product sits in one company's catalogue (`company_id`), but stock belongs to
the company that delivered the batch. Ask `CompanyStock` for what is held from
a company and `CompanyProduct::suppliedBy()` for its products; never group
stock by `company_id`. It is derived from the deliveries, never stored. Stock
with no delivery behind it is the catalogue company's. "Supplier not recorded"
(`Company::isPlaceholder()`) gives way wherever a real supplier is known. Two
companies sending the same batch number and expiry: the older delivery is taken
to sell first. Each company's stock is valued at the rate it charged
(`unit_cost` of its delivery). A company's sales are its own batches sold
(`SoldFrom`), read the same way. Company audits go by `company_id` on purpose:
a product has one place on the rack. A sale costs
what was paid for the goods that leave (`BatchPrices::costOf()`), and nothing
sells below the dearest rate still in stock (`BatchPrices::floor()`).

### Bills on paper

An A4 bill prints as pages `printSlip()` builds (`partials/print-portal`): the
parts of `slips/a4` marked `data-a4` are measured and laid out so the warranty
and signature end every page. Do not go back to a fixed or repeated foot: Chrome
prints a tall one over the items. The logo is in `business_logos`, in the
database so the online copy has it; without one, `Business::initials()`.

### Prices: pharmacy and distributor differ

`Business::sellsAtMrp()` — a pharmacy sells at the MRP and has no selling price
of its own (a discount is given at the till); a distributor keeps a trade price
as well as the MRP. Ask `CompanyProduct::sellingPriceFor($business)` for what a
product sells at; never read `trade_price` directly to price a sale.

**Batches can have prices of their own.** `stock_movements.mrp` / `trade_price`
are empty when a batch goes by its product's price, and `own_cost` says its
rate is not the one its product goes by. Read them only through `BatchPrices`, which
groups what is in stock by selling price; the till shows a row per group and
the bill line sends that group's `price_key`. One product can therefore be on
a bill twice, so anything about a bill's batches is keyed by bill line
(`stock_movements.pos_bill_line_id`), never by product. A delivery that changes
a product's price first calls `BatchPrices::hold()`, so stock already on the
shelf keeps the price printed on it. On a delivery, a product's first line is
its price from then on.

## Posting, in practice

```php
app(LedgerPoster::class)->post(new PostingSpec(
    business:  $business,
    date:      $business->today(),      // business timezone, not the server's
    type:      TransactionType::SaleCredit,
    lines:     [
        PostingLine::debit(AccountCode::MarketReceivables, '180000.00'),
        PostingLine::credit(AccountCode::Sales, '180000.00'),
    ],
    createdBy: $user,
    narration: 'Credit sales to market',
    source:    $dailyEntry,             // the document that caused it
));
```

A day's `DailyEntry` is written only through `DayWriter` (till, deliveries,
collections, company payments, expenses). The Daily Log screen
(`daily/day/{date}`) is read only — there is no hand-entered day form any more.
Closing a day lives there too: the Business standing section and the Close day
window (count, then close). `daily` is the one list of days, closed or not;
`closing` and `closing/day/{date}` only redirect to it.

The Close day window counts and closes in one step (`CloseDay`, both or
neither); a count saved earlier and still true is not taken again, so its
explained difference stays. A cash figure for the business as a whole is called
the business wallet there: cash from earlier days plus the day's count.

Accounts are named by `AccountCode`, never by id or name: ids differ per business
and names are editable. The poster refuses anything that does not balance, posts
into a closed period, names a non-postable account, or omits a reason on an
adjustment or reversal — and it writes nothing at all when it refuses.

Corrections go through `LedgerPoster::reverse($transaction, $reason, $user)`,
which mirrors every line, links both records in both directions, and leaves both
visible.
