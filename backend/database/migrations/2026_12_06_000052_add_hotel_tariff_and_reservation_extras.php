<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel room tariff extras + reservation advance/guest details.
     *
     *   hotel_rooms        status enum gains `reserved`; extra bed/person
     *                      charges + tax rate (tariff flexibility).
     *   hotel_reservations gain a guest link, identity fields, guest count,
     *                      extra beds, advance payment + balance, and a
     *                      `no_show` status.
     *
     * All additive / enum-extended. No data is dropped.
     */
    public function up(): void
    {
        // Rooms: add `reserved` to the status enum + tariff extras.
        DB::statement("ALTER TABLE hotel_rooms MODIFY COLUMN status ENUM('available','occupied','cleaning','maintenance','reserved') NOT NULL DEFAULT 'available'");
        Schema::table('hotel_rooms', function (Blueprint $table) {
            $table->decimal('extra_bed_charge', 10, 2)->default(0)->after('rate_per_night');
            $table->decimal('extra_person_charge', 10, 2)->default(0)->after('extra_bed_charge');
            $table->decimal('tax_rate', 5, 2)->default(0)->after('extra_person_charge');
            $table->string('description')->nullable()->after('type');
        });

        // Reservations: guest profile link + identity + advance + no_show.
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->foreignId('guest_id')->nullable()->after('room_id')->constrained('hotel_guests')->nullOnDelete();
            $table->string('cnic_number', 40)->nullable()->after('guest_phone');
            $table->string('id_image')->nullable()->after('cnic_number');
            $table->unsignedTinyInteger('guests_count')->default(1)->after('id_image');
            $table->unsignedTinyInteger('extra_beds')->default(0)->after('guests_count');
            $table->decimal('advance_paid', 12, 2)->default(0)->after('rate');
            $table->decimal('balance_due', 12, 2)->default(0)->after('advance_paid');
        });
        DB::statement("ALTER TABLE hotel_reservations MODIFY COLUMN status ENUM('reserved','checked_in','checked_out','cancelled','no_show') NOT NULL DEFAULT 'reserved'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE hotel_rooms MODIFY COLUMN status ENUM('available','occupied','cleaning','maintenance') NOT NULL DEFAULT 'available'");
        Schema::table('hotel_rooms', function (Blueprint $table) {
            $table->dropColumn(['extra_bed_charge', 'extra_person_charge', 'tax_rate', 'description']);
        });
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('guest_id');
            $table->dropColumn(['cnic_number', 'id_image', 'guests_count', 'extra_beds', 'advance_paid', 'balance_due']);
        });
        DB::statement("ALTER TABLE hotel_reservations MODIFY COLUMN status ENUM('reserved','checked_in','checked_out','cancelled') NOT NULL DEFAULT 'reserved'");
    }
};
