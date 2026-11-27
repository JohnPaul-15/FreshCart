<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Order Confirmation</title>
</head>
<body style="font-family: Arial, sans-serif; color: #222;">
    <h2>Thank you for your FreshCart order, {{ $order->customer_name }}!</h2>
    <p>Your order <strong>{{ $order->order_number }}</strong> has been processed and confirmed.</p>

    <h3>Order Summary</h3>
    <ul>
        @foreach ($order->items as $item)
            <li>
                {{ $item->product?->name ?? 'Product #' . $item->product_id }}
                &times; {{ $item->quantity }}
                — ${{ number_format((float) $item->subtotal, 2) }}
            </li>
        @endforeach
    </ul>

    <p><strong>Total:</strong> ${{ number_format((float) $order->total, 2) }}</p>
    <p>Thank you for shopping with FreshCart!</p>
</body>
</html>
