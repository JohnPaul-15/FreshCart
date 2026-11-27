<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_number'   => 'FC-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
            'customer_name'  => fake()->name(),
            'customer_email' => fake()->safeEmail(),
            'status'         => OrderStatus::Pending,
            'total'          => 0,
        ];
    }
}
