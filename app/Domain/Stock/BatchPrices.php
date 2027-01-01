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
     * @return Collection<string, array{key: string, price: ?Money, trade: ?Money, mrp: ?Money, floor: ?Money, pieces: int, batches: list<array<string, mixed>>}>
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
                    'floor' => $this->floor($product, $batches->all()),
                    'pieces' => (int) $batches->sum('pieces'),
                    'batches' => $batches->values()->all(),
                ];
            });
    }

    /**
     * The least a pack of these batches may be sold for: the most that was
     * paid for any of it still in stock. Bought at 36 and at 38, it is 38.
     *
     * @param  list<array<string, mixed>>  $batches
     */
    public function floor(CompanyProduct $product, array $batches): ?Money
    {
        $most = null;

        foreach ($batches as $batch) {
            foreach ($batch['from'] as $lot) {
                $rate = $this->rate($product, $lot);

                if ($rate !== null && ($most === null || $rate->greaterThan($most))) {
                    $most = $rate;
                }
            }
        }

        return $most ?? $product->purchase_rate;
    }

    /**
     * What a pack sold out of these batches cost: what was paid for the very
     * goods that leave, each batch giving its oldest delivery first. Sold out
     * of deliveries at different rates, it is their average by quantity.
     *
     * @param  list<array<string, mixed>>  $batches  from {@see ExpiryWatch::batchesInStock()}
     * @param  list<array{key: ?string, packs: int, loose: int}>  $parts  from {@see BatchAllocator::split()}
     */
    public function costOf(CompanyProduct $product, array $batches, array $parts): ?Money
    {
        $size = max(1, (int) $product->units_per_pack);
        $lots = array_column($batches, 'from', 'key');
        $sum = '0';
        $pieces = 0;
        $rates = [];

        foreach ($parts as $part) {
            $left = $part['packs'] * $size + $part['loose'];
            // More than is held has no delivery; the sale is refused later.
            $from = [...($lots[$part['key'] ?? ''] ?? []), ['pieces' => $left, 'rate' => null]];

            foreach ($from as $lot) {
                if (($n = min($left, $lot['pieces'])) < 1) {
                    continue;
                }

                $rate = $this->rate($product, $lot) ?? Money::zero();
                $rates[$rate->toDecimal()] = $rate;
                $sum = bcadd($sum, bcmul($rate->toDecimal(), (string) $n, 2), 2);
                $pieces += $n;
                $left -= $n;
            }
        }

        return match (count($rates)) {
            0 => $product->purchase_rate,
            1 => reset($rates),
            default => Money::of(bcadd(bcdiv($sum, (string) $pieces, 6), '0.005', 2)),
        };
    }

    /** What was paid for goods of one delivery; the product's rate where none is on file. */
    private function rate(CompanyProduct $product, array $lot): ?Money
    {
        return $lot['rate']?->isPositive() ? $lot['rate'] : $product->purchase_rate;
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
