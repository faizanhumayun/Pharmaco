<?php

namespace App\Domain\Stock;

use App\Enums\StockMovementType;
use App\Models\Business;
use App\Models\CompanyProduct;
use App\Models\Order;
use App\Models\PosBillLine;
use App\Models\StockMovement;
use App\Support\Money;
use Generator;

/**
 * Whose goods a sale was.
 *
 * A sale names the batch it came out of, and the batch's deliveries say who
 * sent it. Where two companies sent the same batch, the one that came in first
 * is sold first: 20 from A and then 10 from B, and the first 20 sold are A's.
 * A customer's return gives back what its own bill took, the last of it first.
 *
 * Read forward through every movement of a product, as ExpiryWatch reads what
 * is left, so what a company has sold and what is left of its goods agree. A
 * sale naming no batch is taken from the batches the way it is there. What no
 * delivery stands behind is the catalogue company's.
 */
class SoldFrom
{
    /**
     * Every sale and return of these products, as each company's part of it.
     *
     * @param  array<int, int>  $products  product ids
     * One product at a time as it is read: an old POS brings years of sales.
     *
     * @return Generator<int, array{type: string, date: string, product_id: int, line_id: ?int, source_id: ?int, unit_cost: ?string, size: int, company_id: int, pieces: int}> a return's pieces are positive too; its type says which it is
     */
    public function parts(Business $business, array $products): Generator
    {
        $catalogue = CompanyProduct::forBusiness($business)->whereIn('id', $products)->get(['id', 'company_id', 'units_per_pack'])->keyBy('id');
        $orders = Order::forBusiness($business)->pluck('company_id', 'id');
        $delivery = (new Order)->getMorphClass();
        $current = null;
        $movements = [];

        $rows = StockMovement::forBusiness($business)
            ->whereIn('company_product_id', $catalogue->keys())
            ->orderBy('company_product_id')->orderBy('business_date')
            // What came in on a day was there to be sold that day, and what
            // came back was sold before it did.
            ->orderByRaw("CASE WHEN type IN ('delivery', 'opening') THEN 0 WHEN type = 'sale_return' THEN 2 ELSE 1 END")
            ->orderBy('id')
            ->toBase()
            ->select(['company_product_id', 'business_date', 'type', 'packs', 'loose', 'batch_no', 'expires_on', 'unit_cost', 'source_type', 'source_id', 'pos_bill_line_id'])
            ->cursor();

        foreach ($rows as $row) {
            if ($row->company_product_id !== $current) {
                if ($current !== null) {
                    yield from $this->walk($movements, $catalogue[$current]);
                }

                [$current, $movements] = [$row->company_product_id, []];
            }

            $row->company_id = $row->source_type === $delivery ? ($orders[$row->source_id] ?? null) : null;
            $movements[] = $row;
        }

        if ($current !== null) {
            yield from $this->walk($movements, $catalogue[$current]);
        }
    }

    /**
     * What one company's goods that were sold had cost, returns taken off.
     *
     * @param  array<int, int>  $products  product ids
     * @param  string|null  $since  Y-m-d
     */
    public function cost(Business $business, array $products, int $companyId, ?string $since = null): Money
    {
        $pieces = [];

        foreach ($this->parts($business, $products) as $p) {
            if ($p['company_id'] === $companyId && ($since === null || $p['date'] >= $since)) {
                $at = $p['product_id'].'|'.$p['unit_cost'];
                $pieces[$at] ??= [$p['unit_cost'], $p['size'], 0];
                $pieces[$at][2] += $p['type'] === StockMovementType::Sale->value ? $p['pieces'] : -$p['pieces'];
            }
        }

        return Money::sum(array_map(function (array $row) {
            [$cost, $size, $n] = [Money::of($row[0] ?? 0), $row[1], $row[2]];

            return $cost->times(intdiv($n, $size))->plus(PosBillLine::piece($cost, $size)->times($n % $size));
        }, $pieces));
    }

    /**
     * The lines sold or brought back, as pieces by company. A line that was
     * all the catalogue company's is left out, which is most of them.
     *
     * A bill line is found by its id, or by "bill id|product id" where the
     * movement is from before it named its line. A return line is found by
     * "return id|product id|bill line id".
     *
     * @param  iterable<CompanyProduct>  $products
     * @return array{sale: array<int|string, array<int, int>>, sale_return: array<string, array<int, int>>}
     */
    public function lines(Business $business, iterable $products): array
    {
        $home = collect($products)->pluck('company_id', 'id');
        $found = ['sale' => [], 'sale_return' => []];
        $product = null;
        $these = $found;

        $keep = function () use (&$found, &$these, &$product, $home) {
            foreach ($these as $type => $lines) {
                $found[$type] += array_filter($lines, fn (array $shares) => count($shares) > 1 || ! isset($shares[$home[$product]]));
            }
        };

        foreach ($this->parts($business, $home->keys()->all()) as $p) {
            if ($p['product_id'] !== $product) {
                $keep();
                [$product, $these] = [$p['product_id'], ['sale' => [], 'sale_return' => []]];
            }

            $key = $p['type'] === StockMovementType::Sale->value
                ? ($p['line_id'] ?? $p['source_id'].'|'.$product)
                : $p['source_id'].'|'.$product.'|'.$p['line_id'];
            $these[$p['type']][$key][$p['company_id']] = ($these[$p['type']][$key][$p['company_id']] ?? 0) + $p['pieces'];
        }

        $keep();

        return $found;
    }

