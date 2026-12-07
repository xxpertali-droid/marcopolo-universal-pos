<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel folio line items.
     *
     * A folio is the guest's running bill. Room service, restaurant orders,
     * laundry, minibar and extra services are posted as line items; a "charge
     * to room" from the restaurant POS creates a line on the guest's folio.
     *
     *   hotel_folio_items
     *     id, folio_id, category, description, quantity, rate, amount,
     *     source_order_id (the POS order charged to the room), posted_by
     *
     * Additive. No existing table is altered.
     */
    public function up(): void
    {
        Schema::create('hotel_folio_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('folio_id')->constrained('hotel_folios')->cascadeOnDelete();
            $table->enum('category', ['room_service', 'restaurant', 'laundry', 'minibar', 'extra'])->default('extra');
            $table->string('description');
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('rate', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->foreignId('source_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('folio_id');
            $table->index('category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_folio_items');
    }
};
