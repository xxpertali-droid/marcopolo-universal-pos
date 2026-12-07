<?php

namespace Database\Seeders;

use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class PosOrderSeeder extends Seeder
{
    /**
     * Seed a handful of recent sales so the dashboard has real data.
     */
    public function run(): void
    {
        $cashier = User::where('role', 'cashier')->first() ?? User::first();
        if (! $cashier) {
            return;
        }

        $products = Product::all();
        if ($products->isEmpty()) {
            return;
        }

        $samples = [
            ['minutes' => 12,  'items' => ['Espresso', 'Butter Croissant', 'Fresh Orange Juice']],
            ['minutes' => 48,  'items' => ['Caffè Latte', 'Blueberry Muffin']],
            ['minutes' => 95,  'items' => ['Avocado Toast', 'Iced Peach Tea', 'Choc-Chip Cookie']],
            ['minutes' => 180, 'items' => ['Mango Smoothie', 'Bagel & Cream Cheese']],
            ['minutes' => 320, 'items' => ['Cold Brew', 'Berry Oatmeal', 'Banana Bread', 'Espresso']],
            ['minutes' => 1440, 'items' => ['Cappuccino', 'Butter Croissant']],
        ];

        foreach ($samples as $i => $sample) {
            $lines = collect($sample['items'])->map(fn ($name) => [
                'product' => $products->firstWhere('name', $name) ?? $products->random(),
                'qty' => 1,
            ]);

            $subtotal = $lines->sum(fn ($l) => $l['product']->selling_price * $l['qty']);
            $tax = round($subtotal * 0.0875, 2);
            $total = round($subtotal + $tax, 2);

            $order = PosOrder::create([
                'order_number' => 'POS-'.(1001 + $i),
                'user_id' => $cashier->id,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => $total,
                'payment_method' => $i % 2 === 0 ? 'card' : 'cash',
                'status' => $i === 4 ? 'refunded' : 'paid',
                'created_at' => Carbon::now()->subMinutes($sample['minutes']),
                'updated_at' => Carbon::now()->subMinutes($sample['minutes']),
            ]);

            foreach ($lines as $l) {
                PosOrderItem::create([
                    'pos_order_id' => $order->id,
                    'product_id' => $l['product']->id,
                    'product_name' => $l['product']->name,
                    'unit_price' => $l['product']->selling_price,
                    'quantity' => $l['qty'],
                    'line_total' => $l['product']->selling_price * $l['qty'],
                ]);
            }
        }
    }
}
