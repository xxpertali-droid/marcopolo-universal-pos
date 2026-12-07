<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Purchase invoices + partial receiving.
     *
     * `purchases` gains the supplier's invoice number and the payment due date
     * (a purchase may be a PO first, invoiced and paid later). `purchase_items`
     * gains `received_quantity` so a purchase can be received incrementally:
     * received_quantity = quantity means fully received, < quantity means a
     * partial receipt is still outstanding. Legacy rows are untouched
     * (received_quantity defaults to quantity for already-received purchases).
     */
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->string('invoice_number')->nullable()->after('reference')->index();
            $table->date('due_date')->nullable()->after('purchase_date');
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            $table->integer('received_quantity')->default(0)->after('quantity');
        });

        // Already-received legacy rows: mark as fully received.
        DB::table('purchase_items')->whereNull('received_quantity')->orWhere('received_quantity', 0)
            ->update(['received_quantity' => DB::raw('quantity')]);
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn(['invoice_number', 'due_date']);
        });
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->dropColumn('received_quantity');
        });
    }
};
