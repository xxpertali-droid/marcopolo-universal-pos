<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\User;
use App\Support\BusinessType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Additive, idempotent demo account seeder.
 *
 * Creates the full staff roster for every supported vertical (Business Admin,
 * Manager, two Cashiers, two Staff plus vertical-specific roles). Existing users
 * are never modified and the super_owner is never touched. Accounts are tagged
 * with the business type and identified by the @demo.marcopolo.pk domain so a
 * rerun updates nothing it did not create itself.
 */
class DemoAccountSeeder
{
    public const EMAIL_DOMAIN = '@demo.marcopolo.pk';

    /** Business display names used in the credentials workbook. */
    public const BUSINESS_NAMES = [
        BusinessType::RETAIL => 'MarcoPolo Retail Mart',
        BusinessType::GROCERY => 'MarcoPolo Fresh Grocery',
        BusinessType::RESTAURANT => 'MarcoPolo Grill & Kitchen',
        BusinessType::BAKERY => 'MarcoPolo Bake House',
        BusinessType::MEDICAL => 'MarcoPolo Pharmacy & Clinic',
        BusinessType::HOTEL => 'MarcoPolo Grand Hotel',
        BusinessType::CATERING => 'MarcoPolo Catering & Events',
        BusinessType::WHOLESALE => 'MarcoPolo Wholesale Distributors',
        BusinessType::ELECTRONICS => 'MarcoPolo Electronics & Mobile Hub',
        BusinessType::GARMENTS => 'MarcoPolo Fabrics & Garments',
        BusinessType::GENERAL => 'MarcoPolo Services & Solutions',
    ];