    /**
     * @param  list<object>  $movements  one product's, oldest first
     * @return list<array<string, mixed>>
     */
    private function walk(array $movements, CompanyProduct $product): array
    {
        $size = max(1, (int) $product->units_per_pack);
        $home = (int) $product->company_id;
        $undated = ExpiryWatch::batchKey(null, null);
        /** @var array<string, array{no: string, date: ?string, lots: list<array{0: int, 1: int}>}> $batches */
        $batches = [];
        // What each bill line took, so its return can give it back.
        $took = [];
        $parts = [];

        $open = function (string $key, string $no, ?string $date) use (&$batches, $undated) {
            if (! isset($batches[$key])) {
                $batches[$key] = ['no' => $no, 'date' => $date, 'lots' => []];
                // The same order ExpiryWatch keeps: earliest expiry first,
                // undated stock last.
                uksort($batches, fn ($a, $b) => [(string) $a === $undated, $batches[$a]['date'] ?? '9999-12-31']
                    <=> [(string) $b === $undated, $batches[$b]['date'] ?? '9999-12-31']);
            }
        };

        // Out of one batch, the delivery that came first first.
        $from = function (string $key, int &$pieces) use (&$batches) {
            $out = [];

            foreach ($batches[$key]['lots'] ?? [] as $i => [$company, $left]) {
                $n = min($pieces, $left);

                if ($n > 0) {
                    $batches[$key]['lots'][$i][1] -= $n;
                    $pieces -= $n;
                    $out[] = [$key, $i, $company, $n];
                }
            }

            return $out;
        };

        foreach ($movements as $m) {
            $pieces = (int) $m->packs * $size + (int) $m->loose;
            $no = mb_strtolower(trim((string) $m->batch_no));
            $date = $m->expires_on === null ? null : substr((string) $m->expires_on, 0, 10);
            $key = ExpiryWatch::batchKey($m->batch_no, $date);
            $isSale = $m->type === StockMovementType::Sale->value;
            $isReturn = $m->type === StockMovementType::SaleReturn->value;
            $out = [];

            if ($pieces < 0) {
                $left = -$pieces;

                if ($key !== $undated) {
                    $out = $from($key, $left);

                    // Its delivery was given another expiry since.
                    foreach (array_keys($batches) as $other) {
                        if ($left > 0 && $no !== '' && $batches[$other]['no'] === $no) {
                            array_push($out, ...$from((string) $other, $left));
                        }
                    }
                }

                foreach (array_reverse(array_keys($batches)) as $other) {
                    if ($left > 0) {
                        array_push($out, ...$from((string) $other, $left));
                    }
                }

                if ($left > 0) {
                    $out[] = [null, null, $home, $left];
                }

                if ($isSale) {
                    $line = $m->pos_bill_line_id ?? 'b'.$m->source_id;
                    $took[$line] = [...($took[$line] ?? []), ...$out];
                }
            } elseif ($pieces > 0 && $isReturn) {
                $line = $m->pos_bill_line_id;
                $left = $pieces;

                // This batch's goods first, then whatever else the line took.
                foreach ([true, false] as $same) {
                    foreach (array_reverse(array_keys($took[$line] ?? [])) as $i) {
                        [$of, $lot, $company, $n] = $took[$line][$i];
                        $back = min($left, $n);

                        if ($back < 1 || ($of === $key) !== $same) {
                            continue;
                        }

                        $took[$line][$i][3] -= $back;
                        $left -= $back;
                        $out[] = [$of, $lot, $company, $back];

                        if ($of !== null) {
                            $batches[$of]['lots'][$lot][1] += $back;
                        }
                    }
                }

                if ($left > 0) {
                    $open($key, $no, $date);
                    $lot = array_key_last($batches[$key]['lots']);
                    $lot === null ? $batches[$key]['lots'][] = [$home, $left] : $batches[$key]['lots'][$lot][1] += $left;
                    $out[] = [$key, $lot, $batches[$key]['lots'][$lot ?? 0][0], $left];
                }
            } elseif ($pieces > 0) {
                $open($key, $no, $date);
                $lot = array_key_last($batches[$key]['lots']);

                // More found in a count is the same goods, not a delivery.
                if ($m->type === StockMovementType::Adjustment->value && $lot !== null) {
                    $batches[$key]['lots'][$lot][1] += $pieces;
                } else {
                    $batches[$key]['lots'][] = [(int) ($m->company_id ?? $home), $pieces];
                }
            }

            if ($isSale || $isReturn) {
                foreach ($out as [, , $company, $n]) {
                    $parts[] = [
                        'type' => $m->type,
                        'date' => substr((string) $m->business_date, 0, 10),
                        'product_id' => (int) $product->id,
                        'line_id' => $m->pos_bill_line_id === null ? null : (int) $m->pos_bill_line_id,
                        'source_id' => $m->source_id === null ? null : (int) $m->source_id,
                        'unit_cost' => $m->unit_cost,
                        'size' => $size,
                        'company_id' => $company,
                        'pieces' => $n,
                    ];
                }
            }
        }

        return $parts;
    }
}
