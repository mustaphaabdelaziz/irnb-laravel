<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Category;
use App\Models\FinanceCategory;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use Illuminate\Database\Eloquent\Builder;

/** Lists the Services screens offer (spec 2026-12-25). */
final class ServiceLookups
{
    /** Branch → category → group, as the attendance pickers get them. */
    public static function tags(): array
    {
        return [
            'branches' => Branch::query()->orderBy('id')->get()
                ->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->localized_name])->values()->all(),
            'categories' => Category::query()->orderBy('name')->get()
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->localized_name, 'branch_id' => $c->branch_id, 'is_active' => (bool) ($c->is_active ?? true)])
                ->values()->all(),
            'groups' => TrainingGroup::options()->all(),
        ];
    }

    /** Active suppliers, plus the ones a service already names ($keep: one id or a list). */
    public static function suppliers(int|array|null $keep = null): array
    {
        $keepIds = array_values(array_filter(array_map('intval', (array) $keep)));

        return Supplier::query()
            ->where(fn (Builder $q) => $q->where('is_active', true)->when($keepIds, fn (Builder $q, array $ids) => $q->orWhereIn('id', $ids)))
            ->orderBy('name')->get(['id', 'name', 'activity'])
            ->map(fn (Supplier $s) => ['value' => $s->id, 'label' => $s->name, 'description' => (string) $s->activity])
            ->values()->all();
    }

    /** Active expense categories, plus the ones services already name ($keep: one id or a list). Money: callers check Finance → view. */
    public static function expenseCategories(int|array|null $keep = null): array
    {
        $keepIds = array_values(array_filter(array_map('intval', (array) $keep)));

        return FinanceCategory::query()->where('type', 'expense')
            ->where(fn (Builder $q) => $q->where('is_active', true)->when($keepIds, fn (Builder $q, array $ids) => $q->orWhereIn('id', $ids)))
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (FinanceCategory $c) => ['id' => $c->id, 'name' => $c->localized_name ?? $c->name])
            ->values()->all();
    }
}
