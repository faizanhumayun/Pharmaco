<?php

namespace App\Domain\Stock;

use App\Enums\StockMovementType;
use App\Models\Business;
use App\Models\Company;
use App\Models\CompanyProduct;
use App\Models\Order;
use App\Models\PosBillLine;
use App\Models\StockMovement;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Whose goods the stock in hand is.
 *
 * A product sits in one company's catalogue, but the goods can come from
 * anyone, so stock is the company's that delivered it: two companies that sent
 * the same product each have their own batches of it. Stock no delivery stands
 * behind (brought in from an old POS, or found in a count) is the catalogue
 * company's.
 *
 * Read from the deliveries every time and never stored, so a corrected
 * delivery is right here at once. The company audit does not ask this: a
 * product has one place on the rack whoever sent it, and is counted there.
 */
class CompanyStock
{
    public function __construct(
        private readonly StockLedger $stock,
        private readonly ExpiryWatch $expiry,
    ) {}

    /**
     * What is held from each company, by company id and then product id.
     *
     * A product's shares always add up to its stock, and each is worth what
     * that company charged for it. Negative stock is the catalogue company's,
     * and worth nothing.
     *
     * @return Collection<int, Collection<int, array{product: CompanyProduct, pieces: int, packs: int, loose: int, value: Money, batches: list<array<string, mixed>>}>>
     */
    public function byCompany(Business $business): Collection
    {
        $pieces = $this->stock->piecesByProduct($business)->filter(fn (int $n) => $n !== 0);
        $batches = $this->expiry->batchesInStock($business);
        $found = [];

        $products = CompanyProduct::forBusiness($business)->whereIn('id', $pieces->keys())->with('company')->get();

        foreach ($products as $product) {
            $size = max(1, (int) $product->units_per_pack);
            $shares = collect($batches->get($product->id, []))
                ->flatMap(fn (array $batch) => $this->shares($product, $batch))
                ->groupBy('company_id');

            if ($shares->isEmpty()) {
                $shares = collect([$product->company_id => collect()]);
            }

            foreach ($shares as $companyId => $held) {
                $n = $held->isEmpty() ? $pieces[$product->id] : (int) $held->sum('pieces');
                $found[$companyId][$product->id] = [
                    'product' => $product,
                    'pieces' => $n,
                    'packs' => intdiv($n, $size),
                    'loose' => $n % $size,
                    'value' => Money::sum($held->pluck('value')->filter()),
                    'batches' => $held->values()->all(),
                ];
            }
        }

        return collect($found)->map(fn (array $rows) => collect($rows));
    }

    /**
     * One batch as each company's part of it, at the rate that company
     * charged. Nearly always one part: more only where two companies sent the
     * same batch number and expiry, or one did at two rates.
     *
     * @param  array<string, mixed>  $batch  from {@see ExpiryWatch::batchesInStock()}
     * @return list<array<string, mixed>> the batch, with company_id, rate and value, and that part's pieces, packs and loose
     */
    public function shares(CompanyProduct $product, array $batch): array
    {
        $size = max(1, (int) $product->units_per_pack);
        $lots = [];

        // Two deliveries of one company at one rate are one part.
        foreach ($batch['from'] as $from) {
            $key = $from['company_id'].'|'.$from['rate']?->toDecimal();
            $lots[$key] = ['pieces' => ($lots[$key]['pieces'] ?? 0) + $from['pieces']] + $from;
        }

        return array_map(function (array $from) use ($product, $batch, $size) {
            $rate = $from['rate']?->isPositive() ? $from['rate'] : ($product->purchase_rate ?? $product->trade_price);
            [$packs, $loose] = [intdiv($from['pieces'], $size), $from['pieces'] % $size];

            return [
                'company_id' => $from['company_id'] ?? $product->company_id,
                'rate' => $rate,
                'value' => $rate?->times($packs)->plus(PosBillLine::piece($rate, $size)->times($loose)),
                'pieces' => $from['pieces'],
                'packs' => $packs,
                'loose' => $loose,
            ] + $batch;
        }, array_values($lots));
    }

    /**
     * What each product in stock is worth, at the rates it was bought at.
     *
     * @param  Collection<int, Collection<int, array<string, mixed>>>  $byCompany  from {@see self::byCompany()}
     * @return Collection<int, Money> by product id
     */
    public function valueByProduct(Collection $byCompany): Collection
    {
        $values = [];

        foreach ($byCompany as $rows) {
            foreach ($rows as $id => $row) {
                $values[$id] = ($values[$id] ?? Money::zero())->plus($row['value']);
            }
        }

        return collect($values);
    }

    /**
     * The suppliers of each product by name, for a list with one column for
     * them. A product nobody has delivered is left to its catalogue's company.
     *
     * @return Collection<int, string> by product id, only products delivered
     */
    public function supplierNames(Business $business): Collection
    {
        $names = Company::forBusiness($business)->pluck('name', 'id');

        return $this->deliverers($business)
            ->map(fn (array $ids) => collect($ids)->map(fn ($id) => $names[$id] ?? null)->filter()->join(', '))
            ->filter();
    }

    /**
     * Every company that has delivered each product, by product id.
     *
     * @return Collection<int, list<int>>
     */
    public function deliverers(Business $business): Collection
    {
        $orders = Order::forBusiness($business)->pluck('company_id', 'id');

        return StockMovement::forBusiness($business)
            ->where('type', StockMovementType::Delivery)
            ->where('source_type', (new Order)->getMorphClass())
            ->distinct()
            ->toBase()
            ->get(['company_product_id', 'source_id'])
            ->groupBy('company_product_id')
            ->map(fn (Collection $rows) => $rows->map(fn ($m) => $orders[$m->source_id] ?? null)
                ->filter()->unique()->map(fn ($id) => (int) $id)->values()->all());
    }
}
