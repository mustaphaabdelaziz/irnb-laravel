<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The built-in categories of change owed to players (spec 2026-12-18, P5).
 * They are system categories and inactive: the transaction form never offers
 * them, and only the change paths book on them (LegacyFinanceCategory maps
 * the slugs by code). For each code:
 * - a category with that code exists: nothing changes;
 * - otherwise it is added; when another row holds the name, the new one is
 *   named "<name> (<CODE>)" so the (type, name) unique index holds.
 * Idempotent.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        ['CHO', 'income', 'Change owed to players', 'باقٍ مستحق للاعبين', 'Monnaie due aux joueurs'],
        ['CHR', 'expense', 'Change given back to players', 'باقٍ أُرجع للاعبين', 'Monnaie rendue aux joueurs'],
        ['CHA', 'expense', 'Change used for player payments', 'باقٍ استُعمل في دفعات اللاعبين', 'Monnaie utilisée pour les paiements'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('finance_categories')) {
            return;
        }

        foreach (self::CATEGORIES as [$code, $type, $name, $ar, $fr]) {
            $ofType = fn () => DB::table('finance_categories')->where('type', $type);

            if ($ofType()->where('code', $code)->exists()) {
                continue;
            }

            $nameTaken = $ofType()->where('name', $name)->exists();
            DB::table('finance_categories')->insert([
                'type' => $type,
                'name' => $nameTaken ? "{$name} ({$code})" : $name,
                'name_ar' => $ar,
                'name_fr' => $fr,
                'name_en' => $name,
                'code' => $code,
                'color' => '#94a3b8',
                'sort_order' => ((int) $ofType()->max('sort_order')) + 1,
                'is_active' => false,
                'is_system' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Intentionally empty: never delete a category that may hold transactions.
    }
};
