<?php

namespace App\Services\Player;

use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Support\Season;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Who no longer fits their category's age band, and where they could go (spec
 * 2026-12-18). Worked out live on every call: nothing is stored. Age is the season
 * start year minus the birth year, so the bands move by themselves every season.
 */
class CategoryPlacement
{
    public function ageIn(Season $season, ?CarbonInterface $birthdate): ?int
    {
        return $birthdate === null ? null : $season->startYear - $birthdate->year;
    }

    public function hasRule(Category $category): bool
    {
        return $category->min_age !== null || $category->max_age !== null;
    }

    public function fits(Category $category, int $age): bool
    {
        return $this->hasRule($category)
            && ($category->min_age === null || $age >= $category->min_age)
            && ($category->max_age === null || $age <= $category->max_age);
    }

    /** @return array{proposals: list<array>, choose: list<array>, cantDecide: list<array>} */
    public function review(Season $season, ?int $branchId = null): array
    {
        $out = ['proposals' => [], 'choose' => [], 'cantDecide' => []];
        $categories = Category::query()->get(['id', 'branch_id', 'name', 'name_ar', 'name_fr', 'name_en', 'min_age', 'max_age', 'is_active'])->keyBy('id');
        $ruled = $categories->filter(fn (Category $c) => $this->hasRule($c));
        if ($ruled->isEmpty()) {
            return $out;
        }

        $registrations = BranchRegistration::query()
            ->active()
            ->where('category_locked', false)
            ->whereIn('category_id', $ruled->keys()->all())
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            // Archived players are hidden from lists and never proposed.
            ->whereHas('player', fn ($q) => $q->where('archived', false))
            ->with(['player' => fn ($q) => $q->select(['id', 'birthdate', ...Player::NAME_COLUMNS])])
            ->get(['id', 'player_id', 'branch_id', 'category_id']);

        foreach ($registrations as $registration) {
            $row = $this->row($registration, $categories, $season);
            if ($row === null) {
                continue;
            }
            $section = match (true) {
                $row['reason'] !== null => 'cantDecide',
                count($row['candidate_ids']) === 1 => 'proposals',
                default => 'choose',
            };
            $out[$section][] = $row;
        }

        foreach ($out as $section => $rows) {
            usort($rows, fn (array $a, array $b) => [$a['branch_id'], $a['current_category_id'], $a['name']] <=> [$b['branch_id'], $b['current_category_id'], $b['name']]);
            $out[$section] = $rows;
        }

        return $out;
    }

    public function mismatchCount(Season $season): int
    {
        $review = $this->review($season);

        return count($review['proposals']) + count($review['choose']) + count($review['cantDecide']);
    }

    /** @param  Collection<int, Category>  $categories */
    private function row(BranchRegistration $registration, Collection $categories, Season $season): ?array
    {
        $current = $categories[$registration->category_id];
        $player = $registration->player;
        $age = $this->ageIn($season, $player->birthdate);
        if ($age !== null && $this->fits($current, $age)) {
            return null;
        }

        $candidates = $age === null ? collect() : $categories->filter(fn (Category $c) => $c->is_active
            && in_array($c->branch_id, [null, $registration->branch_id], false)
            && $this->fits($c, $age));

        return [
            'registration_id' => (int) $registration->id,
            'player_id' => (int) $player->id,
            'name' => $player->fullname,
            'branch_id' => $registration->branch_id === null ? null : (int) $registration->branch_id,
            'birth_year' => $player->birthdate?->year,
            'age' => $age,
            'current_category_id' => (int) $current->id,
            'direction' => match (true) {
                $age === null => null,
                $current->max_age !== null && $age > $current->max_age => 'up',
                default => 'down',
            },
            'target_category_id' => $candidates->count() === 1 ? (int) $candidates->first()->id : null,
            'candidate_ids' => $candidates->keys()->map(fn ($id) => (int) $id)->values()->all(),
            'reason' => match (true) {
                $age === null => 'no_birthdate',
                $candidates->isEmpty() => 'no_fit',
                default => null,
            },
        ];
    }
}
