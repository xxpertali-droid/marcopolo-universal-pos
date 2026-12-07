<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backups', function (Blueprint $table) {
            $table->id();
            $table->string('filename')->unique();
            $table->string('type')->default('manual');            // manual | daily | weekly | monthly
            $table->string('scope')->default('full');             // full | database | files
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('status')->default('completed');       // completed | failed
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->index(['type', 'status']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backups');
    }
};
