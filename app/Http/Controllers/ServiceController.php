<?php

namespace App\Http\Controllers;

use App\Models\FinanceAccount;
use App\Models\PaymentOrder;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\ServiceTrip;
use App\Services\Services\ServiceLedger;
use App\Services\Services\ServiceLinks;
use App\Services\Services\ServicePayments;
use App\Services\Services\ServiceSeasonCost;
use App\Support\FinanceAccountLabel;
use App\Support\FiscalPeriod;
use App\Support\ListFilter;
use App\Support\Money;
use App\Support\ServiceLookups;
use App\Support\UiLang;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recurring services (spec 2026-12-25, P1). default_price, the expense
 * category and every total are money: sent and saved only with Finance → view.
 */
class ServiceController extends Controller
{
    public function index(Request $request, ServiceLedger $ledgers): Response
    {
        $money = Money::canSee($request->user());
        $season = FiscalPeriod::currentKey();
        $stats = ServiceTrip::query()
            ->whereBetween('date', [FiscalPeriod::start($season)->toDateString(), FiscalPeriod::end($season)->toDateString()])
            ->groupBy('service_id')
            ->selectRaw('service_id, count(*) as trips, sum(price) as total')
            ->get()->keyBy('service_id');
        // Trips or payments point at it: no delete button (Service::isInUse).
        $inUse = ServiceTrip::query()->distinct()->pluck('service_id')
            ->merge(ServicePayment::query()->distinct()->pluck('service_id'))
            ->map(fn ($id) => (int) $id)->flip();
        $services = Service::query()->with(['supplier:id,name', ...self::TAG_RELATIONS])->orderBy('name')->get();
        // Owed = all trips − counted payments, whatever the season (Finance → view only).
        $owed = $money ? $ledgers->balances($services->pluck('id')) : [];

        return Inertia::render('Services/Index', [
            'services' => $services
                ->map(fn (Service $service) => [
                    ...self::serviceProps($service, $money),
                    'in_use' => isset($inUse[$service->id]),
                    'season_trips' => (int) ($stats[$service->id]->trips ?? 0),
                    ...($money ? [
                        'season_total' => self::amount($stats[$service->id]->total ?? 0),
                        'owed' => $owed[$service->id] ?? '0.00',
                    ] : []),
                ])->values(),
            'suppliers' => ServiceLookups::suppliers(Service::query()->distinct()->pluck('supplier_id')->all()),
            'expenseCategories' => $money ? ServiceLookups::expenseCategories(Service::query()->whereNotNull('finance_category_id')->distinct()->pluck('finance_category_id')->all()) : [],
            ...ServiceLookups::tags(),
            // The season's cost by branch and by category (D12): Finance → view only.
            'season' => $money ? ServiceSeasonCost::build($season) : null,
            'canSeeMoney' => $money,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        // A service is never created at price 0 by someone who cannot see prices.
        abort_unless(Money::canSee($request->user()), 403);

        $this->save(new Service, $this->validated($request, null));

        return back()->with('success', 'flash.service_created');
    }

    public function update(Request $request, Service $service): RedirectResponse
    {
        $this->save($service, $this->validated($request, $service));

        return back()->with('success', 'flash.service_updated');
    }

    public function destroy(Service $service): RedirectResponse
    {
        if ($service->isInUse()) {
            return back()->with('error', 'flash.service_in_use');
        }

        $service->delete();

        return to_route('services.index')->with('success', 'flash.service_deleted');
    }

    /** Link-type filter values: the three types, plus "none" for unlinked trips. */
    private const LINK_FILTER = [...ServiceTrip::LINK_TYPES, 'none'];

    public function show(Request $request, Service $service, ServiceLinks $links, ServiceLedger $ledgers): Response
    {
        $money = Money::canSee($request->user());
        $season = FiscalPeriod::currentKey();
        $range = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $range['from'] ?? FiscalPeriod::start($season)->toDateString();
        $to = $range['to'] ?? FiscalPeriod::end($season)->toDateString();
        $specs = ['link_type' => self::LINK_FILTER, 'branch_id' => ListFilter::IDS, 'category_id' => ListFilter::IDS, 'group_id' => ListFilter::IDS];
        $types = ListFilter::get($request, 'link_type', $specs['link_type']);

        $trips = $service->trips()
            ->whereBetween('date', [$from, $to])
            ->when($types !== [], fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereIn('linked_type', array_values(array_diff($types, ['none'])))
                ->when(in_array('none', $types, true), fn (Builder $n) => $n->orWhereNull('linked_type'))))
            ->tap(function (Builder $q) use ($request, $specs) {
                foreach (['branch_id', 'category_id', 'group_id'] as $tag) {
                    $ids = ListFilter::get($request, $tag, $specs[$tag]);
                    if ($ids !== []) {
                        $q->whereIn($tag, $ids);
                    }
                }
            })
            ->orderByDesc('date')->orderByDesc('id')->get();
        $described = $links->describe($trips);
        // Statuses come from the whole ledger, whatever the filters show (Finance → view only).
        $ledger = $money ? $ledgers->build($service) : null;

        $service->load(['supplier:id,name', ...self::TAG_RELATIONS]);

        return Inertia::render('Services/Show', [
            'service' => self::serviceProps($service, $money),
            'trips' => $trips->map(fn (ServiceTrip $trip) => [
                'id' => $trip->id,
                'date' => $trip->date,
                'linked_type' => $trip->linked_type,
                'linked_id' => $trip->linked_id,
                'link_label' => $described[$trip->id]['label'],
                'link_state' => $described[$trip->id]['state'],
                'branch_id' => $trip->branch_id,
                'category_id' => $trip->category_id,
                'group_id' => $trip->group_id,
                'note' => $trip->note,
                ...($money ? ['price' => $trip->price, 'paid_status' => $ledger['statuses'][$trip->id] ?? null] : []),
            ])->values(),
            'totals' => ['count' => $trips->count(), ...($money ? ['sum' => self::amount($trips->sum('price'))] : [])],
            'range' => ['from' => $from, 'to' => $to],
            'filters' => ListFilter::echo($request, $specs),
            ...ServiceLookups::tags(),
            ...($money ? $this->moneyProps($request, $service, $ledger, $from, $to) : []),
            'canSeeMoney' => $money,
        ]);
    }

    /** The money card, the payments of the period and the Pay dialog's lists (Finance → view; paying → add). */
    private function moneyProps(Request $request, Service $service, array $ledger, string $from, string $to): array
    {
        $statement = ServiceLedger::statement($ledger, $from, $to);
        unset($statement['trips']);
        $canPay = ServicePayments::canPay($request->user());

        return [
            'money' => ['totals' => $ledger['totals'], 'range' => $statement],
            'canPay' => $canPay,
            'payOptions' => $canPay ? [
                'accounts' => FinanceAccount::selectable()
                    ->with(['branch:id,name,name_ar,name_fr,name_en', 'category:id,name,name_ar,name_fr,name_en'])->get()
                    ->map(fn (FinanceAccount $a) => ['id' => $a->id, 'label' => FinanceAccountLabel::for($a)])->values(),
                'methods' => PaymentOrder::METHODS,
                'categories' => ServiceLookups::expenseCategories($service->finance_category_id),
                'canPaymentOrder' => $request->user()->hasPermission('payment_orders', 'add'),
            ] : null,
        ];
    }

    /** The links serviceProps() and Service::prefillTags() read; eager-loaded wherever services are listed or shown. */
    public const TAG_RELATIONS = ['branches:id', 'categories:id,branch_id', 'groups:id,branch_id,category_id'];

    /** Saves the service and its lists in one transaction. */
    private function save(Service $service, array $data): void
    {
        $lists = ['branch_ids' => 'branches', 'category_ids' => 'categories', 'group_ids' => 'groups'];

        DB::transaction(function () use ($service, $data, $lists) {
            $service->fill(array_diff_key($data, $lists))->save();
            foreach ($lists as $key => $relation) {
                if (array_key_exists($key, $data)) {
                    $service->{$relation}()->sync($data[$key] ?? []);
                }
            }
        });
    }

    /** What every screen shows of a service; money only when allowed. */
    public static function serviceProps(Service $service, bool $money): array
    {
        return [
            'id' => $service->id,
            'name' => $service->name,
            'supplier_id' => $service->supplier_id,
            'supplier_name' => $service->supplier?->name,
            ...$service->tagIds(),
            'is_active' => $service->is_active,
            'notes' => $service->notes,
            ...($money ? [
                'default_price' => $service->default_price,
                'finance_category_id' => $service->finance_category_id,
            ] : []),
        ];
    }

    /** Amounts leave the server as 2-decimal strings. */
    public static function amount(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function validated(Request $request, ?Service $service): array
    {
        $rules = [
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')],
            'name' => ['required', 'string', 'max:150'],
            // Lists (2026-12-26); a list left out of the request is kept as it is.
            'branch_ids' => ['sometimes', 'nullable', 'array'],
            'branch_ids.*' => ['integer', 'distinct', Rule::exists('branches', 'id')],
            'category_ids' => ['sometimes', 'nullable', 'array'],
            'category_ids.*' => ['integer', 'distinct', Rule::exists('categories', 'id')],
            'group_ids' => ['sometimes', 'nullable', 'array'],
            'group_ids.*' => ['integer', 'distinct', Rule::exists('training_groups', 'id')],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];

        if (Money::canSee($request->user())) {
            $rules['default_price'] = ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'];
            $rules['finance_category_id'] = ['nullable', 'integer', Rule::exists('finance_categories', 'id')->where('type', 'expense')];
        }

        $data = $request->validate($rules);
        // Its payments went to this supplier: the service keeps it (spec 2026-12-25, P3).
        if ($service !== null && (int) $data['supplier_id'] !== (int) $service->supplier_id && $service->payments()->exists()) {
            throw ValidationException::withMessages(['supplier_id' => UiLang::get('svc.supplier_locked')]);
        }
        $data['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : ($service?->is_active ?? true);

        return $data;
    }
}
