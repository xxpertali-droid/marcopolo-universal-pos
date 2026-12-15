<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshot the chosen variant's label on an order line so receipts and reports
 * can show exactly which variant was sold even if the variant is later renamed
 * or deleted. Mirrors the existing `product_name` snapshot approach — never
 * resolve the label through a live relation for display.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->string('variant_name')->nullable()->after('variant_id');
        });
    }

    public function down(): void
    {
        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->dropColumn('variant_name');
        });
    }
};
