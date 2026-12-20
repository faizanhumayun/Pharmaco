<?php

namespace App\Policies;

use App\Models\UnfinishedDelivery;
use App\Models\User;

/**
 * An unfinished delivery belongs to the person who started it. Nobody else
 * opens it or continues it. Whoever runs the team may discard one, for
 * somebody who has left with work unfinished.
 */
class UnfinishedDeliveryPolicy
{
    public function discard(User $user, UnfinishedDelivery $delivery): bool
    {
        return ($delivery->user_id === $user->id && $user->can('manageOrders', $delivery->business))
            || $user->can('manageMembers', $delivery->business);
    }
}
