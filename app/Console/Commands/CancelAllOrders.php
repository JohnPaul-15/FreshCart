<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CancelAllOrders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'orders:cancel-all
        {--dry-run : Show what would happen without making any changes}
        {--force : Skip the confirmation prompt}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Admin tool: safely cancel all non-cancelled orders and return their stock';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $isForced = (bool) $this->option('force');

        if ($isDryRun) {
            return $this->runDryRun();
        }

        if (! $isForced) {
            $confirmed = $this->confirm(
                'This will cancel all non-cancelled orders and return their stock. Continue?'
            );

            if (! $confirmed) {
                $this->info('Operation cancelled. No changes were made.');

                return self::SUCCESS;
            }
        }

        $cancelledCount = 0;
        $skippedCount = 0;
        $failedCount = 0;
        $totalStockReturned = 0;
        $failures = [];

        Order::query()
            ->orderBy('id')
            ->chunkById(100, function ($orders) use (
                &$cancelledCount,
                &$skippedCount,
                &$failedCount,
                &$totalStockReturned,
                &$failures,
            ) {
                foreach ($orders as $order) {
                    if ($order->status === OrderStatus::Cancelled) {
                        $skippedCount++;

                        continue;
                    }

                    try {
                        $returnedUnits = $this->cancelSingleOrder($order);

                        if ($returnedUnits === null) {
                            $skippedCount++;
                        } else {
                            $cancelledCount++;
                            $totalStockReturned += $returnedUnits;
                        }
                    } catch (Throwable $exception) {
                        $failedCount++;
                        $failures[] = "{$order->order_number}: {$exception->getMessage()}";

                        Log::error("orders:cancel-all failed for order {$order->order_number}", [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }
            });

        $this->line("Cancelled orders: {$cancelledCount}");
        $this->line("Skipped orders (already cancelled): {$skippedCount}");
        $this->line("Failed orders: {$failedCount}");
        $this->line("Total stock units returned: {$totalStockReturned}");

        if ($failedCount > 0) {
            $this->error('Some orders failed to cancel:');
            foreach ($failures as $failure) {
                $this->line("  - {$failure}");
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Preview what would be cancelled without modifying the database.
     */
    protected function runDryRun(): int
    {
        $countsByStatus = [
            OrderStatus::Pending->value => 0,
            OrderStatus::Processing->value => 0,
            OrderStatus::Completed->value => 0,
            OrderStatus::Failed->value => 0,
        ];
        $wouldCancelTotal = 0;
        $alreadyCancelled = 0;
        $stockToReturn = 0;

        Order::query()
            ->with('items')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use (
                &$countsByStatus,
                &$wouldCancelTotal,
                &$alreadyCancelled,
                &$stockToReturn,
            ) {
                foreach ($orders as $order) {
                    if ($order->status === OrderStatus::Cancelled) {
                        $alreadyCancelled++;

                        continue;
                    }

                    $statusValue = $order->status->value;
                    $countsByStatus[$statusValue] = ($countsByStatus[$statusValue] ?? 0) + 1;
                    $wouldCancelTotal++;
                    $stockToReturn += (int) $order->items->sum('quantity');
                }
            });

        $this->info('Dry run complete (no database changes were made).');
        $this->line("Orders that would be cancelled: {$wouldCancelTotal}");
        foreach ($countsByStatus as $status => $count) {
            $this->line("  - {$status}: {$count}");
        }
        $this->line("Already cancelled (would be skipped): {$alreadyCancelled}");
        $this->line("Total stock units that would be returned: {$stockToReturn}");

        return self::SUCCESS;
    }

    /**
     * Lock one order and its products inside a transaction, return stock, and mark cancelled.
     *
     * Returns the number of stock units returned, or null if the order was already cancelled.
     */
    protected function cancelSingleOrder(Order $order): ?int
    {
        return DB::transaction(function () use ($order): ?int {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder || $lockedOrder->status === OrderStatus::Cancelled) {
                return null;
            }

            $items = $lockedOrder->items()
                ->orderBy('product_id')
                ->get();

            $productIds = $items->pluck('product_id')->unique()->sort()->values()->all();
            $returnedUnits = 0;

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
                        $returnedUnits += (int) $item->quantity;
                    }
                }
            }

            $lockedOrder->update([
                'status' => OrderStatus::Cancelled,
            ]);

            return $returnedUnits;
        });
    }
}
