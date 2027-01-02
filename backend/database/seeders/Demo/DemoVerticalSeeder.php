<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Additive, idempotent vertical enrichment for retail, grocery, restaurant,
 * bakery, medical and hotel. Rows are matched on natural keys (SKU, batch
 * number, order number, room number, email) so reruns never duplicate data and
 * existing/QA records are never touched.
 */
class DemoVerticalSeeder
{
    use DemoSeedHelpers;

    public function seed(): array
    {
        $stats = [];
        foreach ([
            'retail' => 'seedRetail',
            'grocery' => 'seedGrocery',
            'restaurant' => 'seedRestaurant',
            'bakery' => 'seedBakery',
            'medical' => 'seedMedical',
            'hotel' => 'seedHotel',
        ] as $type => $method) {
            DB::transaction(fn () => $this->{$method}());
            $stats[$type] = 'ok';
        }

        return $stats;
    }

    // ---------------------------------------------------------------------
    //  Retail
    // ---------------------------------------------------------------------

    private function seedRetail(): void
    {
        $type = 'retail';
        $admin = $this->adminId($type);
        $products = $this->seededProducts($type, 'RTL')->values();
        $customers = $this->customersOf($type);
        $branch = $this->branchId();
        $branch2 = $this->secondBranchId();

        $brandIds = [];
        foreach (['National Foods', 'Tapal Tea', 'Nestlé Pakistan', 'Unilever Pakistan', 'Shan Foods', 'PepsiCo Pakistan', 'Engro Foods', 'Hilal Foods'] as $name) {
            $brandIds[] = $this->ensureBrand($name);
        }
        foreach ($products as $i => $p) {
            if (! $p->brand_id) {
                DB::table('products')->where('id', $p->id)->update(['brand_id' => $brandIds[$i % count($brandIds)]]);
            }
        }

        // Pack-size variants for the first 10 products.
        foreach ($products->take(10)->values() as $i => $p) {
            foreach ([['Regular Pack', 1.0, 40], ['Family Pack', 1.85, 24]] as $j => [$label, $mult, $stock]) {
                $this->ensure('product_variants', ['product_id' => $p->id, 'name' => $label], [
                    'sku' => $p->sku.'-'.($j === 0 ? 'REG' : 'FAM'),
                    'barcode' => '31'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT).str_pad((string) ($j + 1), 5, '0', STR_PAD_LEFT),
                    'price' => round((float) $p->selling_price * $mult, 2),
                    'purchase_price' => round((float) $p->purchase_price * $mult, 2),
                    'stock_quantity' => $stock,
                    'is_active' => true,
                ]);
            }
        }

        // Wholesale price tiers + bulk discounts.
        foreach ($products->slice(10, 10)->values() as $p) {
            $this->ensure('product_price_tiers', ['product_id' => $p->id, 'price_level' => 'wholesale', 'min_quantity' => 6], [
                'unit_price' => round((float) $p->selling_price * 0.9, 2),
                'discount_percent' => 10,
                'valid_from' => now()->subDays(10)->toDateString(),
                'valid_to' => now()->addMonths(3)->toDateString(),
                'is_active' => true,
                'business_type' => $type,
            ]);
        }
        foreach ([[$products[0], 'Buy 10 Get 5% Off', 10, 5], [$products[1], 'Buy 24 Get 10% Off', 24, 10]] as [$p, $name, $minQty, $pct]) {
            $this->ensure('bulk_discounts', ['name' => $name, 'business_type' => $type], [
                'product_id' => $p->id,
                'min_quantity' => $minQty,
                'discount_percent' => $pct,
                'valid_from' => now()->subDays(10)->toDateString(),
                'valid_to' => now()->addMonths(2)->toDateString(),
                'is_active' => true,
            ]);
        }

        // Customer-specific price lists.
        foreach ($customers->take(2)->values() as $i => $c) {
            $p = $products[2 + $i];
            $this->ensure('customer_price_lists', ['customer_id' => $c->id, 'product_id' => $p->id], [
                'unit_price' => round((float) $p->selling_price * 0.95, 2),
                'discount_percent' => 5,
                'min_quantity' => 1,
                'valid_from' => now()->subDays(10)->toDateString(),
                'valid_to' => now()->addMonths(3)->toDateString(),
                'is_active' => true,
            ]);
        }

        // Sales returns linked to real seeded POS orders.
        $orders = DB::table('pos_orders')->where('business_type', $type)->orderBy('id')->take(2)->get();
        foreach ([1, 2] as $n) {
            $order = $orders[$n - 1] ?? null;
            $product = $products[20 + $n];
            $price = (float) $product->selling_price;
            $returnId = $this->ensure('sales_returns', ['return_number' => 'SR-RTL-000'.$n], [
                'customer_id' => $order->customer_id ?? $customers->first()->id,
                'pos_order_id' => $order->id ?? null,
                'return_date' => now()->subDays($n + 1)->toDateString(),
                'reason' => $n === 1 ? 'Damaged packaging' : 'Customer changed mind',
                'subtotal' => $price,
                'total' => $price,
                'restock' => true,
                'refund_method' => $n === 1 ? 'cash' : 'card',
                'status' => 'completed',
                'notes' => 'Demo return',
                'business_type' => $type,
                'created_by' => $admin,
            ]);
            $this->ensure('sales_return_items', ['sales_return_id' => $returnId, 'product_id' => $product->id], [
                'quantity' => 1,
                'unit_price' => $price,
                'line_total' => $price,
                'restock' => true,
            ]);
        }

