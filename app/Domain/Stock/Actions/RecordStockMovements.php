<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\BatchAllocator;
use App\Domain\Stock\BatchPicker;
use App\Domain\Stock\BillBatches;
use App\Domain\Stock\ExpiryWatch;
use App\Enums\StockMovementType;
use App\Models\Business;
use App\Models\CompanyProduct;
use App\Models\Order;
use App\Models\OrderReceiptLine;
use App\Models\PosBill;
use App\Models\PosReturn;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The only class that writes stock movements.
 *
 * Everything that changes a quantity comes through here, so the invariant that
 * a quantity is the sum of its movements is guaranteed by there being one way
 * to add to them — the same reason LedgerPoster is alone in writing entries.
 */
class RecordStockMovements
{
    /**
     * Writes the movements for a delivery, replacing any it already had.
     *
     * Goods arriving is a fact about the godown, not about money, so this does
     * not wait for the invoice to post. A delivery recorded against a day that
     * is still a draft has still physically arrived, and the count says so.
     *
     * Rewritten wholesale rather than merged, exactly as the receipt lines it
     * reads are, so a corrected delivery cannot leave a stale movement behind.
     *
     * A batch whose price differs from its product's carries it here. Rewriting
     * keeps what each batch already had, unless its prices have just been
     * $entered on the delivery.
     */
    public function forDelivery(Order $order, User $by, bool $entered = false): int
    {
        return DB::transaction(function () use ($order, $by, $entered) {
            // What the delivery held before it is rewritten, so a quantity
            // corrected downwards is checked against what has since been sold.
            $had = StockMovement::forBusiness($order->business_id)
                ->where('source_type', Order::class)
                ->where('source_id', $order->id)
                ->get();
            $before = $had->pluck('company_product_id')->all();
            $key = fn ($row) => $row->company_product_id.'|'.ExpiryWatch::batchKey($row->batch_no, $row->expires_on?->toDateString());
            $had = $had->keyBy($key);

            $this->clearDelivery($order);

            $date = ($order->received_at ?? $order->business_date)->toDateString();
            $written = 0;

            $lines = $order->receiptLines()->with('product')->get();

            // The rate the product is bought at from now on: its first line's.
            // A batch held at a rate of its own has no say in it.
            $rates = $lines
                ->filter(fn ($l) => $l->rate?->isPositive() && ! ($had->get($key($l))?->own_cost ?? false))
                ->unique('company_product_id')->pluck('rate', 'company_product_id');

            foreach ($lines as $line) {
                // A line typed by hand names no catalogue product, so there is
                // nothing to count it against. It still appears on the delivery.
                if ($line->company_product_id === null || ($line->packs < 1 && (int) $line->loose < 1)) {
                    continue;
                }

                StockMovement::create([
                    'business_id' => $order->business_id,
                    'company_product_id' => $line->company_product_id,
                    'business_date' => $date,
                    'type' => StockMovementType::Delivery,
                    'packs' => $line->packs,
                    // Part of a pack, in pieces, beside the whole ones.
                    'loose' => (int) $line->loose,
                    // So the count knows what goes out of date and when,
                    // without tracing every pack back to its delivery.
                    'expires_on' => $line->expires_on?->toDateString(),
                    'batch_no' => $line->batch_no,
                    'unit_cost' => $line->unitCost(),
                    ...$this->ownPrices($line, $had->get($key($line)), $rates->get($line->company_product_id), $entered),
                    'source_type' => Order::class,
                    'source_id' => $order->id,
                    'note' => $line->note,
                    'created_by' => $by->id,
                ]);

                $written++;
            }

            // Stock cannot go below zero: a delivery cannot be reduced past
            // what has already gone out of it.
            app(\App\Domain\Stock\StockLedger::class)->assertNotNegative($order->business, $before);

            return $written;
        });
    }

