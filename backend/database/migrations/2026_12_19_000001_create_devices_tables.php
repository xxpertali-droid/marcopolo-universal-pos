<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Universal Device Hub.
 *
 * Every piece of hardware connected to the platform is registered here once and
 * reused everywhere: barcode scanners, receipt/kitchen/label printers, payment
 * terminals (bank POS / Smart POS / SoftPOS / NFC), cash drawers, weighing
 * scales, customer/kitchen displays, shelf labels, attendance readers and the
 * terminals themselves (desktop/laptop/mobile).
 *
 * A device is:
 *   - scoped to a business_type (null = shared/legacy, safe-migration) and a
 *     branch (null = head office / not yet assigned);
 *   - optionally assigned to a user (a waiter's tablet, a cashier's terminal);
 *   - authorized by an issued device token (hashed) so an integration can
 *     authenticate as the device without a full user session;
 *   - revocable without deleting history (revoked_at), and removable only when
 *     it has no activity history (otherwise deactivated — same rule as
 *     physical registers).
 *
 * `config` holds device-specific settings (e.g. a printer's paper width or a
 * scale's unit); `permissions` holds the fine-grained grants (e.g.
 * process_payments, open_cash_drawer, print_receipt) that the device is
 * authorized for. Both are opaque JSON so future hardware vendors never need a
 * schema change to register a new capability.
 *
 * Additive and reversible. No existing table is modified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            // Business vertical this device belongs to (null = shared/legacy).
            $table->string('business_type')->nullable()->index();
            // Store this device is physically located at (null = head office).
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // The user currently holding/operating this device (nullable).
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            // Canonical category + concrete type (see Device::CATEGORIES). The
            // category is DERIVED from the type so a scanner can never be
            // registered as a printer.
            $table->string('device_category')->index();
            $table->string('device_type');
            // Unique hardware/registration identifier (e.g. a MAC-like ID, a
            // scanner's USB PID, or a terminal's registration code).
            $table->string('identifier')->unique();
            $table->string('model')->nullable();
            $table->string('manufacturer')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('firmware_version')->nullable();
            // offline | online | error
            $table->string('connection_status')->default('offline');
            $table->timestamp('last_active_at')->nullable();
            $table->string('last_seen_ip', 64)->nullable();
            // Fine-grained device grants (process_payments, print_receipt, …).
            $table->json('permissions')->nullable();
            // Opaque vendor/device configuration (paper width, unit, port, …).
            $table->json('config')->nullable();
            // Hashed token for device authentication (integration-ready).
            $table->string('device_token')->nullable()->unique();
            $table->timestamp('token_issued_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'connection_status']);
            $table->index(['device_category', 'is_active']);
        });

        // Every meaningful device event (register, connect, disconnect, config
        // change, heartbeat, revoke) so an owner can see the full lifecycle of
        // a terminal/scanner/printer. Append-only.
        Schema::create('device_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event'); // registered, connected, disconnected, heartbeat, config_changed, revoked, activated
            $table->string('description')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['device_id', 'created_at']);
            $table->index('event');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_activity_logs');
        Schema::dropIfExists('devices');
    }
};
