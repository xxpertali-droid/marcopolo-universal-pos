<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Widen the notification `message` column. Sale-completed notifications
     * embed a serialized customer (and now customer group / credit-limit
     * fields), which outgrew the original varchar(255). TEXT is safe for the
     * longest message this app produces and is backward-compatible.
     */
    public function up(): void
    {
        Schema::table('user_notifications', function (Blueprint $table) {
            $table->text('message')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('user_notifications', function (Blueprint $table) {
            $table->string('message')->nullable()->change();
        });
    }
};