    /**
     * Roster per vertical. Each row: [key, full name, role, designation, extras].
     */
    private const ROSTER = [
        'retail' => [
            ['admin', 'Ahmed Raza', 'admin', 'Business Admin', []],
            ['manager', 'Sana Tariq', 'manager', 'Store Manager', []],
            ['cashier1', 'Bilal Khan', 'cashier', 'Cashier', []],
            ['cashier2', 'Ayesha Malik', 'cashier', 'Cashier', []],
            ['staff1', 'Usman Ali', 'staff', 'Sales Staff', []],
            ['staff2', 'Hina Shah', 'staff', 'Sales Staff', []],
            ['store_supervisor', 'Faisal Iqbal', 'staff', 'Store Supervisor', []],
            ['inventory_controller', 'Nadia Hussain', 'staff', 'Inventory Controller', []],
            ['warehouse_keeper', 'Kamran Sheikh', 'staff', 'Warehouse Keeper', []],
            ['sales_associate', 'Zainab Fatima', 'staff', 'Sales Associate', []],
        ],
        'grocery' => [
            ['admin', 'Imran Qureshi', 'admin', 'Business Admin', []],
            ['manager', 'Rabia Nawaz', 'manager', 'Store Manager', []],
            ['cashier1', 'Hamza Tariq', 'cashier', 'Cashier', []],
            ['cashier2', 'Maryam Zafar', 'cashier', 'Cashier', []],
            ['staff1', 'Saad Ahmed', 'staff', 'Sales Staff', []],
            ['staff2', 'Areeba Khan', 'staff', 'Sales Staff', []],
            ['inventory_controller', 'Tahir Mehmood', 'staff', 'Inventory Controller', []],
            ['warehouse_keeper', 'Waqas Ali', 'staff', 'Warehouse Keeper', []],
            ['perishables_supervisor', 'Sobia Aslam', 'staff', 'Perishables Supervisor', []],
            ['sales_associate', 'Danish Raza', 'staff', 'Sales Associate', []],
        ],
        'restaurant' => [
            ['admin', 'Bilal Hussain', 'admin', 'Business Admin', []],
            ['manager', 'Farhan Siddiqui', 'manager', 'Restaurant Manager', []],
            ['cashier1', 'Ali Raza', 'cashier', 'Cashier', []],
            ['cashier2', 'Sadia Noor', 'cashier', 'Cashier', []],
            ['staff1', 'Usman Ghani', 'staff', 'Waiter', []],
            ['staff2', 'Junaid Akram', 'staff', 'Waiter', []],
            ['head_chef', 'Imran Ali', 'staff', 'Head Chef', []],
            ['kitchen_cook', 'Waqar Younis', 'staff', 'Kitchen Cook', []],
            ['inventory_manager', 'Naveed Anjum', 'staff', 'Inventory Manager', []],
            ['owner', 'Kashif Mehmood', 'restaurant_owner', 'Restaurant Owner', []],
            ['rider1', 'Rizwan Ahmed', 'rider', 'Delivery Rider', []],
            ['rider2', 'Salman Khan', 'rider', 'Delivery Rider', []],
        ],
        'bakery' => [
            ['admin', 'Hassan Abbas', 'admin', 'Business Admin', []],
            ['manager', 'Ayesha Siddiqui', 'manager', 'Bakery Manager', []],
            ['cashier1', 'Sara Ahmed', 'cashier', 'Cashier', []],
            ['cashier2', 'Omar Farooq', 'cashier', 'Cashier', []],
            ['staff1', 'Hafiza Noor', 'staff', 'Sales Staff', []],
            ['staff2', 'Tariq Javed', 'staff', 'Sales Staff', []],
            ['head_baker', 'Asadullah Khan', 'staff', 'Head Baker', []],
            ['pastry_chef', 'Maria Rasheed', 'staff', 'Pastry Chef', []],
            ['cake_decorator', 'Sana Mirza', 'staff', 'Cake Decorator', []],
            ['bakery_supervisor', 'Zubair Hassan', 'staff', 'Bakery Supervisor', []],
            ['rider1', 'Noman Ali', 'rider', 'Delivery Rider', []],
        ],
        'medical' => [
            ['admin', 'Sohail Ahmed', 'admin', 'Business Admin', []],
            ['manager', 'Ayesha Raza', 'manager', 'Pharmacy Manager', []],
            ['cashier1', 'Faisal Nadeem', 'cashier', 'Cashier', []],
            ['cashier2', 'Komal Javed', 'cashier', 'Cashier', []],
            ['staff1', 'Rashid Mehmood', 'staff', 'Medical Storekeeper', []],
            ['staff2', 'Nimra Shah', 'staff', 'Pharmacy Assistant', []],
            ['doctor', 'Fahad Hussain', 'staff', 'Doctor', []],
            ['pharmacist', 'Hira Sultan', 'staff', 'Pharmacist', ['is_pharmacist' => true, 'pharmacist_license' => 'PCP-2019-4471']],
            ['receptionist', 'Anum Tariq', 'staff', 'Receptionist', []],
            ['nurse', 'Saima Bibi', 'staff', 'Nurse', []],
        ],
        'hotel' => [
            ['admin', 'Tariq Mahmood', 'admin', 'Business Admin', []],
            ['manager', 'Saira Yousuf', 'manager', 'Hotel Manager', []],
            ['cashier1', 'Rehan Ahmed', 'cashier', 'Front Desk Cashier', []],
            ['cashier2', 'Mehwish Ali', 'cashier', 'Front Desk Cashier', []],
            ['staff1', 'Awais Khan', 'staff', 'Bell Desk Staff', []],
            ['staff2', 'Shazia Parveen', 'staff', 'Housekeeping Attendant', []],
            ['receptionist', 'Zara Ahmed', 'staff', 'Receptionist', []],
            ['housekeeping_supervisor', 'Nusrat Jahan', 'staff', 'Housekeeping Supervisor', []],
            ['room_service', 'Sameer Qureshi', 'staff', 'Room Service Attendant', []],
            ['accountant', 'Asif Iqbal', 'staff', 'Accountant', []],
            ['night_auditor', 'Bushra Khan', 'staff', 'Night Auditor', []],
        ],
        'catering' => [
            ['admin', 'Shahid Mehmood', 'admin', 'Business Admin', []],
            ['manager', 'Sajid Ali', 'manager', 'Operations Manager', []],
            ['cashier1', 'Arsalan Sheikh', 'cashier', 'Billing Cashier', []],
            ['cashier2', 'Laiba Khan', 'cashier', 'Billing Cashier', []],
            ['staff1', 'Waseem Abbas', 'staff', 'Event Waiter', []],
            ['staff2', 'Kiran Shah', 'staff', 'Service Staff', []],
            ['head_chef', 'Zeeshan Haider', 'staff', 'Head Chef', []],
            ['kitchen_supervisor', 'Rizwan Ullah', 'staff', 'Kitchen Supervisor', []],
            ['order_manager', 'Adeel Raza', 'staff', 'Order Manager', []],
            ['event_coordinator', 'Hafsa Malik', 'staff', 'Event Coordinator', []],
            ['rider1', 'Bilal Yousuf', 'rider', 'Delivery Rider', []],
            ['rider2', 'Nabeel Ahmed', 'rider', 'Delivery Rider', []],
        ],
        'wholesale' => [
            ['admin', 'Naveed Iqbal', 'admin', 'Business Admin', []],
            ['manager', 'Shahzad Anwar', 'manager', 'Sales Manager', []],
            ['cashier1', 'Umar Hayat', 'cashier', 'Counter Cashier', []],
            ['cashier2', 'Fariha Noor', 'cashier', 'Counter Cashier', []],
            ['staff1', 'Nadeem Aslam', 'staff', 'Warehouse Assistant', []],
            ['staff2', 'Sanaullah Khan', 'staff', 'Accounts Assistant', []],
            ['salesman1', 'Irfan Mehmood', 'staff', 'Salesman / Sales Rep', []],
            ['salesman2', 'Zeeshan Ali', 'staff', 'Salesman / Sales Rep', []],
            ['warehouse_manager', 'Abdul Rehman', 'staff', 'Warehouse Manager', []],
            ['dispatch_officer', 'Tanveer Ahmed', 'staff', 'Dispatch Officer', []],
            ['accounts_officer', 'Sadia Iqbal', 'staff', 'Accounts Officer', []],
        ],
        'electronics' => [
            ['admin', 'Kashif Naveed', 'admin', 'Business Admin', []],
            ['manager', 'Rizwan Ahmed', 'manager', 'Store Manager', []],
            ['cashier1', 'Shahzaib Khan', 'cashier', 'Cashier', []],
            ['cashier2', 'Mahnoor Ali', 'cashier', 'Cashier', []],
            ['staff1', 'Huzaifa Raza', 'staff', 'Sales Associate', []],
            ['staff2', 'Saima Nawaz', 'staff', 'Customer Service Staff', []],
            ['senior_technician', 'Umar Farooq', 'staff', 'Senior Repair Technician', []],
            ['technician', 'Ali Hamza', 'staff', 'Repair Technician', []],
            ['service_desk', 'Nimra Aslam', 'staff', 'Service Desk Executive', []],
            ['inventory_controller', 'Waleed Ahmed', 'staff', 'Inventory Controller', []],
            ['rider1', 'Jibran Khan', 'rider', 'Delivery Rider', []],
        ],
        'garments' => [
            ['admin', 'Zeeshan Tariq', 'admin', 'Business Admin', []],
            ['manager', 'Ayesha Gul', 'manager', 'Store Manager', []],
            ['cashier1', 'Hareem Fatima', 'cashier', 'Cashier', []],
            ['cashier2', 'Aliya Zahra', 'cashier', 'Cashier', []],
            ['staff1', 'Mehak Noor', 'staff', 'Sales Associate', []],
            ['staff2', 'Sumbal Khan', 'staff', 'Sales Associate', []],
            ['master_tailor', 'Ghulam Nabi', 'staff', 'Master Tailor', []],
            ['alteration_tailor', 'Rafiq Ahmed', 'staff', 'Alteration Tailor', []],
            ['inventory_controller', 'Kashif Ali', 'staff', 'Inventory Controller', []],
            ['visual_merchandiser', 'Misha Raza', 'staff', 'Visual Merchandiser', []],
        ],
        'general' => [
            ['admin', 'Imran Ali', 'admin', 'Business Admin', []],
            ['manager', 'Saima Akram', 'manager', 'Operations Manager', []],
            ['cashier1', 'Noman Shah', 'cashier', 'Cashier', []],
            ['cashier2', 'Bilal Aslam', 'cashier', 'Cashier', []],
            ['staff1', 'Faraz Ahmed', 'staff', 'Service Coordinator', []],
            ['staff2', 'Anum Shehzadi', 'staff', 'Customer Support Staff', []],
            ['field_technician', 'Shahid Hussain', 'staff', 'Field Technician', []],
            ['senior_technician', 'Raza Abbas', 'staff', 'Senior Technician', []],
            ['accountant', 'Tahir Mehmood', 'staff', 'Accountant', []],
            ['sales_executive', 'Rabia Shah', 'staff', 'Sales Executive', []],
        ],
    ];

