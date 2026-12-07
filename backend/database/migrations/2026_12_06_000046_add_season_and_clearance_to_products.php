<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Season / collection tag + old-stock clearance flag (garments).
     *
     * A product can belong to a season collection (Summer, Winter, Eid, Wedding,
     * …) and be flagged as clearance so old stock can be discounted in bulk. The
     * `season` value is free-form (validated by the controller against the known
     * seasons) so the store is not locked to a fixed enum as seasons evolve.
     *
     * All additive; existing products default to no season / not clearance.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('season', 40)->nullable()->after('dosage_strength')->index();
            $table->boolean('is_clearance')->default(false)->after('season')->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['season']);
            $table->dropIndex(['is_clearance']);
            $table->dropColumn(['season', 'is_clearance']);
        });
    }
};
