<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gift vouchers (garments / retail).
     *
     * A gift voucher carries a unique code and a spendable balance, issued to a
     * customer (or bought as a gift). Redemption reduces the balance; the
     * balance is what the POS deducts at billing. `issued_date` + `expiry_date`
     * drive the active/expired status.
     *
     *   gift_vouchers
     *     id, code (unique), customer_id, issued_to, original_value, balance,
     *     issued_date, expiry_date, status (active|redeemed|expired|void), created_by
     *
     * Additive.
     */
    public function up(): void
    {
        Schema::create('gift_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('issued_to')->nullable();
            $table->decimal('original_value', 12, 2);
            $table->decimal('balance', 12, 2);
            $table->date('issued_date');
            $table->date('expiry_date')->nullable();
            $table->enum('status', ['active', 'redeemed', 'expired', 'void'])->default('active');
            $table->string('business_type')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gift_vouchers');
    }
};
