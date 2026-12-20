<?php

namespace App\Enums;

/**
 * A person's role inside one business.
 *
 * What a role may do lives in Permission::forRoles(), never here and never in a
 * controller — so adding a role is a case below plus its permission bundle.
 */
enum BusinessRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Operator = 'operator';
    case Cashier = 'cashier';
    case OrderBooker = 'order_booker';
    case StoreKeeper = 'store_keeper';

    /**
     * Roles whose work is not built yet. They are named wherever roles are
     * listed, marked "Coming soon", and cannot be given to anyone until the
     * day they come out of this list.
     */
    private const PENDING = [self::OrderBooker, self::StoreKeeper];

    public function isAvailable(): bool
    {
        return ! in_array($this, self::PENDING, true);
    }

    /** @return list<self> the roles that can be given to someone today */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $role) => $role->isAvailable()));
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Business Owner',
            self::Admin => 'Admin',
            self::Operator => 'Entry Operator',
            self::Cashier => 'Cashier',
            self::OrderBooker => 'Order Booker',
            self::StoreKeeper => 'Store Keeper',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Owner => 'Full view of the business position; can close days, write off bad debt and record owner drawings.',
            self::Admin => 'Runs the business for the owner: enters and closes days, manages companies, products and orders, and sees the position. Cannot manage staff, reopen a closed day, or record owner capital or drawings.',
            self::Operator => 'Enters day-to-day activity: sales, stock received, collections and expenses, and counts the cash. Corrects products and imports price lists. Cannot close days, pay companies from their account, or see the day\'s profit or the overall business position.',
            self::Cashier => 'Works the counter: sells on the POS, receives what is pending on today\'s bills, takes returns and counts the cash drawer. Nothing else.',
            self::OrderBooker => 'Books orders from pharmacies. Sees products, selling prices and stock only. No daily entries, balances or reports.',
            self::StoreKeeper => 'Receives stock, counts it and watches expiry. No sales, balances or profit.',
        };
    }
}
