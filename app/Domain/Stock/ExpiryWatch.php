<?php

namespace App\Domain\Stock;

use App\Enums\StockMovementType;
use App\Models\Business;
use App\Models\CompanyProduct;
use App\Models\Order;
use App\Models\PosBill;
use App\Models\StockMovement;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Which of the stock on the shelf is running out of time.
 *
 * Stock is a single number per product — the sum of its movements — and the
 * movements say which batch came in and which batch a sale came out of. So
 * what is left of each batch is worked out from them rather than stored.
 *
 * Sales made before the till took batches name none. Those are taken off the
 * latest expiry, so where the books cannot know they are wrong in the safe
 * direction — they warn about a batch that has already been sold before they
 * stay quiet about one that has not. A count by batch puts it right.
 *
 * Derived, never stored, for the same reason balances are: a cached "expires
 * on" column would be wrong the moment a delivery is corrected.
 */
class ExpiryWatch
{
    public function __construct(private readonly StockLedger $stock) {}

    /**
     * The soonest expiry still sitting in stock, per product.
     *
     * @return Collection<int, array{expires_on: Carbon, packs: int, loose: int, batch_no: ?string}>
     */
    public function soonestByProduct(Business $business): Collection
    {
        // The first batch still holding anything is the one that will go out
        // of date first, and the only one worth naming at the counter.
        return $this->heldBatchesByProduct($business)
            ->map(fn (array $batches) => $batches[0]);
    }

    /**
     * Every dated batch in stock, per product, oldest expiry first.
     *
     * A product can have an expired batch and a fresh one on the same shelf,
     * and they are different problems: one is a loss unless it goes back to
     * the company, the other is only something to sell first.
     *
     * @param  array<int, int>|null  $only  product ids, to look at just those
     * @return Collection<int, list<array{key: string, expires_on: Carbon, packs: int, loose: int, pieces: int, batch_no: ?string, unit_cost: ?Money}>>
     */
    public function heldBatchesByProduct(Business $business, ?array $only = null): Collection
    {
        return $this->batchesInStock($business, $only)
            ->map(fn (array $batches) => array_values(array_filter($batches, fn ($batch) => $batch['expires_on'] !== null)))
            ->filter(fn (array $batches) => $batches !== []);
    }

    /** One batch of a product: its number and its date, or neither. */
    public static function batchKey(?string $batchNo, ?string $expiresOn): string
    {
        return mb_strtolower(trim((string) $batchNo)).'|'.($expiresOn === null ? '' : substr($expiresOn, 0, 10));
    }

    /**
     * What is in stock, batch by batch: dated batches by expiry, then stock
     * nobody gave a date. The batches of a product always add up to its stock.
     *
     * Read forward through the movements, in the order they happened. Goods in
     * go onto their batch; a sale comes off the batch it was taken from. What
     * went out with no batch named — every sale before the till took batches,
     * a breakage written off by hand — could have been any of them, so it
     * comes off undated stock first and then the latest expiry in stock that
     * day: wrong, where it is wrong, in the direction that warns.
     *
     * Counted in pieces, the smallest thing sold, and handed back as whole
     * packs plus what is loose: a pharmacy's last strip of an expiring batch
     * is a few tablets, not a pack, and it still has to be found.
     *
     * @param  array<int, int>|null  $only  product ids, to look at just those
     * @param  PosBill|null  $without  as if this bill had not been saved: for correcting it
     * @return Collection<int, list<array{key: string, expires_on: ?Carbon, packs: int, loose: int, pieces: int, batch_no: ?string, unit_cost: ?Money, mrp: ?Money, trade_price: ?Money, own_cost: bool, from: list<array{company_id: ?int, pieces: int, rate: ?Money}>}>>
     */
    public function batchesInStock(Business $business, ?array $only = null, ?PosBill $without = null): Collection
    {
        $held = $this->stock->piecesByProduct($business, null, $only)->filter(fn (int $pieces) => $pieces > 0)->keys();

        if ($without !== null) {
            $held = $held->merge($without->lines->pluck('company_product_id')->filter())->unique()->values();
        }

        if ($held->isEmpty()) {
            return collect();
        }

        $perPack = CompanyProduct::forBusiness($business)->where('units_per_pack', '>', 1)
            ->when($only !== null, fn ($q) => $q->whereIn('id', $only))
            ->pluck('units_per_pack', 'id');

        $inStock = $held->flip();
        $found = [];
        $current = null;
        $movements = [];
        $run = null;

        $finish = function () use (&$found, &$current, &$movements, $perPack) {
            if ($current !== null && ($batches = $this->walk($movements, max(1, (int) ($perPack[$current] ?? 1)))) !== []) {
                $found[$current] = $batches;
            }
        };

        // Plain rows, one product at a time: an old POS brings years of sales
        // with it, and the till asks this every time it opens.
        $rows = StockMovement::forBusiness($business)
            ->when($held->count() <= 1000, fn ($q) => $q->whereIn('company_product_id', $held))
            ->when($without !== null, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('source_id')
                ->orWhere('source_type', '!=', $without->getMorphClass())
                ->orWhere('source_id', '!=', $without->id)))
            // What came in on a day was there to be sold that day.
            ->orderBy('company_product_id')->orderBy('business_date')
            ->orderByRaw('(packs > 0 OR loose > 0) DESC')->orderBy('id')
            ->toBase()
            ->select(['company_product_id', 'type', 'packs', 'loose', 'batch_no', 'expires_on', 'unit_cost', 'mrp', 'trade_price', 'own_cost', 'source_type', 'source_id'])
            ->cursor();

