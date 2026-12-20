<?php

namespace App\Http\Controllers\Business;

use App\Domain\Ledger\BalanceService;
use App\Domain\Opening\Actions\MoveDeliveriesToInvestment;
use App\Domain\Opening\OpeningStock;
use App\Enums\AccountCode;
use App\Exceptions\LedgerException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\MoveDeliveriesRequest;
use App\Models\Business;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/** Deliveries entered as purchases that were the business's opening stock. */
class OpeningStockController extends Controller
{
    public function show(Business $business, OpeningStock $opening, BalanceService $balances): View
    {
        $this->authorize('recordOwnerEquity', $business);

        return view('business.opening-stock', [
            'business' => $business,
            'rows' => $opening->candidates($business),
            'firstSale' => $opening->firstSaleAt($business),
            'now' => [
                'cash' => $balances->asAt($business, AccountCode::Cash),
                'owed' => $balances->asAt($business, AccountCode::CompanyPayables),
                'investment' => $balances->asAt($business, AccountCode::OwnerCapital)
                    ->plus($balances->asAt($business, AccountCode::OpeningBalanceEquity)),
                'position' => $balances->position($business)->netPosition(),
            ],
        ]);
    }

    public function store(MoveDeliveriesRequest $request, Business $business, MoveDeliveriesToInvestment $action): RedirectResponse
    {
        try {
            $moved = $action->handle($business, $request->validated('move', []), $request->user());
        } catch (LedgerException $e) {
            return back()->withInput()->withErrors(['move' => $e->getMessage()]);
        }

        return redirect()->route('businesses.opening-stock', $business)
            ->with('status', $moved.($moved === 1 ? ' delivery is' : ' deliveries are').' now the owner\'s investment.');
    }
}
