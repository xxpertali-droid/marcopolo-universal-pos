<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tag every expense with the business type it was recorded in.
 *
 * Before this, `expenses` had no `business_type` column, so the expense list
 * and the dashboard / P&L expense totals summed EVERY vertical's expenses — a
 * grocery install saw a restaurant's gas bill in its dashboard and its profit
 * figure was wrong.
 *
 * Additive and reversible. Legacy rows keep NULL and are treated as belonging
 * by Setting::activeBusinessScope() (the documented safe-migration behaviour),
 * so no existing expense disappears from the list after deploying this.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('expenses', 'business_type')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->string('business_type')->nullable()->after('reference')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('expenses', 'business_type')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->dropColumn('business_type');
            });
        }
    }
};
