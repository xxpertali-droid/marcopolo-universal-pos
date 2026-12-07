<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menu modifiers / add-ons (restaurant).
     *
     * A modifier group (e.g. "Cheese", "Spice level", "Size") attaches to a
     * menu product and lists the options the guest may pick. Groups are either
     * required (the guest MUST pick at least one, e.g. a burger size) or
     * optional (e.g. "extra cheese" add-ons). Options may carry an extra price
     * that is added to the order line.
     *
     *   modifier_groups        the group definition (required/multiple caps)
     *   modifier_options       the selectable options within a group (+ price)
     *   product_modifier_group the many-to-many link product ⇄ group
     *   pos_order_item_modifiers the options chosen on a sold order line (a
     *                            snapshot of the option name + extra price so
     *                            history stays correct after the menu changes)
     */
    public function up(): void
    {
        Schema::create('modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('business_type')->nullable()->index();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_multiple')->default(false);
            $table->unsignedSmallInteger('min_selections')->default(0);
            $table->unsignedSmallInteger('max_selections')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('modifier_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('modifier_group_id')->constrained('modifier_groups')->cascadeOnDelete();
            $table->string('name');
            $table->decimal('extra_price', 10, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['modifier_group_id', 'is_active']);
        });

        Schema::create('product_modifier_group', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('modifier_group_id')->constrained('modifier_groups')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'modifier_group_id']);
        });

        Schema::create('pos_order_item_modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_order_item_id')->constrained('pos_order_items')->cascadeOnDelete();
            $table->foreignId('modifier_group_id')->nullable()->constrained('modifier_groups')->nullOnDelete();
            $table->foreignId('modifier_option_id')->nullable()->constrained('modifier_options')->nullOnDelete();
            $table->string('group_name')->nullable();
            $table->string('option_name');
            $table->decimal('extra_price', 10, 2)->default(0);
            $table->decimal('quantity', 10, 3)->default(1);
            $table->timestamps();

            $table->index('pos_order_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_order_item_modifiers');
        Schema::dropIfExists('product_modifier_group');
        Schema::dropIfExists('modifier_options');
        Schema::dropIfExists('modifier_groups');
    }
};
