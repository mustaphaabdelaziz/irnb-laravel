<?php

namespace App\Http\Controllers;

use App\Exceptions\Equipment\StockException;
use App\Http\Requests\Equipment\ReceiveStockRequest;
use App\Http\Requests\Equipment\RentEquipmentRequest;
use App\Http\Requests\Equipment\SplitLotRequest;
use App\Models\Branch;
use App\Models\EquipmentCatalog;
use App\Models\EquipmentHistory;
use App\Models\EquipmentItem;
use App\Models\EquipmentRental;
use App\Models\Player;
use App\Models\StorageLocation;
use App\Models\Transaction;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\Equipment\EquipmentLifecycleService;
use App\Services\Equipment\EquipmentStockService;
use App\Services\Equipment\SerialNumberService;
use App\Support\Export;
use App\Support\Import\ImportColumns;
use App\Support\Import\ImportRowError;
use App\Support\Money;
use App\Support\NameNormalizer;
use App\Support\Spreadsheet;
use App\Support\UiLang;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class EquipmentItemController extends Controller
{
    public function __construct(
        private EquipmentLifecycleService $lifecycle,
        private SerialNumberService $serials,
    ) {}

    /** Bring stock into the club. The only path that can spend money. */
    public function receive(ReceiveStockRequest $request, EquipmentStockService $stock): RedirectResponse
    {
        $item = $stock->receive($request->validated(), $request->user()?->id, $request->user());

        return redirect()->route('equipment.catalogs.show', $item->catalog_id)
            ->with('success', 'flash.equipment_stock_received');
    }

    /** Reclassify part of a lot — "3 of these 20 balls are punctured". */
    public function split(SplitLotRequest $request, EquipmentItem $item, EquipmentStockService $stock): RedirectResponse
    {
        try {
            $stock->splitLot(
                $item,
                (int) $request->validated('quantity'),
                $request->validated('condition'),
                $request->user()?->id,
                $request->validated('notes'),
            );
        } catch (StockException $e) {
            return back()->with('error', $e->toFlash());
        }

        return back()->with('success', 'flash.equipment_lot_split');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'catalog_id' => ['required', 'integer', 'exists:equipment_catalogs,id'],
            'designation' => ['nullable', 'string', 'max:255'],
            'purchase_date' => ['required', 'date'],
            'condition' => ['nullable', 'string', 'in:New,Good,Fair,Poor,Damaged'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($validated, $request) {
            $item = new EquipmentItem([
                'catalog_id' => $validated['catalog_id'],
                'designation' => $validated['designation'] ?? null,
                'purchase_date' => $validated['purchase_date'],
                'condition' => $validated['condition'] ?? 'New',
                'location' => $validated['location'] ?? null,
                'notes' => $validated['notes'] ?? null,
                // The price records what the unit is worth. It no longer
                // spends money: purchases go through receive-stock, where
                // recording the expense is an explicit choice.
                // Without Finance → view the price is ignored (D4).
                'unit_price' => Money::canSee($request->user()) ? ($validated['purchase_price'] ?? null) : null,
            ]);

            // Assigns unique_identifier and saves (with collision retry).
            $this->serials->assign($item);

            // A serialized item is always a single unit.
            ActivityRecorder::record($request->user(), ActivityAction::STOCK_RECEIVED, $item, ['quantity' => 1]);
        });

        return redirect()->route('equipment.catalogs.show', $validated['catalog_id'])
            ->with('success', 'flash.equipment_item_added');
    }

    public function previewSerial(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'catalog_id' => ['required', 'integer', 'exists:equipment_catalogs,id'],
            'purchase_date' => ['required', 'date'],
        ]);

        return response()->json([
            'serial' => $this->serials->previewNext($validated['catalog_id'], $validated['purchase_date']),
        ]);
    }

    public function update(Request $request, EquipmentItem $item): RedirectResponse
    {
        $validated = $request->validate([
            'designation' => ['nullable', 'string', 'max:255'],
            'purchase_date' => ['required', 'date'],
            'condition' => ['nullable', 'string', 'in:New,Good,Fair,Poor,Damaged'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ]);

        // Serial (unique_identifier) is immutable identity — never touched here.
        $item->update($validated);

        return back()->with('success', 'flash.equipment_item_updated');
    }

    public function destroy(EquipmentItem $item): RedirectResponse
    {
        if ($item->isRented()) {
            return back()->with('error', 'flash.item_is_rented');
        }

        $this->purge([$item->id]);

        return redirect()->route('equipment.catalogs.show', $item->catalog_id)
            ->with('success', 'flash.equipment_item_deleted');
    }

    public function bulkDestroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            // exists on the array itself: one whereIn query, not one per id.
            'ids' => ['required', 'array', 'min:1', 'max:500', 'exists:equipment_items,id'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $items = EquipmentItem::with('activeRental')
            ->whereIn('id', $validated['ids'])
            ->get();

        if ($items->contains(fn (EquipmentItem $item) => $item->isRented())) {
            return back()->with('error', 'flash.bulk_items_include_rented');
        }

        $catalogId = $items->firstOrFail()->catalog_id;
        $this->purge($items->modelKeys());

        return redirect()->route('equipment.catalogs.show', $catalogId)
            ->with('success', [
                'key' => 'flash.equipment_items_deleted',
                'params' => ['count' => $items->count()],
            ]);
    }

    public function rent(RentEquipmentRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $item = EquipmentItem::findOrFail($validated['equipment_item_id']);

        // Player from the team, or a free-text external person (no account).
        $rentable = $validated['rentable_type'] === 'Player'
            ? Player::findOrFail($validated['rentable_id'])
            : null;

        // The due date is derived from the expected rent period, so overdue
        // detection has a concrete date to compare against.
        $checkout = $validated['checkout_date'] ?? now()->toDateString();
        $dueDate = ! empty($validated['expected_days'])
            ? Carbon::parse($checkout)->addDays((int) $validated['expected_days'])->toDateString()
            : null;

        try {
            $this->lifecycle->rentOut($item, $rentable, [
                'quantity' => (int) ($validated['quantity'] ?? 1),
                'type' => $validated['type'] ?? 'rental',
                'checkout_date' => $checkout,
                'due_date' => $dueDate,
                'external_name' => $validated['external_name'] ?? null,
                'external_phone' => $validated['external_phone'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'user_id' => $request->user()?->id,
            ], $request->user());
        } catch (StockException $e) {
            return back()->with('error', $e->toFlash());
        }

        return back()->with('success', 'flash.equipment_issued');
    }

    public function returnItem(Request $request, EquipmentRental $rental): RedirectResponse
    {
        $validated = $request->validate([
            'quantity' => ['nullable', 'integer', 'min:1'],
            'condition' => ['nullable', 'string', 'in:New,Good,Fair,Poor,Damaged'],
            'return_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $this->lifecycle->returnItem($rental, [
                'quantity' => $validated['quantity'] ?? null,
                'condition' => $validated['condition'] ?? 'Good',
                'return_date' => $validated['return_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'user_id' => $request->user()?->id,
            ], $request->user());
        } catch (StockException $e) {
            return back()->with('error', $e->toFlash());
        }

        return back()->with('success', 'flash.equipment_returned');
    }

    public function repair(Request $request, EquipmentItem $item): RedirectResponse
    {
        $request->validate(['notes' => ['nullable', 'string']]);

        try {
            $this->lifecycle->sendToRepair($item, $request->user()?->id, $request->input('notes'));
        } catch (StockException $e) {
            return back()->with('error', $e->toFlash());
        }

        return back()->with('success', 'flash.equipment_sent_to_repair');
    }

    public function completeRepair(Request $request, EquipmentItem $item): RedirectResponse
    {
        $request->validate([
            'condition' => ['nullable', 'string', 'in:New,Good,Fair,Poor,Damaged'],
        ]);

        try {
            $this->lifecycle->completeRepair($item, $request->user()?->id, $request->input('condition') ?: 'Good');
        } catch (StockException $e) {
            return back()->with('error', $e->toFlash());
        }

        return back()->with('success', 'flash.equipment_repair_completed');
    }

    public function markLost(Request $request, EquipmentItem $item): RedirectResponse
    {
        $request->validate(['notes' => ['nullable', 'string']]);

        $this->lifecycle->markAsLost($item, $request->user()?->id, $request->input('notes'));

        return back()->with('success', 'flash.equipment_marked_as_lost');
    }

    public function markFound(Request $request, EquipmentItem $item): RedirectResponse
    {
        $request->validate(['notes' => ['nullable', 'string']]);

        try {
            $this->lifecycle->markAsFound($item, $request->user()?->id, $request->input('notes'));
        } catch (StockException $e) {
            return back()->with('error', $e->toFlash());
        }

        return back()->with('success', 'flash.equipment_found');
    }

    public function inventory(Request $request): Response
    {
        // Asset value is money: computed and sent only with Finance → view.
        $money = Money::canSee($request->user());

        // Units, not rows: one lot row can hold 100 dossards.
        $statusQuantities = EquipmentItem::query()
            ->selectRaw('status, SUM(quantity) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        // Damaged lots are in the store room but not lendable (EquipmentStockService::availableQuantity).
        $damagedUnits = (int) EquipmentItem::query()
            ->where('condition', EquipmentStockService::BLOCKING_CONDITION)
            ->whereNotIn('status', EquipmentStockService::BLOCKING_STATUSES)
            ->sum('quantity');

        // "Rented" cannot come from the status column any more: a lot of 20
        // with 10 units issued is still status Available. It comes from the
        // open rentals instead.
        $unitsOut = (int) EquipmentRental::query()
            ->whereNull('return_date')
            ->selectRaw('COALESCE(SUM(quantity - returned_quantity), 0) as out_units')
            ->value('out_units');

        $unblockedUnits = (int) $statusQuantities
            ->reject(fn ($quantity, $status) => in_array($status, EquipmentStockService::BLOCKING_STATUSES, true))
            ->sum();

        $summary = [
            'total' => (int) $statusQuantities->sum(),
            'available' => max(0, $unblockedUnits - $damagedUnits - $unitsOut),
            'rented' => $unitsOut,
            'under_repair' => (int) ($statusQuantities['Under Repair'] ?? 0),
            'lost' => (int) ($statusQuantities['Lost'] ?? 0),
            // In the store room but kept apart: not lendable until repaired.
            'damaged' => $damagedUnits,
        ];

        $conditionBreakdown = EquipmentItem::query()
            ->select('condition')
            ->selectRaw('SUM(quantity) as count')
            ->groupBy('condition')
            ->orderBy('condition')
            ->get()
            ->map(fn ($row) => ['condition' => $row->condition, 'count' => (int) $row->count])
            ->values();

        $blockedList = "'".implode("','", EquipmentStockService::BLOCKING_STATUSES)."'";
        // Quoted by the grammar: MySQL and MariaDB reserve the column's name.
        $damagedLot = DB::getQueryGrammar()->wrap('equipment_items.condition')." = '".EquipmentStockService::BLOCKING_CONDITION."'";

        $categoryBreakdown = DB::table('equipment_items')
            ->join('equipment_catalogs', 'equipment_catalogs.id', '=', 'equipment_items.catalog_id')
            ->leftJoin(DB::raw('(SELECT equipment_item_id, SUM(quantity - returned_quantity) AS out_units
                FROM equipment_rentals WHERE return_date IS NULL GROUP BY equipment_item_id) rentals_out'),
                'rentals_out.equipment_item_id', '=', 'equipment_items.id')
            ->groupBy('equipment_catalogs.category')
            ->selectRaw("equipment_catalogs.category as category,
                SUM(equipment_items.quantity) as total,
                SUM(CASE WHEN equipment_items.status IN ({$blockedList}) OR {$damagedLot} THEN 0
                    ELSE equipment_items.quantity - COALESCE(rentals_out.out_units, 0) END) as available,
                COALESCE(SUM(rentals_out.out_units), 0) as rented")
            ->orderBy('equipment_catalogs.category')
            ->get()
            ->map(fn ($row) => [
                'category' => $row->category,
                'total' => (int) $row->total,
                'available' => (int) $row->available,
                'rented' => (int) $row->rented,
            ])
            ->values();

        // Asset value: quantity x what a unit cost, falling back to the
        // catalog's reference value when a lot has no price of its own.
        $totalValue = ! $money ? null : (float) DB::table('equipment_items')
            ->join('equipment_catalogs', 'equipment_catalogs.id', '=', 'equipment_items.catalog_id')
            ->whereNotIn('equipment_items.status', ['Lost', 'Retired'])
            ->selectRaw('COALESCE(SUM(equipment_items.quantity *
                COALESCE(equipment_items.unit_price, equipment_catalogs.purchase_price, 0)), 0) as value')
            ->value('value');

        // Value per branch. Club-wide lots have no branch row, so they are
        // reported separately rather than silently dropped by the join.
        $valueByBranch = ! $money ? collect() : DB::table('branch_equipment_item')
            ->join('branches', 'branches.id', '=', 'branch_equipment_item.branch_id')
            ->join('equipment_items', 'equipment_items.id', '=', 'branch_equipment_item.equipment_item_id')
            ->join('equipment_catalogs', 'equipment_catalogs.id', '=', 'equipment_items.catalog_id')
            ->whereNotIn('equipment_items.status', ['Lost', 'Retired'])
            ->groupBy('branches.id', 'branches.name')
            ->selectRaw('branches.id as branch_id,
                SUM(equipment_items.quantity) as units,
                SUM(equipment_items.quantity *
                    COALESCE(equipment_items.unit_price, equipment_catalogs.purchase_price, 0)) as value')
            ->get();
        // The name in the reader's language, as the other pages show a branch.
        $branchNames = Branch::whereIn('id', $valueByBranch->pluck('branch_id'))->get()
            ->mapWithKeys(fn (Branch $branch) => [$branch->id => $branch->localized_name]);
        $valueByBranch = $valueByBranch
            ->map(fn ($row) => [
                'branch' => $branchNames[$row->branch_id] ?? '',
                'units' => (int) $row->units,
                'value' => (float) $row->value,
            ])
            ->sortBy('branch', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $clubWide = ! $money ? null : DB::table('equipment_items')
            ->join('equipment_catalogs', 'equipment_catalogs.id', '=', 'equipment_items.catalog_id')
            ->whereNotIn('equipment_items.status', ['Lost', 'Retired'])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('branch_equipment_item')
                ->whereColumn('branch_equipment_item.equipment_item_id', 'equipment_items.id'))
            ->selectRaw('COALESCE(SUM(equipment_items.quantity), 0) as units,
                COALESCE(SUM(equipment_items.quantity *
                    COALESCE(equipment_items.unit_price, equipment_catalogs.purchase_price, 0)), 0) as value')
            ->first();

        $overdueRentals = EquipmentRental::query()
            ->with(['equipmentItem.catalog', 'rentable'])
            ->whereNull('return_date')
            ->whereNotNull('due_date')
            // Assignments are open-ended and can never be late.
            ->where('type', '!=', 'assignment')
            ->whereDate('due_date', '<', now())
            ->get()
            ->map(fn (EquipmentRental $rental) => [
                'id' => $rental->id,
                'unique_identifier' => $rental->equipmentItem?->unique_identifier,
                'due_date' => $rental->due_date?->toDateString(),
                'catalog' => $rental->equipmentItem?->catalog
                    ? ['name' => $rental->equipmentItem->catalog->name]
                    : null,
                'quantity' => $rental->outstanding_quantity,
                // A team player or an external person — recipient_name covers both.
                'rented_to' => $rental->recipient_name ? ['name' => $rental->recipient_name] : null,
            ])
            ->values();

        return Inertia::render('Equipment/Inventory', [
            'summary' => $summary,
            ...($money ? [
                'totalValue' => $totalValue,
                'valueByBranch' => $valueByBranch,
                'clubWideValue' => ['units' => (int) $clubWide->units, 'value' => (float) $clubWide->value],
            ] : []),
            'canSeeMoney' => $money,
            'conditionBreakdown' => $conditionBreakdown,
            'categoryBreakdown' => $categoryBreakdown,
            'overdueRentals' => $overdueRentals,
        ]);
    }

    /** Detail keys about money (the price paid, the expense): Finance → view only. */
    private const MONEY_DETAILS = ['unit_price', 'transaction_id'];

    public function history(Request $request, EquipmentItem $item): Response
    {
        $money = Money::canSee($request->user());
        $item->load(['catalog', 'activeRental.rentable']);
        $active = $item->activeRental;
        $rentable = $active?->rentable;

        return Inertia::render('Equipment/History', [
            'item' => [
                'id' => $item->id,
                'unique_identifier' => $item->unique_identifier,
                'designation' => $item->designation,
                'status' => $item->status,
                'condition' => $item->condition,
                'location' => $item->location,
                'due_date' => $active?->due_date?->toDateString(),
                'catalog' => $item->catalog
                    ? ['id' => $item->catalog->id, 'name' => $item->catalog->name]
                    : null,
                // The current holder: a player (linkable) or an external person.
                'rented_to' => $active && $active->recipient_name ? [
                    'name' => $active->recipient_name,
                    'player_id' => $rentable instanceof Player ? $rentable->id : null,
                    'phone' => $active->external_phone,
                    'type' => $active->type,
                ] : null,
            ],
            'history' => $item->histories()
                ->with('user:id,name')
                ->orderByDesc('event_timestamp')
                ->get()
                ->map(fn (EquipmentHistory $event) => [
                    'id' => $event->id,
                    'event_type' => str_replace(' ', '_', strtolower((string) $event->event_type)),
                    'details' => $money || ! is_array($event->details)
                        ? $event->details
                        : array_diff_key($event->details, array_flip(self::MONEY_DETAILS)),
                    'created_at' => $event->event_timestamp?->toDateTimeString(),
                    'user' => $event->user?->name,
                ]),
        ]);
    }

    /**
     * Import columns shared by the template and the importer.
     * Found by header (ar / fr / en, or `legacy`: the old Arabic template's
     * header), else by this position — so keep the order. `example` is the
     * template's example cell; an i18n key when `localized`. The catalog is implicit
     * (the page the file is uploaded from); serials + status are assigned automatically.
     *
     * @var list<array{key:string, label:string, hint?:string, legacy:list<string>, example:string, localized?:bool}>
     */
    private const IMPORT_COLUMNS = [
        ['key' => 'designation', 'label' => 'col.designation', 'legacy' => ['التسمية'], 'example' => 'قميص رقم 10'],
        ['key' => 'purchase_date', 'label' => 'col.purchase_date', 'hint' => 'col.hint.date', 'legacy' => ['تاريخ الشراء (YYYY-MM-DD)'], 'example' => '2026-05-01'],
        ['key' => 'condition', 'label' => 'col.condition', 'legacy' => ['الحالة (New/Good/Fair/Poor/Damaged)'], 'example' => 'new', 'localized' => true],
        ['key' => 'location', 'label' => 'col.location', 'legacy' => ['الموقع'], 'example' => 'المخزن A'],
        ['key' => 'purchase_price', 'label' => 'col.purchase_price', 'legacy' => ['سعر الشراء'], 'example' => ''],
        ['key' => 'notes', 'label' => 'col.notes', 'legacy' => ['ملاحظات'], 'example' => ''],
    ];

    /** Stored condition code => UI label key (the one stateLabel() shows). */
    private const CONDITIONS = ['New' => 'new', 'Good' => 'good', 'Fair' => 'fair', 'Poor' => 'poor', 'Damaged' => 'damaged'];

    /** True when the row repeats the template's fixed example cells (designation, date, location). */
    private function isTemplateExample(array $data): bool
    {
        foreach (self::IMPORT_COLUMNS as $column) {
            if ($column['example'] === '' || ! empty($column['localized'])) {
                continue;
            }
            if (trim((string) ($data[$column['key']] ?? '')) !== $column['example']) {
                return false;
            }
        }

        return true;
    }

    public function importTemplate(Request $request): SymfonyResponse
    {
        $example = array_map(
            fn (array $c) => ($c['localized'] ?? false) ? UiLang::get($c['example']) : $c['example'],
            self::IMPORT_COLUMNS,
        );

        return Export::download(Export::format($request), 'equipment-items-template',
            (new ImportColumns(self::IMPORT_COLUMNS))->headers(), [$example]);
    }

    public function export(Request $request, EquipmentCatalog $catalog): SymfonyResponse
    {
        $rows = $catalog->items()->orderBy('unique_identifier')->get()->map(fn (EquipmentItem $item) => [
            $item->unique_identifier,
            $item->designation,
            EquipmentItem::stateLabel($item->condition),
            $item->location,
            EquipmentItem::stateLabel($item->status),
            $item->purchase_date,
            $item->notes,
        ]);

        $headers = array_map(fn (string $key) => UiLang::get($key), [
            'col.serial', 'col.designation', 'col.condition', 'col.location', 'col.status', 'col.purchase_date', 'col.notes',
        ]);

        // The catalog page's own title is the catalog name.
        return Export::download(Export::format($request), 'equipment-'.$catalog->id.'-'.now()->format('Y-m-d'),
            $headers, $rows->all(), $catalog->name);
    }

    public function import(Request $request, EquipmentCatalog $catalog): RedirectResponse
    {
        $money = Money::canSee($request->user());
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:10240'],
            // D4: without Finance → view the expense is refused and the price column ignored.
            'record_expense' => ['boolean', Rule::prohibitedIf(fn () => $request->boolean('record_expense') && ! $money)],
            'finance_account_id' => ['nullable', 'integer', Rule::exists('finance_accounts', 'id')->where('is_active', true)],
        ]);
        $recordExpense = $money && $request->boolean('record_expense');
        $accountId = $money ? ($request->integer('finance_account_id') ?: null) : null;

        try {
            $rows = Spreadsheet::readRows($request->file('file')->getRealPath());
        } catch (Throwable $e) {
            return back()->with('error', __('Could not read the file. Please use the provided template.'));
        }

        // Skip an export's title/spacer rows and the header row itself.
        [$headerRow, $map] = (new ImportColumns(self::IMPORT_COLUMNS))->locate($rows);
        $rows = array_values(array_slice($rows, $headerRow + 1));

        $imported = 0;
        $errors = [];
        // Storage places by spelling-insensitive key: a typed place takes the list's spelling.
        $places = StorageLocation::pluck('name')->mapWithKeys(fn ($name) => [NameNormalizer::key($name) => $name])->all();

        foreach ($rows as $i => $row) {
            $line = $headerRow + $i + 2; // the real spreadsheet row number
            $data = $this->mapImportRow($row, $map);

            // Skip fully-blank lines (an item needs no designation, but an empty row is noise).
            if (collect($data)->every(fn ($v) => $v === null || $v === '')) {
                continue;
            }

            // The template's own example line, left in by mistake, is not a unit.
            if ($this->isTemplateExample($data)) {
                continue;
            }

            if (($data['location'] ?? '') !== '' && $data['location'] !== null) {
                $place = $places[NameNormalizer::key($data['location'])] ?? null;
                if ($place === null) {
                    // Kept as typed, but said: the list is what the forms offer.
                    $errors[] = __('Row :line: place ":place" is not in the storage places list — kept as typed.', ['line' => $line, 'place' => $data['location']]);
                } else {
                    $data['location'] = $place;
                }
            }

            try {
                if (! $money) {
                    $data['purchase_price'] = null;
                }

                DB::transaction(function () use ($data, $catalog, $request, $recordExpense, $accountId) {
                    $item = new EquipmentItem([
                        'catalog_id' => $catalog->id,
                        'designation' => $data['designation'] ?: null,
                        'purchase_date' => $this->parseDate($data['purchase_date']) ?? now()->toDateString(),
                        'condition' => ImportColumns::value($data['condition'], self::CONDITIONS) ?? 'New',
                        'location' => $data['location'] ?: null,
                        // What the unit cost stays on the unit, expense or not.
                        'unit_price' => is_numeric($data['purchase_price']) && (float) $data['purchase_price'] > 0
                            ? (float) $data['purchase_price']
                            : null,
                        'notes' => $data['notes'] ?: null,
                    ]);

                    $this->serials->assign($item);

                    if ($recordExpense && is_numeric($data['purchase_price']) && (float) $data['purchase_price'] > 0) {
                        $transaction = Transaction::create([
                            'amount' => (float) $data['purchase_price'],
                            'transaction_date' => $item->purchase_date,
                            'transaction_type' => 'expense',
                            'category' => 'equipment',
                            'description' => __('Equipment purchase: :identifier', ['identifier' => $item->unique_identifier]),
                            'recorded_by_user_id' => $request->user()?->id,
                            'finance_account_id' => $accountId,
                            'status' => 'Paid',
                        ]);
                        $item->purchase_transaction_id = $transaction->id;
                        $item->save();
                    }
                });

                $imported++;
            } catch (Throwable $e) {
                // A closed season keeps its own sentence; a database error is
                // logged and the reader gets a sentence instead of English SQL.
                $errors[] = __('Row :line: :message', ['line' => $line, 'message' => ImportRowError::message($e)]);
            }
        }

        // One summary event for the whole file, never one per row.
        if ($imported > 0) {
            ActivityRecorder::record($request->user(), ActivityAction::EQUIPMENT_IMPORTED, $catalog, ['count' => $imported]);
        }

        $message = __(':count items imported successfully.', ['count' => $imported]);

        if ($errors !== []) {
            return back()->with('success', $message)->with('error', implode("\n", array_slice($errors, 0, 10)));
        }

        return back()->with('success', $message);
    }

    /**
     * @param  array<int, mixed>  $row
     * @param  array<string, int>  $map  column key => cell index (a column may be absent)
     * @return array<string, string|null>
     */
    private function mapImportRow(array $row, array $map): array
    {
        $data = [];
        foreach (self::IMPORT_COLUMNS as ['key' => $key]) {
            $value = $row[$map[$key] ?? -1] ?? null;
            $data[$key] = is_string($value) ? trim($value) : ($value === null ? null : trim((string) $value));
        }

        return $data;
    }

    private function parseDate(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Delete items with their cascade-child rows (rentals, histories, inventory
     * session lines) removed explicitly, so deletion is deterministic regardless
     * of DB FK enforcement. The purchase Transaction is intentionally kept. Note:
     * a past inventory session's stored `total_expected` count is not
     * retroactively decremented.
     *
     * @param  array<int, int>  $ids
     */
    private function purge(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            EquipmentRental::whereIn('equipment_item_id', $ids)->delete();
            EquipmentHistory::whereIn('item_id', $ids)->delete();
            DB::table('inventory_session_items')->whereIn('equipment_item_id', $ids)->delete();
            EquipmentItem::whereIn('id', $ids)->delete();
        });
    }
}
