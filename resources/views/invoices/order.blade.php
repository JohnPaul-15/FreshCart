<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invoice {{ $order->order_number }}</title>
    <style>
        body { font-family: Arial, sans-serif; color: #222; margin: 40px; }
        h1 { color: #2e7d32; margin-bottom: 4px; }
        .meta { margin-bottom: 24px; color: #555; }
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        th, td { border: 1px solid #ddd; padding: 10px; text-align: left; }
        th { background-color: #f4f6f4; }
        .total { font-weight: bold; font-size: 1.1em; text-align: right; margin-top: 16px; }
    </style>
</head>
<body>
    <h1>FreshCart Invoice</h1>
    <div class="meta">
        <p><strong>Order Number:</strong> {{ $order->order_number }}</p>
        <p><strong>Customer:</strong> {{ $order->customer_name }} ({{ $order->customer_email }})</p>
        <p><strong>Date:</strong> {{ $order->created_at?->toDateTimeString() }}</p>
    </div>

    <table>
        <thead>
            <tr>
                <th>Product</th>
                <th>Quantity</th>
                <th>Unit Price</th>
                <th>Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($order->items as $item)
                <tr>
                    <td>{{ $item->product?->name ?? 'Product #' . $item->product_id }}</td>
                    <td>{{ $item->quantity }}</td>
                    <td>${{ number_format((float) $item->unit_price, 2) }}</td>
                    <td>${{ number_format((float) $item->subtotal, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="total">Total: ${{ number_format((float) $order->total, 2) }}</p>
</body>
</html>
