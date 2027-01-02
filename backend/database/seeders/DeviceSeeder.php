<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Device;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seed a realistic demo fleet for the Universal Device Hub.
 *
 * Idempotent: every device is keyed by a unique `identifier`, so re-running
 * the seeder never duplicates a device (it updates status instead). Each device
 * is tagged with the ACTIVE business type (so the hub's business-type isolation
 * still holds) and assigned to the first branch when one exists.
 *
 * Used by:
 *   - DatabaseSeeder (plain `php artisan db:seed`)
 *   - BusinessTypeDemoSeeder (so `php artisan demo:seed {type}` also stands up a fleet)
 */
class DeviceSeeder extends Seeder
{
    /**
     * A realistic demo fleet: category-spread, mixed connection statuses.
     * Each entry: [name, device_type, identifier, model, manufacturer, serial, status]
     */
    private const FLEET = [
        ['Front Counter Scanner', 'usb_scanner', 'DEMO-USB-SCN-001', 'DS2208', 'Zebra', 'SN-ZBR-001', 'online'],
        ['Back Counter Scanner', 'bluetooth_scanner', 'DEMO-BT-SCN-002', 'CS3070', 'Symbol', 'SN-SYM-002', 'offline'],
        ['Receipt Printer', 'usb_receipt', 'DEMO-RCP-PRN-001', 'TSP143', 'Star Micronics', 'SN-STR-001', 'online'],
        ['Kitchen Printer', 'kitchen_printer', 'DEMO-KIT-PRN-001', 'TM-T82', 'Epson', 'SN-EPS-001', 'online'],
        ['Label Printer', 'label_printer', 'DEMO-LBL-PRN-001', 'ZD420', 'Zebra', 'SN-ZBR-002', 'online'],
        ['Payment Terminal', 'android_smart_pos', 'DEMO-PAX-A920-001', 'A920', 'PAX', 'SN-PAX-001', 'online'],
        ['Cash Drawer', 'cash_drawer', 'DEMO-DRW-001', 'T320', 'APG', 'SN-APG-001', 'offline'],
        ['Weighing Scale', 'weighing_scale', 'DEMO-SCALE-001', 'CL5000', 'CAS', 'SN-CAS-001', 'offline'],
        ['Main POS Terminal', 'pos_terminal', 'DEMO-POS-TRM-001', 'OptiPlex 3090', 'Dell', 'SN-DELL-001', 'online'],
        ['Kitchen Display', 'kitchen_display', 'DEMO-KDS-001', 'KD-22', 'Custom', 'SN-KDS-001', 'online'],
        ['Handheld Terminal', 'handheld_terminal', 'DEMO-HHT-001', 'MC2200', 'Zebra', 'SN-ZBR-003', 'error'],
        ['Customer Display', 'customer_display', 'DEMO-CUST-DSP-001', 'VFD-220', 'Custom', 'SN-VFD-001', 'offline'],
        ['Waiter Tablet', 'android_tablet', 'DEMO-TAB-001', 'Galaxy Tab A8', 'Samsung', 'SN-SAM-001', 'online'],
        ['NFC Reader', 'nfc_reader', 'DEMO-NFC-001', 'ACR1252', 'ACS', 'SN-ACS-001', 'online'],
    ];

    public function run(): void
    {
        $branch = Branch::where('is_active', true)->first();
        $branchId = $branch?->id;
        $businessType = Setting::activeBusinessType();

        // A user to assign the waiter tablet to, when a staff/admin exists.
        $staff = User::whereIn('role', ['staff', 'cashier', 'admin'])->first();
        $staffId = $staff?->id;

        foreach (self::FLEET as [$name, $type, $identifier, $model, $manufacturer, $serial, $status]) {
            $category = Device::categoryForType($type);
            if ($category === null) {
                continue; // never seed an unknown type
            }

            $device = Device::firstOrNew(['identifier' => $identifier]);
            $device->fill([
                'business_type' => $businessType,
                'branch_id' => $branchId,
                'assigned_user_id' => $type === 'android_tablet' ? $staffId : null,
                'name' => $name,
                'device_category' => $category,
                'device_type' => $type,
                'model' => $model,
                'manufacturer' => $manufacturer,
                'serial_number' => $serial,
                'permissions' => $this->permissionsFor($category),
                'is_active' => true,
            ]);

            if ($device->exists) {
                // Re-run: keep the existing status, just refresh the details.
                $device->save();
                continue;
            }

            $device->save();

            $this->logRegistration($device);

            // Connection status + last_active_at + a lifecycle log for realism.
            $device->markConnection($status, '127.0.0.1');
        }
    }

    private function permissionsFor(string $category): array
    {
        return match ($category) {
            'scanner' => ['scan_products' => true],
            'printer' => ['print_receipt' => true, 'print_label' => true, 'print_kitchen_ticket' => true],
            'payment_terminal' => ['process_payments' => true],
            default => [],
        };
    }

    private function logRegistration(Device $device): void
    {
        // Only log when the row was created by this seeder (avoid log spam on
        // re-runs of an already-seeded device).
        DB::table('device_activity_logs')->insert([
            'device_id' => $device->id,
            'event' => 'registered',
            'description' => "{$device->name} registered",
            'metadata' => json_encode(['device_type' => $device->device_type, 'category' => $device->device_category]),
            'created_at' => now()->subHours(rand(1, 48)),
        ]);
    }
}
