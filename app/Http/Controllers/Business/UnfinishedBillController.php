<?php

namespace App\Http\Controllers\Business;

use App\Domain\Pos\UnfinishedBills;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\KeepUnfinishedBillRequest;
use App\Models\Business;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Keeps the bill on the till as it is rung up, so closing the window loses nothing. */
class UnfinishedBillController extends Controller
{
    public function keep(KeepUnfinishedBillRequest $request, Business $business, UnfinishedBills $bills): JsonResponse
    {
        $bills->keep($business, $request->user(), $request->screen());

        return response()->json(['kept' => true]);
    }

    /** Always the signed-in person's own: no id is taken, so no other can be named. */
    public function clear(Request $request, Business $business, UnfinishedBills $bills): JsonResponse
    {
        $this->authorize('sellAtPos', $business);

        $bills->remove($business, $request->user());

        return response()->json(['cleared' => true]);
    }
}
