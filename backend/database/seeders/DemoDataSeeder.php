<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Expense;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Comprehensive Pakistani demo dataset.
 *
 * Every demo record carries an identifiable marker so ResetDemoData can delete
 * ONLY demo records and never touch genuine business data:
 *   - users:      email ends with @demo.marcopolo.test
 *   - customers/suppliers: email ends with @demo.marcopolo.test
 *   - products:   sku starts with DEMO-
 *   - pos_orders/purchases/expenses/ledger/transfers: client_ref/reference/reason/notes starts with DEMO-
 */
class DemoDataSeeder extends Seeder
{
    public const DEMO_EMAIL = '@demo.marcopolo.test';
    public const DEMO_SKU = 'DEMO-';

    private array $names = [
        'Ahmed', 'Ali', 'Hassan', 'Usman', 'Bilal', 'Imran', 'Faisal', 'Tariq', 'Rashid', 'Kamran',
        'Ayesha', 'Fatima', 'Zainab', 'Sana', 'Nadia', 'Hira', 'Rabia', 'Mariam', 'Sara', 'Amina',
    ];

    private array $languages = ['English', 'Roman-Urdu', 'Urdu'];

    private int $employeeSeq = 0;

    private ?int $nextOrderNum = null;

    public function run(): void
    {
        // Idempotent: never double-seed demo data.
        if (Setting::value('demo_seeded')) {
            return;
        }

        DB::transaction(function () {
            $branch = Branch::first() ?? Branch::create([
                'name' => 'Main Branch', 'code' => 'MAIN', 'address' => 'Karachi, Pakistan', 'is_active' => true,
            ]);
            $admin = $this->employee($branch->id, 'admin');
            $cashiers = [$this->employee($branch->id, 'cashier'), $this->employee($branch->id, 'cashier')];
            $users = array_merge([$admin], $cashiers);

            $categories = $this->categories();
            $products = $this->products($categories);
            $customers = $this->customers();
            $suppliers = $this->suppliers();

            // Sales: 30+ pos_orders with items (decrement stock).
            for ($i = 1; $i <= 32; $i++) {
                $this->sale($branch, $users[array_rand($users)], $products, $customers, $i);
            }

            // Purchases: 20+.
            for ($i = 1; $i <= 22; $i++) {
                $this->purchase($branch, $admin, $suppliers, $products, $i);
            }

            // Stock adjustments (movements): 30+.
            $this->stockMovements($admin, $products);

            // Stock transfers: 10+.
            for ($i = 1; $i <= 12; $i++) {
                StockTransfer::create([
                    'product_id' => $products->random()->id,
                    'from_branch_id' => $branch->id,
                    'to_branch_id' => null,
                    'quantity' => rand(2, 15),
                    'user_id' => $admin->id,
                    'notes' => 'DEMO-Transfer '.$i,
                ]);
            }

            // Expenses: 15+.
            $expenseCats = ['Rent', 'Utilities', 'Salaries', 'Marketing', 'Supplies'];
            for ($i = 1; $i <= 16; $i++) {
                Expense::create([
                    'user_id' => $admin->id,
                    'category' => $expenseCats[array_rand($expenseCats)],
                    'description' => 'DEMO-Expense '.$i,
                    'amount' => rand(500, 20000),
                    'expense_date' => now()->subDays(rand(1, 30))->toDateString(),
                    'reference' => 'DEMO-EXP-'.$i,
                ]);
            }

            // Customer outstanding (ledger) + supplier payables.
            foreach ($customers->take(12) as $c) {
                $amount = rand(1000, 25000);
                CustomerLedgerEntry::create([
                    'customer_id' => $c->id, 'type' => 'sale', 'amount' => $amount,
                    'balance_after' => $c->balance, 'reference' => 'DEMO-LEDGER-'.$c->id,
                    'description' => 'DEMO-Customer outstanding',
                ]);
            }
            foreach ($suppliers->take(12) as $s) {
                SupplierLedgerEntry::create([
                    'supplier_id' => $s->id, 'type' => 'purchase', 'amount' => rand(2000, 40000),
                    'balance_after' => $s->payable, 'reference' => 'DEMO-SUPPLIER-'.$s->id,
                    'description' => 'DEMO-Supplier payable',
                ]);
            }

            // Cash register sessions.
            foreach ($cashiers as $c) {
                CashRegister::create([
                    'user_id' => $c->id, 'branch_id' => $branch->id, 'opening_balance' => 10000,
                    'cash_sales' => rand(50000, 150000), 'card_sales' => rand(20000, 60000),
                    'mobile_sales' => rand(10000, 30000), 'expenses' => rand(1000, 5000),
                    'expected_balance' => 100000, 'actual_balance' => 100000, 'difference' => 0,
                    'status' => 'open', 'opened_at' => now()->subHours(rand(2, 8)),
                ]);
            }

            Setting::set('demo_seeded', now()->toDateTimeString());
        });
    }

