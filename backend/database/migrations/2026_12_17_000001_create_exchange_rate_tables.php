<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dedicated exchange-rate storage (spec: decimal columns, not floats).
 *
 * Amounts are STORED in the business base currency (PKR by default). Each row
 * records how many units of the BASE currency equal ONE unit of the target
 * currency (e.g. base=PKR, rate 278.5 means 1 USD = 278.5 PKR). Rates are
 * written only by the exchange-rate refresh pipeline (provider or manual); the
 * JSON `exchange_rates` settings blob remains the backward-compatible source
 * used by the frontend, and this table mirrors it so future reports/analytics
 * can query rates per currency/date with decimal precision.
 *
 * A rate is never invented: rows exist only for currencies the provider
 * actually returned (or an admin explicitly saved). Failed refreshes never
 * overwrite a valid existing rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            // Target currency (ISO 4217). Base is implicit (base_currency
            // setting) and stored on each row for multi-business clarity.
            $table->string('currency', 3);
            $table->string('base_currency', 3)->default('PKR');
            // Units of base per 1 unit of target — DECIMAL, never float.
            $table->decimal('rate', 18, 8);
            $table->string('provider', 50)->default('manual');
            $table->timestamp('retrieved_at')->nullable();
            $table->timestamps();

            $table->unique(['currency', 'base_currency']);
            $table->index(['base_currency', 'updated_at']);
        });

        Schema::create('exchange_rate_refresh_logs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 50)->default('manual');
            $table->string('status', 20);           // success | failed | skipped
            $table->string('trigger', 20)->default('manual'); // manual | scheduled
            $table->unsignedSmallInteger('currencies_fetched')->default(0);
            $table->unsignedSmallInteger('currencies_saved')->default(0);
            $table->string('error_message', 500)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('attempted_at')->useCurrent();
            $table->timestamps();

            $table->index(['attempted_at']);
            $table->index(['status', 'attempted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rate_refresh_logs');
        Schema::dropIfExists('exchange_rates');
    }
};
