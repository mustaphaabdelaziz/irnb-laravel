<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring services (spec 2026-12-25, P1): a supplier's per-trip service,
 * and the trips recorded by hand. A trip's link to a session, match or
 * activity is information only (no FK: the item may be deleted later).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id');
            $table->string('name', 150);
            $table->decimal('default_price', 12, 2)->default(0);
            $table->unsignedBigInteger('finance_category_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('group_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('supplier_id', 'services_supplier_fk')->references('id')->on('suppliers')->restrictOnDelete();
            $table->foreign('finance_category_id', 'services_fincat_fk')->references('id')->on('finance_categories')->nullOnDelete();
            $table->foreign('branch_id', 'services_branch_fk')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('category_id', 'services_category_fk')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('group_id', 'services_group_fk')->references('id')->on('training_groups')->nullOnDelete();
        });

        Schema::create('service_trips', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_id');
            $table->string('date', 10);
            $table->decimal('price', 12, 2);
            $table->string('linked_type', 20)->nullable();
            $table->unsignedBigInteger('linked_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('group_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['service_id', 'linked_type', 'linked_id'], 'service_trips_link_unique');
            $table->index(['service_id', 'date'], 'service_trips_service_date_index');
            $table->index(['linked_type', 'linked_id'], 'service_trips_link_index');
            $table->foreign('service_id', 'service_trips_service_fk')->references('id')->on('services')->restrictOnDelete();
            $table->foreign('branch_id', 'service_trips_branch_fk')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('category_id', 'service_trips_category_fk')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('group_id', 'service_trips_group_fk')->references('id')->on('training_groups')->nullOnDelete();
            $table->foreign('created_by', 'service_trips_created_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_trips');
        Schema::dropIfExists('services');
    }
};
