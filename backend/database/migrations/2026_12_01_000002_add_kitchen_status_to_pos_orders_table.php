<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->enum('kitchen_status', ['preparing', 'served'])->default('preparing')->after('status');
            $table->timestamp('served_at')->nullable()->after('kitchen_status');
            $table->index('kitchen_status');
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropIndex(['kitchen_status']);
            $table->dropColumn(['kitchen_status', 'served_at']);
        });
    }
};
