<?php

namespace App\Reports\Finance;

use App\Models\Branch;
use App\Models\Coach;
use App\Models\CoachPayment;
use App\Reports\Column;
use App\Reports\Filter;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Services\Coaches\CoachLedger;
use App\Support\Season;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Every paid coach's money for a date range, from CoachLedger (same numbers
 * as the coach page and the statement). The branch filter only picks which
 * coaches are listed; amounts are always the coach's whole ledger.
 */
class CoachFeesSummary extends Report
{
    /** @var array<string, Collection<int, array<string, mixed>>> */
    private array $memo = [];

    public function __construct(private readonly CoachLedger $ledgers) {}

    public function key(): string
    {
        return 'coach_fees';
    }

    public function category(): string
    {
        return 'finance';
    }

    public function module(): string
    {
        return 'finance';
    }

    public function icon(): string
    {
        return 'money';
    }

    public function filters(): array
    {
        return [
            Filter::date('from', 'reports.filter.from'),
            Filter::date('to', 'reports.filter.to'),
            Filter::select('branch_id', 'reports.filter.branch', Branch::orderBy('name')->get()
                ->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->localized_name])->all()),
        ];
    }

    public function columns(): array
    {
        return [
            new Column('name', 'att.coach'),
            new Column('sessions', 'coach.page.counted', Column::NUMBER),
            new Column('earned', 'coach.money.earned', Column::MONEY, true),
            new Column('deductions', 'coach.money.deductions', Column::MONEY, true),
            new Column('paid_gross', 'coach.money.paid_gross', Column::MONEY, true),
            new Column('withheld', 'coach.money.withheld', Column::MONEY, true),
            new Column('net_paid', 'coach.money.net_paid', Column::MONEY, true),
            new Column('balance', 'coach.money.balance', Column::MONEY, true),
        ];
    }

    public function sortable(): array
    {
        return ['name' => 'name', 'balance' => 'balance', 'earned' => 'earned'];
    }

    public function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    public function landscape(): bool
    {
        return true;
    }

    public function note(ReportFilters $filters): ?string
    {
        return $filters->filled('branch_id') ? 'reports.finance.coach_fees.branch_note' : null;
    }

    public function rows(ReportFilters $filters): Collection
    {
        return $this->memo[serialize($filters->values())] ??= $this->build($filters);
    }

    public function totals(ReportFilters $filters): array
    {
        $rows = $this->rows($filters);

        return collect(['earned', 'deductions', 'paid_gross', 'withheld', 'net_paid', 'balance'])
            ->mapWithKeys(fn (string $k) => [$k => round($rows->sum($k), 2)])->all();
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = $this->rows($filters);

        return [
            ['label' => 'coach.money.earned', 'value' => round($rows->sum('earned'), 2), 'format' => 'money'],
            ['label' => 'coach.money.net_paid', 'value' => round($rows->sum('net_paid'), 2), 'format' => 'money'],
            ['label' => 'coach.money.balance', 'value' => round($rows->sum('balance'), 2), 'format' => 'money'],
        ];
    }

    /** @return array{0: string, 1: string} */
    private function range(ReportFilters $filters): array
    {
        $season = Season::current();
        $from = $filters->filled('from') ? (string) $filters->get('from') : $season->start()->toDateString();
        $to = $filters->filled('to') ? (string) $filters->get('to') : $season->end()->toDateString();

        return $to < $from ? [$to, $from] : [$from, $to];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function build(ReportFilters $filters): Collection
    {
        [$from, $to] = $this->range($filters);
        $coaches = Coach::query()->where('is_paid', true)
            ->when($filters->filled('branch_id'), fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereHas('sessionLines.trainingSession', fn (Builder $s) => $s->where('branch_id', $filters->get('branch_id'))->whereBetween('date', [$from, $to]))
                ->orWhereHas('schedules', fn (Builder $s) => $s->where('branch_id', $filters->get('branch_id'))
                    ->where('valid_from', '<=', $to)
                    ->where(fn (Builder $v) => $v->whereNull('valid_to')->orWhere('valid_to', '>=', $from)))))
            ->orderBy('name')->get();

        return $coaches->map(function (Coach $coach) use ($from, $to) {
            $statement = CoachLedger::statement($this->ledgers->build($coach), $from, $to);
            $t = $statement['totals'];
            $sessions = count(array_filter($statement['items'], fn (array $i) => $i['type'] === 'session'));
            $counted = array_filter($statement['payments'], fn (array $p) => $p['state'] === CoachPayment::COUNTED);
            $active = $sessions > 0 || $statement['adjustments'] !== [] || $counted !== [] || (float) $statement['closing'] != 0.0;

            return $active ? [
                'coach_id' => $coach->id,
                'name' => $coach->name,
                'sessions' => $sessions,
                'earned' => (float) $t['earned'],
                'deductions' => (float) $t['deductions'],
                'paid_gross' => (float) $t['paid_gross'],
                'withheld' => (float) $t['withheld'],
                'net_paid' => (float) $t['net_paid'],
                'balance' => (float) $statement['closing'],
            ] : null;
        })->filter()->values();
    }
}
