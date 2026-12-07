<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catering_events', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('client_name');
            $table->string('client_phone')->nullable();
            $table->date('event_date');
            $table->string('venue')->nullable();
            $table->integer('guests')->default(0);
            $table->json('menu')->nullable();
            $table->decimal('total', 10, 2)->default(0);
            $table->decimal('advance_paid', 10, 2)->default(0);
            $table->enum('status', ['inquiry', 'booked', 'confirmed', 'completed', 'cancelled'])->default('inquiry');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_events');
    }
};
