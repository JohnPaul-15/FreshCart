<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Exceptions\OrderCannotBeCancelledException;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class CancelOrderAction
{
    /**
     * Cancel a pending order and return its reserved stock to inventory.
     *
     * @throws OrderCannotBeCancelledException
     */
    public function execute(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status !== OrderStatus::Pending) {
                throw new OrderCannotBeCancelledException(
                    "Order {$lockedOrder->order_number} cannot be cancelled because its status is {$lockedOrder->status->value}."
                );
            }

            $items = $lockedOrder->items()
                ->orderBy('product_id')
                ->get();

            $productIds = $items->pluck('product_id')->all();

            if (! empty($productIds)) {
                $products = Product::query()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($items as $item) {
                    $product = $products->get($item->product_id);
                    if ($product) {
                        $product->increment('stock', $item->quantity);
                    }
                }
            }

            $lockedOrder->update([
                'status' => OrderStatus::Cancelled,
            ]);

            return $lockedOrder->load('items.product');
        });
    }
}
