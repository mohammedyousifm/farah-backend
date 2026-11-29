<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer's payments: status polling after the web view closes, and paying again. */
class PaymentController extends Controller
{
    public function show(Request $request, string $reference): PaymentResource
    {
        $payment = Payment::where('reference', $reference)
            ->where('user_id', $request->user()->id)
            ->with('orders')
            ->firstOrFail();

        return new PaymentResource($payment);
    }

    /**
     * "Pay now" for a still-pending order. The checkout that is already open for the order is returned again
     * (same link); a new one is made only when the earlier one can no longer be used, and that one is closed
     * first. The slots stay held until the order expires; `order` carries expires_at for the countdown.
     */
    public function retry(Request $request, int $order, PaymentService $payments): JsonResponse
    {
        $model = $request->user()->orders()->findOrFail($order);
        $payment = $payments->checkout($request->user(), collect([$model]));

        return response()->json(['data' => [
            'payment' => new PaymentResource($payment),
            'order' => new OrderResource($model->fresh()->load(['bookings.activity', 'bookings.resource', 'venue.city', 'provider'])),
        ]], 201);
    }

    /** Pay a pending order from the Farah wallet. The balance must cover the whole order. */
    public function wallet(Request $request, int $order, WalletService $wallet, PaymentService $payments): JsonResponse
    {
        $model = $request->user()->orders()->findOrFail($order);
        $payment = $wallet->pay($request->user(), $model, $payments);

        return response()->json(['data' => [
            'payment' => new PaymentResource($payment),
            'wallet_balance' => $wallet->balance($request->user()),
        ]]);
    }
}