    private function employee(int $branchId, string $role): User
    {
        $this->employeeSeq++;
        $seq = str_pad((string) $this->employeeSeq, 2, '0', STR_PAD_LEFT);

        return User::create([
            'name' => ($role === 'admin' ? 'Store ' : 'Staff ').$this->names[array_rand($this->names)],
            'email' => $role.'-demo'.$seq.'@demo.marcopolo.test',
            'phone' => $this->phone(),
            'password' => Hash::make('password'),
            'role' => $role,
            'status' => 'active',
            'branch_id' => $branchId,
        ]);
    }

    private function categories(): \Illuminate\Support\Collection
    {
        $data = [
            ['Coffee', 'coffee'], ['Bakery', 'bakery'], ['Breakfast', 'breakfast'], ['Drinks', 'drinks'],
            ['Grocery', 'grocery'], ['Dairy', 'dairy'], ['Meat', 'meat'], ['Pharmacy', 'pharmacy'],
            ['Household', 'household'], ['Snacks', 'snacks'],
        ];
        $out = collect();
        foreach ($data as [$name, $slug]) {
            $out->push(Category::firstOrCreate(['slug' => $slug], ['name' => $name]));
        }
        return $out;
    }

    private function products($categories): \Illuminate\Support\Collection
    {
        $names = ['Basmati Rice', 'Cooking Oil', 'Sugar', 'Atta (Flour)', 'Milk', 'Bread', 'Eggs', 'Tea', 'Coffee Beans', 'Chicken', 'Beef', 'Mutton', 'Tomatoes', 'Onions', 'Potatoes', 'Apples', 'Bananas', 'Biryani Masala', 'Salt', 'Chili Powder', 'Cumin', 'Turmeric', 'Yogurt', 'Cheese', 'Butter', 'Honey', 'Jam', 'Orange Juice', 'Cola', 'Water Bottle', 'Biscuits', 'Chocolate', 'Ice Cream', 'Cake', 'Muffin', 'Croissant', 'Paratha', 'Naan', 'Samosa', 'Pakora', 'Jalebi', 'Gulab Jamun', 'Samosas Frozen', 'Paracetamol', 'Vitamin C', 'Cough Syrup', 'Sanitizer', 'Face Mask', 'Soap', 'Shampoo'];
        $categoriesArr = $categories->all();
        $out = collect();
        foreach ($names as $i => $name) {
            $cat = $categoriesArr[array_rand($categoriesArr)];
            $out->push(Product::create([
                'category_id' => $cat->id,
                'name' => $name,
                'sku' => self::DEMO_SKU.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT),
                'barcode' => '89000000'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'purchase_price' => rand(50, 500),
                'selling_price' => rand(80, 900),
                'stock_quantity' => rand(20, 500),
                'low_stock_threshold' => rand(5, 25),
                'is_active' => true,
            ]));
        }
        return $out;
    }

    private function customers(): \Illuminate\Support\Collection
    {
        $out = collect();
        for ($i = 1; $i <= 22; $i++) {
            $out->push(Customer::create([
                'name' => $this->names[array_rand($this->names)].' '.$this->names[array_rand($this->names)],
                'phone' => $this->phone(),
                'email' => 'customer'.$i.self::DEMO_EMAIL,
                'address' => 'House '.$i.', Block '.chr(64 + ($i % 8)).', Karachi',
                'balance' => $i % 3 === 0 ? rand(1000, 15000) : 0,
            ]));
        }
        return $out;
    }

    private function suppliers(): \Illuminate\Support\Collection
    {
        $out = collect();
        for ($i = 1; $i <= 16; $i++) {
            $out->push(Supplier::create([
                'name' => 'Supplier '.$this->names[array_rand($this->names)],
                'phone' => $this->phone(),
                'email' => 'supplier'.$i.self::DEMO_EMAIL,
                'address' => 'Shop '.$i.', Karachi',
                'payable' => $i % 2 === 0 ? rand(2000, 30000) : 0,
            ]));
        }
        return $out;
    }

    private function sale($branch, $user, $products, $customers, int $i): void
    {
        $count = rand(1, 4);
        $picked = $products->random(min($count, $products->count()));
        $subtotal = 0.0;
        $lines = [];
        foreach ($picked as $p) {
            $qty = rand(1, 3);
            $line = round($p->selling_price * $qty, 2);
            $subtotal += $line;
            $lines[] = [$p, $qty, $line];
        }
        $taxRate = 0.0875;
        $tax = round($subtotal * $taxRate, 2);
        $total = round($subtotal + $tax, 2);
        $customer = $i % 4 === 0 ? $customers->random() : null;

        // Derive the next number from the global max so demo orders never
        // collide with genuine orders already in the database.
        $this->nextOrderNum ??= ((int) substr((string) PosOrder::orderByDesc('id')->value('order_number'), 4)) + 1;
        $num = $this->nextOrderNum++;
        $order = PosOrder::create([
            'order_number' => 'POS-'.$num,
            'client_ref' => 'DEMO-'.$num,
            'user_id' => $user->id,
            'customer_id' => $customer?->id,
            'branch_id' => $branch->id,
            'subtotal' => $subtotal,
            'tax' => $tax,
            'discount_amount' => 0,
            'total' => $total,
            'paid_amount' => $total,
            'credit_amount' => 0,
            'payment_method' => ['cash', 'card', 'mobile'][array_rand(['cash', 'card', 'mobile'])],
            'currency' => 'PKR',
            'status' => 'paid',
            'created_at' => now()->subDays(rand(0, 30))->subMinutes(rand(0, 800)),
            'updated_at' => now(),
        ]);
        foreach ($lines as [$p, $qty, $line]) {
            PosOrderItem::create([
                'pos_order_id' => $order->id,
                'product_id' => $p->id,
                'product_name' => $p->name,
                'unit_price' => $p->selling_price,
                'quantity' => $qty,
                'line_total' => $line,
            ]);
            $p->decrement('stock_quantity', $qty);
        }
    }

    private function purchase($branch, $user, $suppliers, $products, int $i): void
    {
        $supplier = $suppliers->random();
        $count = rand(1, 3);
        $picked = $products->random(min($count, $products->count()));
        $total = 0.0;
        foreach ($picked as $p) {
            $qty = rand(10, 50);
            $total += round($p->purchase_price * $qty, 2);
        }
        Purchase::create([
            'supplier_id' => $supplier->id,
            'user_id' => $user->id,
            'reference' => 'DEMO-PUR-'.$i,
            'notes' => 'DEMO purchase',
            'subtotal' => $total,
            'tax' => 0,
            'total' => $total,
            'paid_amount' => $total,
            'credit_amount' => 0,
            'status' => 'received',
            'purchase_date' => now()->subDays(rand(0, 30))->toDateString(),
        ]);
    }

    private function stockMovements($user, $products): void
    {
        $types = ['adjustment', 'restock', 'sale', 'refund', 'purchase', 'production'];
        for ($i = 1; $i <= 32; $i++) {
            $p = $products->random();
            $change = rand(-20, 40);
            if ($change === 0) {
                $change = 5;
            }
            StockAdjustment::create([
                'product_id' => $p->id,
                'user_id' => $user->id,
                'type' => $types[array_rand($types)],
                'quantity_change' => $change,
                'stock_before' => max(0, $p->stock_quantity),
                'stock_after' => max(0, $p->stock_quantity + $change),
                'reason' => 'DEMO-Movement-'.$i,
            ]);
        }
    }

    private function phone(): string
    {
        return '+92'.rand(300, 349).''.rand(1000000, 9999999);
    }
}