        // Whose delivery each of them was.
        $order = (new Order)->getMorphClass();
        $companies = Order::forBusiness($business)->pluck('company_id', 'id');

        foreach ($rows as $row) {
            if (! isset($inStock[$row->company_product_id])) {
                continue;
            }

            if ($row->company_product_id !== $current) {
                $finish();
                [$current, $movements] = [$row->company_product_id, []];
            }

            $row->company_id = $row->source_type === $order ? ($companies[$row->source_id] ?? null) : null;

            // Sales naming no batch, one after another with nothing coming in
            // between, take from the batches exactly as one sale would.
            $unnamed = $row->batch_no === null && $row->expires_on === null && $row->packs <= 0 && $row->loose <= 0;

            if ($unnamed && $run !== null && $movements !== []) {
                $run->packs += $row->packs;
                $run->loose += $row->loose;

                continue;
            }

            $movements[] = $row;
            $run = $unnamed ? $row : null;
        }

        $finish();

        return collect($found);
    }

    /**
     * One product's movements, oldest first, as the batches left at the end.
     *
     * @param  list<object>  $movements
     * @return list<array<string, mixed>>
     */
    private function walk(array $movements, int $size): array
    {
        $undated = self::batchKey(null, null);
        $batches = [];
        // What was taken from each batch on no more than a guess.
        $guessed = [];
        // What came in on each batch, from whom and at what rate, oldest first.
        $lots = [];
        $owed = 0;

        // Earliest expiry first, a batch with no date after them, and stock
        // with neither number nor date last.
        $sort = function () use (&$batches, $undated) {
            uksort($batches, fn ($a, $b) => [(string) $a === $undated, $batches[$a]['date'] ?? '9999-12-31']
                <=> [(string) $b === $undated, $batches[$b]['date'] ?? '9999-12-31']);
        };

        $open = function (string $key, ?string $batchNo, ?string $date) use (&$batches, $sort) {
            if (! isset($batches[$key])) {
                $batches[$key] = ['no' => $batchNo, 'date' => $date, 'pieces' => 0, 'cost' => null, 'mrp' => null, 'trade' => null, 'own' => false];
                $sort();
            }
        };

        // The price on a batch is the one it last came in with. A count's
        // correction or a customer's return brings no price of its own.
        $price = function (string $key, object $m, bool $new) use (&$batches) {
            if ($m->type === StockMovementType::SaleReturn->value
                || (! $new && $m->type === StockMovementType::Adjustment->value && $m->mrp === null && $m->trade_price === null)) {
                return;
            }

            [$batches[$key]['mrp'], $batches[$key]['trade'], $batches[$key]['own']] = [$m->mrp, $m->trade_price, (bool) $m->own_cost];
        };

        $drain = function (int $pieces, bool $guess) use (&$batches, &$guessed) {
            foreach (array_reverse(array_keys($batches)) as $key) {
                if ($pieces <= 0) {
                    break;
                }

                $n = min($pieces, max(0, $batches[$key]['pieces']));
                $batches[$key]['pieces'] -= $n;
                $pieces -= $n;

                if ($guess && $n > 0) {
                    $guessed[$key] = ($guessed[$key] ?? 0) + $n;
                }
            }

            return $pieces;
        };

        foreach ($movements as $m) {
            $pieces = (int) $m->packs * $size + (int) $m->loose;
            $batchNo = trim((string) $m->batch_no) === '' ? null : trim($m->batch_no);
            $date = $m->expires_on === null ? null : substr((string) $m->expires_on, 0, 10);

            // A customer's return or a count's correction is the same goods
            // again, not more of them from somebody.
            if ($pieces > 0 && in_array($m->type, [StockMovementType::Delivery->value, StockMovementType::Opening->value], true)) {
                $lots[self::batchKey($batchNo, $date)][] = [$m->company_id === null ? null : (int) $m->company_id, $pieces, $m->unit_cost];
            }

            if ($batchNo !== null || $date !== null) {
                $new = ! isset($batches[$key = self::batchKey($batchNo, $date)]);
                $open($key, $batchNo, $date);
                $batches[$key]['pieces'] += $pieces;

                // What it was bought at: its delivery's rate, the latest where
                // it came in more than once.
                // A count's correction knows only today's rate.
                if ($pieces > 0 && $m->unit_cost !== null && $m->type !== StockMovementType::SaleReturn->value
                    && ($batches[$key]['cost'] === null || $m->type !== StockMovementType::Adjustment->value)) {
                    $batches[$key]['cost'] = $m->unit_cost;
                }

                if ($pieces > 0) {
                    $price($key, $m, $new);
                }

                continue;
            }

            if ($pieces < 0) {
                $owed += $drain(-$pieces, true);

                continue;
            }

            // Back from a customer with no batch named: where such sales were
            // taken from, the oldest first.
            if ($m->type === StockMovementType::SaleReturn->value) {
                foreach (array_keys($batches) as $key) {
                    $n = min($pieces, $guessed[$key] ?? 0);

                    if ($n > 0) {
                        $batches[$key]['pieces'] += $n;
                        $guessed[$key] -= $n;
                        $pieces -= $n;
                    }
                }
            }

            if ($pieces > 0) {
                $new = ! isset($batches[$undated]);
                $open($undated, null, null);
                $batches[$undated]['pieces'] += $pieces;
                $price($undated, $m, $new);

                if ($batches[$undated]['own']) {
                    $batches[$undated]['cost'] = $m->unit_cost;
                }
            }
        }

        // A batch sold from and then corrected on its delivery — a new expiry,
        // a smaller quantity — is short. The same number under its new date
        // makes it good; failing that, the rest of the stock does.
        foreach (array_keys($batches) as $key) {
            if ($batches[$key]['pieces'] >= 0) {
                continue;
            }

            $short = -$batches[$key]['pieces'];
            $batches[$key]['pieces'] = 0;

            foreach (array_keys($batches) as $other) {
                if ($short > 0 && $other !== $key && $batches[$key]['no'] !== null && $batches[$other]['pieces'] > 0
                    && mb_strtolower((string) $batches[$other]['no']) === mb_strtolower($batches[$key]['no'])) {
                    $n = min($short, $batches[$other]['pieces']);
                    $batches[$other]['pieces'] -= $n;
                    $short -= $n;
                }
            }

            $owed += $short;
        }

        $drain($owed, false);

        $left = [];

        foreach ($batches as $key => $batch) {
            if ($batch['pieces'] > 0) {
                $left[] = [
                    'key' => (string) $key,
                    'expires_on' => $batch['date'] === null ? null : Carbon::parse($batch['date']),
                    'packs' => intdiv($batch['pieces'], $size),
                    'loose' => $batch['pieces'] % $size,
                    'pieces' => $batch['pieces'],
                    'batch_no' => $batch['no'],
                    'unit_cost' => $batch['cost'] === null ? null : Money::of($batch['cost']),
                    // Empty where the batch goes by its product's; see BatchPrices.
                    'mrp' => $batch['mrp'] === null ? null : Money::of($batch['mrp']),
                    'trade_price' => $batch['trade'] === null ? null : Money::of($batch['trade']),
                    'own_cost' => $batch['own'],
                    // Which company's goods they are; see CompanyStock.
                    'from' => self::origins($lots[$key] ?? [], $batch['pieces']),
                ];
            }
        }

        return $left;
    }

    /**
     * Whose the pieces left of a batch are. The older delivery is taken to
     * have been sold first, so what is left is the latest to come in. Only
     * matters where two companies sent the same batch number and expiry.
     *
     * @param  list<array{0: ?int, 1: int, 2: ?string}>  $lots  company, pieces and rate, oldest first
     * @return list<array{company_id: ?int, pieces: int, rate: ?Money}> one entry for each delivery, in the order they are sold;
     *                                                                 no company where no delivery stands behind it
     */
    private static function origins(array $lots, int $pieces): array
    {
        $left = [];

        foreach (array_reverse($lots) as $lot) {
            if (($n = min($pieces, $lot[1])) > 0) {
                array_unshift($left, [$lot[0], $n, $lot[2]]);
                $pieces -= $n;
            }
        }

        // More than ever came in: a count found it. It goes with the latest.
        if ($pieces > 0) {
            $left === [] ? $left[] = [null, $pieces, null] : $left[count($left) - 1][1] += $pieces;
        }

        return array_map(fn (array $lot) => [
            'company_id' => $lot[0],
            'pieces' => $lot[1],
            'rate' => $lot[2] === null ? null : Money::of($lot[2]),
        ], $left);
    }

    /**
     * How a batch should be treated: gone, going, or fine.
     *
     * Returns null when the business has asked not to be warned, or when the
     * date is far enough off to be nobody's problem yet.
     */
    public function stateFor(Business $business, ?Carbon $expiresOn): ?string
    {
        if ($expiresOn === null) {
            return null;
        }

        $today = $business->today();

        if ($expiresOn->lt($today->copy()->startOfDay())) {
            return 'expired';
        }

        $horizon = $business->expiryHorizon();

        return $horizon !== null && $expiresOn->lte($horizon) ? 'expiring' : null;
    }
}
