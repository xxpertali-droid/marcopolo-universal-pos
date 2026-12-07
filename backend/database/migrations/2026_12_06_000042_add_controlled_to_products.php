<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Controlled / narcotic drug flag (pharmacy).
     *
     * A controlled medicine must be dispensed against a patient + prescription
     * record and is written to the controlled-drug register on every sale. The
     * flag is additive: existing products default to NOT controlled, so no data
     * changes and no product is accidentally gated.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_controlled')->default(false)->after('dosage_strength')->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['is_controlled']);
            $table->dropColumn('is_controlled');
        });
    }
};
