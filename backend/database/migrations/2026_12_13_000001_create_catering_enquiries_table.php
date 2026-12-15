<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catering enquiries — the first stage of the catering funnel
     * (enquiry → quotation → booking). Soft-deleted so an archived enquiry
     * can be restored and history is preserved. `converted_event_id` records
     * the booking created from this enquiry so conversion is never duplicated.
     */
    public function up(): void
    {
        Schema::create('catering_enquiries', function (Blueprint $table) {
            $table->id();
            $table->string('business_type')->nullable()->index();
            $table->string('customer_name');
            $table->string('contact_number')->nullable();
            $table->string('whatsapp_number')->nullable();
            $table->string('event_type')->nullable();
            $table->date('event_date')->nullable();
            $table->integer('expected_guests')->default(0);
            $table->string('venue')->nullable();
            $table->string('location')->nullable();
            $table->string('required_menu')->nullable();
            $table->decimal('estimated_budget', 12, 2)->default(0);
            $table->text('special_requirements')->nullable();
            $table->date('follow_up_date')->nullable();
            $table->text('notes')->nullable();
            $table->enum('status', ['new', 'contacted', 'follow_up', 'quotation_sent', 'confirmed', 'lost', 'cancelled'])
                ->default('new');
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->unsignedBigInteger('converted_event_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'event_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_enquiries');
    }
};
