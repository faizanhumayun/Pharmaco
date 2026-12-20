<?php

namespace App\Enums;

/**
 * The permission registry, named as verbs on resources.
 *
 * Roles are bundles of these, so adding a fourth role later is configuration
 * rather than code — and no controller ever compares a role string.
 * Later phases add their own cases; the roles below expand automatically.
 */
enum Permission: string
{
    // Business administration
    case BusinessView = 'business.view';
    case BusinessConfigure = 'business.configure';
    case BusinessManageUsers = 'business.manage_users';

    // Opening balance (Phase 4)
    case OpeningBalanceView = 'opening_balance.view';
    case OpeningBalanceCreate = 'opening_balance.create';
    case OpeningBalanceFinalize = 'opening_balance.finalize';

    // Daily entry (Phase 5)
    case DailyEntryView = 'daily_entry.view';
    case DailyEntryCreate = 'daily_entry.create';
    case DailyEntryPost = 'daily_entry.post';

    // Closing (Phase 6)
    case ClosingView = 'closing.view';
    // Counting the cash in the drawer. Counter work; agreeing the day is not.
    case ClosingCount = 'closing.count';
    case ClosingFinalize = 'closing.finalize';
    case ClosingReopen = 'closing.reopen';

    // Ledger corrections (Phase 3+)
    case TransactionView = 'transaction.view';
    case TransactionAdjust = 'transaction.adjust';
    case TransactionReverse = 'transaction.reverse';

    // Stock verification (Phase 8)
    case StockVerify = 'stock.verify';

    // Money movements restricted to the owner
    case OwnerEquityRecord = 'owner_equity.record';
    case BadDebtWriteOff = 'bad_debt.write_off';

    // Paying a company from its own page, against what it is owed.
    case CompanyPay = 'company.pay';

    case ExpenseCreate = 'expense.create';

    // Company catalogue and price-list imports
    case ProductView = 'product.view';
    case ProductImport = 'product.import';
    // Changing a product by hand: its name, prices, reorder level, pack contents.
    case ProductEdit = 'product.edit';

    // What goods cost: purchase rates on products, margins, stock at cost.
    case CostView = 'cost.view';

    // Order forms sent to companies
    case OrderView = 'order.view';
    case OrderCreate = 'order.create';
    case OrderSend = 'order.send';

    // Selling at the counter (Phase 11)
    case PosSell = 'pos.sell';
    // Taking goods back against a bill: stock comes in, money or credit goes out.
    case PosReturn = 'pos.return';
    // Taking what is pending on one of today's bills, from the till's bill history.
    case PosCollect = 'pos.collect';
    // Correcting a bill after it was saved. Every edit is kept as a revision.
    case PosEditBill = 'pos.edit_bill';

    // Reporting
    case ReportView = 'report.view';
    case ReportViewPosition = 'report.view_position';
    case ReportExport = 'report.export';
    case AuditView = 'audit.view';

    /** @return array<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }

    /**
     * Permissions granted to each business role.
     *
     * The operator list is deliberately short: they enter the day's activity, and
     * keep the products and price lists it depends on right. They cannot close a day, cannot write off a balance, and
     * cannot see the business's overall position.
     *
     * @return array<string, array<string>>
     */
    public static function forRoles(): array
    {
        $operator = [
            self::BusinessView,
            self::DailyEntryView, self::DailyEntryCreate, self::DailyEntryPost,
            self::ClosingView, self::ClosingCount,
            self::TransactionView,
            self::ExpenseCreate,
            // Rates too: whoever orders has to compare what suppliers charge.
            self::ProductView, self::CostView,
            // Whoever enters stock is the one who sees a wrong pack size or price.
            self::ProductEdit, self::ProductImport,
            self::OrderView, self::OrderCreate, self::OrderSend,
            self::PosSell, self::PosReturn, self::PosCollect,
            self::ReportView,
        ];

        $owner = [
            ...$operator,
            self::BusinessConfigure, self::BusinessManageUsers,
            self::OpeningBalanceView,
            self::ClosingFinalize, self::ClosingReopen,
            self::TransactionAdjust, self::TransactionReverse,
            self::StockVerify,
            self::PosEditBill,
            self::CompanyPay,
            self::OwnerEquityRecord, self::BadDebtWriteOff,
            self::ReportViewPosition, self::ReportExport,
            self::AuditView,
        ];

        /*
         * The owner's manager: everything the owner does except the decisions
         * that stay with the owner — who works here, reopening a closed day,
         * and money moving between the owner and the business.
         */
        $admin = array_values(array_filter($owner, fn (self $p) => ! in_array($p, [
            self::BusinessManageUsers,
            self::ClosingReopen,
            self::OwnerEquityRecord,
            self::BadDebtWriteOff,
        ], true)));

        /*
         * Field staff. The catalogue is what they quote from; nothing
         * financial. Pharmacy order booking adds its own permissions here when
         * it is built.
         */
        $orderBooker = [
            self::BusinessView,
            self::ProductView,
        ];

        /*
         * The counter and nothing behind it: no Daily Log, so no sales total,
         * no purchases and no balances — only the drawer, to count it.
         */
        $cashier = [
            self::BusinessView,
            self::PosSell, self::PosReturn, self::PosCollect,
            self::ClosingCount,
        ];

        // Not built yet (BusinessRole::isAvailable()); it can open the business
        // and no more until its work has permissions of its own.
        $storeKeeper = [
            self::BusinessView,
        ];

        $values = fn (array $permissions) => array_map(fn (self $p) => $p->value, $permissions);

        return [
            BusinessRole::Owner->value => $values($owner),
            BusinessRole::Admin->value => $values($admin),
            BusinessRole::Operator->value => $values($operator),
            BusinessRole::Cashier->value => $values($cashier),
            BusinessRole::StoreKeeper->value => $values($storeKeeper),
            BusinessRole::OrderBooker->value => $values($orderBooker),
        ];
    }
}
