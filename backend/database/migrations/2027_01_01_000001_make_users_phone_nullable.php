<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Admin-created staff accounts may omit a phone number (the Users
            // form labels it optional, and StoreUserRequest validates it as
            // nullable). Without this the insert hit the NOT NULL constraint
            // and returned a 500. The unique index still applies to real
            // numbers, and MySQL permits multiple NULLs.
            $table->string('phone')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone')->nullable(false)->change();
        });
    }
};
