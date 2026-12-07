<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cheque management (received from customers / issued to suppliers).
     *
     *   direction    received | issued
     *   bank         the bank / branch the cheque is drawn on
     *   number       the cheque number
     *   amount       the face value
     *   due_date     the cheque date (post-dated cheques have a future date)
     *   status       pending | cleared | bounced | cancelled
     *   reference    the related sale / purchase / customer / supplier
     */
    public function up(): void
    {
        Schema::create('cheques', function (Blueprint $table) {
            $table->id();
            $table->enum('direction', ['received', 'issued']);
            $table->string('bank');
            $table->string('number');
            $table->decimal('amount', 12, 2);
            $table->date('cheque_date')->nullable();
            $table->date('due_date')->nullable();
            $table->enum('status', ['pending', 'cleared', 'bounced', 'cancelled'])->default('pending');
            $table->string('party_name')->nullable();   // customer or supplier name
            $table->string('reference')->nullable();    // order / purchase / invoice ref
            $table->string('business_type')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_type', 'status', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cheques');
    }
};
