<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Allow products to be soft-deleted.
 *
 * The stock_transfers.product_id foreign key is ON DELETE RESTRICT, so a hard
 * delete of a referenced product is blocked by MySQL. Soft deletes keep the row
 * (deleted_at is set instead of removing it), so a product referenced by stock
 * transfers — or any other history table — can be retired without breaking the
 * foreign-key constraint, and historical rows keep their product reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
