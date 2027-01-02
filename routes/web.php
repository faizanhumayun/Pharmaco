<?php

use App\Http\Controllers\Admin\BusinessController;
use App\Http\Controllers\Admin\BusinessImportController;
use App\Http\Controllers\Admin\BusinessMemberController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\OpeningBalanceController;
use App\Http\Controllers\Admin\PaymentMethodController;
use App\Http\Controllers\Admin\ShopMirrorController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Business\AttentionController;
use App\Http\Controllers\Business\AuditController;
use App\Http\Controllers\Business\CollectionController;
use App\Http\Controllers\Business\CompanyAuditController;
use App\Http\Controllers\Business\CompanyController;
use App\Http\Controllers\Business\DailyClosingController;
use App\Http\Controllers\Business\DailyEntryController;
use App\Http\Controllers\Business\DashboardController as BusinessDashboardController;
use App\Http\Controllers\Business\DirectDeliveryController;
use App\Http\Controllers\Business\ExpenseCategoryController;
use App\Http\Controllers\Business\ExpiringStockController;
use App\Http\Controllers\Business\HistoryController;
use App\Http\Controllers\Business\LedgerController;
use App\Http\Controllers\Business\OrderController;
use App\Http\Controllers\Business\PharmacyController;
use App\Http\Controllers\Business\PosBillController;
use App\Http\Controllers\Business\PosController;
use App\Http\Controllers\Business\PriceListImportController;
use App\Http\Controllers\Business\ProductController;
use App\Http\Controllers\Business\ReportController;
use App\Http\Controllers\Business\SettingsController;
use App\Http\Controllers\Business\StockVerificationController;
use App\Http\Controllers\Business\TeamController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\MirrorStatusController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SecurityCodeController;
use App\Http\Controllers\ShopCopyController;
use App\Models\Business;
use App\Models\PosBill;
use Illuminate\Support\Facades\Route;

// The public landing page. Its feature list is config/landing.php — add a
// feature there when it ships.
Route::view('/', 'landing')->name('home');

// A shop's read-only copy, opened under the platform's own address. Stepping
// in shows the copy's own sign-in page; stepping out returns to the platform.
Route::get('/copy/{slug}', [ShopCopyController::class, 'enter'])->name('copy.enter');
Route::get('/copy-leave', [ShopCopyController::class, 'leave'])->name('copy.leave');

// Security code gate entry (public; exempt from the gate itself). Throttled,
// because a short code is otherwise there to be guessed.
Route::get('/security-code', [SecurityCodeController::class, 'show'])->name('security-code');
Route::post('/security-code', [SecurityCodeController::class, 'verify'])
    ->middleware('throttle:10,1')
    ->name('security-code.verify');

Route::get('/dashboard', fn () => redirect(auth()->user()->homeRoute()))
    ->middleware('auth')
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    // A shop's own computer: is there internet, is the online copy up to
    // date, and send it now. Read by the indicator at the top of its screens.
    Route::get('/mirror/status', [MirrorStatusController::class, 'show'])->name('mirror.status');
    Route::post('/mirror/sync', [MirrorStatusController::class, 'sync'])
        ->middleware('throttle:6,1')->name('mirror.sync');

    // Naming the computer in front of you.
    Route::patch('/device', [DeviceController::class, 'update'])->name('device.update');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::view('/no-business', 'no-business')->name('no-business');
});

/*
 * Back office — platform scope.
 *
 * The App Owner operates the platform and belongs to no business, so these
 * routes carry no business context and are guarded by the platform check alone.
 */
