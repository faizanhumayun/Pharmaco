<?php

namespace App\Domain\Stock;

use App\Enums\StockMovementType;
use App\Models\Business;
use App\Models\CompanyProduct;
use App\Models\StockMovement;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * What each batch of a product sells at.
 *
 * A batch sells at its product's price unless it came in with another one
 * printed on it. The batches that sell at one price are one group: the till
 * shows a row for each group, and a bill has a line for each.
 *
 * Asked by the till to draw its rows and by the server to check the bill, so
 * the two cannot price or cost a batch differently.
 */
class BatchPrices
{
    public function mrp(CompanyProduct $product, array $batch): ?Money
    {
        return $batch['mrp'] ?? $product->mrp;
    }

    public function trade(CompanyProduct $product, array $batch): ?Money
    {
        return $batch['trade_price'] ?? $product->trade_price;
    }

    /** What tells one price from another: the MRP, and a distributor's trade price with it. */
    public function key(Business $business, CompanyProduct $product, array $batch): string
    {
        $mrp = $this->mrp($product, $batch)?->toDecimal() ?? '-';

        return $business->sellsAtMrp() ? $mrp : ($this->trade($product, $batch)?->toDecimal() ?? '-').'/'.$mrp;
    }

    /**
     * The batches in stock by the price they sell at, in the order given.
     *
     * @param  list<array<string, mixed>>  $held  from {@see ExpiryWatch::batchesInStock()}
     * @return Collection<string, array{key: string, price: ?Money, trade: ?Money, mrp: ?Money, cost: ?Money, pieces: int, batches: list<array<string, mixed>>}>
     */
    public function groups(Business $business, CompanyProduct $product, array $held): Collection
    {
        return collect($held)
            ->groupBy(fn (array $batch) => $this->key($business, $product, $batch))
            ->map(function (Collection $batches, string $key) use ($business, $product) {
                $trade = $this->trade($product, $batches->first());
                $mrp = $this->mrp($product, $batches->first());

                return [
                    'key' => $key,
                    'price' => $business->sellsAtMrp() ? $mrp : ($trade ?? $mrp),
                    'trade' => $trade,
                    'mrp' => $mrp,
                    'cost' => $this->cost($product, $batches->all()),
                    'pieces' => (int) $batches->sum('pieces'),
                    'batches' => $batches->values()->all(),
                ];
            });
    }

    /**
     * What a pack of these batches cost: the product's purchase rate, except
     * for a batch that came in at a rate of its own. Where they differ, their
     * average by how much is held of each.
     *
     * @param  list<array<string, mixed>>  $batches
     */
    public function cost(CompanyProduct $product, array $batches): ?Money
    {
        $sum = '0';
        $pieces = 0;
        $rates = [];

        foreach ($batches as $batch) {
            $rate = $this->batchCost($product, $batch);

            if ($rate === null) {
                return $product->purchase_rate;
            }

            $rates[$rate->toDecimal()] = $rate;
            $sum = bcadd($sum, bcmul($rate->toDecimal(), (string) $batch['pieces'], 2), 2);
            $pieces += $batch['pieces'];
        }

        return match (true) {
            count($rates) === 0 || $pieces < 1 => $product->purchase_rate,
            count($rates) === 1 => reset($rates),
            default => Money::of(bcadd(bcdiv($sum, (string) $pieces, 6), '0.005', 2)),
        };
    }

    public function batchCost(CompanyProduct $product, array $batch): ?Money
    {
        $own = ($batch['own_cost'] ?? false) ? ($batch['unit_cost'] ?? null) : null;

        return $own !== null && $own->isPositive() ? $own : $product->purchase_rate;
    }

    /**
     * Holds the stock already on the shelf at the price it has now, because
     * new stock is about to change the product's.
     *
     * Written on the goods that came in, which is where a batch's price is
     * read from. Quantities, dates and costs are not touched. A batch that
     * has its own price already keeps that.
     */
    public function hold(CompanyProduct $product): void
    {
        $in = fn () => StockMovement::forBusiness($product->business_id)
            ->where('company_product_id', $product->id)
            ->where('type', '!=', StockMovementType::SaleReturn)
            ->where(fn ($q) => $q->where('packs', '>', 0)->orWhere('loose', '>', 0));

        // What it cost first: the same rows are about to stop matching.
        $in()->whereNull('mrp')->whereNull('trade_price')->where('unit_cost', '>', 0)->update(['own_cost' => true]);

        foreach (['mrp', 'trade_price'] as $column) {
            if ($product->{$column} !== null) {
                $in()->whereNull($column)->update([$column => $product->{$column}->toDecimal()]);
            }
        }
    }
}
