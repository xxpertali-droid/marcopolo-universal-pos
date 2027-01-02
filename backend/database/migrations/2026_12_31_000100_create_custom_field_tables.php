<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flexible custom fields for the GENERAL business vertical.
 *
 * A definition describes a user-defined field (product / customer / supplier /
 * service_order). Values are stored in a separate EAV table so any subject can
 * carry any set of fields without a schema change. Definitions are
 * business-scoped (a NULL business_type is the shared/legacy fallback) and
 * isolated per vertical by the `custom_fields` module gate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_field_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('business_type')->nullable()->index();
            // Which subject the field applies to (product/customer/supplier/service_order).
            $table->string('applies_to');
            // Machine key, unique per business + subject.
            $table->string('field_key');
            // Human label shown in forms.
            $table->string('label');
            // text | number | date | select | boolean | multiselect
            $table->string('field_type');
            // Options for select / multiselect (JSON array of strings).
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            // Explicit short index name: the auto-generated name exceeds MySQL's
            // 64-character identifier limit.
            $table->unique(['business_type', 'applies_to', 'field_key'], 'cfd_business_subject_key_unique');
        });

        Schema::create('custom_field_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('definition_id')->constrained('custom_field_definitions')->cascadeOnDelete();
            // Polymorphic subject (product/customer/supplier/service_order id).
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->text('value')->nullable();
            $table->timestamps();

            $table->unique(['definition_id', 'subject_type', 'subject_id']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_field_values');
        Schema::dropIfExists('custom_field_definitions');
    }
};