        // Inter-branch stock transfers.
        foreach ([1, 2] as $n) {
            $p = $products[30 + $n];
            $this->ensure('stock_transfers', ['product_id' => $p->id, 'from_branch_id' => $branch, 'to_branch_id' => $branch2, 'notes' => 'Demo transfer #'.$n], [
                'quantity' => 10 + $n * 5,
                'user_id' => $admin,
            ]);
        }

        $this->seedServiceProducts($type, 'RTL', 'Store Services & Packages', [
            ['RTL-SVC-001', 'Gift Wrapping Service', 200, 'svc', 'In-store gift wrapping with ribbon and card.'],
            ['RTL-SVC-002', 'Home Delivery Service', 350, 'svc', 'Same-day home delivery within Karachi city limits.'],
        ], [
            ['RTL-PKG-001', 'Gift Hamper Package', 3500, 'pkg', 'Assorted snacks, dry fruits and a gift item in a presentation box.'],
            ['RTL-PKG-002', 'Monthly Essentials Bundle', 5500, 'pkg', 'Household and grocery essentials bundle for a family of four.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  Grocery
    // ---------------------------------------------------------------------

    private function seedGrocery(): void
    {
        $type = 'grocery';
        $admin = $this->adminId($type);
        $products = $this->seededProducts($type, 'GRC')->values();
        $suppliers = $this->suppliersOf($type);
        $branch = $this->branchId();
        $branch2 = $this->secondBranchId();

        // Perishable batches with expiry dates (some near expiry for alerts).
        $expiries = [18, 40, 75, 120, 180, 240, 300, 365, 45, 210];
        foreach ($products->take(10)->values() as $i => $p) {
            $batchNo = 'GRC-B-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
            $this->ensure('product_batches', ['batch_number' => $batchNo], [
                'product_id' => $p->id,
                'branch_id' => $branch,
                'supplier_id' => $suppliers[$i % max(1, $suppliers->count())]->id ?? null,
                'expiry_date' => now()->addDays($expiries[$i])->toDateString(),
                'manufacturing_date' => now()->subDays(20 + $i)->toDateString(),
                'cost_price' => $p->purchase_price,
                'selling_price' => $p->selling_price,
                'storage_requirement' => $i % 3 === 0 ? 'chilled' : 'ambient',
                'requires_cold_chain' => $i % 3 === 0,
                'location' => 'Aisle '.chr(65 + ($i % 5)),
                'quantity' => 24 + $i * 6,
                'received_at' => now()->subDays(15)->toDateTimeString(),
            ]);
        }

        // Wastage entries for expired/spoiled stock.
        $batches = DB::table('product_batches')->whereIn('product_id', $products->take(10)->pluck('id'))->orderBy('id')->take(2)->get();
        foreach ($batches as $i => $batch) {
            $p = $products->firstWhere('id', $batch->product_id);
            $qty = 2 + $i;
            $this->ensure('wastages', ['product_id' => $batch->product_id, 'batch_number' => $batch->batch_number], [
                'batch_id' => $batch->id,
                'quantity' => $qty,
                'reason' => $i === 0 ? 'Expired stock' : 'Damaged in handling',
                'spoilage_type' => $i === 0 ? 'expiry' : 'damage',
                'value' => round($qty * (float) $p->purchase_price, 2),
                'entry_date' => now()->subDays(2 + $i)->toDateString(),
                'notes' => 'Demo wastage entry',
                'business_type' => $type,
                'entered_by' => $admin,
            ]);
        }

        // Bulk discounts + price tiers.
        foreach ($products->slice(10, 2)->values() as $i => $p) {
            $this->ensure('bulk_discounts', ['name' => 'Grocery Bulk Offer '.($i + 1), 'business_type' => $type], [
                'product_id' => $p->id,
                'min_quantity' => 12 + $i * 12,
                'discount_percent' => 5 + $i * 5,
                'valid_from' => now()->subDays(10)->toDateString(),
                'valid_to' => now()->addMonths(2)->toDateString(),
                'is_active' => true,
            ]);
        }
        foreach ($products->slice(12, 2)->values() as $p) {
            $this->ensure('product_price_tiers', ['product_id' => $p->id, 'price_level' => 'wholesale', 'min_quantity' => 12], [
                'unit_price' => round((float) $p->selling_price * 0.92, 2),
                'discount_percent' => 8,
                'valid_from' => now()->subDays(10)->toDateString(),
                'valid_to' => now()->addMonths(3)->toDateString(),
                'is_active' => true,
                'business_type' => $type,
            ]);
        }

        // Grocery bundles (monthly kitchen bundle, iftar bundle).
        $bundles = [
            ['GRC-BND-001', 'Monthly Kitchen Bundle', $products->slice(14, 3)->values()],
            ['GRC-BND-002', 'Breakfast Starter Bundle', $products->slice(17, 3)->values()],
        ];
        foreach ($bundles as [$sku, $name, $items]) {
            $price = round($items->sum(fn ($p) => (float) $p->selling_price) * 0.9, 2);
            $bundleId = $this->ensure('grocery_bundles', ['sku' => $sku], [
                'name' => $name,
                'price' => $price,
                'business_type' => $type,
                'is_active' => true,
                'notes' => 'Demo bundle — 10% saving vs individual items',
            ]);
            foreach ($items as $p) {
                $this->ensure('grocery_bundle_items', ['grocery_bundle_id' => $bundleId, 'product_id' => $p->id], ['quantity' => 1]);
            }
        }

        // Inter-branch transfers.
        foreach ([1, 2] as $n) {
            $p = $products[20 + $n];
            $this->ensure('stock_transfers', ['product_id' => $p->id, 'from_branch_id' => $branch, 'to_branch_id' => $branch2, 'notes' => 'Grocery demo transfer #'.$n], [
                'quantity' => 8 + $n * 4,
                'user_id' => $admin,
            ]);
        }

        $this->seedServiceProducts($type, 'GRC', 'Grocery Services & Packages', [
            ['GRC-SVC-001', 'Home Delivery Service', 250, 'svc', 'Same-day grocery delivery within Karachi city limits.'],
            ['GRC-SVC-002', 'Gift Wrapping Service', 150, 'svc', 'Gift wrapping for hampers and gift boxes.'],
        ], [
            ['GRC-PKG-001', 'Monthly Family Grocery Bundle', 8500, 'pkg', 'Rice, atta, oil, sugar, tea, daal and spices for a family of four.'],
            ['GRC-PKG-002', 'Ramadan Ration Package', 12000, 'pkg', 'Complete monthly ration package for a family of six.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  Restaurant
    // ---------------------------------------------------------------------

    private function seedRestaurant(): void
    {
        $type = 'restaurant';
        $admin = $this->adminId($type);
        $branch = $this->branchId();

        $this->seedServiceProducts($type, 'RST', 'Services & Events', [
            ['RST-SVC-001', 'Private Hall Booking (per event)', 25000, 'svc', 'Dedicated hall booking for private family or corporate events.'],
            ['RST-SVC-002', 'Event Catering Service (per head)', 1800, 'pax', 'Full-service event catering with buffet setup and service staff.'],
        ], [
            ['RST-PKG-001', 'Family Feast Package (4 persons)', 4200, 'pkg', '2 BBQ platters, 4 naan, 2 drinks and dessert for four.'],
            ['RST-PKG-002', 'Corporate Lunch Package (per 10 persons)', 12000, 'pkg', 'Buffet lunch for ten: rice, karahi, daal, bread, salad and drinks.'],
        ]);

        // Happy-hour promotions.
        foreach ([
            ['Weekday Happy Hour', 'Mon-Fri', '15:00', '18:00', 15],
            ['Late Night Snack Deal', 'Thu-Sat', '22:00', '23:59', 10],
        ] as [$name, $days, $from, $to, $pct]) {
            $this->ensure('happy_hours', ['name' => $name, 'business_type' => $type], [
                'days' => $days,
                'start_time' => $from,
                'end_time' => $to,
                'discount_type' => 'percent',
                'discount_value' => $pct,
                'is_active' => true,
                'sort_order' => 0,
            ]);
        }

        // Two additional table reservations.
        $tables = DB::table('restaurant_tables')->orderBy('id')->take(2)->get();
        foreach ($tables as $i => $table) {
            $this->ensure('restaurant_reservations', ['guest_name' => ['Imran Sheikh', 'Nida Farooq'][$i], 'restaurant_table_id' => $table->id, 'reserved_at' => now()->addDays($i + 1)->setTime(20, 0)], [
                'business_type' => $type,
                'guest_phone' => $this->seedPhone(900 + $i),
                'guests_count' => 4,
                'deposit_amount' => 2000,
                'deposit_paid' => true,
                'deposit_method' => 'cash',
                'status' => 'reserved',
                'notes' => 'Demo reservation',
                'created_by' => $admin,
            ]);
        }
    }

    // ---------------------------------------------------------------------
    //  Bakery
    // ---------------------------------------------------------------------

    private function seedBakery(): void
    {
        $type = 'bakery';
        $admin = $this->adminId($type);
        $products = $this->seededProducts($type, 'BAK');
        $customers = $this->customersOf($type);

        // Custom cake orders across the fulfilment pipeline.
        $cakes = [
            ['CO-BAK-0001', 'Chocolate Fudge Cake', '2 lb', 'Chocolate Ganache', 'Chocolate curls', 1.0, 'Happy Birthday Ali', 'delivery', 'new', 2400, 1000, 3],
            ['CO-BAK-0002', 'Red Velvet Cake', '3 lb', 'Cream Cheese', 'Fresh strawberries', 1.5, 'Congratulations!', 'pickup', 'in_production', 4200, 1500, 5],
            ['CO-BAK-0003', 'Vanilla Cake', '1 lb', 'Vanilla Buttercream', 'Sprinkles', 0.5, 'Happy Anniversary', 'pickup', 'ready', 950, 950, 1],
            ['CO-BAK-0004', 'Black Forest Cake', '2 lb', 'Cherry Cream', 'Cherries and chocolate shavings', 1.0, 'Happy Birthday Sara', 'delivery', 'delivered', 3000, 3000, 2],
        ];
        foreach ($cakes as $i => [$orderNo, $flavour, $size, $filling, $toppings, $kg, $msg, $fulfilment, $status, $total, $advance, $days]) {
            $c = $customers[$i % max(1, $customers->count())];
            $this->ensure('cake_orders', ['order_number' => $orderNo], [
                'customer_id' => $c->id ?? null,
                'customer_name' => $c->name ?? 'Walk-in Customer',
                'customer_phone' => $c->phone ?? $this->seedPhone(800 + $i),
                'flavour' => $flavour,
                'size' => $size,
                'filling' => $filling,
                'toppings' => $toppings,
                'decoration_instructions' => 'Keep decoration simple and elegant; write message in chocolate.',
                'weight_kg' => $kg,
                'cake_message' => $msg,
                'fulfilment' => $fulfilment,
                'delivery_date' => now()->addDays($days)->toDateString(),
                'delivery_time' => '17:00:00',
                'delivery_address' => $fulfilment === 'delivery' ? 'House 12, Block 6, Gulshan-e-Iqbal, Karachi' : null,
                'scheduled_for' => now()->addDays($days)->setTime(17, 0),
                'is_wholesale' => false,
                'status' => $status,
                'total_price' => $total,
                'advance_paid' => $advance,
                'balance_due' => max(0, $total - $advance),
                'notes' => 'Demo custom cake order',
                'business_type' => $type,
                'created_by' => $admin,
            ]);
        }

        // Production batches tied to real recipes.
        foreach (['BAK-0011', 'BAK-0012', 'BAK-0021', 'BAK-0081'] as $i => $sku) {
            $p = $products->get($sku);
            if (! $p) {
                continue;
            }
            $recipe = DB::table('recipes')->where('product_id', $p->id)->first();
            if (! $recipe) {
                continue;
            }
            $qty = [20, 12, 30, 10][$i];
            $cost = round((float) $recipe->cost * $qty, 2);
            $this->ensure('production_batches', ['batch_number' => 'PB-BAK-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT)], [
                'recipe_id' => $recipe->id,
                'expiry_date' => now()->addDays(2 + $i)->toDateString(),
                'qty_produced' => $qty,
                'actual_yield' => $qty,
                'cost' => $cost,
                'unit_cost' => round($cost / max(1, $qty), 2),
                'yield_percent' => 95,
                'waste_percent' => 5,
                'status' => 'completed',
                'produced_by' => $admin,
                'produced_at' => now()->subDays(1)->setTime(7, 30),
            ]);
        }

        // Same-day discount rules.
        foreach ([[20, 25], [21, 35]] as [$hour, $pct]) {
            $this->ensure('bakery_discount_rules', ['business_type' => $type, 'discount_percent' => $pct], [
                'product_id' => null,
                'applies_after_time' => sprintf('%02d:00:00', $hour),
                'applies_until_time' => '23:59:00',
                'is_auto' => true,
                'is_active' => true,
            ]);
        }

        $this->seedServiceProducts($type, 'BAK', 'Services & Packages', [
            ['BAK-SVC-001', 'Custom Cake Design Consultation', 500, 'svc', 'One-on-one consultation with our cake decorator to plan a custom design.'],
            ['BAK-SVC-002', 'Cake Delivery & Setup Service', 1500, 'svc', 'Same-day delivery and on-site cake setup within Karachi.'],
        ], [
            ['BAK-PKG-001', 'Birthday Party Cake Package (2kg + 12 Cupcakes)', 4500, 'pkg', '2kg flavour cake, 12 decorated cupcakes, candles and party topper.'],
            ['BAK-PKG-002', 'Corporate Gift Hamper Package', 6000, 'pkg', 'Premium hamper with assorted cookies, brownies, rusk and a gift cake.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  Medical / pharmacy
    // ---------------------------------------------------------------------

    private function seedMedical(): void
    {
        $type = 'medical';
        $admin = $this->adminId($type);
        $pharmacist = $this->demoUserId($type, 'pharmacist') ?? $admin;
        $doctorUser = $this->demoUserId($type, 'doctor');
        $products = $this->seededProducts($type, 'MED')->values();
        $suppliers = $this->suppliersOf($type);
        $customers = $this->customersOf($type);
        $branch = $this->branchId();

        // Doctors (fictional).
        $doctors = [
            ['Dr. Fahad Hussain', 'PMC-48211', 'General Medicine', 'MarcoPolo Clinic, Karachi'],
            ['Dr. Sana Imtiaz', 'PMC-51387', 'Gynecology', 'MarcoPolo Clinic, Karachi'],
            ['Dr. Bilal Anwar', 'PMC-39420', 'Cardiology', 'Heart Care Hospital, Karachi'],
            ['Dr. Maria Aslam', 'PMC-55872', 'Pediatrics', 'Children Care Clinic, Karachi'],
        ];
        $doctorIds = [];
        foreach ($doctors as $i => [$name, $reg, $spec, $hospital]) {
            $doctorIds[] = $this->ensure('doctors', ['registration_no' => $reg], [
                'name' => $name,
                'specialization' => $spec,
                'hospital' => $hospital,
                'phone' => $this->seedPhone(700 + $i),
                'email' => 'doctor'.($i + 1).'.medical@demo.marcopolo.pk',
                'address' => 'Karachi, Pakistan',
                'status' => 'active',
                'business_type' => $type,
            ]);
        }

        // Fictional demo patients only.
        $patients = [
            ['Ayesha Khan', 'F', 32, 'O+', 'Penicillin', 'Hypertension — on Amlodipine 5mg', 'Gulshan-e-Iqbal, Karachi'],
            ['Muhammad Usman', 'M', 45, 'B+', 'None', 'Type 2 Diabetes — on Metformin', 'Johar Town, Karachi'],
            ['Fatima Noor', 'F', 28, 'A-', 'Sulfa drugs', 'Seasonal allergies', 'DHA Phase 5, Karachi'],
            ['Ali Hassan', 'M', 61, 'AB+', 'None', 'Hyperlipidemia — on Atorvastatin', 'North Nazimabad, Karachi'],
            ['Zainab Bibi', 'F', 54, 'O-', 'Aspirin', 'Osteoarthritis', 'Saddar, Karachi'],
            ['Hamza Sheikh', 'M', 19, 'A+', 'None', 'No chronic conditions', 'Malir, Karachi'],
            ['Sadia Javed', 'F', 37, 'B-', 'None', 'Migraine', 'Clifton, Karachi'],
            ['Rashid Mahmood', 'M', 50, 'O+', 'None', 'Asthma — uses inhaler', 'Landhi, Karachi'],
        ];
        $patientIds = [];
        foreach ($patients as $i => [$name, $gender, $age, $blood, $allergies, $notes, $address]) {
            $patientIds[] = $this->ensure('patients', ['name' => $name, 'phone' => $this->seedPhone(600 + $i)], [
                'email' => 'patient'.($i + 1).'.medical@demo.marcopolo.pk',
                'dob' => now()->subYears($age)->subMonths($i * 3)->toDateString(),
                'age' => $age,
                'gender' => $gender,
                'address' => $address,
                'allergies' => $allergies,
                'medical_notes' => $notes,
                'blood_group' => $blood,
                'emergency_contact' => $this->seedPhone(650 + $i),
                'business_type' => $type,
            ]);
        }

        // Prescriptions linked to patients/doctors.
        $rx = [
            ['pending', 0, [0, 0], 2],
            ['verified', 1, [2, 1], 4],
            ['dispensed', 1, [4, 2], 1],
            ['dispensed', 1, [6, 3], 6],
        ];
        foreach ($rx as $i => [$status, $verified, [$pIdx, $dIdx], $daysAgo]) {
            $patient = $patients[$pIdx];
            $items = [];
            $total = 0.0;
            foreach ($products->slice($i * 3, 2)->values() as $k => $p) {
                $qty = 1 + $k;
                $price = (float) $p->selling_price;
                $items[] = ['product_id' => $p->id, 'name' => $p->name, 'quantity' => $qty, 'price' => $price];
                $total += $price * $qty;
            }
            $this->ensure('prescriptions', ['patient_id' => $patientIds[$pIdx], 'issued_date' => now()->subDays($daysAgo)->toDateString()], [
                'patient_name' => $patient[0],
                'patient_phone' => $this->seedPhone(600 + $pIdx),
                'patient_age' => $patient[2],
                'doctor_name' => $doctors[$dIdx][0],
                'doctor_id' => $doctorIds[$dIdx],
                'note' => 'Take after meals. Complete the prescribed course.',
                'issued_date' => now()->subDays($daysAgo)->toDateString(),
                'valid_until' => now()->addDays(30 - $daysAgo)->toDateString(),
                'refills_authorized' => 1,
                'refills_used' => 0,
                'is_repeat_allowed' => true,
                'items' => json_encode($items),
                'total' => round($total, 2),
                'user_id' => $admin,
                'status' => $status,
                'verification_status' => $verified ? 'verified' : 'pending',
                'verified_at' => $verified ? now()->subDays($daysAgo) : null,
                'verified_by' => $verified ? $pharmacist : null,
                'pharmacist_id' => $verified ? $pharmacist : null,
                'business_type' => $type,
            ]);
        }

        // Medicine batches with expiry (near-expiry rows drive expiry alerts).
        $expiryDays = [20, 45, 90, 150, 240, 330, 400, 480, 30, 210];
        foreach ($products->take(10)->values() as $i => $p) {
            $batchNo = 'MED-B-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
            $this->ensure('product_batches', ['batch_number' => $batchNo], [
                'product_id' => $p->id,
                'branch_id' => $branch,
                'supplier_id' => $suppliers[$i % max(1, $suppliers->count())]->id ?? null,
                'expiry_date' => now()->addDays($expiryDays[$i])->toDateString(),
                'manufacturing_date' => now()->subMonths(8)->toDateString(),
                'cost_price' => $p->purchase_price,
                'selling_price' => $p->selling_price,
                'storage_requirement' => 'cool_dry',
                'requires_cold_chain' => str_contains($p->name, 'Insulin'),
                'location' => 'Rack '.($i + 1),
                'quantity' => 40 + $i * 8,
                'received_at' => now()->subDays(20)->toDateTimeString(),
            ]);
        }

        // Selling units (strip → box of 10).
        $boxId = (int) DB::table('units')->where('symbol', 'box')->value('id');
        foreach ($products->slice(10, 6)->values() as $p) {
            if ($boxId) {
                $this->ensure('product_units', ['product_id' => $p->id, 'unit_id' => $boxId], [
                    'conversion_factor' => 10,
                    'price' => round((float) $p->selling_price * 9, 2),
                    'is_default' => false,
                ]);
            }
        }

        // Generic medicines / dosage forms / active ingredients.
        $generics = ['Paracetamol', 'Amoxicillin', 'Omeprazole', 'Metformin'];
        $forms = ['Tablet', 'Capsule', 'Syrup', 'Injection'];
        $genericIds = $formIds = $ingredientIds = [];
        foreach ($generics as $g) {
            $genericIds[$g] = $this->ensure('generic_medicines', ['name' => $g, 'business_type' => $type], [
                'slug' => Str::slug($g).'-medical',
                'description' => 'Generic medicine: '.$g,
            ]);
            $ingredientIds[$g] = $this->ensure('active_ingredients', ['name' => $g, 'business_type' => $type], [
                'description' => 'Active pharmaceutical ingredient: '.$g,
            ]);
        }
        foreach ($forms as $f) {
            $formIds[$f] = $this->ensure('dosage_forms', ['name' => $f, 'business_type' => $type], ['description' => $f.' dosage form']);
        }
        $link = [0 => ['Paracetamol', 'Tablet'], 10 => ['Amoxicillin', 'Capsule'], 20 => ['Omeprazole', 'Capsule'], 50 => ['Metformin', 'Tablet']];
        foreach ($link as $idx => [$g, $f]) {
            $p = $products[$idx] ?? null;
            if ($p) {
                DB::table('products')->where('id', $p->id)->update([
                    'generic_name' => $g,
                    'generic_medicine_id' => $genericIds[$g],
                    'active_ingredient_id' => $ingredientIds[$g],
                    'dosage_form_id' => $formIds[$f],
                    'prescription_required' => in_array($g, ['Amoxicillin', 'Metformin'], true),
                ]);
            }
        }

        // Medicine returns.
        foreach ([1, 2] as $n) {
            $this->ensure('medicine_returns', ['return_number' => 'MR-MED-000'.$n], [
                'customer_id' => $customers[$n]->id ?? $customers->first()->id,
                'reason' => $n === 1 ? 'Wrong medicine dispensed' : 'Sealed pack returned',
                'total' => $n === 1 ? 450 : 950,
                'status' => 'completed',
                'business_type' => $type,
                'created_by' => $admin,
            ]);
        }

        $this->seedServiceProducts($type, 'MED', 'Health Services & Packages', [
            ['MED-SVC-001', 'Doctor Consultation', 1000, 'svc', 'General physician consultation (15–20 minutes).'],
            ['MED-SVC-002', 'Blood Pressure & Sugar Screening', 500, 'svc', 'On-site blood pressure and random blood sugar check.'],
        ], [
            ['MED-PKG-001', 'Basic Health Checkup Package', 3500, 'pkg', 'CBC, blood sugar, blood pressure, BMI and physician review.'],
            ['MED-PKG-002', 'Diabetes Care Package', 5500, 'pkg', 'HbA1c, fasting glucose, lipid profile, BP check and diet counselling.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  Hotel
    // ---------------------------------------------------------------------

    private function seedHotel(): void
    {
        $type = 'hotel';
        $admin = $this->adminId($type);
        $housekeeping = $this->demoUserId($type, 'housekeeping_supervisor') ?? $admin;
        $staff = $this->demoUserId($type, 'staff1') ?? $admin;
        $accountant = $this->demoUserId($type, 'accountant') ?? $admin;

        // Additional rooms.
        $rooms = [
            ['401', '4th', 'Deluxe', 18000, 'available'],
            ['402', '4th', 'Family Suite', 35000, 'available'],
            ['403', '4th', 'Executive', 25000, 'cleaning'],
            ['404', '4th', 'Presidential Suite', 80000, 'available'],
        ];
        $roomIds = [];
        foreach ($rooms as $i => [$number, $floor, $roomType, $rate, $status]) {
            $roomIds[] = $this->ensure('hotel_rooms', ['number' => $number], [
                'floor' => $floor,
                'type' => $roomType,
                'description' => $roomType.' room with king bed, smart TV, mini bar and city view.',
                'rate_per_night' => $rate,
                'extra_bed_charge' => 2500,
                'extra_person_charge' => 1500,
                'tax_rate' => 0,
                'status' => $status,
                'is_active' => true,
            ]);
        }
        $allRooms = DB::table('hotel_rooms')->where('is_active', true)->orderBy('id')->get();

        // Packages.
        $packages = [
            ['Honeymoon Package', 'Deluxe', 22000, 'Deluxe room, rose-petal setup, breakfast for two, late checkout and airport pickup.'],
            ['Weekend Family Getaway', 'Family Suite', 38000, 'Family suite, breakfast for four, swimming pool access and kids welcome kit.'],
            ['Corporate Stay Package', 'Executive', 23000, 'Executive room, breakfast, airport transfer, laundry allowance and meeting-room discount.'],
        ];
        $packageIds = [];
        foreach ($packages as [$name, $roomType, $price, $desc]) {
            $packageIds[] = $this->ensure('hotel_packages', ['name' => $name], [
                'description' => $desc,
                'includes' => json_encode(['room' => $roomType, 'breakfast' => true, 'transfer' => true]),
                'room_type' => $roomType,
                'rate_type' => 'per_night',
                'price' => $price,
                'valid_from' => now()->subMonths(1)->toDateString(),
                'valid_to' => now()->addMonths(6)->toDateString(),
                'is_active' => true,
                'notes' => 'Demo package',
                'created_by' => $admin,
            ]);
        }

        // Corporate accounts.
        $corporate = [
            ['Askari Bank Limited', 'Imran Baig', 500000, 10, 30],
            ['Systems Limited', 'Hina Rizvi', 750000, 15, 30],
        ];
        $corpIds = [];
        foreach ($corporate as $i => [$name, $contact, $limit, $discount, $terms]) {
            $corpIds[] = $this->ensure('hotel_corporate_accounts', ['name' => $name], [
                'contact_person' => $contact,
                'phone' => $this->seedPhone(500 + $i),
                'email' => 'corporate'.($i + 1).'.hotel@demo.marcopolo.pk',
                'address' => 'Karachi, Pakistan',
                'credit_limit' => $limit,
                'discount_pct' => $discount,
                'payment_terms_days' => $terms,
                'is_active' => true,
                'notes' => 'Negotiated corporate rate',
                'created_by' => $admin,
            ]);
        }

        // Seasonal rate rules.
        foreach ([
            ['Weekend Premium', 'Deluxe', 2, 1, 21000],
            ['Eid Holiday Rate', 'Executive', 12, 4, 29500],
        ] as [$name, $roomType, $startIn, $endIn, $rate]) {
            $this->ensure('hotel_rate_rules', ['notes' => 'Demo rule: '.$name, 'business_type' => $type], [
                'room_id' => null,
                'room_type' => $roomType,
                'start_date' => now()->addDays($startIn)->toDateString(),
                'end_date' => now()->addDays($startIn + 2)->toDateString(),
                'rate' => $rate,
                'priority' => $endIn,
                'is_active' => true,
                'created_by' => $admin,
            ]);
        }

        // Guests (fictional).
        $guests = [
            ['Ahmed Raza', '42101-1234567-1', 'Karachi'],
            ['Sara Khan', '42201-7654321-2', 'Lahore'],
            ['Usman Tariq', '42301-1122334-3', 'Islamabad'],
            ['Hina Shah', '42101-9988776-4', 'Karachi'],
            ['Bilal Ahmed', '42501-5566778-5', 'Hyderabad'],
            ['Maryam Ali', '42101-4433221-6', 'Karachi'],
        ];
        $guestIds = [];
        foreach ($guests as $i => [$name, $cnic, $city]) {
            $guestIds[] = $this->ensure('hotel_guests', ['name' => $name, 'phone' => $this->seedPhone(400 + $i)], [
                'email' => 'guest'.($i + 1).'.hotel@demo.marcopolo.pk',
                'id_type' => 'CNIC',
                'id_number' => $cnic,
                'address' => $city.', Pakistan',
                'notes' => 'Demo guest',
                'business_type' => $type,
                'created_by' => $admin,
            ]);
        }

        // Reservations linked to guests, packages and corporate accounts.
        $reservations = [
            [0, 0, null, 'phone', null, 'reserved', 2],
            [1, 1, null, 'website', 0, 'checked_in', 1],
            [2, 2, 0, 'corporate', 2, 'checked_in', 0],
        ];
        $reservationIds = [];
        foreach ($reservations as $i => [$roomIdx, $guestIdx, $corpIdx, $channel, $pkgIdx, $status, $startedDaysAgo]) {
            $room = $allRooms[$roomIdx % max(1, $allRooms->count())];
            $nights = 3;
            $rate = (float) $room->rate_per_night;
            $total = $rate * $nights;
            $advance = round($total * 0.3, 2);
            $guest = $guests[$guestIdx];
            $reservationIds[] = $this->ensure('hotel_reservations', ['guest_name' => $guest[0], 'check_in' => now()->subDays($startedDaysAgo)->toDateString()], [
                'room_id' => $room->id,
                'guest_id' => $guestIds[$guestIdx],
                'corporate_account_id' => $corpIdx !== null ? $corpIds[$corpIdx] : null,
                'booking_channel' => $channel,
                'package_id' => $pkgIdx !== null ? $packageIds[$pkgIdx] : null,
                'guest_phone' => $this->seedPhone(400 + $guestIdx),
                'cnic_number' => $guest[1],
                'guests_count' => 2,
                'extra_beds' => 0,
                'check_in' => now()->subDays($startedDaysAgo)->toDateString(),
                'check_out' => now()->addDays($nights - $startedDaysAgo)->toDateString(),
                'rate' => $rate,
                'advance_paid' => $advance,
                'balance_due' => max(0, $total - $advance),
                'status' => $status,
            ]);
        }

        // Open folios with room-service / laundry charges.
        foreach (array_slice($reservationIds, 1, 2) as $i => $resId) {
            $res = DB::table('hotel_reservations')->where('id', $resId)->first();
            if (! $res) {
                continue;
            }
            $folioId = $this->ensure('hotel_folios', ['reservation_id' => $res->id], [
                'room_id' => $res->room_id,
                'guest_name' => $res->guest_name,
                'check_in' => $res->check_in,
                'check_out' => $res->check_out,
                'nights' => 3,
                'rate' => $res->rate,
                'amount' => (float) $res->rate * 3,
                'status' => 'open',
            ]);
            foreach ([['room_service', 'Club sandwich & coffee', 2, 900], ['laundry', 'Shirt pressing', 3, 150]] as $j => [$cat, $desc, $qty, $rate]) {
                $this->ensure('hotel_folio_items', ['folio_id' => $folioId, 'description' => $desc], [
                    'category' => $cat,
                    'quantity' => $qty,
                    'rate' => $rate,
                    'amount' => $qty * $rate,
                    'posted_by' => $admin,
                ]);
            }
        }

        // Housekeeping tasks.
        foreach ([
            [$roomIds[0], 'cleaning', 'normal', 'pending'],
            [$roomIds[1], 'deep_clean', 'high', 'in_progress'],
            [$roomIds[2], 'turndown', 'normal', 'done'],
            [$roomIds[3], 'linen_change', 'normal', 'pending'],
        ] as $i => [$roomId, $taskType, $priority, $status]) {
            $this->ensure('hotel_housekeeping_tasks', ['room_id' => $roomId, 'task_type' => $taskType, 'notes' => 'Demo task '.$i], [
                'assigned_to' => $housekeeping,
                'priority' => $priority,
                'status' => $status,
                'completed_at' => $status === 'done' ? now()->subHours(3) : null,
                'created_by' => $admin,
            ]);
        }

        // Maintenance requests.
        foreach ([
            [$roomIds[2], 'AC not cooling', 'HVAC', 'high', 'open'],
            [$allRooms[0]->id ?? $roomIds[0], 'Bathroom tap leaking', 'Plumbing', 'normal', 'in_progress'],
        ] as $i => [$roomId, $title, $category, $priority, $status]) {
            $this->ensure('hotel_maintenance_requests', ['room_id' => $roomId, 'title' => $title], [
                'category' => $category,
                'priority' => $priority,
                'status' => $status,
                'reported_by' => $admin,
                'assigned_to' => $staff,
                'notes' => 'Reported by front desk during demo walkthrough',
            ]);
        }

        // Closed night audits for the last two nights.
        foreach ([2, 1] as $daysAgo) {
            $date = now()->subDays($daysAgo)->toDateString();
            $roomRevenue = 142000 + $daysAgo * 4000;
            $extras = 18500 + $daysAgo * 1000;
            $totalRooms = max(8, $allRooms->count());
            $occupied = 6;
            $this->ensure('hotel_night_audits', ['business_date' => $date], [
                'status' => 'closed',
                'opened_by' => $admin,
                'closed_by' => $accountant,
                'opened_at' => now()->subDays($daysAgo)->setTime(23, 0),
                'closed_at' => now()->subDays($daysAgo - 1)->setTime(1, 0),
                'total_rooms' => $totalRooms,
                'occupied_rooms' => $occupied,
                'occupancy_rate' => round($occupied / $totalRooms * 100, 2),
                'arrivals' => 3,
                'departures' => 2,
                'no_shows' => 0,
                'checked_in' => 3,
                'room_revenue' => $roomRevenue,
                'extras_revenue' => $extras,
                'total_revenue' => $roomRevenue + $extras,
                'payments_total' => $roomRevenue + $extras - 12000,
                'outstanding_total' => 12000,
                'adr' => round($roomRevenue / $occupied, 2),
                'revpar' => round($roomRevenue / $totalRooms, 2),
                'notes' => 'Demo night audit',
            ]);
        }

        // Hotel service categories are non-stock services.
        DB::table('products')
            ->where('business_type', $type)
            ->whereIn('category_id', DB::table('categories')->where('business_type', $type)
                ->whereIn('name', ['Room Services', 'Banquet & Events', 'Laundry & Press', 'Spa & Wellness', 'Transport', 'Business Centre', 'Food & Beverage'])
                ->pluck('id'))
            ->update(['tracks_stock' => false]);
    }

    // ---------------------------------------------------------------------
    //  Shared: service / package products
    // ---------------------------------------------------------------------

    private function uniqueServiceBarcode(string $sku): string
    {
        $n = crc32($sku) % 10000000000;
        $candidate = '28'.str_pad((string) $n, 11, '0', STR_PAD_LEFT);
        $suffix = 0;
        while (DB::table('products')->where('barcode', $candidate)->exists()) {
            $suffix++;
            $candidate = '28'.str_pad((string) (($n + $suffix) % 10000000000), 11, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    /**
     * @param  array<int, array{0:string,1:string,2:float,3:string,4:string}>  $services
     * @param  array<int, array{0:string,1:string,2:float,3:string,4:string}>  $packages
     */
    private function seedServiceProducts(string $type, string $token, string $categoryName, array $services, array $packages): void
    {
        $categoryId = $this->ensure('categories', ['business_type' => $type, 'name' => $categoryName], [
            'slug' => Str::slug($categoryName).'-'.$token.'-services',
            'description' => 'Non-stock services and packages for '.$type.'.',
        ]);
        $units = DB::table('units')->pluck('id', 'symbol');

        foreach (array_merge($services, $packages) as $i => [$sku, $name, $price, $unit, $desc]) {
            $existing = Product::withTrashed()->where('sku', $sku)->first();
            if ($existing) {
                continue;
            }
            $p = new Product;
            $p->sku = $sku;
            $p->barcode = $this->uniqueServiceBarcode($sku);
            $p->category_id = $categoryId;
            $p->business_type = $type;
            $p->unit_id = $units[$unit] ?? $units['svc'] ?? $units['pc'] ?? null;
            $p->name = $name;
            $p->description = $desc;
            $p->purchase_price = 0;
            $p->selling_price = $price;
            $p->stock_quantity = 0;
            $p->tracks_stock = false;
            $p->is_active = true;
            $p->billing_type = 'service';
            $p->service_duration_minutes = 60;
            $p->save();
        }
    }
}
