<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $products = [
            ['sku' => 'FC-1001-FR', 'name' => 'Organic Bananas (1 lb)', 'price' => 1.49, 'stock' => 50],
            ['sku' => 'FC-1002-FR', 'name' => 'Honeycrisp Apples (1 lb)', 'price' => 2.99, 'stock' => 40],
            ['sku' => 'FC-1003-VG', 'name' => 'Baby Spinach (5 oz)', 'price' => 3.49, 'stock' => 35],
            ['sku' => 'FC-1004-VG', 'name' => 'Roma Tomatoes (1 lb)', 'price' => 2.29, 'stock' => 45],
            ['sku' => 'FC-1005-DY', 'name' => 'Whole Milk (1 gal)', 'price' => 4.19, 'stock' => 30],
            ['sku' => 'FC-1006-DY', 'name' => 'Free-Range Eggs (12 ct)', 'price' => 5.49, 'stock' => 25],
            ['sku' => 'FC-1007-DY', 'name' => 'Greek Yogurt (32 oz)', 'price' => 5.99, 'stock' => 20],
            ['sku' => 'FC-1008-BK', 'name' => 'Sourdough Bread Loaf', 'price' => 4.79, 'stock' => 18],
            ['sku' => 'FC-1009-MT', 'name' => 'Chicken Breast (1 lb)', 'price' => 6.99, 'stock' => 22],
            ['sku' => 'FC-1010-PN', 'name' => 'Extra Virgin Olive Oil (500 ml)', 'price' => 11.99, 'stock' => 15],
            ['sku' => 'FC-1011-PN', 'name' => 'Jasmine Rice (2 lb)', 'price' => 4.49, 'stock' => 40],
            ['sku' => 'FC-1012-BV', 'name' => 'Fresh Orange Juice (52 oz)', 'price' => 4.99, 'stock' => 28],
        ];

        foreach ($products as $product) {
            Product::updateOrCreate(
                ['sku' => $product['sku']],
                $product
            );
        }
    }
}
