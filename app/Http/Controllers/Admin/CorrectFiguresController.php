<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Ledger\BalanceService;
use App\Domain\Opening\Actions\CorrectNetPosition;
use App\Domain\Opening\Actions\StartFresh;
use App\Enums\AccountCode;
use App\Exceptions\LedgerException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CorrectFiguresRequest;
use App\Http\Requests\Admin\StartFreshRequest;
use App\Models\Business;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/** The figures behind a business's net position, put right by the App Owner. */
class CorrectFiguresController extends Controller
{
    public function show(Business $business, CorrectNetPosition $action, BalanceService $balances): View
    {
        $this->authorize('correctFigures', $business);

        $position = $balances->position($business);

        return view('admin.businesses.correct-figures', [
            'business' => $business,
            'figures' => $action->figures($business),
            'stock' => $position->balance(AccountCode::Stock->value),
            'investment' => $position->balance(AccountCode::OwnerCapital->value)
                ->plus($position->balance(AccountCode::OpeningBalanceEquity->value)),
            'net' => $position->netPosition(),
        ]);
    }

    public function startFresh(StartFreshRequest $request, Business $business, StartFresh $action): RedirectResponse
    {
        try {
            $investment = $action->handle($business, $request->validated('fresh_reason'), $request->user());
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(['fresh_reason' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.businesses.correct-figures', $business)
            ->with('status', "Started fresh. The owner's investment is now Rs. {$investment->format()}.");
    }

    public function store(CorrectFiguresRequest $request, Business $business, CorrectNetPosition $action): RedirectResponse
    {
        try {
            $done = $action->handle(
                $business,
                $request->validated('figures'),
                $request->validated('seen'),
                $request->validated('reason'),
                $request->user(),
            );
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(['figures' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.businesses.correct-figures', $business)
            ->with('status', $done.($done === 1 ? ' figure' : ' figures').' corrected. Stock did not change.');
    }
}
