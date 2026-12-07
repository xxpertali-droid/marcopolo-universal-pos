<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the 'cashier' role to the users.role enum for MarcoPolo POS.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY role ENUM('admin', 'customer', 'restaurant_owner', 'rider', 'cashier') NOT NULL DEFAULT 'customer'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
 {
        DB::statement("ALTER TABLE users MODIFY role ENUM('admin', 'customer', 'restaurant_owner', 'rider') NOT NULL DEFAULT 'customer'");
    }
};
