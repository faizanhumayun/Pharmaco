<?php

namespace App\Domain\Businesses\Actions;

use App\Models\Business;

class UpdateBusiness
{
    /** @param array<string, mixed> $data */
    public function handle(Business $business, array $data): Business
    {
        // The timezone decides which calendar day a transaction belongs to, so
        // it is frozen once the business has financial history.
        if ($business->opening_date !== null) {
            unset($data['timezone'], $data['currency']);
        }

        $business->fill(array_filter(
            $data,
            fn ($key) => in_array($key, [
                'name', 'business_type', 'currency', 'timezone', 'receipt_format', 'accent', 'receipt_footer', 'pos_net_bill', 'pos_print', 'pos_balance', 'expiry_alert_months',
                'address', 'phone', 'email', 'ntn', 'notes',
                'drug_licence_no', 'drug_licence_expires_on', 'invoice_warranty', 'invoice_hidden_columns', 'bill_show_generic',
            ], true),
            ARRAY_FILTER_USE_KEY
        ));

        $business->save();

        return $business;
    }
}
