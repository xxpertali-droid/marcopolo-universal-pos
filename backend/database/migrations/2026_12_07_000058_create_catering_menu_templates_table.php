<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reusable catering menu templates.
     *
     * A template is a named set of menu lines (deg / platters / dishes) an
     * admin can apply to any event in one click, then tweak per event. Items
     * are stored as JSON (same shape as catering_events.menu) so a template
     * drops straight into the event form.
     *
     *   catering_menu_templates
     *     id, name, business_type, items (json), is_active, timestamps
     *
     * Additive.
     */
    public function up(): void
    {
        Schema::create('catering_menu_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('business_type', 40)->nullable(); // isolation; null = legacy/all
            $table->json('items')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['business_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_menu_templates');
    }
};
