<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Category age moves (spec 2026-12-18): an optional age band per category, a lock
 * per registration, and one history line per category change. Constraint names are
 * explicit, as in the other registration migrations (MySQL names are global).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('categories', 'min_age')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->unsignedSmallInteger('min_age')->nullable();
                $table->unsignedSmallInteger('max_age')->nullable();
            });
        }

        if (! Schema::hasColumn('branch_player', 'category_locked')) {
            Schema::table('branch_player', function (Blueprint $table) {
                $table->boolean('category_locked')->default(false);
            });
        }

        if (! Schema::hasTable('registration_category_changes')) {
            Schema::create('registration_category_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('branch_registration_id');
                $table->unsignedBigInteger('from_category_id')->nullable();
                $table->unsignedBigInteger('to_category_id')->nullable();
                $table->date('changed_on');
                $table->unsignedBigInteger('user_id')->nullable();
                // review | manual
                $table->string('origin', 20);
                $table->timestamps();

                $table->foreign('branch_registration_id', 'reg_cat_reg_fk')->references('id')->on('branch_player')->cascadeOnDelete();
                $table->foreign('from_category_id', 'reg_cat_from_fk')->references('id')->on('categories')->nullOnDelete();
                $table->foreign('to_category_id', 'reg_cat_to_fk')->references('id')->on('categories')->nullOnDelete();
                $table->foreign('user_id', 'reg_cat_user_fk')->references('id')->on('users')->nullOnDelete();
                $table->index(['branch_registration_id', 'changed_on'], 'reg_cat_reg_date_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_category_changes');
        if (Schema::hasColumn('branch_player', 'category_locked')) {
            Schema::table('branch_player', fn (Blueprint $table) => $table->dropColumn('category_locked'));
        }
        if (Schema::hasColumn('categories', 'min_age')) {
            Schema::table('categories', fn (Blueprint $table) => $table->dropColumn(['min_age', 'max_age']));
        }
    }
};
