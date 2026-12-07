<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Extend the users.role ENUM to the full role hierarchy:
     * super_owner, admin, manager, staff, cashier, customer, restaurant_owner, rider.
     *
     * Safe / additive: existing rows keep their current value (admin, cashier,
     * customer, restaurant_owner, rider all remain valid ENUM members), so no
     * existing user or permission is broken. Mirrors App\Support\RoleHierarchy
     * and the frontend ROLE_LABELS.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY role ENUM('super_owner','admin','manager','staff','cashier','customer','restaurant_owner','rider') NOT NULL DEFAULT 'customer'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE users MODIFY role ENUM('admin','customer','restaurant_owner','rider','cashier') NOT NULL DEFAULT 'customer'");
    }
};
