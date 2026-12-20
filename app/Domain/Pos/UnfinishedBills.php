<?php

namespace App\Domain\Pos;

use App\Models\Business;
use App\Models\UnfinishedBill;
use App\Models\User;

/** The bill on a person's till, kept until it is saved or cleared. Theirs alone. */
class UnfinishedBills
{
    /** @param  array<string, mixed>  $screen */
    public function keep(Business $business, User $user, array $screen): void
    {
        // One statement, so two requests at once cannot both try to insert.
        UnfinishedBill::query()->upsert([[
            'business_id' => $business->id,
            'user_id' => $user->id,
            'payload' => json_encode($screen, JSON_UNESCAPED_UNICODE),
        ]], ['business_id', 'user_id'], ['payload']);
    }

    /** Saved or cleared: there is nothing left to finish. */
    public function remove(Business $business, User $user): void
    {
        UnfinishedBill::forBusiness($business)->where('user_id', $user->id)->delete();
    }

    /** @return array<string, mixed>|null */
    public function of(Business $business, User $user): ?array
    {
        return UnfinishedBill::forBusiness($business)->where('user_id', $user->id)->first()?->payload;
    }
}
