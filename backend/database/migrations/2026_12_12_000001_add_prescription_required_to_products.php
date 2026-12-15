<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Prescription-only drug flag (pharmacy).
     *
     * A prescription-required medicine can ONLY be dispensed against a valid
     * prescription that includes it; the order flow refuses a sale of such a
     * product when no matching prescription is supplied. The flag is additive:
     * existing products default to NOT prescription-only, so no data changes and
     * no product is accidentally gated.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('prescription_required')->default(false)->after('is_controlled')->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['prescription_required']);
            $table->dropColumn('prescription_required');
        });
    }
};
