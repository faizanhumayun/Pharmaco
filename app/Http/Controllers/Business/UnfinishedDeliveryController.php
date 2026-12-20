<?php

namespace App\Http\Controllers\Business;

use App\Domain\Orders\UnfinishedDeliveries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\KeepUnfinishedDeliveryRequest;
use App\Models\Business;
use App\Models\UnfinishedDelivery;
use Illuminate\Http\JsonResponse;

/** Keeps what is being typed on Add stock, so closing the window loses nothing. */
class UnfinishedDeliveryController extends Controller
{
    public function keep(KeepUnfinishedDeliveryRequest $request, Business $business, UnfinishedDeliveries $deliveries): JsonResponse
    {
        $kept = $deliveries->keep($business, $request->user(), $request->integer('company_id'), $request->screen());

        return response()->json(['id' => $kept->id]);
    }

    public function discard(Business $business, UnfinishedDelivery $unfinishedDelivery, UnfinishedDeliveries $deliveries): JsonResponse
    {
        $this->authorize('discard', $unfinishedDelivery);

        $deliveries->discard($unfinishedDelivery, request()->user());

        return response()->json(['discarded' => true]);
    }
}
