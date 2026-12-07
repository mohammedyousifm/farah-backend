<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Customer\RefundRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\RefundResource;
use App\Models\Order;
use App\Models\Review;
use App\Services\OrderService;
use App\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** The signed-in customer's orders. Every lookup is scoped to the user. */
class OrderController extends Controller
{
    private const RELATIONS = ['venue.city', 'provider', 'bookings.activity', 'bookings.resource'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = $request->user()->orders()
            ->with(self::RELATIONS)
            ->select('orders.*')
            ->selectSub(Review::selectRaw('COUNT(*) > 0')->whereColumn('reviews.order_id', 'orders.id'), 'reviews_exists')
            ->when(is_string($request->status) && $request->status !== '', fn ($q) => $q->whereIn('status', explode(',', $request->status)))
            ->when($request->scope === 'upcoming', fn ($q) => $q->whereHas('bookings', fn ($b) => $b->where('ends_at', '>=', now())))
            ->when($request->scope === 'past', fn ($q) => $q->whereDoesntHave('bookings', fn ($b) => $b->where('ends_at', '>=', now())))
            ->latest()
            ->paginate($this->perPage($request));

        return OrderResource::collection($orders);
    }

    public function show(Request $request, int $order): OrderResource
    {
        $model = $this->find($request, $order)->load([...self::RELATIONS, 'payment', 'refunds']);
        $model->setAttribute('reviews_exists', Review::where('order_id', $model->id)->exists());

        return new OrderResource($model);
    }

    /**
     * What a refund would give right now. For the whole order by default; for chosen bookings with
     * ?booking_id=5 (one) or ?booking_ids[]=5&booking_ids[]=6. `eligible` is true only when asking would
     * succeed (the policy gives more than zero and no request is under review); otherwise `reason` says why.
     */
    public function refundQuote(Request $request, int $order, RefundService $refunds): JsonResponse
    {
        $request->validate([
            'booking_id' => ['nullable', 'integer'],
            'booking_ids' => ['nullable', 'array', 'min:1'],
            'booking_ids.*' => ['integer', 'distinct'],
        ]);

        $model = $this->find($request, $order)->load('venue', 'bookings');
        $ids = collect($request->input('booking_ids', []))->when($request->filled('booking_id'), fn ($c) => $c->push($request->integer('booking_id')))->unique();
        $items = $ids->isEmpty() ? null : $ids->map(fn ($id) => ['booking_id' => (int) $id])->values()->all();

        return response()->json(['data' => $refunds->quote($model, $items)]);
    }

    public function refund(RefundRequest $request, int $order, RefundService $refunds): JsonResponse
    {
        $model = $this->find($request, $order)->load('venue', 'bookings');
        // Only the booking ids are taken from the request: nothing else the caller adds to an item is stored.
        $items = is_array($request->input('items'))
            ? array_map(fn ($item) => ['booking_id' => (int) $item['booking_id']], $request->input('items'))
            : null;
        $refund = $refunds->request($model, $request->user(), $items, $request->input('reason'));

        return response()->json(['message' => __('api.refunds.requested'), 'data' => new RefundResource($refund)], 201);
    }

    /**
     * The customer steps back from an order that is not paid yet: the held time is freed at once (instead of
     * staying held until the payment window ends). A paid order is never touched here: that is a refund request.
     */
    public function withdraw(Request $request, int $order, OrderService $orders): JsonResponse
    {
        $model = $this->find($request, $order);

        if (! $orders->expire($model, byCustomer: true)) {
            throw new BusinessException(__('api.orders.not_pending'), 'order_not_pending', 409);
        }

        return response()->json(['message' => __('api.orders.withdrawn')]);
    }

    private function find(Request $request, int $id): Order
    {
        return $request->user()->orders()->findOrFail($id);
    }
}
