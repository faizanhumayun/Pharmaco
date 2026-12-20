<?php

namespace App\Domain\Products\Actions;

use App\Domain\Stock\BatchPrices;
use App\Models\Business;
use App\Models\CompanyProduct;
use App\Models\Order;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * The prices a delivery told us about.
 *
 * A delivery is the moment the three figures are known together: the invoice
 * says what the goods cost, the pack says what is printed on it, and the owner
 * decides what to sell it for. Catching them here is the difference between a
 * catalogue that stays current and one that is right on the day it was
 * imported and drifts from then on.
 *
 * Each is left alone when nothing was entered for it — a blank box means "no
 * change", never "set it to nothing".
 */
class ApplyDeliveryPrices
{
    /*
     * Deliberately does not write history itself. A delivery settles the cost
     * and the selling prices in separate steps, and a row per step would read
     * as two price changes an instant apart. Receiving writes the one row,
     * once every figure is on the product — and history rows are immutable, so
     * there is no correcting it afterwards.
     */

    public function __construct(private readonly BatchPrices $batches) {}

    /**
     * From a delivery's lines, where one product can have several, each batch
     * at its own price. The first line of a product is its price from now on;
     * a later one that differs belongs to its batch alone.
     *
     * When the product's price moves, the stock already on the shelf keeps
     * the price it had. Not when a delivery is being corrected: that only
     * puts right what its own goods were entered at.
     *
     * @param  array<int, array<string, mixed>>  $lines  company_product_id, mrp, trade
     * @param  Order|null  $correcting  a delivery already received, being put right
     */
    public function fromLines(Business $business, array $lines, User $by, ?Order $correcting = null): int
    {
        // Prices this delivery's batches hold on their own say nothing about
        // what the product sells at now.
        $own = $correcting === null ? collect() : StockMovement::forBusiness($business)
            ->where('source_type', $correcting->getMorphClass())
            ->where('source_id', $correcting->id)
            ->get(['company_product_id', 'mrp', 'trade_price'])
            ->groupBy('company_product_id');

        $byProduct = [];

        foreach ($lines as $line) {
            $id = (int) ($line['company_product_id'] ?? 0);

            if ($id === 0 || isset($byProduct[$id])) {
                continue;
            }

            $figures = ['mrp' => $line['mrp'] ?? null, 'trade' => $line['trade'] ?? null];

            foreach (['mrp' => 'mrp', 'trade' => 'trade_price'] as $key => $column) {
                $typed = str_replace([',', ' '], '', (string) $figures[$key]);

                if ($typed !== '' && ($own[$id] ?? collect())->contains(fn ($m) => $m->{$column}?->equals(Money::of($typed)) ?? false)) {
                    continue 2;
                }
            }

            $byProduct[$id] = $figures;
        }

        // Every batch of it already goes by its own price, not the product's.
        foreach ($own as $id => $movements) {
            if ($movements->every(fn ($m) => $m->mrp !== null || $m->trade_price !== null)) {
                unset($byProduct[$id]);
            }
        }

        return $this->handle($business, $byProduct, $by, hold: $correcting === null);
    }

    /**
     * @param  array<int, array{mrp?: string|null, trade?: string|null}>  $byProduct  keyed by product id
     * @param  bool  $hold  whether stock already in keeps the price it had
     */
    public function handle(
        Business $business,
        array $byProduct,
        User $by,
        ?Carbon $date = null,
        bool $hold = true,
    ): int {
        $moved = 0;

        $products = CompanyProduct::forBusiness($business)
            ->whereIn('id', array_keys($byProduct))
            ->get()
            ->keyBy('id');

        foreach ($byProduct as $id => $figures) {
            $product = $products->get($id);

            if ($product === null) {
                continue;
            }

            $changes = [];

            foreach (['mrp' => 'mrp', 'trade' => 'trade_price'] as $key => $column) {
                $entered = trim((string) ($figures[$key] ?? ''));

                if ($entered === '') {
                    continue;
                }

                $value = Money::of($entered);

                // Writing the same figure again is not a price change, and a
                // history full of unchanged rows hides the real ones.
                if ($product->{$column}?->equals($value)) {
                    continue;
                }

                $changes[$column] = $value->toDecimal();
            }

            if ($changes === []) {
                continue;
            }

            if ($hold) {
                $this->batches->hold($product);
            }

            $product->forceFill($changes + ['priced_on' => ($date ?? $business->today())->toDateString()])->save();
            $moved++;
        }

        return $moved;
    }
}
