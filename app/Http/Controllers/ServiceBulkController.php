<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Service;
use App\Models\TrainingGroup;
use App\Services\Services\ServiceBulkTrips;
use App\Support\Money;
use App\Support\ServiceLookups;
use App\Support\UiLang;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Add several trips" on a service (spec 2026-12-25, P2, D9). The page's
 * preview rows are built on the server; the save re-checks them in one
 * transaction. Prices are money: sent and taken only with Finance → view.
 */
class ServiceBulkController extends Controller
{
    public function create(Request $request, Service $service, ServiceBulkTrips $bulk): Response|RedirectResponse
    {
        if (! $service->is_active) {
            return to_route('services.show', $service)->with('error', 'flash.service_inactive');
        }

        $money = Money::canSee($request->user());
        $service->load(['supplier:id,name', ...ServiceController::TAG_RELATIONS]);
        $query = $this->query($request, $service);
        ['rows' => $rows, 'truncated' => $truncated] = $bulk->preview($service, $query, $money);

        return Inertia::render('Services/Bulk', [
            'service' => ServiceController::serviceProps($service, $money),
            'query' => $query,
            'rows' => $rows,
            'truncated' => $truncated,
            'maxRows' => ServiceBulkTrips::MAX_ROWS,
            'maxPreview' => ServiceBulkTrips::MAX_PREVIEW,
            ...ServiceLookups::tags(),
            'canSeeMoney' => $money,
        ]);
    }

    public function store(Request $request, Service $service, ServiceBulkTrips $bulk): RedirectResponse
    {
        if (! $service->is_active) {
            return back()->with('error', 'flash.service_inactive');
        }

        $money = Money::canSee($request->user());
        $rules = [
            // The period the rows were listed for: an unlinked row outside it is skipped.
            'from' => ['bail', 'required', 'string', 'date_format:Y-m-d'],
            'to' => ['bail', 'required', 'string', 'date_format:Y-m-d', Rule::when(is_string($request->input('from')), 'after_or_equal:from'), $this->periodRule($request)],
            'rows' => ['required', 'array', 'min:1', 'max:'.ServiceBulkTrips::MAX_ROWS],
            'rows.*.linked_type' => ['nullable', Rule::in(ServiceBulkTrips::LINK_TYPES)],
            'rows.*.linked_id' => ['nullable', 'required_with:rows.*.linked_type', 'integer'],
            'rows.*.date' => ['bail', 'required', 'string', 'date_format:Y-m-d'],
            'rows.*.branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'rows.*.category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'rows.*.group_id' => ['nullable', 'integer', Rule::exists('training_groups', 'id')],
            'rows.*.note' => ['nullable', 'string', 'max:500'],
        ];
        if ($money) {
            $rules['rows.*.price'] = ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'];
        }

        $data = $request->validate($rules, [
            'rows.max' => strtr(UiLang::get('svc.bulk_too_many'), ['{max}' => (string) ServiceBulkTrips::MAX_ROWS]),
        ]);

        try {
            ['created' => $created, 'skipped' => $skipped] = $bulk->save($service, $data['rows'], $request->user(), $money, $data['from'], $data['to']);
        } catch (UniqueConstraintViolationException) {
            return back()->with('error', 'flash.service_trips_conflict');
        }

        if ($created === 0) {
            return back()->with('error', 'flash.service_trips_none_added');
        }

        return to_route('services.show', ['service' => $service, 'from' => $data['from'], 'to' => $data['to']])->with('success', $skipped === 0
            ? ['key' => 'flash.service_trips_added', 'params' => ['count' => $created]]
            : ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => $created, 'skipped' => $skipped]]);
    }

    /** At most MAX_DAYS days, from and to included. */
    private function periodRule(Request $request): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($request) {
            $utc = new DateTimeZone('UTC');
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', is_string($request->input('from')) ? $request->input('from') : '', $utc);
            $end = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value, $utc);
            if ($start && $end && $start->diff($end)->days >= ServiceBulkTrips::MAX_DAYS) {
                $fail(UiLang::get('svc.bulk_period_too_long'));
            }
        };
    }

    /**
     * The page's query. With no mode yet, the scope starts from the service's
     * lists — a tag only where its list holds exactly one; once the user asks
     * for a list, an empty scope field means "all".
     *
     * @return array{mode: ?string, from: string, to: string, branch_id: ?int, category_id: ?int, group_id: ?int, weekdays: list<int>}
     */
    private function query(Request $request, Service $service): array
    {
        $data = $request->validate([
            'mode' => ['nullable', Rule::in(ServiceBulkTrips::MODES)],
            'from' => ['bail', 'required_with:mode', 'nullable', 'string', 'date_format:Y-m-d'],
            'to' => [
                'bail', 'required_with:mode', 'nullable', 'string', 'date_format:Y-m-d', Rule::when(is_string($request->input('from')), 'after_or_equal:from'),
                $this->periodRule($request),
            ],
            // An id deleted since the link was made is dropped below, not an error (no redirect loop).
            'branch_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'group_id' => ['nullable', 'integer'],
            'weekdays' => ['exclude_unless:mode,weekdays', 'required', 'array'],
            'weekdays.*' => ['integer', 'between:1,7'],
        ], [
            'weekdays.required' => UiLang::get('svc.bulk_weekdays_required'),
        ]);

        $mode = $data['mode'] ?? null;
        $known = [
            'branch_id' => Branch::query()->whereKey($data['branch_id'] ?? 0)->exists(),
            'category_id' => Category::query()->whereKey($data['category_id'] ?? 0)->exists(),
            'group_id' => TrainingGroup::query()->whereKey($data['group_id'] ?? 0)->exists(),
        ];
        $prefill = $service->prefillTags();
        $tag = fn (string $key) => $mode === null
            ? $prefill[$key]
            : (isset($data[$key]) && $known[$key] ? (int) $data[$key] : null);
        $weekdays = array_values(array_unique(array_map('intval', $data['weekdays'] ?? [])));
        sort($weekdays);

        return [
            'mode' => $mode,
            'from' => $data['from'] ?? today()->startOfMonth()->toDateString(),
            'to' => $data['to'] ?? today()->toDateString(),
            'branch_id' => $tag('branch_id'),
            'category_id' => $tag('category_id'),
            'group_id' => $tag('group_id'),
            'weekdays' => $weekdays,
        ];
    }
}