Route::middleware(['auth', 'platform.admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');

        // destroy is allowed only while a business is still setup data; the policy
        // refuses it the moment anything has been posted.
        Route::resource('businesses', BusinessController::class);
        // Empties a business and keeps it: for starting one again after a
        // wrong import or opening balance, without setting it up again.
        Route::delete('businesses/{business}/data', [BusinessController::class, 'clearData'])
            ->name('businesses.data.destroy');
        Route::patch('businesses/{business}/status', [BusinessController::class, 'changeStatus'])
            ->name('businesses.status');

        Route::post('businesses/{business}/members', [BusinessMemberController::class, 'store'])
            ->name('businesses.members.store');
        Route::delete('businesses/{business}/members/{user}', [BusinessMemberController::class, 'destroy'])
            ->name('businesses.members.destroy');

        // Cash, receivables and payables brought to what they really are, as
        // corrections of the opening balance.
        Route::get('businesses/{business}/correct-figures', [App\Http\Controllers\Admin\CorrectFiguresController::class, 'show'])
            ->name('businesses.correct-figures');
        Route::post('businesses/{business}/correct-figures', [App\Http\Controllers\Admin\CorrectFiguresController::class, 'store'])
            ->name('businesses.correct-figures.store');
        // The investment becomes what the business has today; profit counts from 0.
        Route::post('businesses/{business}/start-fresh', [App\Http\Controllers\Admin\CorrectFiguresController::class, 'startFresh'])
            ->name('businesses.start-fresh');

        // Opening balance — the business's starting financial position.
        Route::prefix('businesses/{business}/opening-balance')
            ->name('businesses.opening.')
            ->controller(OpeningBalanceController::class)
            ->group(function () {
                Route::get('/', 'show')->name('show');
                Route::get('edit', 'edit')->name('edit');
                Route::put('/', 'update')->name('update');
                Route::get('review', 'review')->name('review');
                Route::post('finalize', 'finalize')->name('finalize');
                Route::post('correct', 'correct')->name('correct');
            });

        // Moving a business in from its old POS: upload its database, preview
        // what would come across, then import it. The delete route discards an
        // upload that has not been imported; it removes no business data.
        Route::prefix('businesses/{business}/import')
            ->name('businesses.import.')
            ->controller(BusinessImportController::class)
            ->group(function () {
                Route::get('/', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                // The file in pieces, for servers that take only small uploads.
                Route::post('pieces', 'chunk')->name('chunk');
                Route::get('{import}', 'show')->whereNumber('import')->name('show');
                Route::post('{import}', 'commit')->whereNumber('import')->name('commit');
                // Balances kept from an import, posted once the opening balance is finalised.
                Route::post('{import}/balances', 'balances')->whereNumber('import')->name('balances');
                Route::delete('{import}', 'destroy')->name('destroy');
            });

        // The wallets and banks any business may be paid through. No delete
        // route: a method that has taken money is switched off, never removed.
        Route::get('payment-methods', [PaymentMethodController::class, 'index'])->name('payment-methods.index');
        Route::post('payment-methods', [PaymentMethodController::class, 'store'])->name('payment-methods.store');
        Route::patch('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update'])->name('payment-methods.update');

        // The site's access gate: the switch, and the codes that open it. No
        // delete route: a code is switched off.
        Route::prefix('security-code')
            ->name('security-code.')
            ->controller(App\Http\Controllers\Admin\SecurityCodeController::class)
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::put('/', 'update')->name('update');
                Route::post('codes', 'store')->name('codes.store');
                Route::patch('codes/{securityCode}', 'toggle')->name('codes.toggle');
            });

        // Shops that run on their own computer and keep a read-only copy
        // here. Removing one stops serving its copy; it deletes no books.
        Route::prefix('shop-copies')
            ->name('shop-mirrors.')
            ->controller(ShopMirrorController::class)
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::post('{shopMirror}/token', 'token')->name('token');
                // The same token again, and the books, for a replacement computer.
                Route::post('{shopMirror}/token/show', 'showToken')->name('token.show');
                Route::post('{shopMirror}/download', 'download')->name('download');
                // Where the shop's books are entered: paused for a fix, or handed back.
                Route::post('{shopMirror}/entry', 'entry')->name('entry');
                Route::put('support-phone', 'supportPhone')->name('support-phone');
                Route::delete('{shopMirror}', 'destroy')->name('destroy');
            });

        Route::resource('users', UserController::class)->except(['show', 'destroy']);
        Route::patch('users/{user}/toggle-active', [UserController::class, 'toggleActive'])
            ->name('users.toggle-active');
    });

