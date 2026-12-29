<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prescription verification workflow. A prescription can be verified by an
 * authorised user before (or after) dispensing; the verification records who
 * verified it and when. Verification is an additive, tracked state — it does
 * not change the existing dispense flow (a prescription-required sale still
 * works exactly as before).
 *
 * Additive and nullable/defaulted — existing prescriptions read as unverified.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('prescriptions', 'verification_status')) {
            return;
        }

        Schema::table('prescriptions', function (Blueprint $table) {
            $table->string('verification_status')->default('unverified')->after('status');
            $table->timestamp('verified_at')->nullable()->after('verification_status');
            $table->foreignId('verified_by')->nullable()->after('verified_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('prescriptions', 'verification_status')) {
            return;
        }

        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dropForeign(['verified_by']);
            $table->dropColumn(['verification_status', 'verified_at', 'verified_by']);
        });
    }
};
