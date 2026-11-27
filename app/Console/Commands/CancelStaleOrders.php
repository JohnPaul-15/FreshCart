<?php

namespace App\Console\Commands;

use App\Actions\CancelOrderAction;
use App\Enums\OrderStatus;
use App\Exceptions\OrderCannotBeCancelledException;
use App\Models\Order;
use Illuminate\Console\Command;

class CancelStaleOrders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'orders:cancel-stale';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Cancel orders that have been pending for more than 30 minutes and restore their stock';

    /**
     * Execute the console command.
     */
    public function handle(CancelOrderAction $cancelOrderAction): int
    {
        $cutoff = now()->subMinutes(30);
        $cancelledCount = 0;

        Order::query()
            ->where('status', OrderStatus::Pending)
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($cancelOrderAction, &$cancelledCount) {
                foreach ($orders as $order) {
                    try {
                        $cancelOrderAction->execute($order);
                        $cancelledCount++;
                    } catch (OrderCannotBeCancelledException) {
                        // Order status changed concurrently before lock; skip safely.
                    }
                }
            });

        $this->info("Cancelled {$cancelledCount} stale pending order(s).");

        return self::SUCCESS;
    }
}