    /**
     * What a delivered batch is priced at on its own, and nothing where it
     * goes by its product.
     *
     * @return array{mrp: ?string, trade_price: ?string, own_cost: bool}
     */
    private function ownPrices(OrderReceiptLine $line, ?StockMovement $had, ?Money $rate, bool $entered): array
    {
        $own = function (string $column) use ($line, $had, $entered): ?string {
            if (($had !== null && ! $entered) || $line->{$column} === null) {
                return $had?->{$column}?->toDecimal();
            }

            $now = $line->product?->{$column};

            return $now === null || $now->equals($line->{$column}) ? null : $line->{$column}->toDecimal();
        };

        return [
            'mrp' => $own('mrp'),
            'trade_price' => $own('trade_price'),
            'own_cost' => ($had?->own_cost ?? false)
                || ($line->rate?->isPositive() && $rate !== null && ! $line->rate->equals($rate)),
        ];
    }

    /** Removes a delivery's movements, for when it is being re-recorded. */
    public function clearDelivery(Order $order): void
    {
        StockMovement::forBusiness($order->business_id)
            ->where('source_type', Order::class)
            ->where('source_id', $order->id)
            ->delete();
    }

    /**
     * The goods that left for a bill, batch by batch.
     *
     * One movement per batch a line came out of, so what is left of a batch
     * is the sum of its movements like everything else. Any the bill already
     * had are replaced: a corrected bill gives back what it took and takes
     * again, from the same batches where it can.
     *
     * @param  array<int, array{batch: ?string, only: ?list<string>}>  $picks  by bill line id: the batch the
     *                                     counter chose, and the batches that sell at the line's price
     * @param  array<int, array<string, int>>  $before  what the bill took before it was corrected,
     *                                                  from {@see BillBatches::takenBy()}
     */
    public function forBill(PosBill $bill, User $by, array $picks = [], array $before = []): void
    {
        StockMovement::forBusiness($bill->business_id)
            ->where('source_type', $bill->getMorphClass())
            ->where('source_id', $bill->id)
            ->delete();

        $business = $bill->business;
        $day = $bill->business_date->toDateString();
        $allocator = app(BatchAllocator::class);
        $held = app(ExpiryWatch::class)->batchesInStock($business, $bill->lines->pluck('company_product_id')->filter()->unique()->values()->all());

        foreach ($bill->lines as $line) {
            $only = $picks[$line->id]['only'] ?? null;

            $parts = $allocator->split(
                $line->name,
                array_values(array_filter(
                    $held->get($line->company_product_id, []),
                    fn (array $batch) => $only === null || in_array($batch['key'], $only, true),
                )),
                (int) $line->units_per_pack,
                $line->quantity,
                $line->loose_quantity,
                $day,
                $picks[$line->id]['batch'] ?? null,
                $before[$line->company_product_id] ?? [],
            );

            foreach ($parts as $part) {
                StockMovement::create([
                    'business_id' => $business->id,
                    'company_product_id' => $line->company_product_id,
                    'business_date' => $day,
                    'type' => StockMovementType::Sale,
                    'packs' => -$part['packs'],
                    'loose' => -$part['loose'],
                    'batch_no' => $part['batch_no'],
                    'expires_on' => $part['expires_on'],
                    'unit_cost' => $line->unit_cost->toDecimal(),
                    'source_type' => $bill->getMorphClass(),
                    'source_id' => $bill->id,
                    'pos_bill_line_id' => $line->id,
                    'note' => 'Sold on bill '.$bill->reference(),
                    'created_by' => $by->id,
                ]);
            }

            // The first of them on the line itself, for a bill read on its own.
            $batchNo = collect($parts)->pluck('batch_no')->filter()->first();
            $line->forceFill(['batch_no' => $batchNo === null ? null : mb_substr($batchNo, 0, 40)])->save();
        }
    }

