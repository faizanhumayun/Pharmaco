<?php

namespace App\Domain\Pos\Actions;

use App\Models\PosBill;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who booked a bill, and the batch each of its lines went out of.
 *
 * Printed matter only: the total, the stock and the day's entry are not
 * touched, which is why this is not a correction and needs no reason. What
 * was changed is still written to the activity log.
 */
class SetBillPrintDetails
{
    /** @param array<int|string, string|null> $batches batch by bill line id */
    public function handle(PosBill $bill, ?string $booker, array $batches, User $by): PosBill
    {
        return DB::transaction(function () use ($bill, $booker, $batches, $by) {
            $changed = [];
            $booker = $booker !== null && trim($booker) !== '' ? trim($booker) : null;

            if ($bill->booker !== $booker) {
                $changed['booker'] = [$bill->booker, $booker];
                $bill->forceFill(['booker' => $booker])->save();
            }

            foreach ($bill->lines as $line) {
                if (! array_key_exists($line->id, $batches)) {
                    continue;
                }

                $batch = $batches[$line->id] !== null && trim($batches[$line->id]) !== '' ? trim($batches[$line->id]) : null;

                if ($line->batch_no !== $batch) {
                    $changed['batch: '.$line->name] = [$line->batch_no, $batch];
                    $line->forceFill(['batch_no' => $batch])->save();
                }
            }

            if ($changed !== []) {
                activity()
                    ->performedOn($bill)
                    ->causedBy($by)
                    ->withProperties(['bill' => $bill->reference(), 'changed' => $changed])
                    ->event('pos.print_details')
                    ->log('Invoice details changed on '.$bill->reference());
            }

            return $bill;
        });
    }
}
