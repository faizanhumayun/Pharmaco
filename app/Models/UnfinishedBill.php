<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/**
 * What is on one person's till and not saved yet.
 *
 * A working copy, not a record: it counts nowhere, posts nothing, holds no
 * stock, and is deleted when the bill is saved or cleared.
 */
class UnfinishedBill extends Model
{
    use BelongsToBusiness;

    protected $fillable = ['business_id', 'user_id', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
