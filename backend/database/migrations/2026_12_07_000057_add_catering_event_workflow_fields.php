<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Extend catering_events with the full Pakwan / catering workflow.
     *
     * Additive only: no column is dropped or renamed. The `status` enum is
     * EXTENDED (not narrowed) so existing rows keep their values — legacy
     * `inquiry` / `booked` remain valid, and `quotation` / `in_preparation`
     * are added. Default flips to `quotation` (the first stage of a catering
     * booking), which only affects NEW rows.
     *
     * New columns:
     *   event_type    wedding / walima / party / other
     *   event_time    start time on the event date
     *   pricing_mode  per_head (pax × rate) or package (flat price)
     *   per_head_rate / package_price / discount / extra_items
     *   terms         quotation & contract terms (editable)
     *   capacity      venue capacity (used for the double-booking warning)
     */
    public function up(): void
    {
        Schema::table('catering_events', function (Blueprint $table) {
            $table->enum('event_type', ['wedding', 'walima', 'party', 'other'])->default('wedding')->after('title');
            $table->time('event_time')->nullable()->after('event_date');
            $table->enum('pricing_mode', ['per_head', 'package'])->default('per_head')->after('venue');
            $table->decimal('per_head_rate', 10, 2)->default(0)->after('pricing_mode');
            $table->decimal('package_price', 10, 2)->default(0)->after('per_head_rate');
            $table->decimal('discount', 10, 2)->default(0)->after('package_price');
            $table->json('extra_items')->nullable()->after('discount');
            $table->integer('capacity')->nullable()->after('guests');
            $table->text('terms')->nullable()->after('menu');

            // Extend the status enum (keep legacy values) + new default.
            $table->enum('status', ['quotation', 'inquiry', 'booked', 'confirmed', 'in_preparation', 'completed', 'cancelled'])
                ->default('quotation')
                ->change();
        });

        // Calendar / upcoming-events queries filter by date range.
        Schema::table('catering_events', function (Blueprint $table) {
            $table->index(['event_date', 'status']);
        });
    }

    public function down(): void
    {
        // No-op: this is additive; rolling back would need the original enum.
        // (The migrations are never rolled back on production data.)
    }
};