    /**
     * Goods back from a customer, into the batches they were sold out of.
     *
     * Where a line came out of several, the counter can say which one is in
     * its hands; otherwise the last of them is taken to have come back first.
     *
     * @param  array<int, string>  $chosen  batch key by bill line id
     */
    public function forReturn(PosReturn $return, PosBill $bill, User $by, array $chosen = []): void
    {
        $batches = app(BillBatches::class);
        $sold = $batches->soldOn($bill);
        $returned = $batches->returnedOn($bill);
        $written = app(BatchPicker::class)->expiriesOn($bill);
        $none = ExpiryWatch::batchKey(null, null);

        foreach ($return->lines as $row) {
            // A line typed by hand names no product; there is nothing to put
            // back on a shelf the books do not know about.
            if ($row->company_product_id === null) {
                continue;
            }

            $line = $bill->lines->firstWhere('id', $row->pos_bill_line_id);
            $size = max(1, (int) $row->units_per_pack);
            $left = $row->pieces();
            $out = array_reverse($batches->stillOut($bill, $line, $sold, $returned));
            $first = $chosen[$line->id] ?? null;

            if ($first !== null) {
                usort($out, fn ($a, $b) => ($b['key'] === $first) <=> ($a['key'] === $first));
            }

            // Whatever no batch accounts for still goes back on the shelf.
            $out[] = ['key' => $none, 'batch_no' => null, 'expires_on' => null, 'pieces' => $left];

            foreach ($out as $part) {
                $n = min($left, $part['pieces']);

                if ($n <= 0) {
                    continue;
                }

                $left -= $n;

                // Sold before the till took batches: the batch printed on the
                // bill, where its expiry is known, is the best there is.
                if ($part['key'] === $none && isset($written[$line->id])) {
                    $part['batch_no'] = $line->batch_no;
                    $part['expires_on'] = $written[$line->id];
                }

                StockMovement::create([
                    'business_id' => $return->business_id,
                    'company_product_id' => $row->company_product_id,
                    'business_date' => $return->business_date->toDateString(),
                    'type' => StockMovementType::SaleReturn,
                    'packs' => intdiv($n, $size),
                    'loose' => $n % $size,
                    'batch_no' => $part['batch_no'],
                    'expires_on' => $part['expires_on']?->toDateString(),
                    'unit_cost' => $row->unit_cost->toDecimal(),
                    'source_type' => $return->getMorphClass(),
                    'source_id' => $return->id,
                    'pos_bill_line_id' => $line->id,
                    'note' => 'Returned on '.$return->reference().' against bill '.$bill->reference(),
                    'created_by' => $by->id,
                ]);
            }
        }
    }

    /**
     * A correction by hand: opening stock, breakage, expiry, a recount.
     *
     * Takes the quantity the movement is, not the quantity to end up at —
     * "twelve went in the bin" rather than "make it 88" — because the first is
     * what happened and the second is only true until the next delivery.
     */
    public function adjust(
        Business $business,
        CompanyProduct $product,
        int $packs,
        StockMovementType $type,
        ?string $note,
        User $by,
        ?string $date = null,
        int $loose = 0,
        ?string $expiresOn = null,
        ?string $batchNo = null,
    ): StockMovement {
        if ($packs === 0 && $loose === 0) {
            throw new RuntimeException('Enter a quantity other than zero.');
        }

        if ($product->business_id !== $business->id) {
            throw new RuntimeException('That product belongs to another business.');
        }

        $movement = StockMovement::create([
            'business_id' => $business->id,
            'company_product_id' => $product->id,
            'business_date' => $date ?? $business->today()->toDateString(),
            'type' => $type,
            'packs' => $packs,
            // Pieces out of an opened pack, where a count found those off too.
            'loose' => $loose,
            // Known for stock brought over from an old system, which wrote
            // the date and batch against the product.
            'expires_on' => $expiresOn,
            'batch_no' => $batchNo,
            'unit_cost' => $product->purchase_rate ?? $product->trade_price ?? Money::zero(),
            'note' => $note,
            'created_by' => $by->id,
        ]);

        // A quantity declared rather than delivered. Worth a record of who said
        // so and why, which is the whole reason a reason is asked for.
        activity()
            ->performedOn($movement)
            ->causedBy($by)
            ->withProperties([
                'product' => $product->label(),
                'packs' => $packs,
                'loose' => $loose,
                'kind' => $type->label(),
                'reason' => $note,
            ])
            ->event('stock.adjusted')
            ->log($packs > 0 || ($packs === 0 && $loose > 0) ? 'Stock added by hand' : 'Stock removed by hand');

        return $movement;
    }
}
