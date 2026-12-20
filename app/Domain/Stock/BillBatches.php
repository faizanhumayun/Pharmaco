<?php

namespace App\Domain\Stock;

use App\Enums\StockMovementType;
use App\Models\PosBill;
use App\Models\PosBillLine;
use App\Models\PosReturn;
use App\Models\StockMovement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The batches a saved bill went out of, read from its stock movements.
 *
 * Nothing about the split is kept on the bill: the movement is the record of
 * which batch lost what. A bill saved before sales were taken from a batch
 * has movements with none, and falls back on the single batch number written
 * on its line.
 */
class BillBatches
{
    public function __construct(private readonly BatchPicker $picker) {}

    /**
     * What each line of the bill took from each batch, in pieces.
     *
     * @return Collection<int, list<array{key: string, batch_no: ?string, expires_on: ?Carbon, pieces: int}>> by bill line id
     */
    public function soldOn(PosBill $bill): Collection
    {
        return $this->parts($bill, StockMovementType::Sale, $bill->getMorphClass(), [$bill->id], -1);
    }

    /**
     * Pieces by batch key by product, for a bill about to be corrected: what
     * it would take again if nothing about it changed. A line saved before
     * the till took batches goes by the batch written on it, so the number
     * on the customer's copy stays the number on the bill.
     *
     * @return array<int, array<string, int>>
     */
    public function takenBy(PosBill $bill): array
    {
        $sold = $this->soldOn($bill);
        $expiries = $this->picker->expiriesOn($bill);
        $none = ExpiryWatch::batchKey(null, null);
        $taken = [];

        foreach ($bill->lines as $line) {
            foreach ($sold->get($line->id, []) as $part) {
                $key = $part['key'] === $none && filled($line->batch_no)
                    ? ExpiryWatch::batchKey($line->batch_no, ($expiries[$line->id] ?? null)?->toDateString())
                    : $part['key'];
                $taken[$line->company_product_id][$key] = ($taken[$line->company_product_id][$key] ?? 0) + $part['pieces'];
            }
        }

        return $taken;
    }

    /**
     * What has come back against the bill, the same way.
     *
     * @return Collection<int, list<array{key: string, batch_no: ?string, expires_on: ?Carbon, pieces: int}>> by bill line id
     */
    public function returnedOn(PosBill $bill): Collection
    {
        $returns = PosReturn::forBusiness($bill->business_id)->where('pos_bill_id', $bill->id)->pluck('id')->all();

        return $returns === []
            ? collect()
            : $this->parts($bill, StockMovementType::SaleReturn, (new PosReturn)->getMorphClass(), $returns, 1);
    }

    /**
     * What can still come back into each batch, for one line.
     *
     * @return list<array{key: string, batch_no: ?string, expires_on: ?Carbon, pieces: int}>
     */
    public function stillOut(PosBill $bill, PosBillLine $line, ?Collection $sold = null, ?Collection $returned = null): array
    {
        $back = collect(($returned ?? $this->returnedOn($bill))->get($line->id, []))->pluck('pieces', 'key');

        return collect(($sold ?? $this->soldOn($bill))->get($line->id, []))
            ->map(fn (array $part) => array_merge($part, ['pieces' => $part['pieces'] - (int) ($back[$part['key']] ?? 0)]))
            ->filter(fn (array $part) => $part['pieces'] > 0)
            ->values()->all();
    }

    /**
     * The batches to print beside each line: number, expiry, and how much came
     * out of each.
     *
     * @return array<int, list<array{batch_no: ?string, expires_on: ?Carbon, pieces: int, quantity: string}>> by bill line id
     */
    public function printed(PosBill $bill): array
    {
        $sold = $this->soldOn($bill);
        $written = null;
        $rows = [];

        foreach ($bill->lines as $line) {
            $parts = $sold->get($line->id, []);

            // One with no batch at all: whatever is written on the line.
            if (count($parts) < 2 && ($parts[0]['key'] ?? ExpiryWatch::batchKey(null, null)) === ExpiryWatch::batchKey(null, null)) {
                $written ??= $this->picker->expiriesOn($bill);
                $parts = [['batch_no' => $line->batch_no, 'expires_on' => $written[$line->id] ?? null, 'pieces' => $line->pieces()]];
            }

            $size = max(1, (int) $line->units_per_pack);

            $rows[$line->id] = array_map(fn (array $part) => [
                'batch_no' => $part['batch_no'],
                'expires_on' => $part['expires_on'],
                'pieces' => $part['pieces'],
                'quantity' => $this->label($part['pieces'], $size),
            ], $parts);
        }

        return $rows;
    }

    /** "3", "2 + 5 loose" or "5 loose". */
    public function label(int $pieces, int $size): string
    {
        [$packs, $loose] = [intdiv($pieces, $size), $pieces % $size];

        return match (true) {
            $loose === 0 => (string) $packs,
            $packs === 0 => $loose.' loose',
            default => "{$packs} + {$loose} loose",
        };
    }

    /** @param  list<int>  $ids */
    private function parts(PosBill $bill, StockMovementType $type, string $source, array $ids, int $sign): Collection
    {
        $size = $bill->lines->pluck('units_per_pack', 'id');
        // A movement from before it named its line: its product was on the
        // bill once, so the product says which line it was.
        $lineOf = $bill->lines->pluck('id', 'company_product_id');

        return StockMovement::forBusiness($bill->business_id)
            ->where('type', $type)
            ->where('source_type', $source)
            ->whereIn('source_id', $ids)
            ->orderBy('id')
            ->get(['company_product_id', 'pos_bill_line_id', 'batch_no', 'expires_on', 'packs', 'loose'])
            ->groupBy(fn ($m) => $m->pos_bill_line_id ?? $lineOf[$m->company_product_id] ?? 0)
            ->map(fn (Collection $movements, $lineId) => $movements
                ->groupBy(fn ($m) => ExpiryWatch::batchKey($m->batch_no, $m->expires_on?->toDateString()))
                ->map(fn (Collection $same, string $key) => [
                    'key' => $key,
                    'batch_no' => $same->first()->batch_no,
                    'expires_on' => $same->first()->expires_on,
                    'pieces' => $sign * (int) $same->sum(fn ($m) => $m->packs * max(1, (int) ($size[$lineId] ?? 1)) + $m->loose),
                ])
                ->values()->all());
    }
}
