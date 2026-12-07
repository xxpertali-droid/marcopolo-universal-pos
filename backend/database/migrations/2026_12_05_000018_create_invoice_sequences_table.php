<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Invoice-number sequences, one row per prefix (e.g. 'POS-').
     *
     * Each row is `lockForUpdate`-locked at allocation time so concurrent sales
     * are serialized and can NEVER produce the same order_number — the previous
     * `MAX(id)+1` approach raced under load and tripped the unique index.
     *
     * Safe / additive:
     *   - Table is new (no existing data touched).
     *   - Seeded from the current MAX numeric suffix per prefix so numbering
     *     stays continuous with historical invoices (no gaps, no re-use).
     */
    public function up(): void
    {
        Schema::create('invoice_sequences', function (Blueprint $table) {
            $table->string('prefix', 64)->primary();
            $table->unsignedBigInteger('next_value')->default(1);
            $table->timestamps();
        });

        // Seed from existing orders so the very next number is MAX+1 (or 1001
        // when no order exists yet, matching the historical starting point).
        $maxByPrefix = [];
        DB::table('pos_orders')->select('order_number')->pluck('order_number')
            ->each(function (string $orderNumber) use (&$maxByPrefix) {
                if (preg_match('/^(.*?)(\d+)$/', $orderNumber, $m)) {
                    $maxByPrefix[$m[1]] = max($maxByPrefix[$m[1]] ?? 0, (int) $m[2]);
                }
            });

        foreach ($maxByPrefix as $prefix => $maxNumber) {
            DB::table('invoice_sequences')->insertOrIgnore([
                'prefix' => $prefix,
                'next_value' => $maxNumber + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('invoice_sequences')->insertOrIgnore([
            'prefix' => 'POS-',
            'next_value' => 1001,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_sequences');
    }
};
