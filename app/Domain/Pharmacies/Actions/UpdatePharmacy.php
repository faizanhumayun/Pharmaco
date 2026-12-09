<?php

namespace App\Domain\Pharmacies\Actions;

use App\Models\Pharmacy;
use App\Models\User;

/**
 * A customer's contact and printing details.
 *
 * The name is left alone on purpose: bills and the day's sale lines find the
 * customer by it, and its ledger account is named after it.
 */
class UpdatePharmacy
{
    /** @param array<string, mixed> $data */
    public function handle(Pharmacy $pharmacy, array $data, User $by): Pharmacy
    {
        $pharmacy->fill(array_intersect_key($data, array_flip([
            'code', 'credit_days', 'contact', 'phone', 'area', 'address', 'drug_licence_no',
        ])));

        $changed = $pharmacy->getDirty();
        $pharmacy->save();

        if ($changed !== []) {
            activity()
                ->performedOn($pharmacy)
                ->causedBy($by)
                ->withProperties(['changed' => array_keys($changed)])
                ->event('pharmacy.updated')
                ->log('Customer details changed: '.$pharmacy->name);
        }

        return $pharmacy;
    }
}
