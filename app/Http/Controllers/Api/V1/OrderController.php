<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\CancelOrderAction;
use App\Actions\PlaceOrderAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    /**
     * List orders with pagination and optional status / customer_email filters.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = Order::query()
            ->with('items.product')
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('customer_email'), fn ($query) => $query->where('customer_email', $request->string('customer_email')))
            ->latest('id')
            ->paginate(15);

        return OrderResource::collection($orders);
    }

    /**
     * Place a new order.
     */
    public function store(StoreOrderRequest $request, PlaceOrderAction $action): JsonResponse
    {
        $order = $action->execute($request->validated());

        return (new OrderResource($order))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Show a single order by order_number with its items and product names.
     */
    public function show(Order $order): OrderResource
    {
        $order->load('items.product');

        return new OrderResource($order);
    }

    /**
     * Cancel a pending order and return stock.
     */
    public function cancel(Order $order, CancelOrderAction $action): OrderResource
    {
        $cancelledOrder = $action->execute($order);

        return new OrderResource($cancelledOrder);
    }
}
