<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schools, lycées, universities and training centres (owner, 2026-12-18),
 * picked on each school year instead of a typed name. The old `institution`
 * text column stays as a read-only fallback.
 *
 * Runs outside a transaction: on SQLite adding the foreign key rebuilds
 * player_academic_years, and only outside a transaction can foreign keys be
 * switched off for it — inside one, dropping the old table would cascade away
 * every trimester (player_academic_records). Each step checks its own work,
 * because the desktop build runs migrate on every boot.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('institutions')) {
            Schema::create('institutions', function (Blueprint $table) {
                $table->id();
                $table->string('name', 255);
                // primary | middle | secondary | university | vocational (Institution::TYPES)
                $table->string('type', 20)->nullable();
                $table->foreignId('wilaya_id')->nullable()->constrained('country_states')->nullOnDelete();
                $table->string('city')->nullable();
                $table->string('address')->nullable();
                $table->timestamps();

                $table->index('name');
            });
        }

        if (! Schema::hasColumn('player_academic_years', 'institution_id')) {
            if (DB::getDriverName() === 'sqlite') {
                // A plain ALTER keeps the table (no rebuild), so no trimester can cascade away.
                DB::statement('ALTER TABLE player_academic_years ADD COLUMN institution_id integer NULL REFERENCES institutions (id) ON DELETE SET NULL');
            } else {
                Schema::table('player_academic_years', function (Blueprint $table) {
                    $table->foreignId('institution_id')->nullable()->after('institution')
                        ->constrained('institutions')->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('player_academic_years', 'institution_id')) {
            Schema::table('player_academic_years', function (Blueprint $table) {
                $table->dropConstrainedForeignId('institution_id');
            });
        }

        Schema::dropIfExists('institutions');
    }
};