    /** @var array<int, array<string, mixed>> */
    private array $created = [];

    public function seed(): void
    {
        $this->created = [];
        $branch = DB::table('branches')->orderBy('id')->value('id');
        $branchId = $branch ? (int) $branch : null;

        foreach (array_keys(BusinessType::all()) as $type) {
            if (! isset(self::ROSTER[$type])) {
                continue;
            }
            foreach (self::ROSTER[$type] as $row) {
                $this->createAccount($type, $row, $branchId);
            }
        }

        $this->writeManifest();
    }

    /**
     * @param  array{0:string,1:string,2:string,3:string,4:array<string,mixed>}  $row
     */
    private function createAccount(string $type, array $row, ?int $branchId): void
    {
        [$key, $name, $role, $designation, $extras] = $row;
        $email = str_replace('_', '.', $key).'.'.$type.self::EMAIL_DOMAIN;
        $password = self::passwordFor($email);

        $existing = User::where('email', $email)->first();
        if (! $existing) {
            $phone = $this->uniquePhone($email);
            $user = User::create(array_merge([
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'employee_code' => 'DEMO-'.strtoupper(self::token($type)).'-'.strtoupper($key),
                'designation' => $designation,
                'password' => Hash::make($password),
                'role' => $role,
                'status' => 'active',
                'branch_id' => $branchId,
                'business_type' => $type,
                'hire_date' => now()->subMonths(8)->toDateString(),
            ], $extras));
        } else {
            $user = $existing;
        }

        $this->created[] = [
            'business_type' => $type,
            'business_name' => self::BUSINESS_NAMES[$type] ?? ucfirst($type),
            'account_key' => $key,
            'full_name' => $user->name,
            'designation' => $user->designation ?: $designation,
            'role' => $user->role,
            'username' => $user->email,
            'email' => $user->email,
            'phone' => $user->phone,
            'password' => $password,
            'status' => $user->status,
            'user_id' => $user->id,
            'newly_created' => $existing === null,
        ];
    }

