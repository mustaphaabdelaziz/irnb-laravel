<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paying a coach books the expense on the expense category coded SAL
 * (CoachPayments::salaryCategory), and the category manager cannot set a code.
 * A database that lost the built-in SAL gets it back:
 * - a category coded SAL exists (active or not): nothing changes;
 * - an expense category named "Salaries / Wages" with no code takes the code;
 * - otherwise a built-in SAL is added (is_system, like the seeded ones: it
 *   cannot be deleted and keeps its base name, code and type). When another
 *   code holds the name, the new row is named "Salaries / Wages (SAL)" so the
 *   (type, name) unique index holds.
 * Idempotent.
 */
return new class extends Migration
{
    private const NAME = 'Salaries / Wages';

    public function up(): void
    {
        if (! Schema::hasTable('finance_categories')) {
            return;
        }

        $expense = fn () => DB::table('finance_categories')->where('type', 'expense');

        if ($expense()->where('code', 'SAL')->exists()) {
            return;
        }

        $twin = $expense()->where('name', self::NAME)
            ->where(fn ($q) => $q->whereNull('code')->orWhere('code', ''))
            ->orderBy('id')->value('id');
        if ($twin) {
            DB::table('finance_categories')->where('id', $twin)->update(['code' => 'SAL', 'updated_at' => now()]);

            return;
        }

        $nameTaken = $expense()->where('name', self::NAME)->exists();
        DB::table('finance_categories')->insert([
            'type' => 'expense',
            'name' => $nameTaken ? self::NAME.' (SAL)' : self::NAME,
            'name_ar' => 'الأجور والرواتب',
            'name_fr' => 'Salaires',
            'name_en' => self::NAME,
            'code' => 'SAL',
            'color' => '#ec4899',
            'sort_order' => ((int) $expense()->max('sort_order')) + 1,
            'is_active' => true,
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Intentionally empty: never delete a category that may hold expenses.
    }
};
