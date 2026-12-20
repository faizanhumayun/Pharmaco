<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one person has typed on Add stock for one company and not saved yet.
 *
 * A working copy, not a record: it counts nowhere, posts nothing, and is
 * deleted when the delivery is saved or discarded.
 */
class UnfinishedDelivery extends Model
{
    use BelongsToBusiness;

    protected $fillable = ['business_id', 'user_id', 'company_id', 'payload', 'items'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'items' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
