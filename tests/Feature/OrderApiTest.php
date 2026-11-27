<?php

use App\Enums\OrderStatus;
use App\Jobs\ProcessOrder;
use App\Mail\OrderConfirmation;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('lists products paginated with 15 per page', function () {
    Product::factory()->count(20)->create();

    $response = $this->getJson('/api/v1/products');

    $response->assertOk()
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 20);
});

test('placing an order returns 201, decreases stock, merges duplicate products, and saves items', function () {
    Queue::fake();

    $bananas = Product::factory()->create([
        'name' => 'Organic Bananas',
        'price' => 2.50,
        'stock' => 10,
    ]);

    $milk = Product::factory()->create([
        'name' => 'Whole Milk',
        'price' => 4.00,
        'stock' => 8,
    ]);

    $response = $this->postJson('/api/v1/orders', [
        'customer_name' => 'Jane Doe',
        'customer_email' => 'jane@example.com',
        'items' => [
            ['product_id' => $bananas->id, 'quantity' => 2],
            ['product_id' => $bananas->id, 'quantity' => 3], // duplicate product_id should merge to 5
            ['product_id' => $milk->id, 'quantity' => 1],
        ],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.customer_name', 'Jane Doe')
        ->assertJsonPath('data.customer_email', 'jane@example.com')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.total', '16.50')
        ->assertJsonCount(2, 'data.items');

    $orderNumber = $response->json('data.order_number');
    expect($orderNumber)->toMatch('/^FC-\d{8}-\d{4,}$/');

    expect($bananas->fresh()->stock)->toBe(5);
    expect($milk->fresh()->stock)->toBe(7);

    $this->assertDatabaseHas('orders', [
        'order_number' => $orderNumber,
        'status' => OrderStatus::Pending->value,
        'total' => '16.50',
    ]);

    $this->assertDatabaseHas('order_items', [
        'product_id' => $bananas->id,
        'quantity' => 5,
        'unit_price' => '2.50',
        'subtotal' => '12.50',
    ]);
});

test('client-sent price and total are ignored and calculated on the server', function () {
    Queue::fake();

    $product = Product::factory()->create([
        'name' => 'Olive Oil',
        'price' => 12.00,
        'stock' => 10,
    ]);

    $response = $this->postJson('/api/v1/orders', [
        'customer_name' => 'Sneaky Buyer',
        'customer_email' => 'buyer@example.com',
        'total' => 0.01,
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 0.01,
                'price' => 0.01,
            ],
        ],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.total', '24.00')
        ->assertJsonPath('data.items.0.unit_price', '12.00')
        ->assertJsonPath('data.items.0.subtotal', '24.00');
});

test('not enough stock returns 422 naming the product and rolls back all stock changes', function () {
    Queue::fake();

    $inStockProduct = Product::factory()->create([
        'name' => 'Sourdough Bread',
        'price' => 5.00,
        'stock' => 10,
    ]);

    $lowStockProduct = Product::factory()->create([
        'name' => 'Free-Range Eggs',
        'price' => 6.00,
        'stock' => 2,
    ]);

    $response = $this->postJson('/api/v1/orders', [
        'customer_name' => 'John Smith',
        'customer_email' => 'john@example.com',
        'items' => [
            ['product_id' => $inStockProduct->id, 'quantity' => 3],
            ['product_id' => $lowStockProduct->id, 'quantity' => 5],
        ],
    ]);

    $response->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors'])
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Free-Range Eggs'));

    // Both products must remain unchanged due to transaction rollback.
    expect($inStockProduct->fresh()->stock)->toBe(10);
    expect($lowStockProduct->fresh()->stock)->toBe(2);
    expect(Order::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('placing an order dispatches the ProcessOrder job', function () {
    Queue::fake();

    $product = Product::factory()->create([
        'price' => 3.50,
        'stock' => 20,
    ]);

    $response = $this->postJson('/api/v1/orders', [
        'customer_name' => 'Alice',
        'customer_email' => 'alice@example.com',
        'items' => [
            ['product_id' => $product->id, 'quantity' => 2],
        ],
    ]);

    $response->assertCreated();
    $orderId = $response->json('data.id');

    Queue::assertPushed(ProcessOrder::class, function (ProcessOrder $job) use ($orderId) {
        return $job->order->id === $orderId;
    });
});

test('cancelling a pending order returns stock and cancelling a non-pending order returns 422', function () {
    Queue::fake();

    $product = Product::factory()->create([
        'price' => 4.50,
        'stock' => 10,
    ]);

    $createResponse = $this->postJson('/api/v1/orders', [
        'customer_name' => 'Bob',
        'customer_email' => 'bob@example.com',
        'items' => [
            ['product_id' => $product->id, 'quantity' => 4],
        ],
    ]);

    $orderNumber = $createResponse->json('data.order_number');
    expect($product->fresh()->stock)->toBe(6);

    // Cancel while pending -> succeeds and restores stock.
    $cancelResponse = $this->postJson("/api/v1/orders/{$orderNumber}/cancel");

    $cancelResponse->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect($product->fresh()->stock)->toBe(10);

    // Cancelling again (already cancelled) -> 422.
    $secondCancel = $this->postJson("/api/v1/orders/{$orderNumber}/cancel");

    $secondCancel->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors']);

    expect($product->fresh()->stock)->toBe(10);
});

test('running ProcessOrder twice does not duplicate the invoice or confirmation email', function () {
    Storage::fake('invoices');
    Mail::fake();

    $product = Product::factory()->create([
        'name' => 'Greek Yogurt',
        'price' => 5.99,
        'stock' => 10,
    ]);

    $order = Order::factory()->create([
        'order_number' => 'FC-20261125-0001',
        'customer_name' => 'Clara',
        'customer_email' => 'clara@example.com',
        'status' => OrderStatus::Pending,
        'total' => 11.98,
    ]);

    $order->items()->create([
        'product_id' => $product->id,
        'quantity' => 2,
        'unit_price' => 5.99,
        'subtotal' => 11.98,
    ]);

    // First run processes the order, writes invoice, and queues confirmation email.
    (new ProcessOrder($order))->handle();

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Completed);
    expect($order->invoice_path)->toBe('invoices/FC-20261125-0001.html');
    expect($order->processed_at)->not->toBeNull();
    Storage::disk('invoices')->assertExists('FC-20261125-0001.html');
    Mail::assertQueued(OrderConfirmation::class, 1);

    $firstProcessedAt = $order->processed_at->toISOString();

    // Second run must be a no-op.
    (new ProcessOrder($order))->handle();

    $order->refresh();
    expect($order->processed_at->toISOString())->toBe($firstProcessedAt);
    Mail::assertQueued(OrderConfirmation::class, 1);
});

test('ProcessOrder failed() marks the order as failed with a reason', function () {
    $order = Order::factory()->create([
        'status' => OrderStatus::Processing,
    ]);

    $job = new ProcessOrder($order);
    $job->failed(new RuntimeException('Disk full while writing invoice'));

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Failed);
    expect($order->failure_reason)->toBe('Disk full while writing invoice');
});

test('order list filters by status and customer_email', function () {
    Order::factory()->create([
        'customer_email' => 'alice@example.com',
        'status' => OrderStatus::Pending,
    ]);
    Order::factory()->create([
        'customer_email' => 'alice@example.com',
        'status' => OrderStatus::Completed,
    ]);
    Order::factory()->create([
        'customer_email' => 'bob@example.com',
        'status' => OrderStatus::Pending,
    ]);

    $this->getJson('/api/v1/orders?status=pending')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson('/api/v1/orders?customer_email=alice@example.com')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson('/api/v1/orders?status=completed&customer_email=alice@example.com')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'completed')
        ->assertJsonPath('data.0.customer_email', 'alice@example.com');
});

test('showing an order returns items with product names and 404 returns consistent JSON', function () {
    $product = Product::factory()->create(['name' => 'Jasmine Rice', 'price' => 4.49]);

    $order = Order::factory()->create([
        'order_number' => 'FC-20261125-0099',
        'total' => 8.98,
    ]);

    $order->items()->create([
        'product_id' => $product->id,
        'quantity' => 2,
        'unit_price' => 4.49,
        'subtotal' => 8.98,
    ]);

    $this->getJson('/api/v1/orders/FC-20261125-0099')
        ->assertOk()
        ->assertJsonPath('data.order_number', 'FC-20261125-0099')
        ->assertJsonPath('data.items.0.product_name', 'Jasmine Rice');

    $this->getJson('/api/v1/orders/FC-99999999-9999')
        ->assertNotFound()
        ->assertExactJson([
            'message' => 'Resource not found.',
            'errors' => [],
        ]);
});

test('placing orders is rate limited to 10 requests per minute per IP', function () {
    Queue::fake();

    $product = Product::factory()->create([
        'price' => 2.00,
        'stock' => 100,
    ]);

    $payload = [
        'customer_name' => 'Rate Limit Tester',
        'customer_email' => 'rate@example.com',
        'items' => [
            ['product_id' => $product->id, 'quantity' => 1],
        ],
    ];

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/orders', $payload)->assertCreated();
    }

    $this->postJson('/api/v1/orders', $payload)
        ->assertTooManyRequests()
        ->assertExactJson([
            'message' => 'Too many requests. Please try again later.',
            'errors' => [],
        ]);
});

test('orders:cancel-stale command cancels pending orders older than 30 minutes and restores stock', function () {
    $product = Product::factory()->create([
        'price' => 5.00,
        'stock' => 10,
    ]);

    $staleOrder = Order::factory()->create([
        'status' => OrderStatus::Pending,
        'total' => 15.00,
        'created_at' => now()->subMinutes(45),
        'updated_at' => now()->subMinutes(45),
    ]);
    $staleOrder->items()->create([
        'product_id' => $product->id,
        'quantity' => 3,
        'unit_price' => 5.00,
        'subtotal' => 15.00,
    ]);

    $recentOrder = Order::factory()->create([
        'status' => OrderStatus::Pending,
        'total' => 5.00,
        'created_at' => now()->subMinutes(10),
        'updated_at' => now()->subMinutes(10),
    ]);
    $recentOrder->items()->create([
        'product_id' => $product->id,
        'quantity' => 1,
        'unit_price' => 5.00,
        'subtotal' => 5.00,
    ]);

    $this->artisan('orders:cancel-stale')
        ->expectsOutput('Cancelled 1 stale pending order(s).')
        ->assertExitCode(0);

    expect($staleOrder->fresh()->status)->toBe(OrderStatus::Cancelled);
    expect($recentOrder->fresh()->status)->toBe(OrderStatus::Pending);
    expect($product->fresh()->stock)->toBe(13);
});

