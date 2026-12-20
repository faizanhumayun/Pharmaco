<?php

namespace App\Domain\Businesses;

use App\Enums\BusinessRole;
use App\Enums\Permission;

/**
 * What each role can do, in the owner's words, for the Team page.
 *
 * Each line names the permission that really decides it, so the table is read
 * from the same bundles the policies ask and cannot say something else. Only
 * work that is built is listed.
 */
class RoleGuide
{
    /** @return array<string, array<string, Permission>> heading → line → what decides it */
    private static function lines(): array
    {
        return [
            'Selling' => [
                'Sell on the POS and see bills' => Permission::PosSell,
                'Take returns against a bill' => Permission::PosReturn,
                'Receive the pending amount on today\'s bills at the POS' => Permission::PosCollect,
                'Change a saved bill' => Permission::PosEditBill,
            ],
            'Daily work' => [
                'Open the Daily Log' => Permission::DailyEntryView,
                'Record other collections, and expenses' => Permission::DailyEntryCreate,
                'Count the cash drawer' => Permission::ClosingCount,
                'Close the day' => Permission::ClosingFinalize,
                'Reopen a closed day' => Permission::ClosingReopen,
            ],
            'Products and stock' => [
                'See products, selling prices, stock and expiry' => Permission::ProductView,
                'See purchase rates and margins on product pages, and stock at cost' => Permission::CostView,
                'Make order forms and receive stock, with the purchase rates' => Permission::OrderCreate,
                'Count and correct stock' => Permission::StockVerify,
                'Approve a company stock audit' => Permission::BusinessConfigure,
                'Change products' => Permission::ProductEdit,
                'Import price lists' => Permission::ProductImport,
            ],
            'Money and accounts' => [
                'Open customer and company accounts' => Permission::BusinessConfigure,
                'Pay companies from their account' => Permission::CompanyPay,
                'Record owner withdrawals' => Permission::OwnerEquityRecord,
            ],
            'Reports' => [
                'Open sales and stock reports' => Permission::ReportView,
                'Download reports' => Permission::ReportExport,
                'See profit, net position and the ledger' => Permission::ReportViewPosition,
                'See who changed what' => Permission::AuditView,
            ],
            'Running the business' => [
                'Change settings' => Permission::BusinessConfigure,
                'Add users, change roles and reset passwords' => Permission::BusinessManageUsers,
            ],
        ];
    }

    /**
     * @return array<string, array<string, array<string, bool|string>>>
     *         heading → line → role → yes, no, or yes with a limit
     */
    public static function table(): array
    {
        $bundles = Permission::forRoles();

        return array_map(fn (array $lines) => array_map(function (Permission $permission) use ($bundles) {
            $row = [];

            foreach (BusinessRole::available() as $role) {
                $has = in_array($permission->value, $bundles[$role->value], true);

                // Past days are counted only by someone who can open them.
                $todayOnly = $permission === Permission::ClosingCount
                    && ! in_array(Permission::ClosingView->value, $bundles[$role->value], true);

                $row[$role->value] = $has && $todayOnly ? 'Today only' : $has;
            }

            return $row;
        }, $lines), self::lines());
    }
}
