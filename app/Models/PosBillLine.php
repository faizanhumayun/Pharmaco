<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Support\Concerns\BelongsToBusiness;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One item on a bill, priced as it was at the moment of sale. */
class PosBillLine extends Model
{
    use BelongsToBusiness;

    protected $fillable = [
        'business_id', 'pos_bill_id', 'company_product_id', 'name', 'batch_no',
        'quantity', 'loose_quantity', 'units_per_pack', 'short_by', 'unit_price', 'unit_cost', 'line_total',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'loose_quantity' => 'integer',
            'units_per_pack' => 'integer',
            'short_by' => 'integer',
            'unit_price' => MoneyCast::class,
            'unit_cost' => MoneyCast::class,
            'line_total' => MoneyCast::class,
        ];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(PosBill::class, 'pos_bill_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CompanyProduct::class, 'company_product_id');
    }

    public function cost(): Money
    {
        return $this->unit_cost->times($this->quantity)
            ->plus(self::piece($this->unit_cost, $this->units_per_pack)->times($this->loose_quantity));
    }

    /**
     * What one loose piece goes for when the pack goes for this much.
     *
     * Rounded to the paisa, half up — the same rule on the bill, on a return
     * and in the cost, so the three can never disagree by a rounding crumb.
     */
    public static function piece(Money $perPack, int $unitsPerPack): Money
    {
        if ($unitsPerPack <= 1) {
            return $perPack;
        }

        return Money::of(bcdiv(bcadd(bcdiv($perPack->toDecimal(), (string) $unitsPerPack, 6), '0.005', 6), '1', 2));
    }

    /** The price of one loose piece on this line. */
    public function piecePrice(): Money
    {
        return self::piece($this->unit_price, $this->units_per_pack);
    }

    /** Everything on the line counted in pieces. */
    public function pieces(): int
    {
        return $this->quantity * max(1, $this->units_per_pack) + $this->loose_quantity;
    }

    /** "2 + 3 loose" — how the quantity reads on paper. */
    public function quantityLabel(): string
    {
        if ($this->loose_quantity === 0) {
            return (string) $this->quantity;
        }

        return $this->quantity > 0
            ? "{$this->quantity} + {$this->loose_quantity} loose"
            : "{$this->loose_quantity} loose";
    }

    /**
     * The line as a customer reads it on the receipt: one row for whole packs
     * and one for tablets out of a pack, each with the quantity, the rate for
     * one of them and what that comes to — so quantity times rate is always
     * the amount beside it. Five tablets at the pack's rate of 300 would read
     * as a bill of 1,500 for anyone checking the arithmetic.
     *
     * The quantity is a bare number; `unit` says what it counts when that is
     * not whole packs ("tablet"), and is printed under the name.
     *
     * A line that came out of several batches is a set of rows for each, with
     * that batch's own quantity and amount. They still add up to the line.
     *
     * @param  list<array{pieces: int}>  $batches  from {@see \App\Domain\Stock\BillBatches::printed()}
     * @return list<array{first: bool, qty: string, unit: ?string, rate: Money, amount: Money, batch?: ?array}>
     */
    public function printedRows(array $batches = []): array
    {
        if (count($batches) > 1) {
            return $this->rowsByBatch($batches);
        }

        $packs = $this->unit_price->times($this->quantity);
        $rows = [];

        if ($this->quantity > 0 || $this->loose_quantity === 0) {
            $rows[] = ['first' => true, 'qty' => (string) $this->quantity, 'unit' => null, 'rate' => $this->unit_price, 'amount' => $this->loose_quantity === 0 ? $this->line_total : $packs];
        }

        if ($this->loose_quantity > 0) {
            $rows[] = [
                'first' => $rows === [],
                'qty' => (string) $this->loose_quantity,
                'unit' => $this->product?->pieceNoun() ?? 'piece',
                'rate' => $this->piecePrice(),
                // Whatever the packs did not account for, so the two rows
                // always add up to the line exactly.
                'amount' => $this->line_total->minus($this->quantity > 0 ? $packs : Money::zero()),
            ];
        }

        return $rows;
    }

    /** @param  list<array{pieces: int}>  $batches */
    private function rowsByBatch(array $batches): array
    {
        $size = max(1, (int) $this->units_per_pack);
        $rows = [];

        foreach ($batches as $batch) {
            $packs = intdiv($batch['pieces'], $size);
            $loose = $batch['pieces'] % $size;

            if ($packs > 0) {
                $rows[] = ['qty' => (string) $packs, 'unit' => null, 'rate' => $this->unit_price, 'amount' => $this->unit_price->times($packs), 'batch' => $batch];
            }

            if ($loose > 0) {
                $rows[] = ['qty' => (string) $loose, 'unit' => $this->product?->pieceNoun() ?? 'piece', 'rate' => $this->piecePrice(), 'amount' => $this->piecePrice()->times($loose), 'batch' => $batch];
            }
        }

        // A pack made up of two batches is charged as a pack; whatever paisas
        // its pieces leave over go on the last row.
        $last = array_key_last($rows);
        $rows[$last]['amount'] = $rows[$last]['amount']->plus($this->line_total->minus(Money::sum(array_column($rows, 'amount'))));

        return array_map(fn (array $row, int $i) => ['first' => $i === 0] + $row, $rows, array_keys($rows));
    }

    /** Sold beyond what the books held — the count needs looking at. */
    public function soldShort(): bool
    {
        return $this->short_by > 0;
    }
}
