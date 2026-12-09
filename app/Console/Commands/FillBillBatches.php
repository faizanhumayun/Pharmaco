<?php

namespace App\Console\Commands;

use App\Domain\Stock\BatchPicker;
use App\Models\Business;
use App\Models\PosBill;
use App\Models\PosBillLine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts a batch number on bill lines saved before bills carried one.
 *
 * The same choice a new sale makes, judged on the bill's own day: of the
 * batches received by then, the one expiring soonest that had not yet
 * expired. Only lines with no batch are touched, so it can be run again, and
 * a batch someone corrected by hand is never overwritten. Printed matter only:
 * no total, stock figure or ledger entry changes.
 */
class FillBillBatches extends Command
{
    protected $signature = 'pos:fill-batches {business? : The business slug; every business when left out} {--dry-run : Count what would be filled, change nothing}';

    protected $description = 'Fill in the batch number on old bill lines that have none';

    public function handle(BatchPicker $picker): int
    {
        $businesses = Business::query()
            ->when($this->argument('business'), fn ($q, $slug) => $q->where('slug', $slug))
            ->whereNull('mirror_id')
            ->get();

        if ($businesses->isEmpty()) {
            $this->error('No such business.');

            return self::FAILURE;
        }

        foreach ($businesses as $business) {
            $filled = 0;
            $none = 0;

            PosBill::forBusiness($business)
                ->whereHas('lines', fn ($q) => $q->whereNull('batch_no')->whereNotNull('company_product_id'))
                ->with(['lines' => fn ($q) => $q->whereNull('batch_no')->whereNotNull('company_product_id')])
                ->orderBy('id')
                ->chunk(200, function ($bills) use ($business, $picker, &$filled, &$none) {
                    DB::transaction(function () use ($bills, $business, $picker, &$filled, &$none) {
                        foreach ($bills as $bill) {
                            $batches = $picker->for($business, $bill->lines->pluck('company_product_id')->all(), $bill->business_date->toDateString());

                            foreach ($bill->lines as $line) {
                                $batch = $batches[$line->company_product_id] ?? null;

                                if ($batch === null) {
                                    $none++;

                                    continue;
                                }

                                if (! $this->option('dry-run')) {
                                    PosBillLine::query()->whereKey($line->id)->whereNull('batch_no')->update(['batch_no' => $batch]);
                                }

                                $filled++;
                            }
                        }
                    });
                });

            $this->line(sprintf(
                '%s: %d %s %s, %d with no batch received to take it from.',
                $business->name,
                $filled,
                $filled === 1 ? 'line' : 'lines',
                $this->option('dry-run') ? 'would be filled' : 'filled',
                $none,
            ));
        }

        return self::SUCCESS;
    }
}
