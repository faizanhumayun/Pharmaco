<?php

namespace App\Domain\Stock;

use App\Enums\StockMovementType;
use App\Models\Business;
use App\Models\StockMovement;

/**
 * Which batch a sale goes out of, for the batch column of an invoice.
 *
 * Stock is counted per product, not per batch, so this is the batch the goods
 * most likely came from rather than a figure the books prove: of the batches
 * received (a delivery, opening stock, a count that added some) the one that
 * runs out soonest and has not yet expired — first expiry, first out. When
 * every batch has expired, the one received last. A product received with no
 * batch written down has none to print.
 *
 * Printed matter only. The bill can be corrected on its page if the goods
 * actually came out of another batch.
 */
class BatchPicker
{
    /**
     * @param  array<int, int>  $productIds
     * @param  string|null  $on  the day of the sale (Y-m-d); today when not given. Only
     *                           batches received by then count, and expiry is judged then.
     * @return array<int, string> product id => batch number
     */
    public function for(Business $business, array $productIds, ?string $on = null): array
    {
        $productIds = array_values(array_unique(array_filter($productIds)));

        if ($productIds === []) {
            return [];
        }

        $today = $on ?? $business->today()->toDateString();

        $received = StockMovement::forBusiness($business)
            ->whereIn('company_product_id', $productIds)
            ->whereIn('type', [StockMovementType::Delivery, StockMovementType::Opening, StockMovementType::Adjustment])
            ->where('packs', '>', 0)
            ->where('business_date', '<=', $today)
            ->whereNotNull('batch_no')
            ->where('batch_no', '!=', '')
            ->orderBy('business_date')
            ->orderBy('id')
            ->get(['company_product_id', 'batch_no', 'expires_on'])
            ->groupBy('company_product_id');

        $picked = [];

        foreach ($received as $productId => $batches) {
            $good = $batches
                ->filter(fn ($m) => $m->expires_on === null || $m->expires_on->toDateString() >= $today)
                ->sortBy(fn ($m) => $m->expires_on?->toDateString() ?? '9999-12-31', SORT_STRING);

            $picked[(int) $productId] = (string) ($good->first() ?? $batches->last())->batch_no;
        }

        return $picked;
    }
}
