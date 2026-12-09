<?php

namespace App\Domain\Companies\Actions;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A company switched off, or back on.
 *
 * For a company no longer bought from, or one entered twice under two names
 * ("Falcon" and "Falcon Lab"): the one with fewer products is made inactive.
 * Nothing about it is removed. Its ledger, bills, payments and products stay
 * exactly as they are, its balance is still owed and can still be paid, and
 * its products can still be sold and are found by any company's stock audit.
 * It only stops being offered for new work: a new delivery, a new product,
 * the monthly audit round.
 */
class SetCompanyActive
{
    public function handle(Company $company, bool $active, User $by): Company
    {
        if ($company->is_active === $active) {
            return $company;
        }

        return DB::transaction(function () use ($company, $active, $by) {
            $company->forceFill(['is_active' => $active])->save();

            activity()
                ->performedOn($company)
                ->causedBy($by)
                ->withProperties(['company' => $company->name, 'active' => $active])
                ->event($active ? 'company.activated' : 'company.deactivated')
                ->log($active ? 'Company made active' : 'Company made inactive');

            return $company;
        });
    }
}
