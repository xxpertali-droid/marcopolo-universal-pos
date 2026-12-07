<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Daily production plans (bakery).
     *
     * A plan lists how much of each recipe is to be produced on a given day.
     * Running a plan creates one ProductionBatch per item (deducting the raw
     * ingredients and adding the finished stock), so the daily bake is planned
     * and executed as a unit.
     *
     *   production_plans       the day's plan (draft → approved → completed)
     *   production_plan_items  recipe + planned/produced quantities
     *
     * All additive.
     */
    public function up(): void
    {
        Schema::create('production_plans', function (Blueprint $table) {
            $table->id();
            $table->date('plan_date');
            $table->enum('status', ['draft', 'approved', 'completed', 'cancelled'])->default('draft');
            $table->text('notes')->nullable();
            $table->string('business_type')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('plan_date');
            $table->unique(['plan_date', 'business_type']);
        });

        Schema::create('production_plan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_plan_id')->constrained('production_plans')->cascadeOnDelete();
            $table->foreignId('recipe_id')->constrained('recipes')->cascadeOnDelete();
            $table->decimal('planned_qty', 10, 3)->default(1);
            $table->decimal('produced_qty', 10, 3)->default(0);
            $table->timestamps();

            $table->unique(['production_plan_id', 'recipe_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_plan_items');
        Schema::dropIfExists('production_plans');
    }
};