/*
 * Business workspace — tenant scope.
 *
 * scopeBindings() is the second isolation layer: it resolves nested models only
 * within the business in the URL, so /b/acme/entries/{entry} cannot load an
 * entry belonging to another tenant even if the id is guessed.
 */
Route::middleware(['auth', 'business'])
    ->prefix('b/{business}')
    ->name('businesses.')
    ->scopeBindings()
    ->group(function () {
        Route::get('/', BusinessDashboardController::class)->name('show');

        // What needs acting on. Read as often as the dashboard, so it sits
        // beside it rather than inside a group.
        Route::get('attention', AttentionController::class)->name('attention');

        Route::get('history', HistoryController::class)->name('history');

        Route::get('audit', AuditController::class)->name('audit');

        // Sales, purchases, stock and returns, each as a table that can be
        // filtered by date and taken away as a spreadsheet.
        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('reports/{report}', [ReportController::class, 'show'])->name('reports.show');

        // The counter. A bill here writes itself onto the day's entry, so the
        // day stays the one financial document.
        Route::get('pos', [PosController::class, 'index'])->name('pos.index');
        Route::post('pos/bills', [PosController::class, 'store'])->name('pos.store');
        // What a customer was last charged for each product.
        Route::get('pos/last-sold/{pharmacy}', [PosController::class, 'lastSold'])->name('pos.last-sold');
        // The bill on the till and not saved yet: each person's own.
        Route::put('pos/unfinished', [\App\Http\Controllers\Business\UnfinishedBillController::class, 'keep'])->name('pos.unfinished.keep');
        Route::delete('pos/unfinished', [\App\Http\Controllers\Business\UnfinishedBillController::class, 'clear'])->name('pos.unfinished.clear');
        Route::get('pos/bills/{posBill}', [PosController::class, 'receipt'])->name('pos.receipt');

        // Correcting a saved bill. The page is also the bill's history: every
        // edit and every return against it, for anyone who can sell.
        // The bill to read. Its old address ended in /edit, from when it was
        // corrected here; that still lands on the same page.
        Route::get('pos/bills/{posBill}/view', [PosBillController::class, 'edit'])->name('pos.bills.edit');
        Route::get('pos/bills/{posBill}/edit', fn (Business $business, PosBill $posBill) => redirect()->route('businesses.pos.bills.edit', [$business, $posBill]));
        Route::put('pos/bills/{posBill}', [PosBillController::class, 'update'])->name('pos.bills.update');
        Route::put('pos/bills/{posBill}/print-details', [PosBillController::class, 'printDetails'])->name('pos.bills.print-details');

        // Goods brought back against a bill.
        Route::get('pos/bills/{posBill}/return', [PosBillController::class, 'returnForm'])->name('pos.bills.return');
        Route::post('pos/bills/{posBill}/return', [PosBillController::class, 'storeReturn'])->name('pos.bills.return.store');

        // Who works here and the logins they use. The owner's page; {member}
        // resolves through Business::members(), so it is always someone in
        // this business.
        Route::get('team', [TeamController::class, 'index'])->name('team.index');
        Route::post('team', [TeamController::class, 'store'])->name('team.store');
        Route::patch('team/{member}', [TeamController::class, 'update'])->name('team.update');
        Route::put('team/{member}/password', [TeamController::class, 'password'])->name('team.password');

        // Read-only window on the ledger: inspect and drill into the figures
        // every other screen is derived from.
        Route::get('ledger', [LedgerController::class, 'index'])->name('ledger');
        Route::get('ledger/{code}', [LedgerController::class, 'show'])->name('ledger.account');

        // Deliveries entered as purchases that were the opening stock.
        Route::get('opening-stock', [\App\Http\Controllers\Business\OpeningStockController::class, 'show'])->name('opening-stock');
        Route::post('opening-stock', [\App\Http\Controllers\Business\OpeningStockController::class, 'store'])->name('opening-stock.store');

        Route::get('companies', [CompanyController::class, 'index'])->name('companies.index');
        Route::post('companies', [CompanyController::class, 'store'])->name('companies.store');
        Route::get('companies/{company}', [CompanyController::class, 'show'])->name('companies.show');
        Route::get('companies/{company}/bills/{purchaseLine}', [CompanyController::class, 'bill'])->name('companies.bill');
        // Money paid to a company against its pending balance.
        Route::post('companies/{company}/pay', [CompanyController::class, 'pay'])->name('companies.pay');
        Route::put('companies/{company}/payments', [CompanyController::class, 'changePayment'])->name('companies.payments.update');
        // What it was already owed when the business started here.
        Route::post('companies/{company}/opening-due', [CompanyController::class, 'openingDue'])->name('companies.opening-due');
        // Switched off (a company entered twice, or no longer bought from) or back on.
        // Nothing is removed: it only stops being offered for new work.
        Route::post('companies/{company}/active', [CompanyController::class, 'setActive'])->name('companies.active');

        /*
         * Price-list import. A company sends a PDF of its catalogue; it is read
         * into a staging table, reviewed line by line, and only then applied.
         * Every step before the last one leaves the catalogue untouched.
         */
        Route::prefix('companies/{company}/price-lists')
            ->name('companies.imports.')
            ->controller(PriceListImportController::class)
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('new', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('{productImport}', 'show')->name('show');
                Route::get('{productImport}/file', 'file')->name('file');
                Route::patch('{productImport}/columns', 'remap')->name('remap');
                Route::patch('{productImport}/rows/{row}', 'updateRow')->name('rows.update');
                Route::post('{productImport}/apply', 'commit')->name('commit');
                Route::post('{productImport}/discard', 'discard')->name('discard');
            });

        /*
         * The same upload screen without a company in the URL, for arriving at
         * it from the catalogue rather than from a company. The form asks which
         * company sent the list; the answer is checked against this business's
         * own companies before anything is read.
         */
        Route::get('price-lists/new', [PriceListImportController::class, 'create'])
            ->name('imports.create');
        Route::post('price-lists', [PriceListImportController::class, 'store'])
            ->name('imports.store');

        /*
         * Order forms. A request sent to a company, never a posting: no route
         * in this group touches the ledger, and a sent order is frozen so the
         * company's copy and ours cannot drift apart.
         */
        Route::prefix('orders')->name('orders.')->controller(OrderController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('new', 'create')->name('create');
            Route::get('product-search', 'productSearch')->name('product-search');
            Route::post('/', 'store')->name('store');
            Route::get('{order}', 'show')->name('show');
            Route::get('{order}/edit', 'edit')->name('edit');
            Route::put('{order}', 'update')->name('update');
            Route::post('{order}/send', 'send')->name('send');
            Route::get('{order}/receive', 'receive')->name('receive');
            Route::post('{order}/receive', 'storeReceipt')->name('receive.store');
            Route::get('{order}/pdf', 'pdf')->name('pdf');
        });

        // The catalogue itself — read-only, and derived wholly from those imports.
        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::get('products/generic-names', [ProductController::class, 'genericNames'])->name('products.generic-names');
        Route::get('products/{product}', [ProductController::class, 'show'])->name('products.show');
        Route::get('products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::post('products/{product}/stock', [ProductController::class, 'adjustStock'])
            ->name('products.adjust-stock');
        // The shelf counted batch by batch, from the same drawer.
        Route::post('products/{product}/count', [ProductController::class, 'countStock'])
            ->name('products.count-stock');

        // What a business looks after itself: its details, and its counter.
        Route::get('settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::put('settings/payment-methods', [SettingsController::class, 'paymentMethods'])->name('settings.payment-methods');

        // One company's rack counted in one go, each company once a month.
        Route::prefix('stock/company-audits')->name('company-audits.')->controller(CompanyAuditController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            // Stock its own company's rack did not have, until it is found or written off.
            Route::get('not-found', 'notFound')->name('not-found');
            Route::post('not-found/write-off', 'writeOff')->name('write-off');
            Route::get('{companyAudit}', 'show')->name('show');
            // A product on the rack the sheet does not list, put on it.
            Route::post('{companyAudit}/items', 'addItem')->name('add-item');
            Route::post('{companyAudit}/items/{companyAuditItem}', 'count')->name('count');
            // A line with nothing in the records, taken off this audit's sheet.
            Route::post('{companyAudit}/items/{companyAuditItem}/remove', 'removeItem')->name('remove-item');
            Route::post('{companyAudit}/finish', 'finish')->name('finish');
            Route::post('{companyAudit}/reopen', 'reopen')->name('reopen');
            Route::post('{companyAudit}/approve', 'approve')->name('approve');
            Route::post('{companyAudit}/close', 'close')->name('close');
        });

        // The shelf sweep: what is running out of time.
        Route::get('stock/expiring', [ExpiringStockController::class, 'index'])->name('stock.expiring');

        // A delivery that arrived without an order form having been raised.
        Route::get('stock/receive', [DirectDeliveryController::class, 'create'])->name('stock.receive');
        Route::post('stock/receive', [DirectDeliveryController::class, 'store'])->name('stock.receive.store');
        Route::post('stock/receive/product', [DirectDeliveryController::class, 'storeProduct'])->name('stock.receive.product');
        // What is typed there and not saved yet, kept per person and company.
        Route::put('stock/receive/unfinished', [\App\Http\Controllers\Business\UnfinishedDeliveryController::class, 'keep'])->name('stock.receive.unfinished.keep');
        Route::delete('stock/receive/unfinished/{unfinishedDelivery}', [\App\Http\Controllers\Business\UnfinishedDeliveryController::class, 'discard'])->name('stock.receive.unfinished.discard');

        // What the market owes, and cash brought back against it.
        Route::get('collections', [CollectionController::class, 'index'])->name('collections.index');
        Route::post('collections', [CollectionController::class, 'store'])->name('collections.store');

        Route::get('pharmacies', [PharmacyController::class, 'index'])->name('pharmacies.index');
        Route::post('pharmacies', [PharmacyController::class, 'store'])->name('pharmacies.store');
        Route::get('pharmacies/{pharmacy}', [PharmacyController::class, 'show'])->name('pharmacies.show');
        Route::put('pharmacies/{pharmacy}', [PharmacyController::class, 'update'])->name('pharmacies.update');
        // What it already owed when the business started here.
        Route::post('pharmacies/{pharmacy}/opening-due', [PharmacyController::class, 'openingDue'])->name('pharmacies.opening-due');

        Route::get('expenses', [ExpenseCategoryController::class, 'index'])->name('expenses.index');
        Route::post('expenses', [ExpenseCategoryController::class, 'store'])->name('expenses.store');
        // An expense added from the Expenses page lands on its day's entry.
        Route::post('expenses/add', [ExpenseCategoryController::class, 'storeExpense'])->name('expenses.add');
        Route::get('expenses/{expense}', [ExpenseCategoryController::class, 'show'])->name('expenses.show');

        Route::get('stock', [StockVerificationController::class, 'index'])->name('stock.index');
        Route::post('stock', [StockVerificationController::class, 'store'])->name('stock.store');

        // The Daily Log: read only. Everything on it is written by the till,
        // deliveries, collections, payments and expenses (DayWriter).
        Route::prefix('daily')->name('daily.')->controller(DailyEntryController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('day/{date?}', 'day')->where('date', '\\d{4}-\\d{2}-\\d{2}')->name('day');
            // Older links to a day by its entry: sent to the day.
            Route::get('{entry}', 'show')->name('show');
        });

        Route::prefix('closing')->name('closing.')->controller(DailyClosingController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            // The drawer on its own, for the counter.
            Route::get('count', 'count')->name('count');
            Route::get('day/{date?}', 'show')->name('show');
            Route::post('holiday', 'holiday')->name('holiday');
            Route::post('day/{date}/reconcile', 'reconcile')->name('reconcile');
            Route::post('day/{date}/finalize', 'finalize')->name('finalize');
            Route::post('day/{date}/reopen', 'reopen')->name('reopen');
        });
    });

require __DIR__.'/auth.php';
