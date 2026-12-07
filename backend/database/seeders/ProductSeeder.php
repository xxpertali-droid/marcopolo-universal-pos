<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class ProductSeeder extends Seeder
{
    /**
     * Seed the menu shown on the dashboard. Shape mirrors the existing
     * React prototype (name, category, emoji, selling price).
     */
    public function run(): void
    {
        $data = [
            ['Espresso', 'Coffee', '☕', 3.50, 1.20, 60],
            ['Caffè Latte', 'Coffee', '🥛', 4.75, 1.60, 45],
            ['Cappuccino', 'Coffee', '🍮', 4.50, 1.50, 50],
            ['Cold Brew', 'Coffee', '🧊', 4.25, 1.40, 40],
            ['Matcha Latte', 'Coffee', '🍵', 5.25, 2.00, 30],
            ['Butter Croissant', 'Bakery', '🥐', 3.25, 1.10, 35],
            ['Blueberry Muffin', 'Bakery', '🧁', 3.75, 1.30, 25],
            ['Choc-Chip Cookie', 'Bakery', '🍪', 2.75, 0.80, 4],
            ['Banana Bread', 'Bakery', '🍌', 3.50, 1.20, 18],
            ['Avocado Toast', 'Breakfast', '🥑', 7.50, 3.00, 20],
            ['Bacon & Egg Roll', 'Breakfast', '🍳', 6.75, 2.60, 22],
            ['Berry Oatmeal', 'Breakfast', '🥣', 5.25, 1.90, 16],
            ['Bagel & Cream Cheese', 'Breakfast', '🥯', 4.50, 1.50, 24],
            ['Fresh Orange Juice', 'Drinks', '🍊', 3.95, 1.40, 30],
            ['Iced Peach Tea', 'Drinks', '🍑', 3.25, 1.00, 28],
            ['Sparkling Lemonade', 'Drinks', '🍋', 3.75, 1.10, 26],
            ['Mango Smoothie', 'Drinks', '🥭', 5.75, 2.20, 12],
        ];

        $prefix = ['Coffee' => 'COF', 'Bakery' => 'BAK', 'Breakfast' => 'BRK', 'Drinks' => 'DRK'];
        $counter = [];

        foreach ($data as [$name, $categoryName, $emoji, $price, $cost, $stock]) {
            $category = Category::where('slug', Str::slug($categoryName))->first();
            if (! $category) {
                continue;
            }

            $catPrefix = $prefix[$categoryName];
            $counter[$catPrefix] = ($counter[$catPrefix] ?? 0) + 1;
            $sku = $catPrefix.'-'.str_pad($counter[$catPrefix], 3, '0', STR_PAD_LEFT);

            Product::updateOrCreate(
                ['sku' => $sku],
                [
                    'category_id' => $category->id,
                    'name' => $name,
                    'sku' => $sku,
                    'barcode' => '4'.mt_rand(1000000000, 9999999999),
                    'emoji' => $emoji,
                    'description' => $name.' — '.$categoryName,
                    'purchase_price' => $cost,
                    'selling_price' => $price,
                    'stock_quantity' => $stock,
                    'low_stock_threshold' => 5,
                    'is_active' => true,
                ]
            );
        }
    }
}
