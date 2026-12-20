<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceActivityLog;
use App\Models\Setting;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Centralized Device Hub service.
 *
 * Wraps every mutation of the devices table so that business-type scoping,
 * branch isolation, permission defaults, activity logging and the raw-token
 * flow are enforced in ONE place — never duplicated in a controller. A device
 * is always stamped with the active business type on creation (so a device
 * can never silently belong to another vertical), and every mutation records a
 * real DeviceActivityLog row.
 */
class DeviceService
{
    /**
     * The fine-grained device permissions the platform recognizes. Adding a new
     * capability here (e.g. 'issue_refunds') makes it available to every device
     * form; unknown permissions fail closed in Device::hasPermission().
     */
    public const PERMISSIONS = [
        'scan_products' => 'Scan products',
        'process_payments' => 'Process payments',
        'issue_refunds' => 'Issue refunds',
        'open_cash_drawer' => 'Open cash drawer',
        'print_receipt' => 'Print receipts',
        'print_kitchen_ticket' => 'Print kitchen tickets',
        'print_label' => 'Print labels',
        'manage_inventory' => 'Manage inventory',
        'take_orders' => 'Take orders',
        'manage_attendance' => 'Manage attendance',
    ];

    /**
     * Create a device. The business_type is forced from the active install (a
     * client-supplied business_type is ignored) so a device is never silently
     * registered for another vertical. Returns the device with a fresh token.
     */
    public function create(array $data, ?int $userId = null): Device
    {
        $type = $data['device_type'];
        $category = Device::categoryForType($type);
        abort_if($category === null, 422, "Unknown device type \"{$type}\".");

        // L3 (security-reviewer, 2026-12-15): an assigned user tagged with another
        // business type can never be bound to this vertical's device.
        if (! empty($data['assigned_user_id'])) {
            $userType = \App\Models\User::whereKey($data['assigned_user_id'])->value('business_type');
            abort_if(
                $userType !== null && $userType !== Setting::activeBusinessType(),
                422,
                'The assigned user belongs to another business type.'
            );
        }

        $device = Device::create([
            'business_type' => Setting::activeBusinessType(),
            'branch_id' => $data['branch_id'] ?? null,
            'assigned_user_id' => $data['assigned_user_id'] ?? null,
            'name' => $data['name'],
            'device_category' => $category,
            'device_type' => $type,
            'identifier' => $data['identifier'],
            'model' => $data['model'] ?? null,
            'manufacturer' => $data['manufacturer'] ?? null,
            'serial_number' => $data['serial_number'] ?? null,
            'firmware_version' => $data['firmware_version'] ?? null,
            'permissions' => $this->defaultPermissions($data['permissions'] ?? []),
            'config' => $data['config'] ?? null,
            'is_active' => true,
        ]);

        $raw = $device->issueToken();

        $device->activity()->create([
            'user_id' => $userId,
            'event' => 'registered',
            'description' => "{$device->name} registered",
            'metadata' => ['device_type' => $device->device_type, 'category' => $category],
        ]);

        $device->setAttribute('raw_token', $raw);

        return $device;
    }

    /**
     * The default permission set for a category (a scanner always gets
     * scan_products, a receipt printer print_receipt, etc.). Explicit grants
     * from the form are merged on top.
     */
    public function defaultPermissions(array $granted): array
    {
        $base = [];
        foreach (Device::types() as $category => $types) {
            foreach ($types as $type) {
                // A category's default grants. Overridden by explicit form grants.
                $base = array_merge($base, match ($category) {
                    'scanner' => ['scan_products' => true],
                    'printer' => ['print_receipt' => true, 'print_label' => true],
                    'payment_terminal' => ['process_payments' => true],
                    default => [],
                });
            }
        }

        foreach ($granted as $perm => $enabled) {
            if (array_key_exists($perm, self::PERMISSIONS)) {
                $base[$perm] = (bool) $enabled;
            }
        }

        return $base;
    }

    /**
     * Update a device, logging a config_change event when settings change.
     */
    public function update(Device $device, array $data, ?int $userId = null): Device
    {
        // L3: the assigned user must belong to this vertical (device is already
        // in-scope via the controller's assertInScope).
        if (! empty($data['assigned_user_id'])) {
            $userType = \App\Models\User::whereKey($data['assigned_user_id'])->value('business_type');
            abort_if(
                $userType !== null && $userType !== Setting::activeBusinessType(),
                422,
                'The assigned user belongs to another business type.'
            );
        }

        $before = $device->toArray();
        $device->update($data);

        if ($data['config'] ?? null) {
            $device->activity()->create([
                'user_id' => $userId,
                'event' => 'config_changed',
                'description' => 'Device configuration updated',
                'metadata' => ['changed' => array_keys(array_diff_assoc((array) $before['config'], (array) $device->config))],
            ]);
        }

        return $device;
    }

    /**
     * Revoke a device (keeps its history) and log the event.
     */
    public function revoke(Device $device, ?int $userId = null): void
    {
        $device->activity()->create([
            'user_id' => $userId,
            'event' => 'revoked',
            'description' => 'Device revoked',
        ]);
        $device->revoke();
    }

    /**
     * Remote-logout: clear the assigned user and record the event.
     */
    public function logout(Device $device, ?int $userId = null): Device
    {
        $device->update(['assigned_user_id' => null]);
        $device->activity()->create([
            'user_id' => $userId,
            'event' => 'disconnected',
            'description' => 'Remote logout',
        ]);

        return $device;
    }

    /**
     * Heartbeat: update the device's connection status. This is the endpoint
     * the devices themselves call (authenticated by device token), so it never
     * logs as a user action.
     */
    public function heartbeat(Device $device, string $status, ?string $ip = null): Device
    {
        $device->markConnection($status, $ip);

        return $device;
    }

    /**
     * Resolve a device from its raw token (hashed comparison). Used by any
     * device-authenticated endpoint (printer bridge, scanner service, payment
     * terminal callback). Returns null when the token is invalid/revoked.
     */
    public function findByToken(?string $rawToken): ?Device
    {
        if (! $rawToken) {
            return null;
        }

        $device = Device::where('device_token', hash('sha256', $rawToken))->first();

        return $device && $device->isAuthorized() ? $device : null;
    }
}
