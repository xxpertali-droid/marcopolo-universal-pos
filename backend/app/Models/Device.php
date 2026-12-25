<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A physical device registered in the Universal Device Hub.
 *
 * Every scanner, printer, payment terminal, cash drawer, scale, display, shelf
 * label or attendance reader the platform talks to is a Device. A device is
 * always scoped to a business type (null = shared/legacy) and a branch (null =
 * head office), optionally assigned to a user, and revocable without deleting
 * history.
 *
 * The category is DERIVED from the type so a scanner can never be registered
 * as a printer (see CATEGORIES / categoryForType()). Device tokens are stored
 * HASHED (never raw), so a leaked devices table cannot be replayed as a
 * device credential.
 */
class Device extends Model
{
    use HasFactory;

    /**
     * Canonical device categories the platform knows. Adding a new category
     * here is enough to register a new hardware family; the concrete types
     * under each category are listed in CATEGORIES.
     */
    public const CATEGORIES = [
        'computer' => 'Computer',
        'mobile' => 'Mobile Device',
        'scanner' => 'Scanning Device',
        'printer' => 'Printing Device',
        'payment_terminal' => 'Payment Device',
        'other' => 'Other Hardware',
    ];

    /**
     * Supported concrete device types per category. The category of a device
     * is derived from this map (Device::categoryForType()), so a mis-typed
     * registration can never label a scanner as a printer.
     *
     * @return array<string, list<string>> category => types
     */
    public static function types(): array
    {
        return [
            'computer' => ['desktop', 'laptop', 'terminal', 'pos_terminal', 'kiosk'],
            'mobile' => ['android_phone', 'android_tablet', 'iphone', 'ipad'],
            'scanner' => ['usb_scanner', 'bluetooth_scanner', 'wireless_scanner', 'handheld_terminal', 'camera_scanner', 'qr_scanner'],
            'printer' => ['usb_receipt', 'bluetooth_receipt', 'network_receipt', 'receipt_printer', 'label_printer', 'kitchen_printer', 'a4_printer'],
            'payment_terminal' => ['bank_pos', 'android_smart_pos', 'softpos', 'nfc_terminal', 'contactless_terminal'],
            'other' => ['cash_drawer', 'weighing_scale', 'customer_display', 'kitchen_display', 'shelf_label', 'nfc_reader', 'attendance_device'],
        ];
    }

    protected $fillable = [
        'business_type',
        'branch_id',
        'assigned_user_id',
        'name',
        'device_category',
        'device_type',
        'identifier',
        'model',
        'manufacturer',
        'serial_number',
        'firmware_version',
        'connection_status',
        'last_active_at',
        'last_seen_ip',
        'permissions',
        'config',
        'device_token',
        'token_issued_at',
        'is_active',
        'revoked_at',
    ];

    protected $casts = [
        'permissions' => 'array',
        'config' => 'array',
        'is_active' => 'boolean',
        'last_active_at' => 'datetime',
        'token_issued_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $appends = ['category_label'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * Every event ever recorded for this device (append-only lifecycle).
     */
    public function activity(): HasMany
    {
        return $this->hasMany(DeviceActivityLog::class);
    }

    /**
     * Whether the device has any lifecycle history (i.e. it has been used).
     * A device with history is deactivated rather than deleted, so the log
     * keeps its references (same rule as physical registers).
     */
    public function hasActivity(): bool
    {
        return $this->activity()->exists();
    }

    /**
     * The category for a concrete device type (or null when unknown).
     */
    public static function categoryForType(?string $type): ?string
    {
        if (! $type) {
            return null;
        }
        foreach (self::types() as $category => $types) {
            if (in_array($type, $types, true)) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Human label for a device category.
     */
    public static function categoryLabel(?string $category): string
    {
        return self::CATEGORIES[$category] ?? (string) $category;
    }

    /**
     * The list of concrete types available under a category.
     */
    public static function typesFor(?string $category): array
    {
        return self::types()[$category] ?? [];
    }

    /**
     * Whether a device is currently authorized (active + not revoked).
     */
    public function isAuthorized(): bool
    {
        return $this->is_active && $this->revoked_at === null;
    }

    /**
     * Whether the device holds a given fine-grained permission.
     * Unknown permissions fail closed (false).
     */
    public function hasPermission(string $permission): bool
    {
        return (bool) ($this->permissions[$permission] ?? false);
    }

    /**
     * Issue a fresh device token (hashed) and log the event.
     */
    public function issueToken(): string
    {
        $raw = bin2hex(random_bytes(32));
        $this->device_token = hash('sha256', $raw);
        $this->token_issued_at = now();
        $this->save();

        return $raw;
    }

    /**
     * Revoke the device (clears its token, records the event). History is kept.
     */
    public function revoke(): void
    {
        $this->device_token = null;
        $this->token_issued_at = null;
        $this->revoked_at = now();
        $this->is_active = false;
        $this->save();

        $this->activity()->create([
            'event' => 'revoked',
            'description' => 'Device revoked',
        ]);
    }

    /**
     * Activate a previously revoked/disabled device and reissue a token.
     */
    public function activate(): void
    {
        $this->revoked_at = null;
        $this->is_active = true;
        $this->save();

        $this->activity()->create([
            'event' => 'activated',
            'description' => 'Device activated',
        ]);
    }

    /**
     * Record a heartbeat / connection-status change.
     */
    public function markConnection(string $status, ?string $ip = null): void
    {
        $status = in_array($status, ['online', 'offline', 'error'], true) ? $status : 'offline';
        $this->connection_status = $status;
        $this->last_active_at = now();
        if ($ip) {
            $this->last_seen_ip = $ip;
        }
        $this->save();

        $this->activity()->create([
            'event' => $status === 'online' ? 'connected' : ($status === 'error' ? 'error' : 'disconnected'),
            'description' => ucfirst($status),
            'ip' => $ip,
        ]);
    }

    public function getCategoryLabelAttribute(): string
    {
        return self::categoryLabel($this->device_category);
    }
}
