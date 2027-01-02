<?php

namespace App\Domain\Orders\Actions;

use App\Models\StockMovement;
use App\Enums\StockMovementType;
use App\Domain\Orders\DeliveryTax;
use App\Domain\Stock\ExpiryWatch;
use App\Domain\Stock\BatchPrices;
use App\Domain\Stock\Actions\RecordStockMovements;
use App\Enums\OrderStatus;
use App\Models\CompanyProduct;
use App\Models\Order;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Records what actually arrived against an order.
 *
 * The order is not touched beyond being marked received — it has to keep saying
 * what was asked for, because the difference between the two documents is the
 * thing worth having. A line received in full, short, over, or not at all is
 * recorded the same way; the shortfalls are found by comparing, not by being
 * flagged here.
 *
 * Nothing posts. The delivery is a fact about goods, not about money: the
 * invoice is entered in the daily entry as it always was.
 */
class ReceiveOrder
{
    public function __construct(
        private readonly RecordDeliveryPurchase $purchase,
        private readonly RecordStockMovements $movements,
        private readonly \App\Domain\Products\Actions\RecordProductPrice $prices,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(Order $order, array $data, User $by): Order
    {
        // Sent means recording it for the first time; received means correcting
        // what was recorded. A draft has not gone anywhere yet.
        if ($order->status === OrderStatus::Draft) {
            throw new RuntimeException('This order has not been sent yet.');
        }

        // Remembered before the status moves, so the trail can tell recording
        // a delivery apart from correcting one.
        $wasReceived = $order->status === OrderStatus::Received;

        return DB::transaction(function () use ($order, $data, $by, $wasReceived) {
            $order->loadLines();

            // Read before the lines go: a correction that says nothing of the
            // tax keeps what the bill had.
            $tax = DeliveryTax::from($data, $order);

            // Rewriting the receipt is allowed right up until it is saved, and
            // saving it is what closes the order — so the table is cleared and
            // rebuilt rather than merged into.
            $order->receiptLines()->delete();

            $position = 0;

            foreach ($order->lines as $line) {
                $row = $data['lines'][$line->id] ?? [];
                $packs = $this->packsFor($row, $line->case_size);

                // No figure at all means the line was never checked off, and
                // no receipt line is written — its absence is what that means.
                // A recorded zero is different: someone looked, none had come,
                // and they may have said why. That gets a line.
                if ($packs === null) {
                    continue;
                }

                $order->receiptLines()->create([
                    'order_line_id' => $line->id,
                    'company_product_id' => $line->company_product_id,
                    'position' => $position++,
                    'code' => $line->code,
                    'brand_name' => $line->brand_name,
                    'generic_name' => $line->generic_name,
                    'strength' => $line->strength,
                    'dosage_form' => $line->dosage_form,
                    'pack_size' => $line->pack_size,
                    'case_size' => $line->case_size,
                    'cartons' => $this->cartons($packs, $line->case_size),
                    'packs' => $packs,
                    'expires_on' => $this->expiry($row['expires_on'] ?? null),
                    // As printed on the carton, so a recall can find the goods.
                    'batch_no' => trim((string) ($row['batch_no'] ?? '')) ?: null,
                    'rate' => $line->rate,
                    'discount_percent' => $line->discount_percent,
                    'note' => $this->note($row['note'] ?? null),
                ]);
            }

            foreach ($this->extras($order, $data['extras'] ?? []) as $extra) {
                $order->receiptLines()->create($extra + ['position' => $position++]);
            }

            // Nothing was checked off at all. Closing the order on that would
            // say the delivery came and was empty, which is not what anyone
            // means by it — they have simply not ticked anything yet. A genuine
            // empty delivery is recorded by marking the lines "none arrived",
            // which leaves rows behind and satisfies this.
            if ($order->receiptLines()->count() === 0) {
                throw new RuntimeException(
                    'No item has been checked, so there is no delivery to record. '
                    .'Tick the items that arrived, or use Record change to mark a line as none arrived.'
                );
            }

            $tax->shareOver($order);

            // The invoice, if a payment or a number was entered. The bill is
            // not taken from the form: it is what the delivery comes to at the
            // order's own rates, worked out here from the lines just written.
            $this->purchase->handle($order, [
                ...$data,
                'bill_amount' => $order->load('receiptLines')->receivedTotal()->toDecimal(),
            ], $by);

            $order->forceFill([
                'status' => OrderStatus::Received,
                'received_at' => now(),
                'received_by' => $by->id,
                'tax_percent' => $tax->percent,
            ])->save();

            // The packs themselves. Written after the status, so the movements
            // are dated by when the delivery was received rather than by when
            // the order was raised.
            $written = $this->movements->forDelivery($order->fresh(), $by, entered: true);
            $this->refuseUnclearBatches($order);

            // And what the company actually charged for them.
            $this->repriceFrom($order->fresh()->load('receiptLines.product'), $by);

            /*
             * The delivery, in the trail.
             *
             * What was ordered against what came is the part worth being able
             * to answer later, so the exceptions are counted here rather than
             * left to be recomputed from two documents months afterwards.
             */
            $order = $order->fresh()->loadLines()->load('receiptLines', 'purchaseLine');
            $exceptions = $order->deliveryExceptions();

            activity()
                ->performedOn($order)
                ->causedBy($by)
                ->withProperties([
                    'reference' => $order->reference,
                    'company' => $order->company->name,
                    'ordered' => $order->total()->toDecimal(),
                    'received' => $order->receivedTotal()->toDecimal(),
                    'tax' => $order->taxTotal()->toDecimal(),
                    'tax_percent' => $order->tax_percent,
                    'lines_received' => $order->receiptLines->count(),
                    'differences' => $exceptions->count(),
                    'short' => $exceptions->filter(fn (array $r) => $r['difference'] < 0)->count(),
                    'over' => $exceptions->filter(fn (array $r) => $r['difference'] > 0)->count(),
                    'stock_movements' => $written,
                    'invoice_no' => $order->purchaseLine?->invoice_no,
                    'paid' => $order->purchaseLine?->paid->toDecimal(),
                    'owner_paid' => $order->purchaseLine?->owner_paid->toDecimal(),
                    'opening_stock' => $order->purchaseLine?->is_opening ?? false,
                ])
                ->event($wasReceived ? 'delivery.corrected' : 'delivery.received')
                ->log($wasReceived ? 'Delivery corrected' : 'Delivery recorded');

            return $order->fresh()->loadLines()->load('receiptLines');
        });
    }

    /**
     * Extra products the company sent that were never ordered.
     *
     * Checked against the company's own catalogue, so an unordered item is
     * still a real product of theirs rather than whatever the form said.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    /**
     * Brings the catalogue into line with what was invoiced.
     *
     * The rate on a delivery is what the goods cost — that is not an opinion,
     * it is the bill. Leaving the catalogue on last month's figure meant every
     * margin, every stock valuation and the counter's own price floor went on
     * using a number the company had stopped charging, and the product's price
     * history showed nothing had happened.
     *
     * The move is recorded against this delivery, so the history says which
     * one moved it and a wrong rate can be traced and corrected rather than
     * silently becoming the truth.
     */
    private function repriceFrom(Order $order, User $by): void
    {
        // Batches that came in at a rate of their own do not set the product's.
        $own = StockMovement::forBusiness($order->business_id)
            ->where('source_type', Order::class)->where('source_id', $order->id)->where('own_cost', true)
            ->get()->map(fn ($m) => $m->company_product_id.'|'.ExpiryWatch::batchKey($m->batch_no, $m->expires_on?->toDateString()))->flip();

        $lines = $order->receiptLines
            ->filter(fn ($l) => $l->product !== null && $l->rate?->isPositive()
                && ! $own->has($l->company_product_id.'|'.ExpiryWatch::batchKey($l->batch_no, $l->expires_on?->toDateString())))
            ->unique('company_product_id');

        foreach ($lines as $line) {
            $product = $line->product;

            if ($product->purchase_rate === null || ! $product->purchase_rate->equals($line->rate)) {
                $product->forceFill([
                    'purchase_rate' => $line->rate->toDecimal(),
                    'priced_on' => ($order->received_at ?? $order->business_date)->toDateString(),
                ])->save();
            }

            /*
             * Recorded for every delivered product, not only the ones whose
             * cost moved: the selling prices entered with the delivery are
             * already on the product by now, and this is the one row that
             * carries all three. Identical figures record nothing.
             */
            $this->prices->handle(
                $product->fresh(),
                $by,
                date: $order->received_at ?? $order->business_date,
                source: $order,
            );
        }
    }

    /**
     * Two prices need two batches.
     *
     * A batch is known by its number and expiry, and sells at one price. Goods
     * of one expiry with no number, at two prices, cannot be told apart on the
     * shelf or at the till, so the number on the carton is asked for.
     */
    private function refuseUnclearBatches(Order $order): void
    {
        $business = $order->business;
        $prices = app(BatchPrices::class);
        $mine = fn ($m) => ['mrp' => $m->mrp, 'trade_price' => $m->trade_price];

        $arrived = StockMovement::forBusiness($business)->with('product')
            ->where('source_type', Order::class)->where('source_id', $order->id)->orderBy('id')->get();

        // What else came in of those products under no number.
        $others = StockMovement::forBusiness($business)
            ->whereIn('company_product_id', $arrived->pluck('company_product_id')->unique()->all())
            ->where(fn ($q) => $q->where('source_type', '!=', Order::class)->orWhereNull('source_id')->orWhere('source_id', '!=', $order->id))
            ->whereNull('batch_no')
            ->whereIn('type', [StockMovementType::Delivery, StockMovementType::Opening])
            ->get()->groupBy('company_product_id');
        $held = app(ExpiryWatch::class)->batchesInStock($business, $arrived->pluck('company_product_id')->unique()->values()->all());

        foreach ($arrived->groupBy(fn ($m) => $m->company_product_id.'|'.ExpiryWatch::batchKey($m->batch_no, $m->expires_on?->toDateString())) as $same) {
            $first = $same->first();
            $batchKey = ExpiryWatch::batchKey($first->batch_no, $first->expires_on?->toDateString());
            $at = $same->map(fn ($m) => $prices->key($business, $m->product, $mine($m)));
            $new = $same->sum(fn ($m) => $m->packs * max(1, (int) $m->product->units_per_pack) + $m->loose);

            // Only what is still on the shelf beside it matters.
            $left = (int) (collect($held->get($first->company_product_id, []))->firstWhere('key', $batchKey)['pieces'] ?? 0);

            if ($first->batch_no === null && $left > $new) {
                $at = $at->concat($others->get($first->company_product_id, collect())
                    ->filter(fn ($m) => ExpiryWatch::batchKey(null, $m->expires_on?->toDateString()) === $batchKey)
                    ->map(fn ($m) => $prices->key($business, $first->product, $mine($m))));
            }

            if ($at->unique()->count() > 1) {
                throw new RuntimeException(sprintf(
                    '%s: stock expiring %s has more than one %s. Enter the batch number printed on each, so they can be told apart.',
                    $first->product->label(),
                    $first->expires_on?->format('M Y') ?? 'on no date',
                    $business->sellsAtMrp() ? 'MRP' : 'price',
                ));
            }
        }
    }

    /** A price as typed, or nothing. */
    private function price(mixed $value): ?string
    {
        $value = str_replace([',', ' '], '', trim((string) $value));

        return is_numeric($value) && (float) $value > 0 ? Money::of($value)->toDecimal() : null;
    }

    /**
     * A date typed on a delivery, or nothing.
     *
     * Cartons are printed to the month — "09/2027" — and the goods are good
     * through the whole of it, so a month becomes its last day. Taking the
     * first would write off a month of perfectly good stock.
     *
     * Not everything expires, so a blank is an answer rather than an omission.
     * An unreadable date is treated the same way: one nobody can parse is
     * worse than none, because it would be believed.
     */
    private function expiry(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        try {
            $date = \Illuminate\Support\Carbon::parse($value);

            return preg_match('/^\d{4}-\d{2}$/', $value)
                ? $date->endOfMonth()->toDateString()
                : $date->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function extras(Order $order, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        /*
         * Any product of this business, not only the delivering company's
         * own. A product sits in one company's catalogue, but the goods are
         * bought wherever they are in stock that week — and the product page
         * already lists every company a product has come from.
         */
        $catalogue = CompanyProduct::forBusiness($order->business_id)
            ->whereIn('id', collect($rows)->pluck('company_product_id')->filter()->map(fn ($id) => (int) $id)->all())
            ->get()
            ->keyBy('id');

        $extras = [];

        foreach ($rows as $row) {
            $product = isset($row['company_product_id']) && $row['company_product_id'] !== ''
                ? $catalogue->get((int) $row['company_product_id'])
                : null;

            $brand = $product?->brand_name ?? trim((string) ($row['brand_name'] ?? ''));

            if ($brand === '') {
                continue;
            }

            $caseSize = $product?->case_size;
            $packs = $this->packsFor($row, $caseSize);

            // Loose pieces beside the whole packs, where the product is one
            // whose packs are opened; anywhere else there is no such thing.
            $per = (int) ($product?->units_per_pack ?? 1);
            $loose = $per > 1 ? (int) ($this->integer($row['loose'] ?? null) ?? 0) : 0;
            $packs ??= $loose > 0 ? 0 : null;

            // An extra with nothing in it is not an extra.
            if ($packs === null || ($packs < 1 && $loose < 1)) {
                continue;
            }

            $rate = $row['rate'] ?? null;
            $rate = $rate === null || $rate === ''
                ? ($product?->purchase_rate ?? $product?->trade_price ?? Money::zero())
                : Money::of((string) $rate);

            $extras[] = [
                'order_line_id' => null,
                'company_product_id' => $product?->id,
                'code' => $product?->code,
                'brand_name' => mb_substr($brand, 0, 200),
                'generic_name' => $product?->generic_name,
                'strength' => $product?->strength,
                'dosage_form' => $product?->dosage_form,
                'pack_size' => $product?->pack_size,
                'case_size' => $caseSize,
                'cartons' => $this->cartons($packs, $caseSize),
                'packs' => $packs,
                'loose' => $loose,
                'units_per_pack' => max(1, $per),
                'expires_on' => $this->expiry($row['expires_on'] ?? null),
                // As printed on the carton, so a recall can find the goods.
                'batch_no' => trim((string) ($row['batch_no'] ?? '')) ?: null,
                'rate' => $rate,
                // As printed on this batch; nothing typed means the product's.
                'mrp' => $this->price($row['mrp'] ?? null),
                'trade_price' => $this->price($row['trade'] ?? null),
                'discount_percent' => null,
                'note' => $this->note($row['note'] ?? null),
            ];
        }

        return $extras;
    }

    /**
     * Packs from whichever of the two boxes was filled in.
     *
     * Null means nothing arrived, which is different from zero being typed —
     * both end up as no receipt line, and both read as a full shortfall.
     *
     * @param  array<string, mixed>  $row
     */
    private function packsFor(array $row, ?int $caseSize): ?int
    {
        $cartons = $this->integer($row['cartons'] ?? null);

        if ($cartons !== null && $cartons > 0 && $caseSize !== null && $caseSize > 0) {
            return $cartons * $caseSize;
        }

        return $this->integer($row['packs'] ?? null);
    }

    private function cartons(int $packs, ?int $caseSize): ?int
    {
        return $packs > 0 && $caseSize !== null && $caseSize > 0 && $packs % $caseSize === 0
            ? intdiv($packs, $caseSize)
            : null;
    }

    private function note(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 255);
    }

    /** Null for blank or nonsense; zero is a legitimate answer. */
    private function integer(mixed $value): ?int
    {
        $value = trim((string) $value);

        return $value === '' || ! ctype_digit($value) ? null : (int) $value;
    }
}
