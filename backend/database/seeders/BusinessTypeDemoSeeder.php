<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Expense;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use App\Support\BusinessType;
use App\Support\ProductCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Business-type-aware demo seeder: `php artisan demo:seed {type}`.
 *
 * This is the destructive "wipe + reseed" path used to stand up a specific
 * business vertical in the real database. It is ALWAYS re-runnable: it first
 * wipes every business/vertical record (system + reference tables are kept),
 * sets the active business type, then seeds a fresh, fully-tagged dataset:
 *   - exactly 8 categories x exactly 5 products = 40 products
 *   - 5+ records in every applicable table (customers, suppliers, purchases,
 *     orders+payments, expenses, registers, held orders, quotations, stock
 *     adjustments, ledgers, plus the vertical's own tables)
 *
 * Records that carry a `business_type` column are tagged with the requested
 * type so the business-type isolation (Setting::activeBusinessScope) holds and
 * no other vertical's data leaks into this one.
 */
class BusinessTypeDemoSeeder extends Seeder
{
    /** Realistic company domain used for seeded staff / people (no demo marker). */
    public const EMAIL_DOMAIN = '@marcopolo.pk';

    /** Per-vertical SKU / barcode prefix (realistic, not a demo marker). */
    private const SKU_PREFIX = [
        BusinessType::RETAIL => 'RTL',
        BusinessType::GROCERY => 'GRC',
        BusinessType::RESTAURANT => 'RST',
        BusinessType::BAKERY => 'BAK',
        BusinessType::MEDICAL => 'MED',
        BusinessType::HOTEL => 'HTL',
        BusinessType::CATERING => 'CAT',
        BusinessType::WHOLESALE => 'WHL',
        BusinessType::ELECTRONICS => 'ELE',
        BusinessType::GARMENTS => 'GAR',
        BusinessType::GENERAL => 'GEN',
    ];

    /** Pakistani full names used for staff (drawn without replacement per vertical). */
    private const EMPLOYEE_NAMES = [
        'Ahmed Raza', 'Ali Khan', 'Hassan Sheikh', 'Usman Farooq', 'Bilal Ahmed',
        'Imran Qureshi', 'Faisal Mahmood', 'Tariq Javed', 'Kamran Iqbal', 'Ayesha Siddiqui',
        'Fatima Noor', 'Zainab Ali', 'Hamza Tariq', 'Sana Yousuf', 'Danish Ali', 'Rabia Aslam',
    ];

    /** Realistic Pakistani supplier business names (unique within a vertical). */
    private const SUPPLIER_NAMES = [
        'Al-Karam Traders', 'Bismillah General Store', 'Karachi Wholesale House',
        'Shalimar Distributors', 'Madina Traders', 'Rehman Enterprises',
        'Siddiqui & Sons', 'National Suppliers',
    ];

    /** Tables that are NEVER wiped (system, reference, config, auth). */
    private const KEEP_TABLES = [
        'users', 'settings', 'branches', 'units', 'brands', 'payment_methods',
        'expense_categories', 'customer_groups', 'supplier_groups', 'registers',
        'migrations', 'personal_access_tokens', 'password_reset_tokens',
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions',
        'audit_logs', 'backups', 'invoice_sequences', 'addresses',
    ];

    private string $type;

    private ?int $branchId = null;

    private int $employeeSeq = 0;

    private int $orderSeq = 1;

    /** Monotonic counter so generated phone numbers never collide (phone is UNIQUE). */
    private int $phoneSeq = 10000000;

    /** @var array<int, string> per-vertical shuffled staff names */
    private array $employeeNames = [];

    private int $employeeNameSeq = 0;

    /** @var array<int, int> kitchen station name => id */
    private array $stations = [];

    private bool $isRestaurant = false;

    public function run(?string $type = null): void
    {
        // 1. Wipe every business/vertical record (system tables kept).
        $this->wipe();

        // 2. Declare the active vertical — the single enforcement point.
        $this->type = BusinessType::resolve($type);
        $this->isRestaurant = $this->type === BusinessType::RESTAURANT;
        Setting::set('business_type', $this->type);

        // 3. Seed a fresh, fully-tagged dataset for this vertical.
        $this->seedActiveType();

        Setting::set('demo_seeded', now()->toDateTimeString());
    }

    /**
     * Seed an independent demo business for EVERY vertical without mixing their
     * records. Wipes once, then seeds each type in turn (each tagged with its
     * own business_type, so the active-business scope keeps them isolated).
     * Leaves the active business type as the first vertical (retail).
     */
    public function runAll(): void
    {
        $this->wipe();

        $types = array_keys(BusinessType::all());
        $first = $types[0];
        foreach ($types as $type) {
            $this->seedType($type);
        }

        Setting::set('business_type', $first);
        Setting::set('demo_seeded', now()->toDateTimeString());
    }

    /**
     * Seed one vertical's dataset (no wipe — the caller owns wiping).
     */
    private function seedType(string $type): void
    {
        $this->type = $type;
        $this->isRestaurant = $type === BusinessType::RESTAURANT;
        $this->resetEmployeePool();

        $this->seedInfra();
        $this->seedUsers();
        $this->seedCatalog();
        $this->seedPeople();
        $this->seedSales();
        $this->seedPurchases();
        $this->seedExpenses();
        $this->seedRegisters();
        $this->seedStockAdjustments();
        $this->seedHeldAndQuotations();
        $this->seedLedgers();
        $this->seedDevices();

        if ($this->isRestaurant) {
            $this->seedRestaurant();
        } else {
            $this->seedVertical($type);
        }
    }

    private function seedActiveType(): void
    {
        $this->resetEmployeePool();
        $this->seedInfra();
        $this->seedUsers();
        $this->seedCatalog();
        $this->seedPeople();
        $this->seedSales();
        $this->seedPurchases();
        $this->seedExpenses();
        $this->seedRegisters();
        $this->seedStockAdjustments();
        $this->seedHeldAndQuotations();
        $this->seedLedgers();
        $this->seedDevices();

        if ($this->isRestaurant) {
            $this->seedRestaurant();
        } else {
            $this->seedVertical($this->type);
        }
    }

    // ---------------------------------------------------------------------
    //  Universal Device Hub demo fleet
    // ---------------------------------------------------------------------

    private function seedDevices(): void
    {
        $branch = Branch::where('is_active', true)->first();
        $branchId = $branch?->id;
        $staff = User::where('business_type', $this->type)
            ->whereIn('role', ['staff', 'cashier', 'admin'])->first();

        // Identifiers are scoped by vertical so seeding every vertical keeps one
        // fleet per business instead of re-tagging the same devices each pass.
        $prefix = $this->typeToken();
        $fleet = [
            ['Front Counter Scanner', 'usb_scanner', $prefix.'-USB-SCN-001', 'DS2208', 'Zebra', 'SN-ZBR-001', 'online'],
            ['Back Counter Scanner', 'bluetooth_scanner', $prefix.'-BT-SCN-002', 'CS3070', 'Symbol', 'SN-SYM-002', 'offline'],
            ['Receipt Printer', 'usb_receipt', $prefix.'-RCP-PRN-001', 'TSP143', 'Star Micronics', 'SN-STR-001', 'online'],
            ['Kitchen Printer', 'kitchen_printer', $prefix.'-KIT-PRN-001', 'TM-T82', 'Epson', 'SN-EPS-001', 'online'],
            ['Label Printer', 'label_printer', $prefix.'-LBL-PRN-001', 'ZD420', 'Zebra', 'SN-ZBR-002', 'online'],
            ['Payment Terminal', 'android_smart_pos', $prefix.'-PAX-A920-001', 'A920', 'PAX', 'SN-PAX-001', 'online'],
            ['Cash Drawer', 'cash_drawer', $prefix.'-DRW-001', 'T320', 'APG', 'SN-APG-001', 'offline'],
            ['Weighing Scale', 'weighing_scale', $prefix.'-SCALE-001', 'CL5000', 'CAS', 'SN-CAS-001', 'offline'],
            ['Main POS Terminal', 'pos_terminal', $prefix.'-POS-TRM-001', 'OptiPlex 3090', 'Dell', 'SN-DELL-001', 'online'],
            ['Kitchen Display', 'kitchen_display', $prefix.'-KDS-001', 'KD-22', 'Custom', 'SN-KDS-001', 'online'],
            ['Handheld Terminal', 'handheld_terminal', $prefix.'-HHT-001', 'MC2200', 'Zebra', 'SN-ZBR-003', 'error'],
            ['Customer Display', 'customer_display', $prefix.'-CUST-DSP-001', 'VFD-220', 'Custom', 'SN-VFD-001', 'offline'],
            ['Waiter Tablet', 'android_tablet', $prefix.'-TAB-001', 'Galaxy Tab A8', 'Samsung', 'SN-SAM-001', 'online'],
            ['NFC Reader', 'nfc_reader', $prefix.'-NFC-001', 'ACR1252', 'ACS', 'SN-ACS-001', 'online'],
        ];

        foreach ($fleet as [$name, $type, $identifier, $model, $manufacturer, $serial, $status]) {
            $category = \App\Models\Device::categoryForType($type);
            if ($category === null) {
                continue;
            }

            $device = \App\Models\Device::firstOrNew(['identifier' => $identifier]);
            $device->fill([
                'business_type' => $this->type,
                'branch_id' => $branchId,
                'assigned_user_id' => $type === 'android_tablet' ? $staff?->id : null,
                'name' => $name,
                'device_category' => $category,
                'device_type' => $type,
                'model' => $model,
                'manufacturer' => $manufacturer,
                'serial_number' => $serial,
                'permissions' => $this->devicePermissions($category),
                'is_active' => true,
            ]);

            if ($device->exists) {
                $device->save();
                continue;
            }

            $device->save();
            $device->markConnection($status, '127.0.0.1');
        }
    }

    private function devicePermissions(string $category): array
    {
        return match ($category) {
            'scanner' => ['scan_products' => true],
            'printer' => ['print_receipt' => true, 'print_label' => true, 'print_kitchen_ticket' => true],
            'payment_terminal' => ['process_payments' => true],
            default => [],
        };
    }

    /**
     * Vertical-specific records for non-restaurant types. Each seeds the
     * applicable module tables (isolated by business_type where the column
     * exists). Kept minimal-but-valid so no count is padded with records a
     * vertical would never use.
     */
    private function seedVertical(string $type): void
    {
        match ($type) {
            BusinessType::MEDICAL => $this->seedMedical(),
            BusinessType::HOTEL => $this->seedHotel(),
            BusinessType::CATERING => $this->seedCatering(),
            BusinessType::BAKERY => $this->seedBakery(),
            default => null,
        };
    }

    // ---- Medical / pharmacy vertical ----------------------------------------

    private function seedMedical(): void
    {
        $products = Product::where('business_type', $this->type)->get();
        $adminId = $this->adminId();

        // Medicine batches with expiry (FIFO lot tracking).
        foreach ($products->take(6) as $p) {
            DB::table('product_batches')->insert([
                'product_id' => $p->id,
                'batch_number' => 'BATCH-'.rand(1000, 9999),
                'expiry_date' => now()->addMonths(rand(2, 18))->toDateString(),
                'cost_price' => $p->purchase_price,
                'quantity' => rand(10, 50),
                'received_at' => now()->subDays(rand(1, 60)),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Prescriptions (dispensed medicine orders).
        $names = ['Ahmed Raza', 'Ali Khan', 'Hassan Sheikh', 'Usman Farooq', 'Bilal Ahmed', 'Fatima Noor'];
        $doctors = ['Dr. Farhan', 'Dr. Sana', 'Dr. Imran', 'Dr. Ayesha', 'Dr. Bilal'];
        foreach ($names as $i => $name) {
            $items = $products->take(2)->map(fn ($p) => [
                'product_id' => $p->id, 'name' => $p->name, 'quantity' => rand(1, 3),
                'price' => (float) $p->selling_price,
            ])->values()->all();
            $total = collect($items)->sum(fn ($it) => $it['price'] * $it['quantity']);
            DB::table('prescriptions')->insert([
                'patient_name' => $name,
                'patient_phone' => $this->phone(),
                'doctor_name' => $doctors[$i % count($doctors)],
                'items' => json_encode($items),
                'total' => round($total, 2),
                'user_id' => $adminId,
                'status' => 'dispensed',
                'business_type' => $this->type,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // ---- Hotel / hospitality vertical ---------------------------------------

    private function seedHotel(): void
    {
        $adminId = $this->adminId();
        $roomIds = [];
        $types = ['Standard', 'Deluxe', 'Executive', 'Family Suite', 'Presidential Suite'];
        $floors = ['Ground', '1st', '2nd', '3rd'];
        for ($i = 1; $i <= 8; $i++) {
            $roomIds[] = DB::table('hotel_rooms')->insertGetId([
                'number' => ($floors[($i - 1) % 4][0] ?? 'G').sprintf('%02d', $i),
                'floor' => $floors[($i - 1) % 4],
                'type' => $types[($i - 1) % 5],
                'rate_per_night' => [8000, 12000, 18000, 25000, 40000][($i - 1) % 5],
                'status' => ['available', 'occupied', 'cleaning'][$i % 3],
                'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $guests = ['Ahmed Raza', 'Ali Khan', 'Hassan Sheikh', 'Usman Farooq', 'Bilal Ahmed', 'Ayesha Siddiqui'];
        $rates = [8000, 12000, 18000, 25000, 40000];
        for ($i = 1; $i <= 5; $i++) {
            $roomId = $roomIds[($i - 1) % count($roomIds)];
            $rate = $rates[($i - 1) % 5];
            $status = ['reserved', 'checked_in', 'checked_out'][$i % 3];
            $resId = DB::table('hotel_reservations')->insertGetId([
                'room_id' => $roomId,
                'guest_name' => $guests[($i - 1) % count($guests)],
                'guest_phone' => $this->phone(),
                'check_in' => now()->subDays($i)->toDateString(),
                'check_out' => now()->addDays(2)->toDateString(),
                'rate' => $rate,
                'status' => $status,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $nights = 3;
            DB::table('hotel_folios')->insert([
                'reservation_id' => $resId,
                'room_id' => $roomId,
                'guest_name' => $guests[($i - 1) % count($guests)],
                'check_in' => now()->subDays($i)->toDateString(),
                'check_out' => now()->addDays(2)->toDateString(),
                'nights' => $nights,
                'rate' => $rate,
                'amount' => $rate * $nights,
                'status' => 'open',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // ---- Catering / events vertical -----------------------------------------

    private function seedCatering(): void
    {
        $titles = ['Wedding Dinner', 'Corporate Lunch', 'Birthday Party', 'Eid Gathering', 'Milad Function', 'Engagement Dinner'];
        $venues = ['Karachi Marriott', 'Pearl Continental', 'Movenpick', 'Beach Club', 'Grand Ballroom', 'Community Hall'];
        for ($i = 1; $i <= 6; $i++) {
            $guests = rand(50, 500);
            $perHead = rand(800, 2500);
            $total = $guests * $perHead;
            $advance = round($total * (rand(20, 50) / 100), 2);
            DB::table('catering_events')->insert([
                'business_type' => $this->type,
                'title' => $titles[($i - 1) % count($titles)],
                'client_name' => ['Ahmed Raza', 'Ali Khan', 'Hassan Sheikh', 'Fatima Noor', 'Ayesha Siddiqui', 'Bilal Ahmed'][($i - 1) % 6],
                'client_phone' => $this->phone(),
                'event_date' => now()->addDays(rand(3, 45))->toDateString(),
                'venue' => $venues[($i - 1) % count($venues)],
                'guests' => $guests,
                'menu' => json_encode([['name' => 'Biryani', 'qty' => $guests], ['name' => 'Karahi', 'qty' => $guests]]),
                'total' => $total,
                'advance_paid' => $advance,
                'status' => ['booked', 'confirmed', 'completed'][$i % 3],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // ---- Bakery vertical -----------------------------------------------------

    private function seedBakery(): void
    {
        $adminId = $this->adminId();
        $products = Product::where('business_type', $this->type)->get();
        $ingredients = $products->take(4);

        // Recipes (BOM) for finished bakery goods + a production batch each.
        foreach ($products->take(5) as $p) {
            $cost = 0.0;
            foreach ($ingredients as $ing) {
                $cost += round((float) $ing->purchase_price * 0.2, 2);
            }
            $rid = DB::table('recipes')->insertGetId([
                'product_id' => $p->id, 'name' => 'Recipe: '.$p->name,
                'yield_qty' => 1, 'cost' => round($cost, 2),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($ingredients as $ing) {
                DB::table('recipe_ingredients')->insert([
                    'recipe_id' => $rid, 'ingredient_product_id' => $ing->id,
                    'qty' => 0.5, 'unit' => 'unit', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('production_batches')->insert([
                'recipe_id' => $rid,
                'qty_produced' => rand(10, 40),
                'cost' => round($cost * rand(10, 40), 2),
                'produced_by' => $adminId,
                'produced_at' => now()->subDays(rand(0, 5)),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // ---------------------------------------------------------------------
    //  Wipe
    // ---------------------------------------------------------------------

    private function wipe(): void
    {
        $tables = DB::select(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        );

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($tables as $t) {
                $name = $t->TABLE_NAME;
                if (in_array($name, self::KEEP_TABLES, true)) {
                    continue;
                }
                // Truncate is DDL (implicit commit); run outside any transaction.
                DB::statement("TRUNCATE TABLE `{$name}`");
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // Remove seeded staff accounts; real admin/super-owner logins are kept.
        // Matches both the current seeded domain and the legacy demo domain so
        // a reseed always starts from a clean user table.
        DB::table('users')->where(function ($q) {
            $q->where('email', 'LIKE', '%'.self::EMAIL_DOMAIN)
                ->orWhere('email', 'LIKE', '%@demo.marcopolo.test');
        })->delete();
        // Route through the model so the settings cache / in-request memo are
        // invalidated (a raw DB delete would leave them stale).
        \App\Models\Setting::forget('demo_seeded');
    }

    // ---------------------------------------------------------------------
    //  Infrastructure
    // ---------------------------------------------------------------------

    private function seedInfra(): void
    {
        $branch = Branch::first() ?? Branch::create([
            'name' => 'Main Branch', 'code' => 'MAIN', 'address' => 'Karachi, Pakistan', 'is_active' => true,
        ]);
        $this->branchId = $branch->id;

        // Payment methods (cash/card/easypaisa/jazzcash) — reference data.
        foreach ([['Cash', 'cash', true], ['Card', 'card', false], ['Easypaisa', 'easypaisa', false], ['JazzCash', 'jazzcash', false]] as [$name, $code, $isCash]) {
            if (! DB::table('payment_methods')->where('code', $code)->exists()) {
                DB::table('payment_methods')->insert([
                    'name' => $name, 'code' => $code, 'is_cash' => $isCash, 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        if ($this->isRestaurant) {
            $this->createStations();
        }
    }

    private function createStations(): void
    {
        $stations = ['Grill', 'Tandoor', 'Main Kitchen', 'Dessert Bar', 'Beverage Bar', 'Fryer'];
        foreach ($stations as $i => $name) {
            $id = DB::table('kitchen_stations')->insertGetId([
                'name' => $name, 'business_type' => $this->type, 'is_active' => true,
                'sort_order' => $i, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->stations[$name] = $id;
        }
    }

    // ---------------------------------------------------------------------
    //  Users
    // ---------------------------------------------------------------------

    private function seedUsers(): void
    {
        $this->employee($this->branchId, 'admin');
        // Staff (waiters/cashiers) for the business.
        for ($i = 0; $i < 3; $i++) {
            $this->employee($this->branchId, 'staff');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->employee($this->branchId, 'cashier');
        }
    }

    private function employee(?int $branchId, string $role): User
    {
        $this->employeeSeq++;
        $name = $this->nextEmployeeName();
        $slug = strtolower(str_replace(' ', '.', $name));
        $email = $slug.'.'.$this->type.self::EMAIL_DOMAIN;

        return User::create([
            'name' => $name,
            // Type-scoped email so seeding every vertical never collides.
            'email' => $email,
            'phone' => $this->phone(),
            // Strong deterministic password per seeded staff account (never the
            // trivial literal "password" — demo staff accounts are real logins).
            'password' => Hash::make('Mp'.ucfirst($this->type).ucfirst($role).'#'.substr(hash('sha256', $email.'|marcopolo-seed-2027'), 0, 8).'!'),
            'role' => $role,
            'status' => 'active',
            'branch_id' => $branchId,
            'business_type' => $this->type,
        ]);
    }

    /** Reset the shuffled staff-name pool at the start of each vertical. */
    private function resetEmployeePool(): void
    {
        $this->employeeNames = self::EMPLOYEE_NAMES;
        shuffle($this->employeeNames);
        $this->employeeNameSeq = 0;
    }

    private function nextEmployeeName(): string
    {
        if ($this->employeeNames === []) {
            $this->resetEmployeePool();
        }

        $name = $this->employeeNames[$this->employeeNameSeq % count($this->employeeNames)];
        $this->employeeNameSeq++;

        return $name;
    }

    /** Realistic SKU/barcode token for this vertical (RTL, GRC, RST, …). */
    private function typeToken(): string
    {
        return self::SKU_PREFIX[$this->type]
            ?? strtoupper(substr(str_replace('_', '', $this->type), 0, 3));
    }

    private function adminId(): int
    {
        return (int) User::where('business_type', $this->type)
            ->where('role', 'admin')
            ->value('id');
    }

    private function waiters(): \Illuminate\Support\Collection
    {
        return User::where('business_type', $this->type)
            ->where('role', 'staff')
            ->get();
    }

    // ---------------------------------------------------------------------
    //  Catalog: exactly 8 categories x exactly 5 products = 40
    // ---------------------------------------------------------------------

    private function seedCatalog(): void
    {
        $catalog = $this->catalog();
        $token = $this->typeToken();
        $num = 0;

        foreach ($catalog as $catIndex => [$catName, $products]) {
            $catSeq = $catIndex + 1;
            $slug = strtolower(str_replace([' ', '&', '/'], ['-', 'and', '-'], $catName)).'-'.$token.'-'.$catSeq;
            $catId = DB::table('categories')->insertGetId([
                'name' => $catName, 'slug' => $slug,
                'description' => $catName, 'business_type' => $this->type,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            foreach ($products as $pIndex => $p) {
                [$name, $sell, $stock, $unit, $desc, $attrs] = $p;
                $num++;
                $stationId = $this->isRestaurant ? $this->stationFor($catIndex) : null;

                $fields = [
                    'category_id' => $catId,
                    'business_type' => $this->type,
                    'name' => $name,
                    'sku' => $token.'-'.str_pad((string) $num, 4, '0', STR_PAD_LEFT),
                    'barcode' => '8964'.$token.str_pad((string) $num, 6, '0', STR_PAD_LEFT),
                    'purchase_price' => round((float) $sell * 0.6, 2),
                    'selling_price' => (float) $sell,
                    'stock_quantity' => (int) $stock,
                    'tracks_stock' => ! ProductCatalog::isServiceEntry($p),
                    'low_stock_threshold' => 12,
                    'is_active' => true,
                    'description' => $desc,
                    'unit_id' => $this->unitIdFor($unit),
                    'kitchen_station_id' => $stationId,
                ];
                foreach ($attrs as $attrKey => $attrValue) {
                    $column = $this->attrColumn($attrKey);
                    if ($column !== null) {
                        $fields[$column] = $attrValue;
                    }
                }

                Product::create($fields);
            }
        }
    }

    /** Resolve a catalog unit symbol to a Unit id, creating it when missing. */
    private function unitIdFor(string $symbol): ?int
    {
        $name = ProductCatalog::unitNameForSymbol($this->type, $symbol);
        if ($name === null) {
            return null;
        }

        $unit = \App\Models\Unit::where('name', $name)->first()
            ?? \App\Models\Unit::create(['name' => $name, 'symbol' => $symbol]);

        return $unit->id;
    }

    /** Map a catalog business-attribute key to a products table column. */
    private function attrColumn(string $key): ?string
    {
        return [
            'discount_percent' => 'discount_percent',
            'loyalty_points' => 'loyalty_points',
            'wholesale_price' => 'wholesale_price',
            'min_order_qty' => 'min_order_qty',
            'is_weighable' => 'is_weighable',
            'weight_value' => 'weight_value',
            'perishable' => 'perishable',
            'expiry_date' => 'expiry_date',
            'generic_name' => 'generic_name',
            'dosage_strength' => 'dosage_strength',
            'is_controlled' => 'is_controlled',
            'prescription_required' => 'prescription_required',
        ][$key] ?? null;
    }

    private function stationFor(int $catIndex): ?int
    {
        // BBQ/Karahi/Biryani -> Grill+Kitchen, Fast Food/Breads -> Kitchen+Tandoor,
        // Desserts -> Dessert Bar.
        $map = [0 => 'Grill', 1 => 'Grill', 2 => 'Main Kitchen', 3 => 'Main Kitchen', 4 => 'Tandoor', 5 => 'Main Kitchen', 6 => 'Dessert Bar', 7 => 'Main Kitchen'];

        return $this->stations[$map[$catIndex] ?? 'Main Kitchen'] ?? null;
    }

    /**
     * The 8x5 product catalog for a given business type, exposed publicly so the
     * demo-catalog correction command and the seeder share ONE source of truth.
     *
     * @return array<int, array{0:string, 1:array<int,array{0:string,1:int,2:int}>}>
     */
    public static function catalogFor(string $type): array
    {
        return ProductCatalog::catalogFor($type);
    }

    /**
     * The canonical product catalog for this vertical (10 categories x 10
     * products), read from the single source of truth {@see ProductCatalog}.
     * Each vertical has its OWN dedicated catalog; there is no generic
     * grocery fallback, so a vertical can never receive another's products.
     *
     * @return array<int, array{0:string, 1:array<int,array<int,mixed>>}>
     */
    private function catalog(): array
    {
        return ProductCatalog::catalogFor($this->type);
    }


    // ---------------------------------------------------------------------
    //  People
    // ---------------------------------------------------------------------

    private function seedPeople(): void
    {
        $names = ['Ahmed Raza', 'Ali Khan', 'Hassan Sheikh', 'Usman Farooq', 'Bilal Ahmed', 'Imran Qureshi', 'Faisal Mahmood', 'Tariq Javed', 'Kamran Iqbal', 'Ayesha Siddiqui', 'Fatima Noor', 'Zainab Ali'];
        $areas = ['Gulshan-e-Iqbal', 'DHA Phase 5', 'PECHS', 'North Nazimabad', 'Bahadurabad', 'Clifton', 'Saddar', 'Gulistan-e-Johar'];

        // Draw names WITHOUT replacement so every customer/supplier is unique
        // within this vertical (the duplicate-businesses bug was sampling with
        // replacement). Rows stay isolated by their business_type tag.
        $customerNames = $names;
        shuffle($customerNames);
        for ($i = 1; $i <= count($customerNames); $i++) {
            $name = $customerNames[$i - 1];
            Customer::create([
                'name' => $name,
                'phone' => $this->phone(),
                'email' => strtolower(str_replace(' ', '.', $name)).'.'.$this->type.self::EMAIL_DOMAIN,
                'address' => 'House '.$i.', Block '.chr(64 + ($i % 8)).', '.$areas[($i - 1) % count($areas)].', Karachi',
                'balance' => $i % 3 === 0 ? rand(1000, 15000) : 0,
                // Tag the owning business. Untagged rows are treated as shared by
                // Setting::activeBusinessScope(), which would leak every vertical's
                // customers into every other vertical's list (the reported bug).
                'business_type' => $this->type,
            ]);
        }

        $supplierNames = self::SUPPLIER_NAMES;
        shuffle($supplierNames);
        for ($i = 1; $i <= count($supplierNames); $i++) {
            $name = $supplierNames[$i - 1];
            Supplier::create([
                'name' => $name,
                'phone' => $this->phone(),
                'email' => strtolower(preg_replace('/[^a-z0-9]+/i', '', $name)).'.'.$this->type.self::EMAIL_DOMAIN,
                'address' => 'Shop '.$i.', '.$areas[($i - 1) % count($areas)].', Karachi',
                'payable' => $i % 2 === 0 ? rand(2000, 30000) : 0,
                'business_type' => $this->type,
            ]);
        }
    }

    // ---------------------------------------------------------------------
    //  Sales (orders + payments + stock + ledgers)
    // ---------------------------------------------------------------------

    private function seedSales(): void
    {
        $products = Product::where('business_type', $this->type)->get();
        // Only THIS vertical's customers — using Customer::all() attached sales to
        // another vertical's customer and left that customer mistagged, so it
        // then appeared in the wrong business's customer list.
        $customers = Customer::where('business_type', $this->type)->get();
        $users = User::where('business_type', $this->type)->whereIn('role', ['cashier', 'admin', 'staff'])->get();
        $waiters = $this->waiters();
        $tables = $this->isRestaurant ? DB::table('restaurant_tables')->get() : collect();

        for ($i = 1; $i <= 18; $i++) {
            $this->sale($products, $customers, $users, $waiters, $tables, $i);
        }
    }

    private function sale($products, $customers, $users, $waiters, $tables, int $i): void
    {
        $user = $users->random();
        $count = rand(1, 3);
        $picked = $products->random(min($count, $products->count()));
        $subtotal = 0.0;
        $lines = [];
        foreach ($picked as $p) {
            $qty = rand(1, 3);
            $line = round((float) $p->selling_price * $qty, 2);
            $subtotal += $line;
            $lines[] = [$p, $qty, $line];
        }

        $taxRate = Setting::taxRate();
        $tax = round($subtotal * $taxRate, 2);
        $serviceCharge = 0.0;
        $orderType = $this->isRestaurant
            ? ['dine_in', 'delivery', 'takeaway', 'dine_in', 'delivery', 'takeaway'][$i % 6]
            : 'takeaway';
        if ($orderType === 'dine_in') {
            $serviceCharge = round($subtotal * 0.05, 2);
        }
        $total = round($subtotal + $tax + $serviceCharge, 2);

        $credit = $i % 5 === 0 ? round($total, 2) : 0.0;
        $paid = round($total - $credit, 2);
        $method = ['cash', 'card', 'easypaisa', 'jazzcash'][array_rand(['cash', 'card', 'easypaisa', 'jazzcash'])];
        $customer = $i % 4 === 0 ? $customers->random() : null;

        $num = $this->orderSeq++;
        $tableId = null;
        $waiterId = null;
        $guests = null;
        if ($orderType === 'dine_in' && $tables->isNotEmpty()) {
            $tableId = $tables->random()->id;
            $waiterId = $waiters->isNotEmpty() ? $waiters->random()->id : null;
            $guests = rand(2, 6);
        }

        $order = PosOrder::create([
            'order_number' => 'POS-'.$num,
            'client_ref' => 'POS-'.$num,
            'user_id' => $user->id,
            'customer_id' => $customer?->id,
            'branch_id' => $this->branchId,
            'business_type' => $this->type,
            'subtotal' => $subtotal,
            'tax' => $tax,
            'discount_amount' => 0,
            'total' => $total,
            'paid_amount' => $paid,
            'credit_amount' => $credit,
            'payment_method' => $credit > 0 ? 'credit' : $method,
            'currency' => 'PKR',
            'status' => 'paid',
            'order_type' => $orderType,
            'restaurant_table_id' => $tableId,
            'waiter_id' => $waiterId,
            'guests_count' => $guests,
            'service_charge' => $serviceCharge,
            'service_charge_rate' => $serviceCharge > 0 ? 5 : 0,
            'delivery_charge' => 0,
            'delivery_address' => $orderType === 'delivery' ? 'Flat '.rand(1, 30).', Block '.chr(64 + rand(1, 8)).', Karachi' : null,
            'delivery_phone' => $orderType === 'delivery' ? $this->phone() : null,
            'delivery_customer_name' => $orderType === 'delivery' ? ($customer->name ?? 'Walk-in Guest') : null,
            'delivery_source' => $orderType === 'delivery' ? 'pos' : null,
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
                'food_cost' => round((float) $p->purchase_price * $qty, 2),
                'kot_status' => $this->isRestaurant && $orderType !== 'takeaway' ? 'served' : null,
            ]);
            // Non-inventory services (per-head packages/menus, staff, ...) are
            // never stock-decremented, so a demo sale cannot drive them negative.
            if ($p->tracksStock()) {
                $p->decrement('stock_quantity', $qty);
            }
        }

        // Tender line (cash register + payment method).
        $methodRow = DB::table('payment_methods')->where('code', $method)->first();
        if ($paid > 0 && $methodRow) {
            DB::table('payments')->insert([
                'pos_order_id' => $order->id,
                'payment_method_id' => $methodRow->id,
                'amount' => $paid,
                'change_amount' => 0,
                'status' => 'paid',
                'reference' => 'PAY-'.$num,
                'paid_at' => $order->created_at,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Customer ledger for credit (udhaar) sales.
        if ($credit > 0 && $customer) {
            CustomerLedgerEntry::create([
                'customer_id' => $customer->id,
                'type' => 'sale',
                'amount' => $credit,
                'balance_after' => $customer->balance,
                'reference' => 'UDHAAR-'.$order->id,
                'description' => 'Customer udhaar (order '.$num.')',
            ]);
        }

        // Kitchen ticket (KOT) for dine-in restaurant orders.
        if ($this->isRestaurant && $orderType === 'dine_in') {
            $this->createKot($order, $lines);
        }
    }

    private function createKot(PosOrder $order, array $lines): void
    {
        $stations = DB::table('kitchen_stations')->where('business_type', $this->type)->get();
        if ($stations->isEmpty()) {
            return;
        }
        $station = $stations->random();
        $ticketId = DB::table('kitchen_tickets')->insertGetId([
            'kot_number' => 'KOT-'.str_pad((string) $order->id, 4, '0', STR_PAD_LEFT),
            'pos_order_id' => $order->id,
            'kitchen_station_id' => $station->id,
            'status' => 'served',
            'printed_at' => $order->created_at,
            'printed_by' => $order->user_id,
            'reprinted_count' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($order->items as $item) {
            DB::table('kitchen_ticket_items')->insert([
                'kitchen_ticket_id' => $ticketId,
                'pos_order_item_id' => $item->id,
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'status' => 'served',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // ---------------------------------------------------------------------
    //  Purchases
    // ---------------------------------------------------------------------

    private function seedPurchases(): void
    {
        $suppliers = Supplier::where('business_type', $this->type)->get();
        $adminId = $this->adminId();
        $products = Product::where('business_type', $this->type)->get();

        for ($i = 1; $i <= 10; $i++) {
            $supplier = $suppliers->random();
            $picked = $products->random(rand(1, 3));
            $total = 0.0;
            foreach ($picked as $p) {
                $qty = rand(10, 40);
                $total += round((float) $p->purchase_price * $qty, 2);
            }

            $purchase = Purchase::create([
                'supplier_id' => $supplier->id,
                'user_id' => $adminId,
                'reference' => 'PUR-'.$this->typeToken().'-'.$i,
                'notes' => 'Stock purchase',
                'subtotal' => $total,
                'tax' => 0,
                'total' => $total,
                'paid_amount' => $total,
                'credit_amount' => 0,
                'status' => 'received',
                'purchase_date' => now()->subDays(rand(0, 30))->toDateString(),
            ]);

            foreach ($picked as $p) {
                $qty = rand(10, 40);
                DB::table('purchase_items')->insert([
                    'purchase_id' => $purchase->id,
                    'product_id' => $p->id,
                    'product_name' => $p->name,
                    'quantity' => $qty,
                    'received_quantity' => $qty,
                    'unit_cost' => $p->purchase_price,
                    'line_total' => round((float) $p->purchase_price * $qty, 2),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $p->increment('stock_quantity', $qty);
            }
        }
    }

    // ---------------------------------------------------------------------
    //  Expenses
    // ---------------------------------------------------------------------

    private function seedExpenses(): void
    {
        $adminId = $this->adminId();
        $cats = ['Rent', 'Utilities', 'Salaries', 'Marketing', 'Gas & Fuel', 'Supplies'];
        for ($i = 1; $i <= 10; $i++) {
            $category = $cats[array_rand($cats)];
            Expense::create([
                'user_id' => $adminId,
                'category' => $category,
                'description' => $category.' expense for '.now()->format('F Y'),
                'amount' => rand(800, 25000),
                'expense_date' => now()->subDays(rand(1, 30))->toDateString(),
                'reference' => 'EXP-'.$this->typeToken().'-'.$i,
                // Tagged so the dashboard / P&L totals for one vertical never
                // include another vertical's expenses.
                'business_type' => $this->type,
            ]);
        }
    }

    // ---------------------------------------------------------------------
    //  Cash registers
    // ---------------------------------------------------------------------

    private function seedRegisters(): void
    {
        $staff = User::where('business_type', $this->type)
            ->whereIn('role', ['cashier', 'staff'])->take(5)->get();
        foreach ($staff as $c) {
            $cashSales = rand(50000, 150000);
            $cardSales = rand(20000, 60000);
            $mobileSales = rand(10000, 30000);
            $exp = rand(1000, 5000);
            CashRegister::create([
                'user_id' => $c->id,
                'branch_id' => $this->branchId,
                'opening_balance' => 10000,
                'cash_sales' => $cashSales,
                'card_sales' => $cardSales,
                'mobile_sales' => $mobileSales,
                'expenses' => $exp,
                'expected_balance' => 10000 + $cashSales - $exp,
                'actual_balance' => 10000 + $cashSales - $exp,
                'difference' => 0,
                'status' => 'open',
                'opened_at' => now()->subHours(rand(2, 8)),
            ]);
        }
    }

    // ---------------------------------------------------------------------
    //  Stock adjustments
    // ---------------------------------------------------------------------

    private function seedStockAdjustments(): void
    {
        $adminId = $this->adminId();
        $products = Product::where('business_type', $this->type)->get();
        $types = ['adjustment', 'restock', 'sale', 'refund', 'purchase', 'production'];
        for ($i = 1; $i <= 12; $i++) {
            $p = $products->random();
            $change = rand(-20, 40);
            if ($change === 0) {
                $change = 5;
            }
            $after = max(0, (float) $p->stock_quantity + $change);
            StockAdjustment::create([
                'product_id' => $p->id,
                'user_id' => $adminId,
                'type' => $types[array_rand($types)],
                'quantity_change' => $change,
                'stock_before' => max(0, (float) $p->stock_quantity),
                'stock_after' => $after,
                'reason' => 'Stock adjustment - '.$i,
            ]);
        }
    }

    // ---------------------------------------------------------------------
    //  Held orders + quotations
    // ---------------------------------------------------------------------

    private function seedHeldAndQuotations(): void
    {
        $adminId = $this->adminId();
        $products = Product::where('business_type', $this->type)->get();
        $customers = Customer::where('business_type', $this->type)->get();

        for ($i = 1; $i <= 6; $i++) {
            $picked = $products->random(rand(1, 2));
            $items = $picked->map(fn ($p) => [
                'product_id' => $p->id, 'name' => $p->name, 'quantity' => 1,
                'unit_price' => (float) $p->selling_price, 'line_total' => (float) $p->selling_price,
            ])->values()->all();
            $subtotal = collect($items)->sum('line_total');
            $tax = round($subtotal * Setting::taxRate(), 2);

            $heldCustomer = $i % 2 === 0 ? $customers->random() : null;
            DB::table('held_orders')->insert([
                'user_id' => $adminId,
                'customer_id' => $heldCustomer?->id,
                'customer_name' => $heldCustomer?->name,
                'items' => json_encode($items),
                'subtotal' => $subtotal,
                'discount_amount' => 0,
                'tax' => $tax,
                'total' => round($subtotal + $tax, 2),
                'notes' => 'Held at counter',
                'status' => 'held',
                'held_at' => now()->subHours(rand(1, 12)),
                'business_type' => $this->type,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $quoteCustomer = $customers->random();
            DB::table('quotations')->insert([
                'quotation_number' => 'QTN-'.$this->typeToken().'-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'user_id' => $adminId,
                'customer_id' => $quoteCustomer->id,
                'customer_name' => $quoteCustomer->name,
                'items' => json_encode($items),
                'subtotal' => $subtotal,
                'discount_amount' => 0,
                'tax' => $tax,
                'total' => round($subtotal + $tax, 2),
                'status' => ['draft', 'sent', 'accepted'][array_rand(['draft', 'sent', 'accepted'])],
                'valid_until' => now()->addDays(7)->toDateString(),
                'notes' => 'Quotation for customer',
                'business_type' => $this->type,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // ---------------------------------------------------------------------
    //  Customer + supplier ledgers (udhaar / payables)
    // ---------------------------------------------------------------------

    private function seedLedgers(): void
    {
        $customers = Customer::where('business_type', $this->type)->get();
        foreach ($customers->take(6) as $c) {
            $amount = $c->balance > 0 ? $c->balance : rand(1500, 20000);
            CustomerLedgerEntry::create([
                'customer_id' => $c->id,
                'type' => 'sale',
                'amount' => $amount,
                'balance_after' => $amount,
                'reference' => 'LEDGER-C'.$c->id,
                'description' => 'Customer outstanding (udhaar)',
            ]);
            $c->update(['balance' => $amount]);
        }

        $suppliers = Supplier::where('business_type', $this->type)->get();
        foreach ($suppliers->take(6) as $s) {
            $amount = $s->payable > 0 ? $s->payable : rand(5000, 40000);
            SupplierLedgerEntry::create([
                'supplier_id' => $s->id,
                'type' => 'purchase',
                'amount' => $amount,
                'balance_after' => $amount,
                'reference' => 'LEDGER-S'.$s->id,
                'description' => 'Supplier payable',
            ]);
            $s->update(['payable' => $amount]);
        }
    }

    // ---------------------------------------------------------------------
    //  Restaurant vertical (tables, reservations, modifiers, deals, recipes,
    //  deliveries/riders, shifts)
    // ---------------------------------------------------------------------

    private function seedRestaurant(): void
    {
        $this->seedTables();
        $this->seedReservations();
        $this->seedModifiers();
        $this->seedDeals();
        $this->seedRecipes();
        $this->seedDeliveries();
        $this->seedShifts();
    }

    private function seedTables(): void
    {
        $floors = ['Ground Floor', 'First Floor'];
        $sections = ['Window', 'Main Hall', 'Family', 'Terrace'];
        $statuses = ['available', 'occupied', 'reserved', 'cleaning', 'bill_printed'];
        for ($i = 1; $i <= 8; $i++) {
            DB::table('restaurant_tables')->insert([
                'name' => 'Table '.$i,
                'code' => 'T'.$i,
                'capacity' => [2, 4, 4, 6, 4, 8, 2, 10][$i - 1],
                'status' => $statuses[$i % count($statuses)],
                'floor' => $floors[($i - 1) % 2],
                'section' => $sections[($i - 1) % 4],
                'position_x' => rand(2, 30) * 10,
                'position_y' => rand(2, 30) * 10,
                'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function seedReservations(): void
    {
        $tables = DB::table('restaurant_tables')->get();
        $adminId = $this->adminId();
        $names = ['Ahmed Raza', 'Ali Khan', 'Hassan Sheikh', 'Usman Farooq', 'Bilal Ahmed', 'Imran Qureshi'];
        for ($i = 1; $i <= 5; $i++) {
            DB::table('restaurant_reservations')->insert([
                'restaurant_table_id' => $tables->random()->id,
                'guest_name' => $names[array_rand($names)],
                'guest_phone' => $this->phone(),
                'guests_count' => rand(2, 8),
                'reserved_at' => now()->addHours(rand(2, 48)),
                'notes' => 'Table booking',
                'status' => ['reserved', 'seated', 'completed'][array_rand(['reserved', 'seated', 'completed'])],
                'created_by' => $adminId,
                'business_type' => $this->type,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function seedModifiers(): void
    {
        $products = Product::where('business_type', $this->type)->get();
        $groups = [
            ['Size', true, false, 1, 1, [['Small', 0], ['Regular', 0], ['Large', 100]]],
            ['Extra Cheese', false, true, 0, 3, [['Add Cheese', 150], ['Double Cheese', 300]]],
            ['Spice Level', true, false, 1, 1, [['Mild', 0], ['Medium', 0], ['Hot', 0]]],
        ];
        foreach ($groups as [$name, $req, $multi, $min, $max, $options]) {
            $gid = DB::table('modifier_groups')->insertGetId([
                'name' => $name, 'business_type' => $this->type, 'is_required' => $req,
                'is_multiple' => $multi, 'min_selections' => $min, 'max_selections' => $max,
                'is_active' => true, 'sort_order' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($options as [$oname, $price]) {
                DB::table('modifier_options')->insert([
                    'modifier_group_id' => $gid, 'name' => $oname, 'extra_price' => $price,
                    'is_default' => $oname === 'Regular', 'is_active' => true, 'sort_order' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach ($products->take(6) as $p) {
                DB::table('product_modifier_group')->insert([
                    'product_id' => $p->id, 'modifier_group_id' => $gid, 'sort_order' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    private function seedDeals(): void
    {
        $products = Product::where('business_type', $this->type)->get();
        $deals = [
            ['Family Combo', 2200, ['Chicken Karahi (full)', 'Naan', 'Chicken Biryani', 'Coca Cola 1.5L']],
            ['Zinger Combo', 950, ['Zinger Burger', 'Regular Fries', 'Coca Cola 1.5L']],
            ['BBQ Platter', 1800, ['Chicken Tikka (8 pc)', 'Seekh Kebab (8 pc)', 'Naan']],
            ['Breakfast Deal', 750, ['Halwa Puri', 'Doodh Patti', 'Omelette']],
            ['Dessert Platter', 600, ['Kheer', 'Gulab Jamun (4 pc)', 'Lassi']],
        ];
        foreach ($deals as [$name, $price, $itemNames]) {
            $did = DB::table('deals')->insertGetId([
                'name' => $name, 'description' => 'Combo deal', 'price' => $price,
                'business_type' => $this->type, 'is_active' => true,
                'valid_from' => now()->toDateString(), 'valid_to' => now()->addMonth()->toDateString(),
                'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($itemNames as $itemName) {
                $p = $products->firstWhere('name', $itemName);
                if (! $p) {
                    continue;
                }
                DB::table('deal_items')->insert([
                    'deal_id' => $did, 'product_id' => $p->id, 'quantity' => 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    private function seedRecipes(): void
    {
        $products = Product::where('business_type', $this->type)->get();
        $recipes = [
            ['Chicken Biryani', ['Basmati Rice' => 0.5], 1],
            ['Chicken Karahi (full)', ['Chicken' => 1], 1],
        ];
        // Use actual product names that exist in the catalog as ingredients.
        $ingredients = $products->filter(fn ($p) => in_array($p->name, ['Naan', 'Regular Fries', 'Doodh Patti', 'Kheer', 'Omelette'], true))->values();

        $made = 0;
        foreach ($products->take(5) as $p) {
            $ing = $ingredients->take(2);
            $cost = 0.0;
            foreach ($ing as $i) {
                $cost += round((float) $i->purchase_price * 0.3, 2);
            }
            $rid = DB::table('recipes')->insertGetId([
                'product_id' => $p->id, 'name' => 'Recipe: '.$p->name,
                'yield_qty' => 1, 'cost' => round($cost, 2),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($ing as $i) {
                DB::table('recipe_ingredients')->insert([
                    'recipe_id' => $rid, 'ingredient_product_id' => $i->id,
                    'qty' => 1, 'unit' => 'unit', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $made++;
        }
        // Guarantee at least 5 recipes.
        while ($made < 5) {
            $p = $products->get($made);
            if (! $p) {
                break;
            }
            $rid = DB::table('recipes')->insertGetId([
                'product_id' => $p->id, 'name' => 'Recipe: '.$p->name,
                'yield_qty' => 1, 'cost' => rand(50, 200),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('recipe_ingredients')->insert([
                'recipe_id' => $rid, 'ingredient_product_id' => $ingredients->first()->id,
                'qty' => 1, 'unit' => 'unit', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $made++;
        }
    }

    private function seedDeliveries(): void
    {
        $riders = [];
        $riderNames = ['Bilal Ahmed', 'Usman Khan', 'Kamran Ali', 'Tariq Mahmood', 'Imran Qureshi'];
        foreach ($riderNames as $i => $name) {
            $uid = $this->employee($this->branchId, 'rider')->id;
            $riders[] = DB::table('riders')->insertGetId([
                'user_id' => $uid, 'name' => $name, 'phone' => $this->phone(),
                'status' => 'active', 'vehicle_type' => 'motorcycle', 'vehicle_number' => 'KHI-'.rand(1000, 9999),
                'business_type' => $this->type, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $orders = PosOrder::where('business_type', $this->type)->where('order_type', 'delivery')->get();
        foreach ($orders->take(5) as $order) {
            DB::table('deliveries')->insert([
                'pos_order_id' => $order->id,
                'rider_id' => $riders[array_rand($riders)],
                'status' => ['assigned', 'picked_up', 'delivered'][array_rand(['assigned', 'picked_up', 'delivered'])],
                'source' => 'pos',
                'customer_name' => $order->delivery_customer_name,
                'delivery_address' => $order->delivery_address,
                'delivery_phone' => $order->delivery_phone,
                'delivery_charge' => 100,
                'rider_fee' => 60,
                'delivery_notes' => 'Delivery order',
                'created_at' => $order->created_at, 'updated_at' => now(),
            ]);
        }
    }

    private function seedShifts(): void
    {
        $adminId = $this->adminId();
        $users = User::whereIn('role', ['staff', 'cashier', 'admin'])->get();
        foreach ($users->take(5) as $u) {
            DB::table('employee_shifts')->insert([
                'user_id' => $u->id,
                'shift_date' => now()->toDateString(),
                'start_time' => '09:00:00',
                'end_time' => '18:00:00',
                'break_minutes' => 30,
                'notes' => 'Morning shift',
                'status' => 'scheduled',
                'created_by' => $adminId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function phone(): string
    {
        // Monotonic sequence + a random operator digit keeps every generated
        // phone unique (customers/suppliers/users.phone are UNIQUE columns).
        $this->phoneSeq++;

        return '+92 3'.rand(0, 9).' '.sprintf('%08d', $this->phoneSeq);
    }
}
