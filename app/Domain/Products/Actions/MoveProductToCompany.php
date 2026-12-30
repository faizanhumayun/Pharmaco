<?php

namespace App\Domain\Products\Actions;

use App\Models\Company;
use App\Models\CompanyProduct;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Puts a product under the company it really belongs to.
 *
 * Only the catalogue changes. Its bills, deliveries, batches and stock are the
 * product's own and stay as they are, and what a company is owed comes from
 * its deliveries, not from its catalogue. Reports that group sales by a
 * product's company show it under the new one from now on.
 */
class MoveProductToCompany
{
    public function handle(CompanyProduct $product, Company $company, User $by): CompanyProduct
    {
        if ($company->business_id !== $product->business_id) {
            throw new RuntimeException('That company belongs to another business.');
        }

        if ($product->company_id === $company->id) {
            return $product;
        }

        // One company cannot list the same product twice.
        $same = CompanyProduct::forBusiness($product->business_id)
            ->where('company_id', $company->id)
            ->where('match_key', $product->match_key)
            ->first();

        if ($same !== null) {
            throw new RuntimeException("{$company->name} already lists {$same->label()} ({$same->code}), so this one cannot be moved there. Choose Wrong rack to count it where it is.");
        }

        return DB::transaction(function () use ($product, $company, $by) {
            $from = $product->company?->name;

            $product->company_id = $company->id;
            $product->save();

            activity()
                ->performedOn($product)
                ->causedBy($by)
                ->withProperties([
                    'product' => $product->label(),
                    'before' => ['company' => (string) $from],
                    'after' => ['company' => $company->name],
                ])
                ->event('product.updated')
                ->log('Product moved to another company');

            return $product->fresh();
        });
    }
}
