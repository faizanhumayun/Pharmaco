<?php

namespace App\Domain\Companies;

use App\Domain\Stock\SoldFrom;
use App\Models\Business;
use App\Models\Company;
use App\Models\CompanyProduct;
use App\Models\PosBill;
use App\Models\PosBillLine;
use App\Models\PosReturnLine;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * What one company's goods have sold for at the counter.
 *
 * Its goods are the ones it delivered ({@see SoldFrom}): a product two
 * companies send is each one's only as far as its own batches were sold. Read
 * from the bill lines, the same way the Sales by product report reads them, so
 * every company together comes to what that report says. A discount given on
 * the whole bill belongs to no one product, so it is not shared out here.
 */
class CompanySales
{
    public function __construct(private readonly SoldFrom $sold) {}

    /** @return array{sales: Money, returned: Money, net: Money, bills: int, packs: int, last: ?string} */
    public function for(Business $business, Company $company): array
    {
        $products = CompanyProduct::forBusiness($business)->suppliedBy($company, orFiled: true)->get(['id', 'company_id', 'units_per_pack'])->keyBy('id');
        $ids = $products->keys()->all();
        $split = $this->sold->lines($business, $products);

        $sales = $returned = Money::zero();
        $pieces = $bills = [];

        // Plain rows, one at a time: years of bills are too many to hold.
        $add = function (object $row, ?array $shares, int $sign) use (&$pieces, $products, $company): ?Money {
            $product = $products[$row->company_product_id];
            $all = (int) $row->quantity * max(1, (int) $row->units_per_pack) + (int) $row->loose_quantity;
            $shares ??= [(int) $product->company_id => $all];

            if (! isset($shares[$company->id])) {
                return null;
            }

            $pieces[$product->id] = ($pieces[$product->id] ?? 0) + $sign * $shares[$company->id];

            return self::share(Money::of($row->line_total), $shares, $company->id);
        };

        $columns = ['company_product_id', 'quantity', 'loose_quantity', 'units_per_pack', 'line_total'];

        foreach (PosBillLine::forBusiness($business)->whereIn('company_product_id', $ids)->toBase()->select([...$columns, 'id', 'pos_bill_id'])->cursor() as $l) {
            $part = $add($l, $split['sale'][$l->id] ?? $split['sale'][$l->pos_bill_id.'|'.$l->company_product_id] ?? null, 1);

            if ($part !== null) {
                $sales = $sales->plus($part);
                $bills[$l->pos_bill_id] = true;
            }
        }

        foreach (PosReturnLine::forBusiness($business)->whereIn('company_product_id', $ids)->toBase()->select([...$columns, 'pos_return_id', 'pos_bill_line_id'])->cursor() as $r) {
            $part = $add($r, $split['sale_return'][$r->pos_return_id.'|'.$r->company_product_id.'|'.$r->pos_bill_line_id]
                ?? $split['sale_return'][$r->pos_return_id.'|'.$r->company_product_id.'|'] ?? null, -1);
            $returned = $returned->plus($part ?? Money::zero());
        }

        // Asked for in parts: a database takes only so many ids at once.
        $last = collect(array_keys($bills))->chunk(5000)
            ->map(fn ($some) => PosBill::forBusiness($business)->whereIn('id', $some)->max('business_date'))->max();

        return [
            'sales' => $sales,
            'returned' => $returned,
            'net' => $sales->minus($returned),
            'bills' => count($bills),
            'packs' => (int) collect($pieces)->map(fn (int $n, int $id) => intdiv($n, max(1, (int) $products[$id]->units_per_pack)))->sum(),
            'last' => $last === null ? null : Carbon::parse($last)->format('j M Y'),
        ];
    }

    /**
     * One company's part of a line's money, by pieces. The last company takes
     * what rounding leaves, so the parts always come to the line.
     *
     * @param  array<int, int>  $shares  pieces by company id
     */
    public static function share(Money $total, array $shares, int $companyId): Money
    {
        if (! isset($shares[$companyId])) {
            return Money::zero();
        }

        ksort($shares);
        $all = array_sum($shares);
        $left = $total;

        foreach ($shares as $id => $n) {
            $part = $id === array_key_last($shares)
                ? $left
                : Money::of(bcadd(bcdiv(bcmul($total->toDecimal(), (string) $n, 2), (string) $all, 6), '0.005', 2));

            if ($id === $companyId) {
                return $part;
            }

            $left = $left->minus($part);
        }

        return Money::zero();
    }
}
