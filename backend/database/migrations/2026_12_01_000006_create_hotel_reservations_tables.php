<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hotel_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('hotel_rooms')->cascadeOnDelete();
            $table->string('guest_name');
            $table->string('guest_phone')->nullable();
            $table->date('check_in');
            $table->date('check_out')->nullable();
            $table->decimal('rate', 10, 2);
            $table->enum('status', ['reserved', 'checked_in', 'checked_out', 'cancelled'])->default('reserved');
            $table->timestamps();
        });

        Schema::create('hotel_folios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('hotel_reservations')->cascadeOnDelete();
            $table->foreignId('room_id')->constrained('hotel_rooms')->cascadeOnDelete();
            $table->string('guest_name');
            $table->date('check_in');
            $table->date('check_out')->nullable();
            $table->integer('nights');
            $table->decimal('rate', 10, 2);
            $table->decimal('amount', 10, 2);
            $table->enum('status', ['open', 'paid'])->default('open');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_folios');
        Schema::dropIfExists('hotel_reservations');
    }
};
