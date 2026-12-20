<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enums\StockMovementType;
use App\Support\Concerns\BelongsToBusiness;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One movement of packs, in or out.
 *
 * The quantity held is the sum of these. Nothing stores a running count, for
 * the same reason nothing stores a running balance: a figure kept in step by
 * maintenance is a figure that can fall out of step.
 */
class StockMovement extends Model
{
    use BelongsToBusiness;
    use \App\Support\Concerns\RecordsDevice;

    protected $fillable = [
        'business_id', 'company_product_id', 'business_date', 'type',
        'packs', 'unit_cost', 'source_type', 'source_id', 'note', 'created_by',
        'expires_on', 'loose', 'batch_no', 'mrp', 'trade_price', 'own_cost', 'pos_bill_line_id',
    ];

    protected function casts(): array
    {
        return [
            'expires_on' => 'date',
            'business_date' => 'date',
            'type' => StockMovementType::class,
            'packs' => 'integer',
            'loose' => 'integer',
            'unit_cost' => MoneyCast::class,
            // Only where the batch differs from its product; see BatchPrices.
            'mrp' => MoneyCast::class,
            'trade_price' => MoneyCast::class,
            'own_cost' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CompanyProduct::class, 'company_product_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeUpTo(Builder $query, ?string $date): Builder
    {
        return $date === null ? $query : $query->where('business_date', '<=', $date);
    }

    public function isIncoming(): bool
    {
        return $this->packs > 0 || ($this->packs === 0 && $this->loose > 0);
    }

    /** What this movement was worth, when a cost is known for it. */
    public function value(): ?Money
    {
        return $this->unit_cost?->times(abs($this->packs));
    }
}
