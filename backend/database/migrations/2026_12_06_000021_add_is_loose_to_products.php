<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `is_loose` marks a grocery item sold by loose quantity (weighed at the
     * counter) versus a pre-packed unit. Loose items use the weighable
     * price-per-kg flow; packed items sell by whole units. Additive only —
     * existing products default to packed (is_loose = false), so no data changes.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_loose')->default(false)->after('is_weighable')->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['is_loose']);
            $table->dropColumn('is_loose');
        });
    }
};
