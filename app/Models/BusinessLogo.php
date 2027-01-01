<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** The logo on a business's bills. Written only by SetBusinessLogo. */
class BusinessLogo extends Model
{
    use BelongsToBusiness;

    protected $fillable = ['business_id', 'image'];
}
