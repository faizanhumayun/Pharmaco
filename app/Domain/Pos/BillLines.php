<?php

namespace App\Domain\Pos;

use App\Domain\Stock\BatchAllocator;
use App\Domain\Stock\BatchPrices;
use App\Domain\Stock\BillBatches;
use App\Domain\Stock\ExpiryWatch;
use App\Exceptions\LedgerException;
use App\Models\Business;
use App\Models\CompanyProduct;
use App\Models\PosBill;
use App\Models\PosBillLine;
use App\Support\Money;

/**
 * Turns what the till sent into the lines of a bill.
 *
 * Used when a bill is first rung up and again when one is corrected, so the
 * two cannot price, cost or round a line differently. Priced and costed from
 * this business's own catalogue, never from what the browser said.
 */
class BillLines
{
    public function __construct(
        private readonly ExpiryWatch $expiry,
        private readonly BatchPrices $prices,
        private readonly BatchAllocator $allocator,
    ) {}

    /**
     * What the stock side needs to know about each line just written: the
     * batch the counter chose, and which batches sell at the line's price.
     *
     * @param  array<int, array<string, mixed>>  $lines  from {@see self::build()}
     * @param  iterable<PosBillLine>  $written  the same lines, saved, in the same order
     * @return array<int, array{batch: ?string, only: ?list<string>}> by bill line id
     */
    public static function picks(array $lines, iterable $written): array
    {
        $picks = [];

        foreach ($written as $i => $line) {
            $picks[$line->id] = $lines[$i]['pick'];
        }

        return $picks;
    }

    /** A built line as it is saved. */
    public static function saved(array $line): array
    {
        return array_diff_key($line, ['pick' => true]);
    }

    /**
     * Which price each line of a saved bill was sold from, as its batches
     * stand now. Null for a line whose batch is not known.
     *
     * @param  PosBill  $bill  with its lines
     * @return array<int, ?string> price key by bill line id
     */
    public function priceKeys(Business $business, PosBill $bill): array
    {
        $sold = app(BillBatches::class)->soldOn($bill);
        $held = $this->expiry->batchesInStock($business, $bill->lines->pluck('company_product_id')->filter()->unique()->values()->all(), $bill);
        $products = CompanyProduct::forBusiness($business)->whereIn('id', $bill->lines->pluck('company_product_id'))->get()->keyBy('id');
        $keys = [];

        foreach ($bill->lines as $line) {
            $from = collect($sold->get($line->id, []))->pluck('key');
            $batch = collect($held->get($line->company_product_id, []))->first(fn (array $b) => $from->contains($b['key']));
            $product = $products->get($line->company_product_id);
            $keys[$line->id] = $batch === null || $product === null ? null : $this->prices->key($business, $product, $batch);
        }

        return $keys;
    }

