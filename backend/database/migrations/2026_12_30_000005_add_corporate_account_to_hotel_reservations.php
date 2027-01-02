<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link a hotel reservation to a corporate account for billing on account.
     *
     * Additive. `corporate_account_id` is nullable so walk-in / cash guests are
     * unaffected; when set, the reservation's folio becomes a corporate
     * receivable on that account's statement. Nullable foreign key with
     * `nullOnDelete` so deleting an account never orphans a reservation's
     * billing history.
     */
    public function up(): void
    {
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->foreignId('corporate_account_id')
                ->nullable()
                ->after('guest_id')
                ->constrained('hotel_corporate_accounts')
                ->nullOnDelete();
            $table->index('corporate_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('corporate_account_id');
        });
    }
};
