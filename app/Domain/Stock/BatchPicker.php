<?php

namespace App\Domain\Stock;

use App\Enums\StockMovementType;
use App\Models\Business;
use App\Models\PosBill;
use App\Models\StockMovement;
use Illuminate\Support\Carbon;

/**
 * Which batch a bill saved before sales were taken from a batch went out of,
 * for the batch column of its invoice.
 *
 * Such a bill's stock movements name no batch, so this is the one the goods
 * most likely came from rather than a figure the books prove: of the batches
 * received (a delivery, opening stock, a count that added some) the one that
 * runs out soonest and has not yet expired. When every batch has expired, the
 * one received last. A product received with no batch written down has none.
 *
 * Bills saved since know theirs: see {@see BatchAllocator} and {@see BillBatches}.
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

    /**
     * When the batch on each line of a bill expires, as it was written down
     * when that batch was received.
     *
     * Looked up rather than kept on the bill, so it follows a batch corrected
     * on the bill and an expiry corrected on the delivery. A batch number
     * received with more than one expiry is read the way {@see self::for()}
     * picks: the soonest not yet expired on the day of the bill, else the
     * last. A line with no batch, or a batch never received, has none.
     *
     * @return array<int, Carbon> bill line id => expiry
     */
    public function expiriesOn(PosBill $bill): array
    {
        $lines = $bill->lines->filter(fn ($line) => $line->company_product_id !== null && filled($line->batch_no));

        if ($lines->isEmpty()) {
            return [];
        }

        $key = fn ($productId, $batch) => $productId.'|'.mb_strtolower(trim((string) $batch));
        $day = $bill->business_date->toDateString();

        $received = StockMovement::forBusiness($bill->business_id)
            ->whereIn('company_product_id', $lines->pluck('company_product_id')->unique()->all())
            ->whereNotNull('expires_on')
            ->whereNotNull('batch_no')
            ->orderBy('expires_on')
            ->get(['company_product_id', 'batch_no', 'expires_on'])
            ->groupBy(fn ($m) => $key($m->company_product_id, $m->batch_no));

        $expiries = [];

        foreach ($lines as $line) {
            $dates = $received->get($key($line->company_product_id, $line->batch_no));

            if ($dates !== null) {
                $expiries[$line->id] = ($dates->first(fn ($m) => $m->expires_on->toDateString() >= $day) ?? $dates->last())->expires_on;
            }
        }

        return $expiries;
    }
}
