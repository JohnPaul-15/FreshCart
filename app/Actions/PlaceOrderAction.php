<?php

namespace App\Actions;

use App\Enums\OrderStatus;
use App\Exceptions\InsufficientStockException;
use App\Jobs\ProcessOrder;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlaceOrderAction
{
    /**
     * Place a new order inside a database transaction and dispatch background processing.
     *
     * @param  array{customer_name: string, customer_email: string, items: array<int, array{product_id: int, quantity: int}>}  $data
     *
     * @throws InsufficientStockException
     */
    public function execute(array $data): Order
    {
        // Merge duplicate product_ids by summing their quantities.
        $mergedItems = [];
        foreach ($data['items'] as $item) {
            $productId = (int) $item['product_id'];
            $mergedItems[$productId] = ($mergedItems[$productId] ?? 0) + (int) $item['quantity'];
        }

        // Sort product IDs ascending so concurrent transactions always lock rows in the same order.
        ksort($mergedItems);

        $order = DB::transaction(function () use ($data, $mergedItems): Order {
            $productIds = array_keys($mergedItems);

            // Lock all requested product rows for update in deterministic ID order.
            $products = Product::query()
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Verify every product has enough stock before modifying anything.
            foreach ($mergedItems as $productId => $quantity) {
                $product = $products->get($productId);

                if (! $product || $product->stock < $quantity) {
                    $productName = $product ? $product->name : "Product #{$productId}";
                    $available = $product ? $product->stock : 0;

                    throw new InsufficientStockException(
                        "Insufficient stock for {$productName}. Requested {$quantity}, available {$available}."
                    );
                }
            }

            // Create the order with a temporary unique placeholder to obtain the auto-increment ID.
            $order = Order::create([
                'order_number' => 'TMP-'.Str::uuid()->toString(),
                'customer_name' => $data['customer_name'],
                'customer_email' => $data['customer_email'],
                'status' => OrderStatus::Pending,
                'total' => 0,
            ]);

            $totalCents = 0;

            foreach ($mergedItems as $productId => $quantity) {
                $product = $products->get($productId);

                $product->decrement('stock', $quantity);

                // Always use the server-side product price, never client-supplied values.
                $unitPriceCents = (int) round(((float) $product->price) * 100);
                $subtotalCents = $unitPriceCents * $quantity;
                $totalCents += $subtotalCents;

                $order->items()->create([
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'unit_price' => number_format($unitPriceCents / 100, 2, '.', ''),
                    'subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
                ]);
            }

            // Format: FC-YYYYMMDD-NNNN using the auto-increment ID for guaranteed concurrency safety.
            $orderNumber = sprintf(
                'FC-%s-%04d',
                now()->format('Ymd'),
                $order->id
            );

            $order->update([
                'order_number' => $orderNumber,
                'total' => number_format($totalCents / 100, 2, '.', ''),
            ]);

            return $order;
        });

        // Dispatch after the database transaction has committed so the worker sees the committed order.
        ProcessOrder::dispatch($order);

        return $order->load('items.product');
    }
}
