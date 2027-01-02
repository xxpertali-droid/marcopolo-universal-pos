<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Additive, idempotent vertical enrichment for catering, wholesale, electronics,
 * garments and general services.
 */
class DemoVerticalExpansionSeeder
{
    use DemoSeedHelpers;

    public function seed(): array
    {
        $stats = [];
        foreach ([
            'catering' => 'seedCatering',
            'wholesale' => 'seedWholesale',
            'electronics' => 'seedElectronics',
            'garments' => 'seedGarments',
            'general' => 'seedGeneral',
        ] as $type => $method) {
            DB::transaction(fn () => $this->{$method}());
            $stats[$type] = 'ok';
        }

        return $stats;
    }

    // ---------------------------------------------------------------------
    //  Catering
    // ---------------------------------------------------------------------

    private function seedCatering(): void
    {
        $type = 'catering';
        $admin = $this->adminId($type);
        $products = $this->seededProducts($type, 'CAT');
        $customers = $this->customersOf($type);
        $demoUsers = [
            'chef' => $this->demoUserId($type, 'head_chef') ?? $admin,
            'waiter' => $this->demoUserId($type, 'staff1') ?? $admin,
            'coordinator' => $this->demoUserId($type, 'event_coordinator') ?? $admin,
            'rider' => $this->demoUserId($type, 'rider1') ?? $admin,
        ];

        // Packages.
        $packages = [
            ['Gold Wedding Menu (per head)', 'per_head', 2800, null, 100, 'Chicken Biryani, Chicken Karahi, Seekh Kebab, Naan, Salad, Kheer and Soft Drinks.'],
            ['Corporate Lunch Menu (per head)', 'per_head', 1800, null, 30, 'Chicken Pulao, Daal Makhani, Naan, Fresh Salad and Soft Drinks.'],
            ['Birthday Party Package', 'package', null, 45000, 40, 'Menu for 40 guests, birthday cake, table setup and service staff.'],
            ['Royal Wedding Package', 'per_head', 4500, null, 200, 'Premium BBQ, Karahi, Biryani, Dessert Bar, Live Station, Decor and Service Staff.'],
        ];
        $packageIds = [];
        foreach ($packages as $i => [$name, $mode, $perHead, $pkgPrice, $minGuests, $desc]) {
            $packageIds[] = $this->ensure('catering_packages', ['business_type' => $type, 'name' => $name], [
                'description' => $desc,
                'pricing_mode' => $mode,
                'per_head_rate' => $perHead ?? 0,
                'package_price' => $pkgPrice ?? 0,
                'min_guests' => $minGuests,
                'items' => json_encode([['name' => 'Chicken Biryani (kg)', 'qty' => 1], ['name' => 'Naan (dozen)', 'qty' => 1]]),
                'is_active' => true,
            ]);
        }

        // Venues.
        $venues = [
            ['Grand Ballroom, Karachi', 'Club Road, Karachi', 600, 250000],
            ['Pearl Continental Lawn', 'Club Road, Karachi', 800, 300000],
            ['Beach View Marquee', 'DHA Phase 8, Karachi', 400, 180000],
        ];
        $venueIds = [];
        foreach ($venues as $i => [$name, $address, $capacity, $rent]) {
            $venueIds[] = $this->ensure('catering_venues', ['business_type' => $type, 'name' => $name], [
                'address' => $address,
                'capacity' => $capacity,
                'rental_cost' => $rent,
                'notes' => 'Demo venue',
                'is_active' => true,
            ]);
        }

        // Equipment.
        foreach ([
            ['Chafing Dishes', 'deg', 50, 'pc'],
            ['Round Banquet Tables', 'other', 40, 'pc'],
            ['Banquet Chairs', 'chairs', 400, 'pc'],
            ['Crockery Sets', 'crockery', 500, 'set'],
        ] as $i => [$name, $eqType, $qty, $unit]) {
            $this->ensure('catering_equipment', ['business_type' => $type, 'name' => $name], [
                'type' => $eqType,
                'quantity' => $qty,
                'unit' => $unit,
                'notes' => 'Demo equipment inventory',
                'is_active' => true,
            ]);
        }

        // Events (4 new, linked to packages/venues).
        $events = [
            ['Ayesha & Hamza Wedding Reception', 'wedding', 'Ayesha Khan', 'per_head', 0, 2800, null, 300, 14, 'confirmed', 250000, 0],
            ['Systems Ltd Annual Dinner', 'party', 'Systems Limited', 'per_head', 1, 2500, null, 150, 9, 'booked', 100000, 1],
            ['Ali & Zara Walima', 'walima', 'Ali Raza', 'package', null, null, 350000, 250, 21, 'in_preparation', 150000, 2],
            ['Family Birthday Celebration', 'party', 'Fatima Noor', 'package', 2, null, 85000, 60, 5, 'booked', 30000, null],
        ];
        $eventIds = [];
        foreach ($events as $i => [$title, $eventType, $client, $mode, $pkgIdx, $perHead, $pkgPrice, $guests, $daysAhead, $status, $advance, $venueIdx]) {
            $discount = $i === 0 ? 20000 : 0;
            $total = $mode === 'per_head' ? ($guests * $perHead - $discount) : (float) $pkgPrice;
            $eventIds[] = $this->ensure('catering_events', ['business_type' => $type, 'title' => $title], [
                'event_type' => $eventType,
                'client_name' => $client,
                'client_phone' => $this->seedPhone(300 + $i),
                'customer_id' => $customers[$i]->id ?? null,
                'event_date' => now()->addDays($daysAhead)->toDateString(),
                'event_time' => '19:00:00',
                'venue' => $venues[$venueIdx ?? 0][0],
                'venue_id' => $venueIdx !== null ? $venueIds[$venueIdx] : null,
                'pricing_mode' => $mode,
                'package_id' => $pkgIdx !== null ? $packageIds[$pkgIdx] : null,
                'per_head_rate' => $perHead ?? 0,
                'package_price' => $pkgPrice ?? 0,
                'discount' => $discount,
                'guests' => $guests,
                'capacity' => $guests,
                'menu' => json_encode([['name' => 'Chicken Biryani (kg)', 'qty' => $guests], ['name' => 'Naan (dozen)', 'qty' => $guests], ['name' => 'Kheer (kg)', 'qty' => $guests]]),
                'terms' => '50% advance to confirm booking; balance payable on event day.',
                'total' => round($total, 2),
                'advance_paid' => $advance,
                'status' => $status,
            ]);
        }

        // Quotes, costs, milestones, payments, contracts and invoices for the first two events.
        $eventRows = DB::table('catering_events')->whereIn('id', array_slice($eventIds, 0, 2))->get();
        foreach ($eventRows as $i => $ev) {
            $this->ensure('catering_event_quotes', ['catering_event_id' => $ev->id, 'version' => 1], [
                'guest_count' => $ev->guests,
                'pricing_mode' => $ev->pricing_mode,
                'per_head_rate' => $ev->per_head_rate,
                'package_price' => $ev->package_price,
                'discount' => $ev->discount,
                'extra_items' => json_encode([]),
                'menu' => $ev->menu,
                'recipe_items' => json_encode([]),
                'total' => $ev->total,
                'cost' => round((float) $ev->total * 0.62, 2),
                'notes' => 'Demo quotation v1',
                'created_by' => $admin,
            ]);

            foreach ([
                ['ingredient', 'Raw ingredients and meat', round((float) $ev->total * 0.45, 2)],
                ['labour', 'Service staff and chef charges', round((float) $ev->total * 0.08, 2)],
                ['transportation', 'Delivery vehicles and fuel', 25000],
                ['equipment', 'Crockery and serving equipment', 18000],
            ] as [$cat, $desc, $amount]) {
                $this->ensure('catering_event_costs', ['catering_event_id' => $ev->id, 'category' => $cat], [
                    'description' => $desc,
                    'amount' => $amount,
                    'notes' => 'Demo cost line',
                ]);
            }

            $payments = [
                ['Advance Payment', 30, 'paid', 250000, 'cash'],
                ['Mid-way Payment', 40, 'pending', 300000, 'bank_transfer'],
            ];
            $paymentId = null;
            foreach ($payments as [$label, $pct, $mStatus, $amount, $method]) {
                if ($i === 1) {
                    $amount = $label === 'Advance Payment' ? 100000 : 150000;
                }
                $paymentId = $this->ensure('catering_payments', ['catering_event_id' => $ev->id, 'note' => 'Demo '.$label], [
                    'amount' => $amount,
                    'method' => $method,
                    'reference' => 'TXN-'.strtoupper(substr(md5($ev->id.$label), 0, 8)),
                    'receipt_no' => 'CRCPT-'.$ev->id.'-'.($label === 'Advance Payment' ? '1' : '2'),
                    'paid_at' => $mStatus === 'paid' ? now()->subDays(3) : null,
                    'created_by' => $admin,
                ]);
                $this->ensure('catering_event_milestones', ['catering_event_id' => $ev->id, 'label' => $label], [
                    'percentage' => $pct,
                    'amount' => $amount,
                    'due_date' => now()->addDays($i === 0 ? 3 : 10)->toDateString(),
                    'status' => $mStatus,
                    'paid_at' => $mStatus === 'paid' ? now()->subDays(3) : null,
                    'payment_id' => $mStatus === 'paid' ? $paymentId : null,
                    'notes' => 'Demo milestone',
                ]);
            }

            $this->ensure('catering_event_contracts', ['catering_event_id' => $ev->id], [
                'contract_no' => 'CAT-CON-'.str_pad((string) $ev->id, 4, '0', STR_PAD_LEFT),
                'terms' => 'Standard catering terms: 50% advance, final guest count confirmed 48 hours before event.',
                'status' => 'signed',
                'signed_at' => now()->subDays(5),
                'signed_by' => $ev->client_name,
                'notes' => 'Demo contract',
            ]);

            $this->ensure('catering_event_invoices', ['catering_event_id' => $ev->id], [
                'invoice_no' => 'CAT-INV-'.str_pad((string) $ev->id, 4, '0', STR_PAD_LEFT),
                'amount' => $ev->total,
                'paid_amount' => $ev->advance_paid,
                'status' => 'issued',
                'issued_at' => now()->subDays(4),
                'due_date' => now()->addDays(7)->toDateString(),
                'items' => $ev->menu,
                'notes' => 'Demo event invoice',
                'created_by' => $admin,
            ]);
        }

        // Staff assignments.
        foreach ([
            [$eventIds[0], $demoUsers['chef'], 'cook', 15000],
            [$eventIds[0], $demoUsers['waiter'], 'waiter', 8000],
            [$eventIds[0], $demoUsers['rider'], 'helper', 5000],
            [$eventIds[1], $demoUsers['coordinator'], 'helper', 12000],
        ] as [$eventId, $userId, $role, $charge]) {
            $this->ensure('catering_staff_assignments', ['catering_event_id' => $eventId, 'user_id' => $userId, 'staff_role' => $role], [
                'charge' => $charge,
                'paid' => true,
                'notes' => 'Demo staff assignment',
            ]);
        }

        // Deliveries.
        foreach ([
            [$eventIds[0], 'Toyota Hiace – KHI-1234', 'Bilal Yousuf', 'delivered', 8000],
            [$eventIds[1], 'Suzuki Bolan – KHI-5678', 'Nabeel Ahmed', 'scheduled', 5000],
            [$eventIds[2], 'Toyota Hiace – KHI-9012', 'Bilal Yousuf', 'scheduled', 9000],
        ] as [$eventId, $vehicle, $driver, $status, $cost]) {
            $this->ensure('catering_deliveries', ['catering_event_id' => $eventId, 'vehicle' => $vehicle], [
                'driver_name' => $driver,
                'driver_phone' => $this->seedPhone(200 + $eventId),
                'setup_time' => now()->addDays(5)->setTime(17, 0),
                'scheduled_at' => now()->addDays(5)->setTime(16, 0),
                'delivered_at' => $status === 'delivered' ? now()->subDays(1)->setTime(16, 30) : null,
                'cost' => $cost,
                'status' => $status,
                'notes' => 'Demo delivery schedule',
            ]);
        }

        // Event recipe lines (scaled by guests).
        foreach (['CAT-0001', 'CAT-0021'] as $sku) {
            $p = $products->get($sku);
            $recipe = $p ? DB::table('recipes')->where('product_id', $p->id)->first() : null;
            if (! $p || ! $recipe) {
                continue;
            }
            $this->ensure('catering_event_recipes', ['catering_event_id' => $eventIds[0], 'recipe_id' => $recipe->id], [
                'product_id' => $p->id,
                'name' => $p->name,
                'yield_qty' => 1,
                'guests' => 300,
                'batches' => 3,
                'unit_price' => $p->selling_price,
            ]);
        }

        // Menu templates + enquiries.
        foreach ([
            ['Wedding Standard Menu', ['Chicken Biryani (kg)', 'Chicken Karahi (serves 10)', 'Naan (dozen)', 'Kheer (kg)']],
            ['Corporate Lunch Menu', ['Chicken Pulao (kg)', 'Daal Makhani', 'Naan (dozen)', 'Soft Drinks (per head)']],
        ] as [$name, $items]) {
            $this->ensure('catering_menu_templates', ['business_type' => $type, 'name' => $name], [
                'items' => json_encode($items),
                'is_active' => true,
            ]);
        }
        foreach ([
            ['Sana & Faraz Wedding Enquiry', 'wedding', 250, 'confirmed'],
            ['TechCorp Product Launch', 'party', 120, 'follow_up'],
        ] as $i => [$name, $eventType, $guests, $status]) {
            $this->ensure('catering_enquiries', ['business_type' => $type, 'customer_name' => $name], [
                'contact_number' => $this->seedPhone(100 + $i),
                'event_type' => $eventType,
                'event_date' => now()->addDays(30 + $i * 5)->toDateString(),
                'expected_guests' => $guests,
                'venue' => 'To be confirmed',
                'location' => 'Karachi',
                'estimated_budget' => $guests * 2200,
                'status' => $status,
                'follow_up_date' => now()->addDays(3)->toDateString(),
                'notes' => 'Demo enquiry',
                'assigned_user_id' => $demoUsers['coordinator'],
            ]);
        }

        $this->seedServiceCategory($type, 'Catering Services', [
            ['CAT-SVC-001', 'Event Setup & Decor Service', 35000, 'svc', 'Complete stage, floral and lighting setup for events.'],
            ['CAT-SVC-002', 'Live BBQ Counter Service (per event)', 45000, 'svc', 'Live charcoal BBQ counter with chef and serving staff for up to 200 guests.'],
        ], [
            ['CAT-PKG-001', 'Wedding Package (per event)', 350000, 'pkg', 'Complete wedding catering package: 250 guests, 3-course menu, decor and service staff.'],
            ['CAT-PKG-002', 'Corporate Event Package', 150000, 'pkg', 'Corporate catering package: 100 guests, buffet lunch, hi-tea and serving staff.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  Wholesale
    // ---------------------------------------------------------------------

    private function seedWholesale(): void
    {
        $type = 'wholesale';
        $admin = $this->adminId($type);
        $products = $this->seededProducts($type, 'WHL')->values();
        $customers = $this->customersOf($type);
        $branch = $this->branchId();

        $territoryIds = [];
        foreach ([['Karachi South', 'KHI-S', 'Sindh'], ['Karachi North', 'KHI-N', 'Sindh']] as [$name, $code, $region]) {
            $territoryIds[] = $this->ensure('territories', ['code' => $code, 'business_type' => $type], [
                'name' => $name,
                'region' => $region,
                'manager_name' => 'Shahzad Anwar',
                'is_active' => true,
            ]);
        }

        $vehicleIds = [];
        foreach ([['Delivery Van 1', 'KHI-4521', 'van', 1200], ['Delivery Van 2', 'KHI-7834', 'van', 1500]] as $i => [$name, $plate, $vType, $cap]) {
            $vehicleIds[] = $this->ensure('vehicles', ['plate_number' => $plate, 'business_type' => $type], [
                'name' => $name,
                'type' => $vType,
                'capacity_kg' => $cap,
                'driver_name' => ['Irfan Mehmood', 'Zeeshan Ali'][$i],
                'driver_phone' => $this->seedPhone(850 + $i),
                'is_active' => true,
            ]);
        }

        $routeIds = [];
        foreach ([['South Route A', 0, 'Monday'], ['North Route B', 1, 'Thursday']] as $i => [$name, $tIdx, $day]) {
            $routeIds[] = $this->ensure('routes', ['name' => $name, 'business_type' => $type], [
                'territory_id' => $territoryIds[$tIdx],
                'day_of_week' => $day,
                'vehicle_id' => $vehicleIds[$i],
                'is_active' => true,
            ]);
        }
        DB::table('vehicles')->whereIn('id', $vehicleIds)->update(['route_id' => $routeIds[0]]);

        $salesmanIds = [];
        foreach ([['Irfan Mehmood', 0], ['Zeeshan Ali', 1]] as $i => [$name, $tIdx]) {
            $salesmanIds[] = $this->ensure('salesmen', ['name' => $name, 'business_type' => $type], [
                'phone' => $this->seedPhone(850 + $i),
                'email' => 'salesman'.($i + 1).'.wholesale@demo.marcopolo.pk',
                'territory_id' => $territoryIds[$tIdx],
                'commission_percent' => 2.5,
                'monthly_target' => 2000000,
                'is_active' => true,
            ]);
        }

        // Assign salesmen / routes / territories to the first four retailer customers.
        foreach ($customers->take(4)->values() as $i => $c) {
            DB::table('customers')->where('id', $c->id)->update([
                'salesman_id' => $salesmanIds[$i % 2],
                'route_id' => $routeIds[$i % 2],
                'territory_id' => $territoryIds[$i % 2],
            ]);
        }

        // Sales orders with bulk quantities.
        $orderIds = [];
        foreach ([['SO-WHL-0001', 'delivered', 1, [24, 36, 12]], ['SO-WHL-0002', 'confirmed', 3, [48, 24]], ['SO-WHL-0003', 'pending', 5, [12, 24, 12]]] as $i => [$orderNo, $status, $custIdx, $qtys]) {
            $customer = $customers[$custIdx] ?? $customers->first();
            $items = [];
            $subtotal = 0.0;
            foreach ($qtys as $k => $qty) {
                $p = $products[($i * 3 + $k) % $products->count()];
                $unit = round((float) ($p->wholesale_price ?: $p->selling_price * 0.88), 2);
                $line = round($unit * $qty, 2);
                $subtotal += $line;
                $items[] = ['product_id' => $p->id, 'product_name' => $p->name, 'quantity' => $qty, 'unit_price' => $unit, 'line_total' => $line];
            }
            $discount = round($subtotal * 0.02, 2);
            $tax = 0.0;
            $total = round($subtotal - $discount + $tax, 2);
            $orderId = $this->ensure('sales_orders', ['order_number' => $orderNo], [
                'customer_id' => $customer->id,
                'salesman_id' => $salesmanIds[$i % 2],
                'branch_id' => $branch,
                'status' => $status,
                'order_date' => now()->subDays(6 - $i * 2)->toDateString(),
                'required_date' => now()->addDays(2 + $i)->toDateString(),
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'notes' => 'Demo wholesale order',
                'invoice_number' => 'INV-WHL-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'business_type' => $type,
                'created_by' => $admin,
            ]);
            $orderIds[] = $orderId;
            foreach ($items as $it) {
                $this->ensure('sales_order_items', ['sales_order_id' => $orderId, 'product_id' => $it['product_id']], [
                    'product_name' => $it['product_name'],
                    'quantity' => $it['quantity'],
                    'fulfilled_quantity' => $status === 'delivered' ? $it['quantity'] : 0,
                    'unit_price' => $it['unit_price'],
                    'discount_amount' => 0,
                    'line_total' => $it['line_total'],
                ]);
            }
        }

        // Shipments.
        foreach (array_slice($orderIds, 0, 2) as $i => $orderId) {
            $this->ensure('sales_order_shipments', ['sales_order_id' => $orderId, 'shipment_number' => 'SHP-WHL-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT)], [
                'vehicle_id' => $vehicleIds[$i],
                'driver_name' => ['Irfan Mehmood', 'Zeeshan Ali'][$i],
                'status' => $i === 0 ? 'delivered' : 'dispatched',
                'picked_at' => now()->subDays(4),
                'packed_at' => now()->subDays(4),
                'dispatched_at' => now()->subDays(3),
                'delivered_at' => $i === 0 ? now()->subDays(2) : null,
                'notes' => 'Demo shipment',
                'business_type' => $type,
                'created_by' => $admin,
            ]);
        }

        // Sales returns.
        foreach ([1, 2] as $n) {
            $orderId = $orderIds[$n - 1];
            $p = $products[30 + $n];
            $price = round((float) ($p->wholesale_price ?: $p->selling_price * 0.88), 2);
            $returnId = $this->ensure('sales_returns', ['return_number' => 'SR-WHL-000'.$n], [
                'customer_id' => $customers[$n]->id ?? $customers->first()->id,
                'sales_order_id' => $orderId,
                'return_date' => now()->subDays($n)->toDateString(),
                'reason' => $n === 1 ? 'Damaged cartons on delivery' : 'Short expiry batch',
                'subtotal' => $price * 6,
                'total' => $price * 6,
                'restock' => $n === 1,
                'refund_method' => 'credit_note',
                'status' => 'completed',
                'notes' => 'Demo wholesale return',
                'business_type' => $type,
                'created_by' => $admin,
            ]);
            $this->ensure('sales_return_items', ['sales_return_id' => $returnId, 'product_id' => $p->id], [
                'quantity' => 6,
                'unit_price' => $price,
                'line_total' => $price * 6,
                'restock' => $n === 1,
            ]);
        }

        // Quantity price tiers + bulk discounts.
        foreach ($products->take(8)->values() as $p) {
            foreach ([['wholesale', 12, 0.88], ['distributor', 48, 0.82], ['bulk', 100, 0.78]] as [$level, $minQty, $mult]) {
                $this->ensure('product_price_tiers', ['product_id' => $p->id, 'price_level' => $level, 'min_quantity' => $minQty], [
                    'unit_price' => round((float) $p->selling_price * $mult, 2),
                    'discount_percent' => round((1 - $mult) * 100),
                    'valid_from' => now()->subDays(10)->toDateString(),
                    'valid_to' => now()->addMonths(3)->toDateString(),
                    'is_active' => true,
                    'business_type' => $type,
                ]);
            }
        }
        foreach ([[10, 5], [24, 8], [50, 12]] as $i => [$minQty, $pct]) {
            $this->ensure('bulk_discounts', ['name' => 'Wholesale Volume Discount '.($i + 1), 'business_type' => $type], [
                'product_id' => null,
                'min_quantity' => $minQty,
                'discount_percent' => $pct,
                'valid_from' => now()->subDays(10)->toDateString(),
                'valid_to' => now()->addMonths(3)->toDateString(),
                'is_active' => true,
            ]);
        }

        // Customer price lists, credit reminders, distributor commissions.
        foreach ($customers->take(2)->values() as $i => $c) {
            $p = $products[8 + $i];
            $this->ensure('customer_price_lists', ['customer_id' => $c->id, 'product_id' => $p->id], [
                'unit_price' => round((float) $p->selling_price * 0.85, 2),
                'discount_percent' => 15,
                'min_quantity' => 24,
                'valid_from' => now()->subDays(10)->toDateString(),
                'valid_to' => now()->addMonths(3)->toDateString(),
                'is_active' => true,
            ]);
        }
        foreach ($customers->take(2)->values() as $i => $c) {
            $this->ensure('credit_reminders', ['customer_id' => $c->id, 'channel' => $i === 0 ? 'sms' : 'call', 'business_type' => $type], [
                'amount_due' => 45000 + $i * 20000,
                'overdue_amount' => 15000 + $i * 5000,
                'due_date' => now()->subDays(5 + $i)->toDateString(),
                'status' => $i === 0 ? 'sent' : 'pending',
                'message' => 'Dear customer, your outstanding balance is due. Please arrange payment.',
                'sent_at' => $i === 0 ? now()->subDays(1) : null,
                'user_id' => $admin,
            ]);
        }
        foreach (array_slice($orderIds, 0, 2) as $i => $orderId) {
            $order = DB::table('sales_orders')->where('id', $orderId)->first();
            $base = (float) $order->subtotal;
            $this->ensure('distributor_commissions', ['sales_order_id' => $orderId, 'salesman_id' => $order->salesman_id, 'business_type' => $type], [
                'customer_id' => $order->customer_id,
                'base_amount' => $base,
                'commission_percent' => 2.5,
                'commission_amount' => round($base * 0.025, 2),
                'status' => $i === 0 ? 'posted' : 'pending',
                'posted_at' => $i === 0 ? now()->subDays(1) : null,
                'earned_on' => now()->subDays(2 + $i)->toDateString(),
                'reference' => 'COM-WHL-'.($i + 1),
            ]);
        }

        $this->seedServiceCategory($type, 'Wholesale Services', [
            ['WHL-SVC-001', 'Bulk Delivery Service', 5000, 'svc', 'Palletized bulk delivery within Karachi city limits.'],
            ['WHL-SVC-002', 'Warehouse Storage Service (per pallet/month)', 8000, 'svc', 'Secure racked pallet storage in our warehouse.'],
        ], [
            ['WHL-PKG-001', 'Retailer Starter Stock Package', 150000, 'pkg', 'Mixed cartons of fast-moving staples and beverages to open a new retail outlet.'],
            ['WHL-PKG-002', 'Annual Supply Contract Package', 500000, 'pkg', 'Monthly scheduled supply of agreed SKUs with fixed pricing and credit terms.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  Electronics
    // ---------------------------------------------------------------------

    private function seedElectronics(): void
    {
        $type = 'electronics';
        $admin = $this->adminId($type);
        $products = $this->seededProducts($type, 'ELE')->values();
        $customers = $this->customersOf($type);
        $suppliers = $this->suppliersOf($type);
        $branch = $this->branchId();

        // Brand catalogue + product brand assignment.
        $brands = ['Samsung', 'Apple', 'Dell', 'HP', 'Xiaomi', 'LG', 'Sony', 'JBL', 'Oppo', 'Tecno', 'Infinix', 'Nokia', 'Lenovo', 'Acer', 'Microsoft', 'Nintendo', 'Marshall', 'boAt'];
        $brandIds = [];
        foreach ($brands as $b) {
            $brandIds[$b] = $this->ensureBrand($b);
        }
        $brandMap = [
            'Samsung' => 'Samsung', 'Xiaomi' => 'Xiaomi', 'Redmi' => 'Xiaomi', 'iPhone' => 'Apple', 'iPad' => 'Apple',
            'MacBook' => 'Apple', 'AirPods' => 'Apple', 'Apple Watch' => 'Apple', 'Oppo' => 'Oppo', 'Tecno' => 'Tecno',
            'Infinix' => 'Infinix', 'Nokia' => 'Nokia', 'HP' => 'HP', 'Dell' => 'Dell', 'Lenovo' => 'Lenovo', 'Acer' => 'Acer',
            'JBL' => 'JBL', 'Sony' => 'Sony', 'Boat' => 'boAt', 'Marshall' => 'Marshall', 'PS5' => 'Sony',
            'DualSense' => 'Sony', 'Xbox' => 'Microsoft', 'Nintendo' => 'Nintendo',
        ];
        foreach ($products as $p) {
            if ($p->brand_id) {
                continue;
            }
            foreach ($brandMap as $needle => $brand) {
                if (str_contains($p->name, $needle)) {
                    DB::table('products')->where('id', $p->id)->update(['brand_id' => $brandIds[$brand]]);
                    break;
                }
            }
        }

        // Device models.
        $models = [
            ['Samsung', 'Galaxy A15', 'SM-A155F', 'Smartphone', ['ram' => '6GB', 'storage' => '128GB', 'screen' => '6.5" AMOLED'], 2024],
            ['Apple', 'iPhone 13', 'A2633', 'Smartphone', ['ram' => '4GB', 'storage' => '128GB', 'chip' => 'A15 Bionic'], 2021],
            ['Xiaomi', 'Redmi Note 13', '23124RA7E', 'Smartphone', ['ram' => '8GB', 'storage' => '256GB', 'battery' => '5000mAh'], 2024],
            ['HP', 'Pavilion 15', '15-eg2xxx', 'Laptop', ['cpu' => 'Core i5-1235U', 'ram' => '8GB', 'storage' => '512GB SSD'], 2023],
            ['Dell', 'Inspiron 15 3520', 'INS-3520', 'Laptop', ['cpu' => 'Core i5-1235U', 'ram' => '16GB', 'storage' => '512GB SSD'], 2024],
            ['Apple', 'iPad 10th Gen', 'A2696', 'Tablet', ['ram' => '4GB', 'storage' => '64GB', 'screen' => '10.9" Liquid Retina'], 2022],
        ];
        $modelIds = [];
        foreach ($models as [$brand, $name, $modelNo, $cat, $specs, $year]) {
            $modelIds[] = $this->ensure('device_models', ['model_number' => $modelNo], [
                'brand_id' => $brandIds[$brand],
                'name' => $name,
                'category' => $cat,
                'specs' => json_encode($specs),
                'release_year' => $year,
                'is_active' => true,
            ]);
        }

        // Serials for the first 8 products.
        $serialIds = [];
        foreach ($products->take(8)->values() as $i => $p) {
            $serial = 'SN-ELE-'.str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT);
            $isPhone = $i < 4;
            $imei = $isPhone ? '35'.str_pad((string) (861000000000000 + $i * 137), 13, '0', STR_PAD_LEFT) : null;
            $serialIds[] = $this->ensure('product_serials', ['serial_number' => $serial], [
                'product_id' => $p->id,
                'device_model_id' => $i < count($modelIds) ? $modelIds[$i] : null,
                'supplier_id' => $suppliers[$i % max(1, $suppliers->count())]->id ?? null,
                'customer_id' => $i >= 5 ? ($customers[$i]->id ?? null) : null,
                'imei1' => $imei,
                'imei2' => $imei ? (string) ((int) $imei + 1) : null,
                'status' => $i >= 5 ? 'sold' : 'in_stock',
                'condition' => $i === 2 ? 'used' : 'new',
                'acquisition_type' => 'purchase',
                'cost_price' => $p->purchase_price,
                'supplier_warranty_months' => 12,
                'supplier_warranty_end' => now()->addMonths(12)->toDateString(),
                'notes' => 'Demo serial',
            ]);
        }

        // Service centres + technicians.
        $centerIds = [];
        foreach ([['MarcoPolo Service Centre – Gulshan', 'Gulshan-e-Iqbal, Karachi'], ['MarcoPolo Service Centre – Saddar', 'Saddar, Karachi']] as $i => [$name, $address]) {
            $centerIds[] = $this->ensure('service_centers', ['name' => $name, 'business_type' => $type], [
                'contact_person' => ['Umar Farooq', 'Ali Hamza'][$i],
                'phone' => $this->seedPhone(780 + $i),
                'email' => 'service'.($i + 1).'.electronics@demo.marcopolo.pk',
                'address' => $address,
                'is_authorized' => true,
                'is_active' => true,
            ]);
        }
        $techIds = [];
        foreach ([['Umar Farooq', 'Mobile & tablet repair', 0], ['Ali Hamza', 'Laptop & desktop repair', 0], ['Shahid Mehmood', 'Home appliance repair', 1]] as $i => [$name, $spec, $cIdx]) {
            $techIds[] = $this->ensure('technicians', ['name' => $name, 'business_type' => $type], [
                'phone' => $this->seedPhone(780 + $i),
                'email' => 'tech'.($i + 1).'.electronics@demo.marcopolo.pk',
                'specialization' => $spec,
                'service_center_id' => $centerIds[$cIdx],
                'is_active' => true,
            ]);
        }

        // Repair jobs.
        $jobs = [
            ['RJ-ELE-0001', 'Samsung Galaxy A15', 'Cracked screen replacement', 'completed', 'approved', 6500, 3000, 0],
            ['RJ-ELE-0002', 'HP Pavilion i5', 'Overheating and slow performance', 'in_progress', 'approved', 4500, 2500, 1],
            ['RJ-ELE-0003', 'Dell Inspiron 15', 'Battery not charging', 'pending', 'pending', 0, 0, 2],
        ];
        foreach ($jobs as $i => [$jobNo, $model, $issue, $status, $approval, $parts, $labour, $techIdx]) {
            $c = $customers[$i % max(1, $customers->count())];
            $p = $products[($i * 10) % $products->count()];
            $estimated = $parts + $labour;
            $advance = $status === 'pending' ? 0 : 1000;
            $this->ensure('repair_jobs', ['job_number' => $jobNo], [
                'customer_id' => $c->id ?? null,
                'customer_name' => $c->name ?? 'Walk-in Customer',
                'customer_phone' => $c->phone ?? $this->seedPhone(770 + $i),
                'product_id' => $p->id,
                'serial_id' => $serialIds[$i] ?? null,
                'service_center_id' => $centerIds[$techIdx % count($centerIds)],
                'device_brand' => explode(' ', $model)[0],
                'device_model' => $model,
                'issue_description' => $issue,
                'status' => $status,
                'approval_status' => $approval,
                'technician' => ['Umar Farooq', 'Ali Hamza', 'Shahid Mehmood'][$techIdx],
                'technician_id' => $techIds[$techIdx],
                'diagnosis_notes' => 'Initial diagnosis recorded by service desk.',
                'parts_cost' => $parts,
                'labour_charges' => $labour,
                'estimated_cost' => $estimated,
                'advance_paid' => $advance,
                'balance_due' => max(0, $estimated - $advance),
                'delivery_date' => now()->addDays(3 + $i)->toDateString(),
                'business_type' => $type,
                'created_by' => $admin,
                'received_at' => now()->subDays(2 + $i),
                'priority' => $i === 0 ? 'high' : 'normal',
            ]);
        }

        // Warranties + claims for two sold serials.
        $soldSerials = array_slice($serialIds, 5, 2);
        $warrantyIds = [];
        foreach ($soldSerials as $i => $serialId) {
            $serial = DB::table('product_serials')->where('id', $serialId)->first();
            $c = $customers[5 + $i] ?? $customers->first();
            $warrantyIds[] = $this->ensure('warranties', ['serial_id' => $serialId, 'business_type' => $type], [
                'product_id' => $serial->product_id,
                'customer_id' => $c->id ?? null,
                'customer_name' => $c->name ?? 'Customer',
                'customer_phone' => $c->phone ?? $this->seedPhone(760 + $i),
                'warranty_period_months' => 12,
                'start_date' => now()->subMonths(3)->toDateString(),
                'end_date' => now()->addMonths(9)->toDateString(),
                'status' => 'active',
                'created_by' => $admin,
            ]);
        }
        foreach ($warrantyIds as $i => $warrantyId) {
            $w = DB::table('warranties')->where('id', $warrantyId)->first();
            $this->ensure('warranty_claims', ['claim_number' => 'WC-ELE-000'.($i + 1)], [
                'warranty_id' => $warrantyId,
                'serial_id' => $w->serial_id,
                'product_id' => $w->product_id,
                'customer_id' => $w->customer_id,
                'customer_name' => $w->customer_name,
                'customer_phone' => $w->customer_phone,
                'issue' => $i === 0 ? 'Device does not power on' : 'Speaker distortion at high volume',
                'status' => $i === 0 ? 'resolved' : 'open',
                'resolution' => $i === 0 ? 'Battery connector reseated; tested OK' : null,
                'claim_date' => now()->subDays(4 - $i * 2)->toDateString(),
                'resolved_at' => $i === 0 ? now()->subDays(1) : null,
                'business_type' => $type,
                'created_by' => $admin,
            ]);
        }

        // Product bundles (packages).
        $bundleDefs = [
            ['ELE-BND-001', 'Gaming Starter Bundle', [['ELE-0095', 1], ['ELE-0096', 1], ['ELE-0039', 1]]],
            ['ELE-BND-002', 'Student Laptop Bundle', [['ELE-0011', 1], ['ELE-0070', 1], ['ELE-0079', 1]]],
        ];
        foreach ($bundleDefs as [$sku, $name, $lines]) {
            $total = 0.0;
            $items = [];
            foreach ($lines as [$pSku, $qty]) {
                $p = $this->productBySku($type, 'ELE', $pSku);
                if (! $p) {
                    continue;
                }
                $items[] = ['product_id' => $p->id, 'quantity' => $qty, 'unit_price' => (float) $p->selling_price];
                $total += (float) $p->selling_price * $qty;
            }
            $bundleId = $this->ensure('product_bundles', ['sku' => $sku], [
                'name' => $name,
                'price' => round($total * 0.92, 2),
                'description' => 'Demo bundle — 8% saving vs buying items separately.',
                'is_active' => true,
                'business_type' => $type,
            ]);
            foreach ($items as $it) {
                $this->ensure('product_bundle_items', ['product_bundle_id' => $bundleId, 'product_id' => $it['product_id']], [
                    'quantity' => $it['quantity'],
                    'unit_price' => $it['unit_price'],
                ]);
            }
        }

        // Trade-ins.
        foreach ([1, 2] as $n) {
            $old = $products[50 + $n];
            $new = $products[$n];
            $tradeValue = round((float) $old->selling_price * 0.4, 2);
            $diff = max(0, (float) $new->selling_price - $tradeValue);
            $c = $customers[10 + $n] ?? $customers->first();
            $this->ensure('trade_ins', ['trade_number' => 'TI-ELE-000'.$n], [
                'customer_id' => $c->id ?? null,
                'customer_name' => $c->name ?? 'Walk-in Customer',
                'customer_phone' => $c->phone ?? $this->seedPhone(750 + $n),
                'old_product_id' => $old->id,
                'old_product_name' => $old->name,
                'trade_value' => $tradeValue,
                'new_product_id' => $new->id,
                'new_product_name' => $new->name,
                'price_difference' => $diff,
                'mode' => 'cash',
                'status' => $n === 1 ? 'completed' : 'pending',
                'business_type' => $type,
                'created_by' => $admin,
                'device_condition' => 'good',
                'valuation_notes' => 'Evaluated by service desk technician.',
                'cost_value' => round($tradeValue * 0.8, 2),
                'exchange_adjustment' => 0,
            ]);
        }

        // Installment plans.
        foreach ([1, 2] as $n) {
            $p = $products[$n];
            $total = (float) $p->selling_price;
            $down = round($total * 0.2, 2);
            $financed = $total - $down;
            $months = $n === 1 ? 6 : 12;
            $interest = 12;
            $monthly = round($financed * (1 + $interest / 100) / $months, 2);
            $c = $customers[8 + $n] ?? $customers->first();
            $this->ensure('installment_plans', ['plan_number' => 'IP-ELE-000'.$n], [
                'customer_id' => $c->id ?? null,
                'customer_name' => $c->name ?? 'Walk-in Customer',
                'customer_phone' => $c->phone ?? $this->seedPhone(740 + $n),
                'product_id' => $p->id,
                'total_amount' => $total,
                'down_payment' => $down,
                'financed_amount' => $financed,
                'months' => $months,
                'interest_percent' => $interest,
                'monthly_installment' => $monthly,
                'start_date' => now()->subMonth()->toDateString(),
                'next_due_date' => now()->addDays(5 + $n * 3)->toDateString(),
                'status' => 'active',
                'business_type' => $type,
                'created_by' => $admin,
                'finance_provider' => 'MarcoPolo Easy Installments',
                'finance_reference' => 'MP-INST-'.($n + 100),
                'processing_fee' => 1500,
                'approved_at' => now()->subMonth(),
            ]);
        }

        $this->seedServiceCategory($type, 'Electronics Services', [
            ['ELE-SVC-001', 'Mobile Screen Replacement', 3500, 'svc', 'Screen replacement service for common smartphone models (parts extra).'],
            ['ELE-SVC-002', 'Laptop Software Installation & Tune-up', 2500, 'svc', 'OS installation, drivers, antivirus and performance tune-up.'],
            ['ELE-SVC-003', 'Extended Warranty – 1 Year', 4000, 'svc', 'One-year extended warranty on selected electronics.'],
            ['ELE-SVC-004', 'Home Installation Service', 1500, 'svc', 'On-site installation and setup for TVs and home appliances.'],
        ], [
            ['ELE-PKG-001', 'Student Laptop Bundle', 195000, 'pkg', 'HP Pavilion i5 laptop, backpack, wireless mouse and 1-year extended warranty.'],
            ['ELE-PKG-002', 'Home Entertainment Package', 135000, 'pkg', '43-inch Smart TV, 2.1 soundbar and wall-mount installation.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  Garments
    // ---------------------------------------------------------------------

    private function seedGarments(): void
    {
        $type = 'garments';
        $admin = $this->adminId($type);
        $products = $this->seededProducts($type, 'GAR');
        $customers = $this->customersOf($type);
        $suppliers = $this->suppliersOf($type);

        $collectionIds = [];
        foreach ([
            ['Summer Lawn 2027', 'Summer', 2027, 'Lightweight lawn and cotton collections for summer.'],
            ['Winter Shawl 2026', 'Winter', 2026, 'Khaddar, shawls and pashmina for winter.'],
        ] as [$name, $season, $year, $desc]) {
            $collectionIds[] = $this->ensure('garment_collections', ['business_type' => $type, 'name' => $name], [
                'season' => $season,
                'year' => $year,
                'launch_date' => now()->subMonths(1)->toDateString(),
                'end_date' => now()->addMonths(4)->toDateString(),
                'status' => 'active',
                'description' => $desc,
            ]);
        }

        $sizeIds = [];
        foreach (['XS' => 1, 'S' => 2, 'M' => 3, 'L' => 4, 'XL' => 5, 'XXL' => 6] as $name => $order) {
            $sizeIds[$name] = $this->ensure('garment_sizes', ['business_type' => $type, 'name' => $name], [
                'code' => $name,
                'sort_order' => $order,
                'is_active' => true,
            ]);
        }
        foreach ([['Black', '#111111', 'Neutral'], ['White', '#FFFFFF', 'Neutral'], ['Navy', '#1B2A4A', 'Blue'], ['Maroon', '#800020', 'Red'], ['Beige', '#D9C7A7', 'Neutral']] as $i => [$name, $hex, $family]) {
            $this->ensure('garment_colors', ['business_type' => $type, 'name' => $name], [
                'code' => strtoupper(substr($name, 0, 3)),
                'hex' => $hex,
                'family' => $family,
                'is_active' => true,
            ]);
        }
        $fabricIds = [];
        foreach ([['Cotton Lawn', '100% Cotton', 'meter', 850, 'White'], ['Denim', '100% Cotton', 'meter', 700, 'Blue'], ['Khaddar', '100% Cotton', 'meter', 550, 'Beige']] as $i => [$name, $composition, $unit, $cost, $color]) {
            $fabricIds[] = $this->ensure('garment_fabrics', ['business_type' => $type, 'name' => $name], [
                'code' => 'FAB-'.strtoupper(substr($name, 0, 3)),
                'composition' => $composition,
                'unit' => $unit,
                'cost_per_unit' => $cost,
                'color' => $color,
                'supplier_id' => $suppliers[$i % max(1, $suppliers->count())]->id ?? null,
                'is_active' => true,
            ]);
        }
        $styleIds = [];
        foreach ([['Kurta', 'Classic straight kurta'], ['Shalwar Kameez', 'Traditional two-piece suit'], ['Jeans', 'Straight-fit denim']] as $i => [$name, $desc]) {
            $styleIds[] = $this->ensure('garment_styles', ['business_type' => $type, 'name' => $name], [
                'code' => 'STY-'.strtoupper(substr($name, 0, 3)),
                'description' => $desc,
                'is_active' => true,
            ]);
        }

        // Size variants for ten apparel products.
        foreach (['GAR-0001', 'GAR-0002', 'GAR-0003', 'GAR-0004', 'GAR-0005', 'GAR-0006', 'GAR-0011', 'GAR-0012', 'GAR-0013', 'GAR-0014'] as $pIdx => $sku) {
            $p = $products->get($sku);
            if (! $p) {
                continue;
            }
            foreach (['S', 'M', 'L'] as $k => $size) {
                $this->ensure('product_variants', ['product_id' => $p->id, 'name' => 'Size '.$size], [
                    'size' => $size,
                    'sku' => $p->sku.'-'.$size,
                    'barcode' => '32'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT).str_pad((string) ($k + 1), 5, '0', STR_PAD_LEFT),
                    'price' => $p->selling_price,
                    'purchase_price' => $p->purchase_price,
                    'stock_quantity' => 12 + $k * 4,
                    'is_active' => true,
                ]);
            }
        }

        // Measurement profiles + custom/tailoring orders.
        $profileIds = [];
        foreach ([0, 1] as $i) {
            $c = $customers[$i] ?? $customers->first();
            $profileIds[] = $this->ensure('customer_measurement_profiles', ['business_type' => $type, 'customer_id' => $c->id ?? null, 'profile_name' => 'Default'], [
                'customer_name' => $c->name ?? 'Customer',
                'measurements' => json_encode(['chest' => 40 + $i * 2, 'waist' => 34 + $i * 2, 'length' => 41, 'shoulder' => 17.5, 'sleeve' => 24]),
                'is_default' => true,
                'notes' => 'Demo measurements (inches)',
                'created_by' => $admin,
            ]);
        }
        $tailoringIds = [];
        foreach ([0, 1] as $i) {
            $c = $customers[2 + $i] ?? $customers->first();
            $product = $products->get('GAR-0002');
            $charges = $i === 0 ? 3500 : 4200;
            $tailoringIds[] = $this->ensure('tailoring_orders', ['order_number' => 'TO-GAR-000'.($i + 1)], [
                'customer_id' => $c->id ?? null,
                'customer_name' => $c->name ?? 'Customer',
                'customer_phone' => $c->phone ?? $this->seedPhone(710 + $i),
                'product_id' => $product?->id,
                'fabric_id' => $fabricIds[$i],
                'style_id' => $styleIds[$i],
                'measurement_profile_id' => $profileIds[$i],
                'description' => 'Custom stitched suit',
                'design_instructions' => 'Standard collar, side pockets, slim fit.',
                'quantity' => 1,
                'measurements' => json_encode(['chest' => 40 + $i, 'waist' => 34 + $i, 'length' => 42]),
                'delivery_date' => now()->addDays(6 + $i * 2)->toDateString(),
                'status' => $i === 0 ? 'in_progress' : 'ready',
                'charges' => $charges,
                'advance_paid' => 1500,
                'balance_due' => $charges - 1500,
                'notes' => 'Demo tailoring order',
                'business_type' => $type,
                'created_by' => $admin,
            ]);
            $this->ensure('garment_custom_orders', ['order_number' => 'GCO-GAR-000'.($i + 1)], [
                'business_type' => $type,
                'customer_id' => $c->id ?? null,
                'customer_name' => $c->name ?? 'Customer',
                'customer_phone' => $c->phone ?? $this->seedPhone(710 + $i),
                'style_id' => $styleIds[$i],
                'fabric_id' => $fabricIds[$i],
                'measurement_profile_id' => $profileIds[$i],
                'measurements' => json_encode(['chest' => 40 + $i, 'waist' => 34 + $i, 'length' => 42]),
                'design_instructions' => 'Embroidered neckline, contrasting buttons.',
                'quantity' => 1,
                'unit_price' => 6500 + $i * 1000,
                'total' => 6500 + $i * 1000,
                'advance_paid' => 2000,
                'balance_due' => 4500 + $i * 1000,
                'delivery_date' => now()->addDays(8 + $i * 2)->toDateString(),
                'status' => $i === 0 ? 'measuring' : 'in_progress',
                'notes' => 'Demo custom order',
                'created_by' => $admin,
            ]);
        }
        foreach ([0, 1] as $i) {
            $c = $customers[4 + $i] ?? $customers->first();
            $this->ensure('garment_alterations', ['order_number' => 'ALT-GAR-000'.($i + 1), 'business_type' => $type], [
                'tailoring_order_id' => $tailoringIds[$i] ?? null,
                'customer_id' => $c->id ?? null,
                'customer_name' => $c->name ?? 'Customer',
                'garment_description' => $i === 0 ? 'Men kurta – shorten sleeves' : 'Shalwar kameez – take in waist',
                'alteration_type' => $i === 0 ? 'length_shorten' : 'waist_take_in',
                'charges' => $i === 0 ? 600 : 900,
                'status' => $i === 0 ? 'in_progress' : 'ready',
                'due_date' => now()->addDays(2 + $i)->toDateString(),
                'notes' => 'Demo alteration',
                'created_by' => $admin,
            ]);
        }

        // Gift vouchers, markdowns, seasonal prices, outfit bundles.
        foreach ([1, 2] as $n) {
            $c = $customers[6 + $n] ?? null;
            $value = $n === 1 ? 5000 : 10000;
            $this->ensure('gift_vouchers', ['code' => 'GV-GAR-000'.$n], [
                'customer_id' => $c->id ?? null,
                'issued_to' => $c->name ?? 'Gift Customer',
                'original_value' => $value,
                'balance' => $value,
                'issued_date' => now()->subDays(5)->toDateString(),
                'expiry_date' => now()->addMonths(6)->toDateString(),
                'status' => 'active',
                'business_type' => $type,
                'created_by' => $admin,
            ]);
        }
        foreach ([['End of Season – 20% Off', 'season', 20], ['Winter Clearance – 30% Off', 'clearance', 30]] as [$name, $scope, $pct]) {
            $this->ensure('garment_markdowns', ['business_type' => $type, 'name' => $name], [
                'scope' => $scope,
                'season' => $scope === 'season' ? 'Winter' : null,
                'discount_percent' => $pct,
                'start_date' => now()->subDays(3)->toDateString(),
                'end_date' => now()->addDays(20)->toDateString(),
                'status' => 'active',
                'notes' => 'Demo markdown',
            ]);
            $this->ensure('garment_seasonal_prices', ['business_type' => $type, 'name' => $name], [
                'season' => $scope === 'season' ? 'Winter' : 'Clearance',
                'collection_id' => $collectionIds[$scope === 'season' ? 1 : 0],
                'discount_percent' => $pct,
                'start_date' => now()->subDays(3)->toDateString(),
                'end_date' => now()->addDays(20)->toDateString(),
                'status' => 'active',
            ]);
        }
        foreach ([
            ['GAR-BND-001', '3-Piece Lawn Outfit Bundle', [['GAR-0023', 1], ['GAR-0024', 1], ['GAR-0021', 1]], 0.9],
            ['GAR-BND-002', 'Men Formal Office Bundle', [['GAR-0010', 2], ['GAR-0005', 1], ['GAR-0051', 1]], 0.88],
        ] as [$sku, $name, $lines, $mult]) {
            $total = 0.0;
            $items = [];
            foreach ($lines as [$pSku, $qty]) {
                $p = $products->get($pSku);
                if (! $p) {
                    continue;
                }
                $items[] = [$p->id, $qty];
                $total += (float) $p->selling_price * $qty;
            }
            $bundleId = $this->ensure('garment_outfit_bundles', ['sku' => $sku, 'business_type' => $type], [
                'name' => $name,
                'price' => round($total * $mult, 2),
                'discount_percent' => round((1 - $mult) * 100),
                'is_active' => true,
            ]);
            foreach ($items as [$pid, $qty]) {
                $this->ensure('garment_bundle_items', ['bundle_id' => $bundleId, 'product_id' => $pid], ['quantity' => $qty]);
            }
        }

        $this->seedServiceCategory($type, 'Tailoring & Services', [
            ['GAR-SVC-001', 'Master Tailoring – Custom Suit', 12000, 'svc', 'Custom stitched 3-piece suit by our master tailor (fabric extra).'],
            ['GAR-SVC-002', 'Alteration Service', 800, 'svc', 'Professional garment alteration – hemming, fitting or waist adjustment.'],
        ], [
            ['GAR-PKG-001', 'Bridal Stitching Package', 25000, 'pkg', 'Bridal dress stitching with two fittings, embroidery work and finishing.'],
            ['GAR-PKG-002', 'Gift Voucher Package', 5000, 'pkg', 'Gift voucher pack redeemable across all garments and tailoring services.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  General services
    // ---------------------------------------------------------------------

    private function seedGeneral(): void
    {
        $type = 'general';
        $admin = $this->adminId($type);
        $customers = $this->customersOf($type);
        $tech = $this->demoUserId($type, 'senior_technician') ?? $admin;

        $serviceProducts = DB::table('products')->where('business_type', $type)->whereRaw('sku REGEXP ?', ['^GEN-[0-9]{4}$'])->orderBy('sku')->get();

        // Service orders.
        $orders = [
            ['SV-GEN-0001', 0, 'completed', 3, 2],
            ['SV-GEN-0002', 1, 'in_progress', 2, 1],
            ['SV-GEN-0003', 2, 'scheduled', 1, 1],
        ];
        foreach ($orders as $i => [$orderNo, $pIdx, $status, $hours, $qty]) {
            $c = $customers[$i] ?? $customers->first();
            $sp = $serviceProducts[$pIdx] ?? $serviceProducts->first();
            if (! $sp) {
                continue;
            }
            $rate = (float) $sp->selling_price;
            $subtotal = round($rate * $qty, 2);
            $this->ensure('service_orders', ['order_number' => $orderNo], [
                'business_type' => $type,
                'customer_id' => $c->id ?? null,
                'service_product_id' => $sp->id,
                'title' => $sp->name.' – '.($c->name ?? 'Customer'),
                'description' => 'Scheduled service job with on-site technician visit.',
                'service_type' => $i === 0 ? 'consultation' : ($i === 1 ? 'setup' : 'maintenance'),
                'rate' => $rate,
                'hours' => $hours,
                'quantity' => $qty,
                'items' => json_encode([['name' => $sp->name, 'qty' => $qty, 'rate' => $rate]]),
                'scheduled_at' => now()->addDays($i * 2 - 1)->setTime(11, 0),
                'completed_at' => $status === 'completed' ? now()->subDays(1) : null,
                'technician' => $tech,
                'priority' => $i === 0 ? 'normal' : 'high',
                'status' => $status,
                'subtotal' => $subtotal,
                'discount_amount' => 0,
                'tax' => 0,
                'total' => $subtotal,
                'notes' => 'Demo service order',
                'created_by' => $admin,
            ]);
        }

        // Recurring invoices.
        foreach ([1, 2] as $n) {
            $c = $customers[3 + $n] ?? $customers->first();
            $sp = $serviceProducts[2] ?? $serviceProducts->first();
            $rate = $sp ? (float) $sp->selling_price : 3000;
            $qty = $n;
            $total = $rate * $qty;
            $this->ensure('recurring_invoices', ['invoice_number' => 'RI-GEN-000'.$n], [
                'business_type' => $type,
                'customer_id' => $c->id ?? null,
                'title' => $n === 1 ? 'Monthly Maintenance – '.($c->name ?? 'Customer') : 'Quarterly Support – '.($c->name ?? 'Customer'),
                'schedule' => $n === 1 ? 'monthly' : 'quarterly',
                'interval' => $n === 1 ? 1 : 3,
                'day_of_month' => 5,
                'start_date' => now()->subMonths(1)->toDateString(),
                'next_run_date' => now()->addDays(7)->toDateString(),
                'end_date' => now()->addYear()->toDateString(),
                'items' => json_encode([['product_id' => $sp?->id, 'title' => $sp?->name ?? 'Maintenance (visit)', 'quantity' => $qty, 'unit_price' => $rate, 'line_total' => $total]]),
                'subtotal' => $total,
                'discount_amount' => 0,
                'tax' => 0,
                'total' => $total,
                'payment_method' => 'bank_transfer',
                'status' => 'active',
                'auto_generate' => true,
                'last_generated_at' => now()->subMonth(),
                'created_by' => $admin,
            ]);
        }

        // Custom field definitions.
        foreach ([
            ['product', 'warranty_months', 'Warranty (months)', 'number', null, false],
            ['customer', 'preferred_contact_time', 'Preferred Contact Time', 'select', ['Morning', 'Afternoon', 'Evening'], false],
            ['service_order', 'site_address', 'Service Site Address', 'text', null, true],
        ] as $i => [$appliesTo, $key, $label, $fieldType, $options, $required]) {
            $this->ensure('custom_field_definitions', ['business_type' => $type, 'applies_to' => $appliesTo, 'field_key' => $key], [
                'label' => $label,
                'field_type' => $fieldType,
                'options' => $options ? json_encode($options) : null,
                'is_required' => $required,
                'is_active' => true,
                'sort_order' => $i,
                'created_by' => $admin,
            ]);
        }

        $this->seedServiceCategory($type, 'Packages', [
            ['GEN-SVC-001', 'On-site Equipment Repair Visit', 3500, 'svc', 'Technician visit, diagnostics and minor repair at the customer site.'],
            ['GEN-SVC-002', 'Annual Maintenance Visit (per visit)', 5000, 'svc', 'Scheduled preventive maintenance visit covering inspection and tune-up.'],
        ], [
            ['GEN-PKG-001', 'Annual Maintenance Package', 45000, 'pkg', '12 monthly preventive maintenance visits, priority support and 10% parts discount.'],
            ['GEN-PKG-002', 'Small Business Setup Package', 35000, 'pkg', 'On-site setup of equipment, software configuration and staff training.'],
        ]);
    }

    // ---------------------------------------------------------------------
    //  Shared: service / package products
    // ---------------------------------------------------------------------

    /**
     * @param  array<int, array{0:string,1:string,2:float,3:string,4:string}>  $services
     * @param  array<int, array{0:string,1:string,2:float,3:string,4:string}>  $packages
     */
    private function seedServiceCategory(string $type, string $categoryName, array $services, array $packages = []): void
    {
        $categoryId = $this->ensure('categories', ['business_type' => $type, 'name' => $categoryName], [
            'slug' => Str::slug($categoryName).'-'.strtoupper(substr($type, 0, 3)).'-svc',
            'description' => 'Non-stock services and packages for '.$type.'.',
        ]);
        $units = DB::table('units')->pluck('id', 'symbol');

        foreach (array_merge($services, $packages) as $i => [$sku, $name, $price, $unit, $desc]) {
            if (Product::withTrashed()->where('sku', $sku)->exists()) {
                continue;
            }
            $n = crc32($sku) % 10000000000;
            $barcode = '28'.str_pad((string) $n, 11, '0', STR_PAD_LEFT);
            $suffix = 0;
            while (DB::table('products')->where('barcode', $barcode)->exists()) {
                $suffix++;
                $barcode = '28'.str_pad((string) (($n + $suffix) % 10000000000), 11, '0', STR_PAD_LEFT);
            }
            $p = new Product;
            $p->sku = $sku;
            $p->barcode = $barcode;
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
