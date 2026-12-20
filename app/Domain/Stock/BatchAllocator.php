<?php

namespace App\Domain\Stock;

/**
 * Which batches a quantity sold comes out of.
 *
 * Worked out, not asked: the batch that expires first goes first, and when it
 * runs out the next one gives the rest. The counter can name another batch for
 * any line — the carton in hand is the better evidence — and that one is then
 * emptied first, the rest following in the usual order.
 *
 * Expired batches go last, so they are only reached when nothing else is
 * left. They are not refused: the till warns instead.
 *
 * The till shows the same split before the bill is saved (batchParts() in
 * resources/views/business/pos/index.blade.php). Keep the two in step.
 */
class BatchAllocator
{
    /**
     * The order batches are sold in: soonest expiry first, then stock with no
     * date, then what has already expired.
     *
     * @param  list<array<string, mixed>>  $held  from {@see ExpiryWatch::batchesInStock()}
     * @param  string  $day  the day of the sale, Y-m-d
     * @return list<array<string, mixed>>
     */
    public function order(array $held, string $day): array
    {
        $rank = fn (array $batch) => match (true) {
            $batch['expires_on'] === null => '1',
            $batch['expires_on']->toDateString() < $day => '2'.$batch['expires_on']->toDateString(),
            default => '0'.$batch['expires_on']->toDateString(),
        };

        // Stable, so batches of one date keep the order they came in.
        usort($held, fn ($a, $b) => strcmp($rank($a), $rank($b)));

        return $held;
    }

    /**
     * @param  list<array<string, mixed>>  $held  what is in stock of this product, batch by batch
     * @param  string|null  $first  the batch the counter chose to sell from, by its key
     * @param  array<string, int>  $prefer  pieces by batch key to take first where they are still there:
     *                                      what a bill being corrected went out of before
     * @return list<array{key: ?string, batch_no: ?string, expires_on: ?string, packs: int, loose: int}>
     */
    public function split(
        string $name,
        array $held,
        int $size,
        int $packs,
        int $loose,
        string $day,
        ?string $first = null,
        array $prefer = [],
    ): array {
        $held = $this->order($held, $day);
        $size = max(1, $size);
        $left = array_column($held, 'pieces', 'key');
        $taken = [];

        $take = function (string $key, int $pieces) use (&$left, &$taken) {
            if ($pieces > 0) {
                $left[$key] -= $pieces;
                $taken[$key] = ($taken[$key] ?? 0) + $pieces;
            }
        };

        // The batch chosen at the counter: all it can give, down to the piece.
        if ($first !== null && isset($left[$first])) {
            $pieces = $packs * $size + $loose;
            $n = min($pieces, $left[$first]);
            $take($first, $n);
            [$packs, $loose] = [intdiv($pieces - $n, $size), ($pieces - $n) % $size];
            // Chosen now: what the bill took before no longer decides.
            $prefer = [];
        }

        // Whole packs from whole packs, so a pack is not made up of two
        // batches while one batch still has a full one.
        foreach ($prefer as $key => $most) {
            $n = min($packs, intdiv(min($most, $left[$key] ?? 0), $size));
            $take((string) $key, $n * $size);
            $packs -= $n;
            $n = min($loose, $most - $n * $size, $left[$key] ?? 0);
            $take((string) $key, $n);
            $loose -= max(0, $n);
        }

        foreach (array_keys($left) as $key) {
            $n = min($packs, intdiv(max(0, $left[$key]), $size));
            $take((string) $key, $n * $size);
            $packs -= $n;
        }

        // Then the pieces, and any pack only the leftovers can make up.
        $pieces = $packs * $size + $loose;

        foreach (array_keys($left) as $key) {
            $n = min($pieces, max(0, $left[$key]));
            $take((string) $key, $n);
            $pieces -= $n;
        }

        $parts = [];

        foreach ($held as $batch) {
            if (($n = $taken[$batch['key']] ?? 0) > 0) {
                $parts[] = [
                    'key' => $batch['key'],
                    'batch_no' => $batch['batch_no'],
                    'expires_on' => $batch['expires_on']?->toDateString(),
                    'packs' => intdiv($n, $size),
                    'loose' => $n % $size,
                ];
            }
        }

        // More than is held. Written down all the same: the check that stock
        // never goes below zero runs next, and refuses the sale as a whole.
        if ($pieces > 0) {
            $parts[] = ['key' => null, 'batch_no' => null, 'expires_on' => null, 'packs' => intdiv($pieces, $size), 'loose' => $pieces % $size];
        }

        return $parts;
    }
}
