<?php

namespace App\Services\Player;

use App\Models\BranchRegistration;
use App\Models\RegistrationCategoryChange;
use Illuminate\Support\Collection;

/**
 * The past categories of a branch registration: one dated line per change, written by
 * the registration's `updated` hook for every writer. A review apply wraps its saves in
 * during() so its lines carry the season start and the `review` origin. That date is only
 * the history line: training groups always end the day before the change is saved.
 *
 * Bound as a singleton (AppServiceProvider): the context must survive between
 * the caller and the model hook.
 */
class CategoryHistory
{
    /** @var array{origin: string, on: string}|null */
    private ?array $context = null;

    public function during(string $origin, string $on, callable $fn): mixed
    {
        $previous = $this->context;
        $this->context = ['origin' => $origin, 'on' => substr($on, 0, 10)];

        try {
            return $fn();
        } finally {
            $this->context = $previous;
        }
    }

    public function moveDate(): string
    {
        return $this->context['on'] ?? now()->toDateString();
    }

    public function record(BranchRegistration $registration, ?int $from, ?int $to, string $on): RegistrationCategoryChange
    {
        return RegistrationCategoryChange::create([
            'branch_registration_id' => $registration->id,
            'from_category_id' => $from,
            'to_category_id' => $to,
            'changed_on' => substr($on, 0, 10),
            'user_id' => auth()->id(),
            'origin' => $this->context['origin'] ?? RegistrationCategoryChange::ORIGIN_MANUAL,
        ]);
    }

    /** @param  Collection<int, BranchRegistration>  $registrations */
    public function attachTo(Collection $registrations): void
    {
        $lines = RegistrationCategoryChange::query()
            ->whereIn('branch_registration_id', $registrations->modelKeys())
            ->with(['fromCategory', 'toCategory', 'user:id,name,firstname,lastname'])
            ->orderByDesc('changed_on')
            ->orderByDesc('id')
            ->get()
            ->groupBy('branch_registration_id');

        $category = fn ($c) => $c === null ? null : ['id' => $c->id, 'localized_name' => $c->localized_name];

        $registrations->each(fn (BranchRegistration $registration) => $registration->setAttribute(
            'category_history',
            ($lines[$registration->id] ?? collect())->map(fn (RegistrationCategoryChange $line) => [
                'id' => $line->id,
                'from_category' => $category($line->fromCategory),
                'to_category' => $category($line->toCategory),
                'changed_on' => $line->changed_on->toDateString(),
                'origin' => $line->origin,
                'user' => $line->user?->fullname,
            ])->values()->all(),
        ));
    }
}
