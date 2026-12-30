<?php

namespace App\Domain\Stock\Audits\Actions;

use App\Domain\Stock\Actions\RecordStockCount;
use App\Domain\Stock\Actions\ResolveStockCount;
use App\Domain\Stock\Audits\NotFoundYet;
use App\Models\Business;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The owner gives up looking: stock found on no rack comes off the books.
 *
 * Written as what it is, a count of nothing, approved at once — so the stock,
 * the batches and the loss go through the same two actions as any other count,
 * and it can be read later on the product's own page. All of them or none.
 */
class WriteOffNotFound
{
    public function __construct(
        private readonly NotFoundYet $notFound,
        private readonly RecordStockCount $counts,
        private readonly ResolveStockCount $resolve,
    ) {}

    /**
     * @param  list<int>  $productIds
     * @return int how many products were written off
     */
    public function handle(Business $business, array $productIds, User $by, ?string $reason = null): int
    {
        $reason = trim((string) $reason) ?: 'Not found on any rack';

        return DB::transaction(function () use ($business, $productIds, $by, $reason) {
            // One write-off at a time, so the same goods cannot go twice.
            Business::query()->whereKey($business->id)->lockForUpdate()->first();

            $rows = $this->notFound->for($business);

            foreach (array_unique($productIds) as $id) {
                $row = $rows->get($id);

                if ($row === null) {
                    throw new RuntimeException('One of these products has been counted or sold since the page was opened. Nothing was removed. Check the list and try again.');
                }

                if ($row['delivered_since']) {
                    throw new RuntimeException("{$row['product']->label()} was delivered again after its rack was counted, so some of it is here. Count it from its own page instead. Nothing was removed.");
                }

                $count = $this->counts->handle($business, $row['product'], 0, $by, $reason, 0, []);
                $this->resolve->approve($count, $by, $reason);
            }

            return count(array_unique($productIds));
        });
    }
}
