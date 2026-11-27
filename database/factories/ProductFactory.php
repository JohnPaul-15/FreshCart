<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sku'   => strtoupper(fake()->unique()->bothify('FC-####-??')),
            'name'  => fake()->unique()->words(2, true),
            'price' => fake()->randomFloat(2, 0.99, 25),
            'stock' => fake()->numberBetween(5, 100),
        ];
    }
}
