<?php

namespace App\Domain\Orders;

use App\Models\Business;
use App\Models\UnfinishedDelivery;
use App\Models\User;

/**
 * Deliveries begun on Add stock and not saved yet: one per person and company.
 *
 * A person gets back only their own. Of the others' they are told that there
 * is one, so the same supplier bill is not entered twice.
 */
class UnfinishedDeliveries
{
    /** @param  array<string, mixed>  $screen */
    public function keep(Business $business, User $user, int $companyId, array $screen): UnfinishedDelivery
    {
        // One statement, so two requests at once cannot both try to insert.
        UnfinishedDelivery::query()->upsert([[
            'business_id' => $business->id,
            'user_id' => $user->id,
            'company_id' => $companyId,
            'payload' => json_encode($screen, JSON_UNESCAPED_UNICODE),
            'items' => count($screen['lines'] ?? []),
        ]], ['business_id', 'user_id', 'company_id'], ['payload', 'items']);

        return UnfinishedDelivery::forBusiness($business)
            ->where('user_id', $user->id)->where('company_id', $companyId)->firstOrFail();
    }

    /** The delivery has been saved, so there is nothing left to finish. */
    public function finished(Business $business, User $user, int $companyId): void
    {
        UnfinishedDelivery::forBusiness($business)
            ->where('user_id', $user->id)->where('company_id', $companyId)->delete();
    }

    public function discard(UnfinishedDelivery $delivery, User $by): void
    {
        // Somebody else's work thrown away is worth a line in the activity.
        if ($delivery->user_id !== $by->id) {
            activity()
                ->performedOn($delivery->company)
                ->causedBy($by)
                ->withProperties(['started_by' => $delivery->user->name, 'items' => $delivery->items])
                ->event('delivery.unfinished_discarded')
                ->log("Unfinished delivery from {$delivery->company->name} discarded ({$delivery->user->name}, {$delivery->items} items)");
        }

        $delivery->delete();
    }

    /**
     * This person's own, by company, with what was typed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function of(Business $business, User $user): array
    {
        return UnfinishedDelivery::forBusiness($business)
            ->where('user_id', $user->id)
            // A company switched off since cannot be delivered from.
            ->whereHas('company', fn ($q) => $q->where('is_active', true))
            ->get()
            ->mapWithKeys(fn (UnfinishedDelivery $d) => [$d->company_id => ['id' => $d->id] + $d->payload])
            ->all();
    }

    /**
     * Everybody else's: whose, from which company and how much, never what.
     *
     * @return list<array<string, mixed>>
     */
    public function ofOthers(Business $business, User $user): array
    {
        return UnfinishedDelivery::forBusiness($business)
            ->where('user_id', '!=', $user->id)
            ->where('items', '>', 0)
            ->with(['user:id,name', 'company:id,name'])
            ->latest('updated_at')
            ->get(['id', 'business_id', 'user_id', 'company_id', 'items', 'updated_at'])
            ->map(fn (UnfinishedDelivery $d) => [
                'id' => $d->id,
                'companyId' => (string) $d->company_id,
                'company' => $d->company?->name,
                'name' => $d->user?->name,
                'items' => $d->items,
                'at' => $d->updated_at->getTimestampMs(),
            ])
            ->values()
            ->all();
    }
}
