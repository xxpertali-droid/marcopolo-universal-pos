<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catering & event management expansion.
 *
 * Additive only: every new table is event-scoped or business-type scoped, and
 * catering_events gains only nullable columns (existing rows keep working). No
 * column is dropped or renamed.
 *
 *   catering_venues              venue master (capacity, rental cost)
 *   catering_packages            reusable packages (per-head / flat + items)
 *   catering_event_quotes        immutable quotation snapshots (versioned)
 *   catering_event_milestones    payment milestones (advance / installments)
 *   catering_event_costs         manual cost lines by category
 *   catering_event_recipes       recipe lines scaled by guest count
 *   catering_production_plans    production schedule per event
 *   catering_production_items    dishes to produce (recipe / product)
 *   catering_event_reservations  ingredient reservations (no double deduct)
 *   catering_consumptions        planned vs actual food consumption
 *   catering_leftovers           leftover tracking / disposition
 *   catering_event_invoices      event invoices
 *   catering_event_refunds       refunds against an event
 *   catering_event_contracts     client contract / signature record
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catering_venues', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name');
            $table->string('address')->nullable();
            $table->integer('capacity')->default(0);
            $table->decimal('rental_cost', 12, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['business_type', 'is_active']);
        });

        Schema::create('catering_packages', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name');
            $table->string('description', 500)->nullable();
            $table->enum('pricing_mode', ['per_head', 'package'])->default('per_head');
            $table->decimal('per_head_rate', 12, 2)->default(0);
            $table->decimal('package_price', 12, 2)->default(0);
            $table->integer('min_guests')->default(0);
            $table->json('items')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('catering_events', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->after('client_phone')->index();
            $table->unsignedBigInteger('venue_id')->nullable()->after('venue')->index();
            $table->unsignedBigInteger('package_id')->nullable()->after('pricing_mode')->index();
            $table->unsignedBigInteger('converted_order_id')->nullable()->after('status');
            $table->timestamp('completed_at')->nullable()->after('status');
            $table->timestamp('stock_deducted_at')->nullable()->after('completed_at');
        });

        Schema::create('catering_event_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->integer('guest_count')->default(0);
            $table->string('pricing_mode', 30)->nullable();
            $table->decimal('per_head_rate', 12, 2)->default(0);
            $table->decimal('package_price', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->json('extra_items')->nullable();
            $table->json('menu')->nullable();
            $table->json('recipe_items')->nullable();
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('cost', 12, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['catering_event_id', 'version']);
        });

        Schema::create('catering_event_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->string('label', 120);
            $table->decimal('percentage', 5, 2)->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->date('due_date')->nullable();
            $table->enum('status', ['pending', 'invoiced', 'paid', 'cancelled'])->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['catering_event_id', 'status']);
        });

        Schema::create('catering_event_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->enum('category', ['ingredient', 'production', 'labour', 'transportation', 'equipment', 'packaging', 'additional'])->default('additional');
            $table->string('description', 255)->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['catering_event_id', 'category']);
        });

        Schema::create('catering_event_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->unsignedBigInteger('recipe_id')->nullable()->index();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->string('name', 150);
            $table->decimal('yield_qty', 12, 2)->default(1);
            $table->integer('guests')->default(0);
            $table->decimal('batches', 12, 2)->default(0);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->timestamps();
            $table->index(['catering_event_id']);
        });

        Schema::create('catering_production_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->string('business_type', 40)->nullable()->index();
            $table->date('production_date')->nullable();
            $table->enum('status', ['draft', 'scheduled', 'in_progress', 'completed', 'cancelled'])->default('draft');
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['catering_event_id', 'status']);
        });

        Schema::create('catering_production_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_production_plan_id')->constrained('catering_production_plans')->cascadeOnDelete();
            $table->unsignedBigInteger('recipe_id')->nullable()->index();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->string('name', 150);
            $table->decimal('planned_qty', 12, 3)->default(0);
            $table->decimal('produced_qty', 12, 3)->default(0);
            $table->string('unit', 30)->default('pc');
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('catering_event_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable()->index();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->enum('status', ['reserved', 'released', 'consumed'])->default('reserved');
            $table->timestamps();
            $table->index(['catering_event_id', 'status']);
        });

        Schema::create('catering_consumptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->string('name', 150)->nullable();
            $table->decimal('planned_qty', 12, 3)->default(0);
            $table->decimal('consumed_qty', 12, 3)->default(0);
            $table->string('unit', 30)->default('pc');
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->timestamp('recorded_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['catering_event_id']);
        });

        Schema::create('catering_leftovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->string('name', 150)->nullable();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->string('unit', 30)->default('pc');
            $table->enum('disposition', ['discarded', 'donated', 'staff', 'sold', 'returned'])->default('discarded');
            $table->decimal('value', 12, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['catering_event_id']);
        });

        Schema::create('catering_event_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->string('invoice_no', 60)->unique();
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->enum('status', ['draft', 'issued', 'paid', 'void'])->default('issued');
            $table->date('issued_at')->nullable();
            $table->date('due_date')->nullable();
            $table->json('items')->nullable();
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['catering_event_id', 'status']);
        });

        Schema::create('catering_event_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('reason', 255)->nullable();
            $table->string('method', 30)->default('cash');
            $table->enum('status', ['pending', 'approved', 'paid', 'rejected'])->default('approved');
            $table->timestamp('refunded_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['catering_event_id', 'status']);
        });

        Schema::create('catering_event_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->string('contract_no', 60)->nullable();
            $table->text('terms')->nullable();
            $table->enum('status', ['draft', 'sent', 'signed', 'cancelled'])->default('draft');
            $table->timestamp('signed_at')->nullable();
            $table->string('signed_by', 150)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->unique('catering_event_id');
        });

        // Equipment rental charge and delivery scheduling/cost are additive.
        Schema::table('catering_equipment_issues', function (Blueprint $table) {
            $table->decimal('rental_charge', 12, 2)->default(0)->after('quantity_damaged');
        });

        Schema::table('catering_deliveries', function (Blueprint $table) {
            $table->timestamp('scheduled_at')->nullable()->after('setup_time');
            $table->decimal('cost', 12, 2)->default(0)->after('delivered_at');
            $table->string('status', 30)->default('scheduled')->after('cost');
        });
    }

    public function down(): void
    {
        // Additive migration — never rolled back on production data.
    }
};
