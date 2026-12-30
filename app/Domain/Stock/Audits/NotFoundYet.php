<?php

namespace App\Domain\Stock\Audits;

use App\Domain\Stock\StockLedger;
use App\Enums\StockMovementType;
use App\Models\Business;
use App\Models\CompanyAudit;
use App\Models\CompanyAuditItem;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Stock an audit of its company's rack did not find.
 *
 * The records say the shop holds it, its company's rack has been counted, and
 * nobody has seen it: it is on another company's rack, or it is missing. It
 * stays in stock, and can be sold, until it is counted somewhere or the owner
 * writes it off.
 *
 * Nothing is stored. A product is on this list when it was left uncounted on
 * the last finished audit of its own company, the records still hold stock of
 * it, and no count of it stands from that audit on. A count judged a mistake
 * (dismissed) does not take it off.
 */
class NotFoundYet
{
    public function __construct(
        private readonly StockLedger $stock,
        private readonly CompanyAuditReport $report,
    ) {}

    /**
     * Keyed by product, in the order of their names.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function for(Business $business): Collection
    {
        // The latest audit that left each one out: keyBy keeps the last.
        $items = CompanyAuditItem::forBusiness($business)
            ->whereNull('stock_count_id')
            ->whereHas('audit', fn ($q) => $q->done())
            ->with(['audit.company', 'product.company'])
            ->orderBy('company_audit_id')
            ->get()
            // Another company's product put on that sheet by mistake was never
            // looked for there.
            ->filter(fn (CompanyAuditItem $i) => $i->product->company_id === $i->audit->company_id)
            ->keyBy('company_product_id');

        if ($items->isEmpty()) {
            return collect();
        }

        $ids = $items->keys()->all();
        $pieces = $this->stock->piecesByProduct($business, null, $ids);

        $counted = StockCount::forBusiness($business)
            ->whereIn('company_product_id', $ids)
            ->where('status', '!=', StockCount::DISMISSED)
            ->groupBy('company_product_id')
            ->selectRaw('company_product_id, MAX(created_at) as last')
            ->toBase()->pluck('last', 'company_product_id');

        $delivered = StockMovement::forBusiness($business)
            ->whereIn('company_product_id', $ids)
            ->where('type', StockMovementType::Delivery)
            ->where('packs', '>', 0)
            ->groupBy('company_product_id')
            ->selectRaw('company_product_id, MAX(created_at) as last')
            ->toBase()->pluck('last', 'company_product_id');

        return $items
            ->filter(function (CompanyAuditItem $item, int $id) use ($pieces, $counted) {
                $since = $item->audit->created_at->toDateTimeString();

                return (int) ($pieces[$id] ?? 0) > 0 && ! (isset($counted[$id]) && $counted[$id] >= $since);
            })
            ->map(function (CompanyAuditItem $item, int $id) use ($pieces, $delivered) {
                $product = $item->product;
                $per = max(1, (int) $product->units_per_pack);
                $held = (int) $pieces[$id];

                return [
                    'product' => $product,
                    'audit' => $item->audit,
                    'pieces' => $held,
                    'held' => $product->stockLabel(intdiv($held, $per), $held % $per),
                    'value' => $this->report->value($product->purchase_rate ?? $product->trade_price ?? Money::zero(), $held, $per),
                    // Goods came in after the rack was counted, so some of
                    // what is held is known to be here: count it, do not
                    // write it all off.
                    'delivered_since' => isset($delivered[$id])
                        && $delivered[$id] >= $item->audit->created_at->toDateTimeString(),
                ];
            })
            ->sortBy(fn (array $r) => mb_strtolower($r['product']->label()));
    }

    /** What one audit left unfound and is still unfound. */
    public function ofAudit(CompanyAudit $audit): Collection
    {
        return $this->for($audit->business)->filter(fn (array $r) => $r['audit']->id === $audit->id);
    }
}
