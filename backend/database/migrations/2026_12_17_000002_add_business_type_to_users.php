<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tag users (staff/employees) with their business type so each vertical
     * sees only its own roster. Nullable/backward-compatible: an untagged user
     * (legacy, or a real login like super_owner/admin) belongs to every scope,
     * matching Setting::activeBusinessScope()'s "safe migration" behaviour.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('branch_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn('business_type');
        });
    }
};