    /**
     * @param  array<int, array{product_id: int, quantity?: int, loose?: int, unit_price?: string, batch?: ?string, price_key?: ?string}>  $items
     *                                                                                                                                             A product whose batches sell at different prices can be on the bill once
     *                                                                                                                                             at each: price_key says which, as the till was given it.
     * @param  array<int|string, string>  $knownCosts  unit cost by product id, and by "product id|price key",
     *                                                 for lines that were already on the bill
     * @param  PosBill|null  $editing  the bill being corrected: what it took is there to be sold again
     * @param  string|null  $day  the day of the sale, Y-m-d; today when not said
     * @return array{lines: array<int, array<string, mixed>>, total: Money, cost: Money, floor: Money} floor is the least the bill may come to
     */
    public function build(Business $business, array $items, array $knownCosts = [], ?PosBill $editing = null, ?string $day = null): array
    {
        $day ??= ($editing?->business_date ?? $business->today())->toDateString();

        if ($items === []) {
            throw new LedgerException('Add at least one item to the bill.');
        }

        $products = CompanyProduct::forBusiness($business)
            ->whereIn('id', array_column($items, 'product_id'))
            ->get()
            ->keyBy('id');
        $held = $this->expiry->batchesInStock($business, $products->keys()->all(), $editing);

        $lines = [];
        $total = Money::zero();
        $cost = Money::zero();
        $least = Money::zero();

        foreach ($items as $item) {
            $product = $products->get($item['product_id'] ?? 0);

            if ($product === null) {
                throw new LedgerException('One of the items is not in this business\'s product list.');
            }

            $groups = $this->prices->groups($business, $product, $held->get($product->id, []));
            $asked = trim((string) ($item['price_key'] ?? ''));
            $group = null;

            // One price in stock needs no telling apart.
            if ($groups->count() > 1 && $asked !== '') {
                $group = $groups->get($asked) ?? throw new LedgerException(
                    "{$product->brand_name}: the stock at this price has changed. Remove it from the bill, then add it again."
                );
            }

            $at = $product->id.'|'.($group['key'] ?? '');

            if (isset($lines[$at]) || ($group === null && collect($lines)->contains('company_product_id', $product->id))) {
                throw new LedgerException("{$product->brand_name} is on the bill twice. Enter it on one line only.");
            }

            $size = max(1, (int) $product->units_per_pack);
            $quantity = max(0, (int) ($item['quantity'] ?? 0));
            // Loose pieces only where a pack can be opened, and never a whole
            // pack's worth: that is a pack, and is counted as one.
            $loose = $product->sellsLoose() ? max(0, (int) ($item['loose'] ?? 0)) : 0;
            $quantity += intdiv($loose, $size);
            $loose %= $size;

            if ($quantity < 1 && $loose < 1) {
                throw new LedgerException("{$product->brand_name}: enter a quantity greater than zero.");
            }

            if ($group !== null && $quantity * $size + $loose > $group['pieces']) {
                throw new LedgerException(sprintf(
                    '%s: only %s in stock at %s.', $product->brand_name,
                    $product->stockLabel(intdiv($group['pieces'], $size), $group['pieces'] % $size),
                    'Rs. '.($group['price']?->format() ?? '0.00'),
                ));
            }

            // Every batch in stock at one price: that is the product's price,
            // even where it is not the one on the product's page.
            $priced = $group ?? ($groups->count() === 1 ? $groups->first() : null);
            $unitPrice = Money::of($item['unit_price'] ?? $priced['price'] ?? $product->sellingPriceFor($business) ?? 0);

            $batch = filled($item['batch'] ?? null) ? (string) $item['batch'] : null;

            // Only what was paid for the goods counts as their cost: the
            // deliveries this sale empties, split as the stock side will. A
            // line that was already on the bill keeps the cost it was sold at.
            $known = $knownCosts[$at] ?? ($group === null ? ($knownCosts[$product->id] ?? null) : null);
            $unitCost = $known !== null
                ? Money::of($known)
                : ($priced === null ? $product->purchase_rate : $this->prices->costOf($product, $priced['batches'], $this->allocator->split(
                    $product->label(), $priced['batches'], $size, $quantity, $loose, $day, $batch,
                ))) ?? Money::zero();
            $floor = $known !== null ? $unitCost : ($priced['floor'] ?? $unitCost);

            /*
             * Never below what the stock cost: the dearest of it, so a price
             * is safe whichever delivery the goods come from. A price typed at the counter is the
             * one figure on a bill that nothing else checks. Refused here
             * rather than only in the till, because a rule the browser keeps
             * is not a rule.
             */
            if ($floor->isPositive() && $unitPrice->lessThan($floor)) {
                throw new LedgerException(
                    "{$product->brand_name}: the price of Rs. {$unitPrice->format()} is less than the purchase price of Rs. {$floor->format()}."
                );
            }

            $lineTotal = $unitPrice->times($quantity)
                ->plus(PosBillLine::piece($unitPrice, $size)->times($loose));

            $lines[$at] = [
                'business_id' => $business->id,
                'company_product_id' => $product->id,
                'name' => $product->label(),
                'quantity' => $quantity,
                'loose_quantity' => $loose,
                'units_per_pack' => $size,
                'unit_price' => $unitPrice->toDecimal(),
                'unit_cost' => $unitCost->toDecimal(),
                'line_total' => $lineTotal->toDecimal(),
                'pick' => [
                    'batch' => $batch,
                    'only' => $group === null ? null : array_column($group['batches'], 'key'),
                ],
            ];

            $total = $total->plus($lineTotal);
            $cost = $cost->plus($unitCost->times($quantity))
                ->plus(PosBillLine::piece($unitCost, $size)->times($loose));
            $least = $least->plus($floor->times($quantity))
                ->plus(PosBillLine::piece($floor, $size)->times($loose));
        }

        return ['lines' => array_values($lines), 'total' => $total, 'cost' => $cost, 'floor' => $least];
    }
}
