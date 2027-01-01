<?php

namespace App\Domain\Pos;

use App\Models\Business;
use App\Models\Pharmacy;
use App\Models\PosBill;
use App\Models\PosBillLine;

/**
 * What a customer was last charged for each product.
 *
 * Shown on a distributor's till over an item's price, so whoever makes the
 * bill knows the price this customer was given before. Derived from the saved
 * bills, never stored. The last sale is the one on the latest day, not the
 * one entered last: a bill can be entered for an earlier day.
 */
class LastSold
{
    /**
     * @param  PosBill|null  $editing  a bill being corrected: only what was sold before it counts
     * @return array<int, array{price: string, date: string, bill: string}> by product id
     */
    public function to(Business $business, Pharmacy $customer, ?PosBill $editing = null): array
    {
        $bills = PosBill::forBusiness($business)
            ->where('pharmacy_id', $customer->id)
            ->when($editing, function ($query) use ($editing) {
                $day = $editing->business_date->toDateString();

                $query->where(fn ($q) => $q
                    ->where('business_date', '<', $day)
                    ->orWhere(fn ($same) => $same->where('business_date', $day)->where('id', '<', $editing->id)));
            })
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->get(['id', 'business_date', 'bill_no', 'daily_no'])
            ->keyBy('id');

        $newest = array_flip($bills->keys()->all());
        $last = [];

        PosBillLine::forBusiness($business)
            ->whereIn('pos_bill_id', $bills->keys())
            ->whereNotNull('company_product_id')
            ->orderBy('id')
            ->get(['id', 'pos_bill_id', 'company_product_id', 'unit_price'])
            ->each(function (PosBillLine $line) use (&$last, $newest) {
                $held = $last[$line->company_product_id] ?? null;

                if ($held === null || $newest[$line->pos_bill_id] <= $newest[$held->pos_bill_id]) {
                    $last[$line->company_product_id] = $line;
                }
            });

        return array_map(fn (PosBillLine $line) => [
            'price' => $line->unit_price->toDecimal(),
            'date' => $bills[$line->pos_bill_id]->business_date->format('j M Y'),
            'bill' => $bills[$line->pos_bill_id]->reference(),
        ], $last);
    }
}
