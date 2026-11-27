<?php

use App\Actions\PlaceOrderAction;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('orders:cancel-all cancels pending, processing, completed, and failed orders and returns stock', function () {
    Storage::fake('invoices');
    Mail::fake();

    $bananas = Product::factory()->create(['price' => 2.00, 'stock' => 10]);
    $milk = Product::factory()->create(['price' => 4.00, 'stock' => 10]);

    Storage::disk('invoices')->put('FC-20261127-0002.html', '<html>Invoice</html>');

    $pendingOrder = Order::factory()->create(['status' => OrderStatus::Pending, 'total' => 4.00]);
    $pendingOrder->items()->create([
        'product_id' => $bananas->id,
        'quantity' => 2,
        'unit_price' => 2.00,
        'subtotal' => 4.00,
    ]);

    $completedOrder = Order::factory()->create([
        'order_number' => 'FC-20261127-0002',
        'status' => OrderStatus::Completed,
        'invoice_path' => 'invoices/FC-20261127-0002.html',
        'total' => 12.00,
    ]);
    $completedOrder->items()->create([
        'product_id' => $milk->id,
        'quantity' => 3,
        'unit_price' => 4.00,
        'subtotal' => 12.00,
    ]);

    $processingOrder = Order::factory()->create(['status' => OrderStatus::Processing, 'total' => 2.00]);
    $processingOrder->items()->create([
        'product_id' => $bananas->id,
        'quantity' => 1,
        'unit_price' => 2.00,
        'subtotal' => 2.00,
    ]);

    $failedOrder = Order::factory()->create([
        'status' => OrderStatus::Failed,
        'failure_reason' => 'Disk full',
        'total' => 4.00,
    ]);
    $failedOrder->items()->create([
        'product_id' => $milk->id,
        'quantity' => 1,
        'unit_price' => 4.00,
        'subtotal' => 4.00,
    ]);

    $this->artisan('orders:cancel-all', ['--force' => true])
        ->expectsOutput('Cancelled orders: 4')
        ->expectsOutput('Skipped orders (already cancelled): 0')
        ->expectsOutput('Failed orders: 0')
        ->expectsOutput('Total stock units returned: 7')
        ->assertExitCode(0);

    expect($pendingOrder->fresh()->status)->toBe(OrderStatus::Cancelled);
    expect($completedOrder->fresh()->status)->toBe(OrderStatus::Cancelled);
    expect($processingOrder->fresh()->status)->toBe(OrderStatus::Cancelled);
    expect($failedOrder->fresh()->status)->toBe(OrderStatus::Cancelled);

    // Bananas: 10 + 2 + 1 = 13; Milk: 10 + 3 + 1 = 14
    expect($bananas->fresh()->stock)->toBe(13);
    expect($milk->fresh()->stock)->toBe(14);

    // Invoice files are NOT deleted and no email is sent.
    Storage::disk('invoices')->assertExists('FC-20261127-0002.html');
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

test('orders:cancel-all does not return stock twice for an already cancelled order', function () {
    $product = Product::factory()->create(['price' => 5.00, 'stock' => 20]);

    $alreadyCancelled = Order::factory()->create(['status' => OrderStatus::Cancelled, 'total' => 15.00]);
    $alreadyCancelled->items()->create([
        'product_id' => $product->id,
        'quantity' => 3,
        'unit_price' => 5.00,
        'subtotal' => 15.00,
    ]);

    $pendingOrder = Order::factory()->create(['status' => OrderStatus::Pending, 'total' => 10.00]);
    $pendingOrder->items()->create([
        'product_id' => $product->id,
        'quantity' => 2,
        'unit_price' => 5.00,
        'subtotal' => 10.00,
    ]);

    $this->artisan('orders:cancel-all', ['--force' => true])
        ->expectsOutput('Cancelled orders: 1')
        ->expectsOutput('Skipped orders (already cancelled): 1')
        ->expectsOutput('Failed orders: 0')
        ->expectsOutput('Total stock units returned: 2')
        ->assertExitCode(0);

    // Only the 2 units from the pending order were returned (20 + 2 = 22, NOT 25).
    expect($product->fresh()->stock)->toBe(22);
});

test('orders:cancel-all --dry-run changes nothing in the database', function () {
    $product = Product::factory()->create(['price' => 3.00, 'stock' => 15]);

    $pendingOrder = Order::factory()->create(['status' => OrderStatus::Pending, 'total' => 6.00]);
    $pendingOrder->items()->create([
        'product_id' => $product->id,
        'quantity' => 2,
        'unit_price' => 3.00,
        'subtotal' => 6.00,
    ]);

    $completedOrder = Order::factory()->create(['status' => OrderStatus::Completed, 'total' => 9.00]);
    $completedOrder->items()->create([
        'product_id' => $product->id,
        'quantity' => 3,
        'unit_price' => 3.00,
        'subtotal' => 9.00,
    ]);

    $this->artisan('orders:cancel-all', ['--dry-run' => true])
        ->expectsOutput('Dry run complete (no database changes were made).')
        ->expectsOutput('Orders that would be cancelled: 2')
        ->expectsOutput('  - pending: 1')
        ->expectsOutput('  - completed: 1')
        ->expectsOutput('Total stock units that would be returned: 5')
        ->assertExitCode(0);

    expect($pendingOrder->fresh()->status)->toBe(OrderStatus::Pending);
    expect($completedOrder->fresh()->status)->toBe(OrderStatus::Completed);
    expect($product->fresh()->stock)->toBe(15);
});

test('orders:cancel-all restores exact starting stock without going negative or above total', function () {
    Queue::fake();

    $bananas = Product::factory()->create(['price' => 1.50, 'stock' => 25]);
    $eggs = Product::factory()->create(['price' => 5.00, 'stock' => 12]);

    $placeOrder = app(PlaceOrderAction::class);

    $order1 = $placeOrder->execute([
        'customer_name' => 'Alice',
        'customer_email' => 'alice@example.com',
        'items' => [
            ['product_id' => $bananas->id, 'quantity' => 5],
            ['product_id' => $eggs->id, 'quantity' => 2],
        ],
    ]);

    $order2 = $placeOrder->execute([
        'customer_name' => 'Bob',
        'customer_email' => 'bob@example.com',
        'items' => [
            ['product_id' => $bananas->id, 'quantity' => 4],
            ['product_id' => $eggs->id, 'quantity' => 3],
        ],
    ]);

    // Simulate one order having finished processing before the admin bulk cancel.
    $order1->update(['status' => OrderStatus::Completed]);

    expect($bananas->fresh()->stock)->toBe(16);
    expect($eggs->fresh()->stock)->toBe(7);

    $this->artisan('orders:cancel-all', ['--force' => true])
        ->expectsOutput('Cancelled orders: 2')
        ->expectsOutput('Total stock units returned: 14')
        ->assertExitCode(0);

    // Stock returns to the exact starting values — never negative and never above original totals.
    expect($bananas->fresh()->stock)->toBe(25);
    expect($eggs->fresh()->stock)->toBe(12);
    expect($order1->fresh()->status)->toBe(OrderStatus::Cancelled);
    expect($order2->fresh()->status)->toBe(OrderStatus::Cancelled);
});

test('running orders:cancel-all twice gives the exact same final state as running it once', function () {
    Queue::fake();

    $product = Product::factory()->create(['price' => 4.00, 'stock' => 30]);

    app(PlaceOrderAction::class)->execute([
        'customer_name' => 'Jane',
        'customer_email' => 'jane@example.com',
        'items' => [
            ['product_id' => $product->id, 'quantity' => 6],
        ],
    ]);

    expect($product->fresh()->stock)->toBe(24);

    // First run cancels the order and returns 6 units.
    $this->artisan('orders:cancel-all', ['--force' => true])
        ->expectsOutput('Cancelled orders: 1')
        ->expectsOutput('Skipped orders (already cancelled): 0')
        ->expectsOutput('Total stock units returned: 6')
        ->assertExitCode(0);

    expect($product->fresh()->stock)->toBe(30);

    // Second run skips the already-cancelled order and returns 0 units.
    $this->artisan('orders:cancel-all', ['--force' => true])
        ->expectsOutput('Cancelled orders: 0')
        ->expectsOutput('Skipped orders (already cancelled): 1')
        ->expectsOutput('Total stock units returned: 0')
        ->assertExitCode(0);

    expect($product->fresh()->stock)->toBe(30);
});

test('orders:cancel-all asks for confirmation without --force and aborts if user says no', function () {
    $product = Product::factory()->create(['price' => 2.00, 'stock' => 10]);

    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total' => 4.00]);
    $order->items()->create([
        'product_id' => $product->id,
        'quantity' => 2,
        'unit_price' => 2.00,
        'subtotal' => 4.00,
    ]);

    $this->artisan('orders:cancel-all')
        ->expectsConfirmation(
            'This will cancel all non-cancelled orders and return their stock. Continue?',
            'no'
        )
        ->expectsOutput('Operation cancelled. No changes were made.')
        ->assertExitCode(0);

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
    expect($product->fresh()->stock)->toBe(10);
});