    /**
     * Deterministic strong password per account (upper + lower + digit + symbol).
     */
    public static function passwordFor(string $email): string
    {
        $parts = explode('.', explode('@', $email)[0]);
        $role = $parts[0] ?? 'user';
        $type = $parts[1] ?? 'demo';
        $digest = substr(hash('sha256', $email.'|marcopolo-demo-2027'), 0, 8);

        return 'Mp'.ucfirst($type).str_replace(' ', '', ucwords(str_replace('_', ' ', $role))).'#'.$digest.'!';
    }

    private function uniquePhone(string $email): string
    {
        $base = 300000000 + (crc32($email) % 90000000);
        $phone = '+923'.$base;
        $suffix = 0;
        while (DB::table('users')->where('phone', $phone)->exists()) {
            $suffix++;
            $phone = '+923'.($base + $suffix);
        }

        return $phone;
    }

    private static function token(string $type): string
    {
        return match ($type) {
            'restaurant' => 'RST',
            'bakery' => 'BAK',
            'medical' => 'MED',
            'hotel' => 'HTL',
            'catering' => 'CAT',
            'wholesale' => 'WHL',
            'electronics' => 'ELE',
            'garments' => 'GAR',
            'general' => 'GEN',
            'grocery' => 'GRC',
            default => 'RTL',
        };
    }

    private function writeManifest(): void
    {
        // Never let the test suite overwrite the live credentials manifest.
        if (app()->runningUnitTests()) {
            return;
        }
        // The manifest contains plaintext demo passwords — never write it in production.
        if (app()->environment('production')) {
            return;
        }
        $path = database_path('seeders/data/demo_accounts.json');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, json_encode($this->created, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
