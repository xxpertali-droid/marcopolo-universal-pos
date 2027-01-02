<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel corporate accounts (corporate billing).
     *
     * A company that pays for its employees'/guests' stays on account. A
     * reservation is linked to an account via `hotel_reservations.corporate_account_id`;
     * the account's statement aggregates those reservations' folios into a
     * corporate receivable, bounded by `credit_limit` and settled per the
     * negotiated `payment_terms_days`.
     *
     *   hotel_corporate_accounts
     *     id, name, contact_person, phone, email, address,
     *     credit_limit, discount_pct, payment_terms_days, is_active, notes,
     *     created_by, timestamps
     *
     * Additive. No existing table is altered. Corporate accounts are
     * platform-level (like hotel reservations), so no business_type column is
     * needed; the module gate (`module:folio_billing`) keeps them hotel-scoped.
     */
    public function up(): void
    {
        Schema::create('hotel_corporate_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('address')->nullable();
            $table->decimal('credit_limit', 12, 2)->default(0);
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->unsignedInteger('payment_terms_days')->default(0);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_corporate_accounts');
    }
};
