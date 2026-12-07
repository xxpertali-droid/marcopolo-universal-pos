<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Membership card number for the loyalty / membership program. Additive —
     * existing customers have no card until one is issued.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('card_number')->nullable()->unique()->after('group_id');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['card_number']);
            $table->dropColumn('card_number');
        });
    }
};
