<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\CompanyProduct;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives a generic name to products that have none, from the products that do.
 *
 * A brand's generic name is read from the catalogues on this installation
 * where someone has already typed it, matched on the brand name with spaces,
 * capitals and punctuation ignored. What was typed there is not trusted as it
 * stands: shop staff have used the field for a category ("COUGH", "CREAM"), a
 * letter ("S") or a short form ("CIPRO"), and misspell ("AZITROMYCIN"). So a
 * name is copied only when every word of it is in resources/data/generic-names.txt
 * and at least one of them is a medicine, not only a salt or a vitamin letter.
 *
 * Only a brand known by exactly one such name is filled; a brand found with
 * two different ones is left for a person, because a wrong salt on a bill is
 * worse than none. A generic name already set is never changed.
 *
 * Printed matter only: no price, stock figure or ledger entry is touched.
 */
class FillGenericNames extends Command
{
    protected $signature = 'products:fill-generic
        {business? : The business slug; every business when left out}
        {--dry-run : Count what would be filled, change nothing}';

    protected $description = 'Fill in missing generic names from products that already have one';

    public function handle(): int
    {
        $key = fn (?string $brand) => preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $brand));

        [$medicines, $words] = $this->vocabulary();

        // What every catalogue here already says, brand by brand, keeping only
        // what reads as a real generic name.
        $known = [];
        CompanyProduct::query()->withoutGlobalScopes()
            ->whereNotNull('generic_name')->where('generic_name', '!=', '')
            ->select(['brand_name', 'generic_name'])
            ->orderBy('id')
            ->each(function (CompanyProduct $p) use (&$known, $key, $medicines, $words) {
                $generic = $this->tidy($p->generic_name);

                if ($this->looksGeneric($generic, $medicines, $words)) {
                    $known[$key($p->brand_name)][mb_strtoupper($generic)] ??= mb_strtoupper($generic);
                }
            });

        $businesses = Business::query()
            ->when($this->argument('business'), fn ($q, $slug) => $q->where('slug', $slug))
            ->whereNull('mirror_id')
            ->get();

        if ($businesses->isEmpty()) {
            $this->error('No such business.');

            return self::FAILURE;
        }

        foreach ($businesses as $business) {
            $filled = $unsure = $unknown = 0;
            $changes = [];

            CompanyProduct::forBusiness($business)
                ->where(fn ($q) => $q->whereNull('generic_name')->orWhere('generic_name', ''))
                ->select(['id', 'brand_name'])
                ->orderBy('id')
                ->each(function (CompanyProduct $p) use ($known, $key, &$filled, &$unsure, &$unknown, &$changes) {
                    $answers = $known[$key($p->brand_name)] ?? [];

                    if (count($answers) === 1) {
                        $changes[$p->id] = reset($answers);
                        $filled++;
                    } elseif (count($answers) > 1) {
                        $unsure++;
                    } else {
                        $unknown++;
                    }
                });

            if (! $this->option('dry-run') && $changes !== []) {
                DB::transaction(function () use ($business, $changes) {
                    foreach ($changes as $id => $generic) {
                        CompanyProduct::forBusiness($business)->whereKey($id)
                            ->where(fn ($q) => $q->whereNull('generic_name')->orWhere('generic_name', ''))
                            ->update(['generic_name' => $generic]);
                    }

                    activity()
                        ->performedOn($business)
                        ->withProperties(['filled' => count($changes)])
                        ->event('products.generic_filled')
                        ->log('Generic names filled in on '.count($changes).' products');
                });
            }

            $this->line(sprintf(
                '%s: %d %s, %d left (brand has two different generic names), %d with no generic name known.',
                $business->name, $filled, $this->option('dry-run') ? 'would be filled' : 'filled', $unsure, $unknown,
            ));
        }

        return self::SUCCESS;
    }

    /**
     * The reference list: medicines, then (after the "# Salts" line) the salt,
     * vitamin and mineral words that may go with them.
     *
     * @return array{0: array<string, true>, 1: array<string, true>}
     */
    private function vocabulary(): array
    {
        $medicines = $words = [];
        $helpers = false;

        foreach (file(resource_path('data/generic-names.txt'), FILE_IGNORE_NEW_LINES) as $line) {
            $line = mb_strtolower(trim($line));

            if (str_starts_with($line, '# salts')) {
                $helpers = true;
            }

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $words[$line] = true;

            if (! $helpers) {
                $medicines[$line] = true;
            }
        }

        return [$medicines, $words];
    }

    /**
     * The generic name as it should print: no strength ("ESOMEPRAZOLE 20MG" is
     * esomeprazole; the strength belongs to the product), no pharmacopoeia
     * mark (BP, USP), HCl where HCI was typed, single spaces, capitals.
     */
    private function tidy(string $generic): string
    {
        $generic = mb_strtoupper($generic);
        $generic = preg_replace('/\b\d+(\.\d+)?\s*(MG|G|ML|MCG|IU|%)\b/u', ' ', $generic) ?? $generic;
        $generic = preg_replace('/\b(BP|USP)\b/u', ' ', $generic) ?? $generic;
        $generic = preg_replace('/\bHCI\b/u', 'HCL', $generic) ?? $generic;
        $generic = preg_replace('/\s*([+\/,])\s*/u', ' $1 ', $generic) ?? $generic;

        return trim(preg_replace('/\s+/u', ' ', $generic) ?? $generic, ' +/,');
    }

    /** Every word known, at least one a medicine, and a lone letter only after "vitamin". */
    private function looksGeneric(string $generic, array $medicines, array $words): bool
    {
        $parts = preg_split('/[^a-z0-9]+/', mb_strtolower($generic), -1, PREG_SPLIT_NO_EMPTY);

        if ($parts === [] || array_diff($parts, ['and']) === []) {
            return false;
        }

        $vitamin = (bool) array_intersect($parts, ['vitamin', 'vitamins', 'multivitamin', 'multivitamins']);
        $medicine = $vitamin;

        foreach ($parts as $part) {
            if ($part === 'and') {
                continue;
            }

            if (! isset($words[$part]) || (mb_strlen($part) <= 2 && ! $vitamin && ! preg_match('/^(d3|b\d+|co)$/', $part))) {
                return false;
            }

            $medicine = $medicine || isset($medicines[$part]);
        }

        return $medicine;
    }
}
