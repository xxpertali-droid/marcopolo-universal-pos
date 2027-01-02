<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flexible service billing on products (GENERAL vertical).
 *
 * A product may be billed as fixed-price, hourly or recurring (subscription).
 * `tracks_stock = false` already marks a non-inventory service; billing_type
 * refines HOW that service is priced. These columns are additive and surfaced
 * only for the general vertical via the product-attribute map.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('billing_type')->nullable()->after('tracks_stock');
            $table->unsignedInteger('service_duration_minutes')->nullable()->after('billing_type');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['billing_type', 'service_duration_minutes']);
        });
    }
};
