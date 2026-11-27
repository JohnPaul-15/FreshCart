<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Mail\OrderConfirmation;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessOrder implements ShouldQueue
{
    use Queueable;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Order $order,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $order = Order::query()
            ->with('items.product')
            ->find($this->order->id);

        if (! $order) {
            return;
        }

        // Idempotency guard: do nothing if the order is already completed or cancelled.
        if (in_array($order->status, [OrderStatus::Completed, OrderStatus::Cancelled], true)) {
            return;
        }

        $order->update([
            'status' => OrderStatus::Processing,
        ]);

        $fileName = "{$order->order_number}.html";
        $invoiceHtml = view('invoices.order', ['order' => $order])->render();

        Storage::disk('invoices')->put($fileName, $invoiceHtml);

        $order->update([
            'invoice_path' => "invoices/{$fileName}",
            'status' => OrderStatus::Completed,
            'processed_at' => now(),
        ]);

        Mail::to($order->customer_email)->queue(new OrderConfirmation($order));
    }

    /**
     * Handle a job failure.
     */
    public function failed(Throwable $exception): void
    {
        $order = Order::query()->find($this->order->id);

        if (! $order) {
            return;
        }

        $order->update([
            'status' => OrderStatus::Failed,
            'failure_reason' => $exception->getMessage(),
        ]);
    }
}
