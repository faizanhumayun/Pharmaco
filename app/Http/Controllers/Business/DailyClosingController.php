<?php

namespace App\Http\Controllers\Business;

use App\Domain\Closing\Actions\CloseDay;
use App\Domain\Closing\Actions\FinalizeDailyClosing;
use App\Domain\Closing\Actions\MarkHolidays;
use App\Domain\Closing\Actions\ReconcileCash;
use App\Domain\Closing\Actions\ReopenDailyClosing;
use App\Domain\Closing\ClosingGuard;
use App\Domain\Closing\DailyClosingCalculator;
use App\Exceptions\LedgerException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\CloseDayRequest;
use App\Models\Business;
use App\Models\DailyClosing;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class DailyClosingController extends Controller
{
    public function __construct(
        private readonly DailyClosingCalculator $calculator,
        private readonly ClosingGuard $guard,
    ) {}

    /** The closings are listed in the Daily Log now, beside each day's trading. */
    public function index(Request $request, Business $business): RedirectResponse
    {
        $this->authorize('viewAny', [DailyClosing::class, $business]);

        return redirect()->route('businesses.daily.index', [$business, ...$request->only('from', 'to')]);
    }

    /**
     * A day's closing is part of its Daily Log now: Business standing shows
     * where the business stands, and Close day there counts and closes.
     * Older links land on that section. With no day named, the one due.
     */
    public function show(Business $business, ?string $date = null): RedirectResponse
    {
        $this->authorize('viewAny', [DailyClosing::class, $business]);

        $date = $date
            ? Carbon::parse($date)
            : ($business->locked_through_date?->copy()->addDay() ?? $business->opening_date?->copy()->addDay() ?? $business->today());

        return redirect()->route('businesses.daily.day', [$business, $date->toDateString(), 'section' => 'standing']);
    }

    /**
     * Today's drawer, for someone at the counter who has no Daily Log to
     * count it from: the cash that should be in it, and nothing else.
     */
    public function count(Business $business): View
    {
        $this->authorize('reconcile', [DailyClosing::class, $business]);

        $day = $business->today();
        $closing = DailyClosing::forBusiness($business)->where('business_date', $day->toDateString())->first();
        $figures = $this->calculator->compute($business, $day);
        $carried = $this->calculator->carriedCash($business, $day);

        return view('business.closing.count', [
            'business' => $business,
            'day' => $day,
            'closing' => $closing,
            'figures' => $figures,
            'carried' => $carried,
            'drawerCash' => $figures['closing_cash']->minus($carried),
            'drawerCounted' => $closing?->counted_cash?->minus($carried),
            'closed' => $business->isDayClosed($day),
        ]);
    }

    public function reconcile(Request $request, Business $business, string $date, ReconcileCash $action): RedirectResponse
    {
        $this->authorize('reconcile', [DailyClosing::class, $business]);

        // Someone who cannot open past days counts today's drawer only.
        abort_unless(
            $request->user()->can('viewAny', [DailyClosing::class, $business])
                || $date === $business->today()->toDateString(),
            403,
        );

        $validated = $request->validate([
            // May be below zero: the owner treats a drawer that paid out more
            // than it held as negative — money owed back to the drawer.
            'counted_cash' => ['required', 'string', 'regex:/^-?[\d,]*\.?\d*$/'],
            'variance_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $action->handle(
                $business,
                Carbon::parse($date),
                Money::of(str_replace(',', '', $validated['counted_cash'])),
                $validated['variance_reason'] ?? null,
                $request->user(),
                // The form counts today's drawer only, not all the owner's cash.
                drawerOnly: true,
            );
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['variance_reason' => $e->getMessage()]);
        }

        // Back to the day, with the Close day window open again.
        return back()->with('status', 'Cash count saved.')->with('closeDay', 'count');
    }

    /** The count comes with it from the Close day window; without one, the count saved before stands. */
    public function finalize(CloseDayRequest $request, Business $business, string $date, CloseDay $closeDay, FinalizeDailyClosing $finalize): RedirectResponse
    {
        $this->authorize('finalize', [DailyClosing::class, $business]);

        try {
            $counted = $request->counted();

            $counted === null
                ? $finalize->handle($business, Carbon::parse($date), $request->user())
                : $closeDay->handle($business, Carbon::parse($date), $counted, $request->validated('variance_reason'), $request->user());
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return redirect()
            ->route('businesses.daily.day', [$business, $date, 'section' => 'standing'])
            ->with('status', "Day closed. No entry can now be posted on or before {$date}.");
    }

    /** The days the business was shut, from the day due up to the one chosen. */
    public function holiday(Request $request, Business $business, MarkHolidays $action): RedirectResponse
    {
        $this->authorize('finalize', [DailyClosing::class, $business]);

        $validated = $request->validate([
            'to' => ['required', 'date_format:Y-m-d'],
            'holiday_reason' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $days = $action->handle($business, Carbon::parse($validated['to']), $validated['holiday_reason'] ?? null, $request->user());
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['to' => $e->getMessage()]);
        }

        // On to the day that was waiting for these, in the same window.
        return back()->with('status', $days === 1 ? 'Marked as a holiday.' : "{$days} days marked as holidays.")->with('closeDay', 'next');
    }

    public function reopen(Request $request, Business $business, string $date, ReopenDailyClosing $action): RedirectResponse
    {
        $this->authorize('reopen', [DailyClosing::class, $business]);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'reason.required' => 'Enter the reason for reopening this day. It is kept on the permanent record.',
        ]);

        try {
            $action->handle($business, Carbon::parse($date), $validated['reason'], $request->user());
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return back()->with('status', 'Day reopened. The earlier closing is kept on record.');
    }
}
