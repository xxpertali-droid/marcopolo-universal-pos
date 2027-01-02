<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel packages — pre-defined stay bundles (room + meals + amenities) sold
     * at a package price. A reservation linked via
     * `hotel_reservations.package_id` uses the package price instead of the
     * resolved room rate.
     *
     *   hotel_packages
     *     id, name, description, includes, room_type (nullable), rate_type
     *     ('per_night' | 'per_stay'), price, valid_from, valid_to, is_active,
     *     notes, created_by, timestamps
     *
     * Additive. `room_type` optionally scopes a package to one room type; null
     * means it applies to any room. `includes` is a free-text summary of what
     * the package covers (breakfast, airport pickup, etc.).
     */
    public function up(): void
    {
        Schema::create('hotel_packages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('includes')->nullable();
            $table->string('room_type', 100)->nullable();
            $table->string('rate_type', 20)->default('per_night'); // per_night | per_stay
            $table->decimal('price', 12, 2);
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_packages');
    }
};
