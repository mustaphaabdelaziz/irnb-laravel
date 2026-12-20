<?php

namespace App\Http\Controllers;

use App\Enums\AcademicCertificate;
use App\Http\Requests\Player\BulkUpdatePlayersRequest;
use App\Http\Requests\Player\StorePlayerRequest;
use App\Http\Requests\Player\UpdatePlayerRequest;
use App\Models\Branch;
use App\Models\Category;
use App\Models\DocumentType;
use App\Models\FinanceAccount;
use App\Models\Institution;
use App\Models\MemberJob;
use App\Models\Player;
use App\Models\PlayerAcademicRecord;
use App\Models\PlayerEmergencyContact;
use App\Models\PlayerStatus;
use App\Models\Position;
use App\Models\SportingStatus;
use App\Models\Subscription;
use App\Models\TrainingGroup;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WebsiteConfig;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\Attendance\AttendanceStatusCatalog;
use App\Services\Attendance\GroupMembership;
use App\Services\Dashboard\ModuleStats;
use App\Services\Finance\DefaultRegisterResolver;
use App\Services\Finance\PlayerChangeLedger;
use App\Services\Handouts\HandoutRoster;
use App\Services\Pdf\ClubHeader;
use App\Services\Pdf\PdfService;
use App\Services\Player\CategoryHistory;
use App\Services\Player\DocumentChecklist;
use App\Services\Player\DocumentStats;
use App\Services\Player\MembershipNumber;
use App\Services\Player\MissingDocuments;
use App\Services\Player\PlayerDocumentService;
use App\Services\Player\PlayerOverview;
use App\Services\Player\RegisterPlayerService;
use App\Services\Player\RegistrationCounts;
use App\Services\Player\RegistrationDisplay;
use App\Services\Player\RegistrationService;
use App\Services\Player\StatusHistory;
use App\Services\Storage\FileStorageService;
use App\Support\AlgeriaGeo;
use App\Support\CertificateThresholds;
use App\Support\ClubIdentity;
use App\Support\Export;
use App\Support\ListFilter;
use App\Support\Media;
use App\Support\Money;
use App\Support\Season;
use App\Support\TransactionTitle;
use App\Support\UiLang;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class PlayerController extends Controller
{
    public function index(Request $request): Response
    {
        // Missing documents per row, computed in SQL — the twin of the player
        // page's checklist (DocumentChecklist; the two are tested to agree).
        // One branch selected: that registration's. Otherwise any active one's.
        [$missingSql, $missingBindings] = DocumentChecklist::missingCountSql(null, null, $this->selectedBranch($request));

        // Debts are money: only with Finance → view (docs/superpowers/specs/2026-12-14-money-gate-design.md).
        $money = Money::canSee($request->user());

        $query = Player::query()
            ->select('players.*')
            ->when($money, fn ($query) => $query->selectRaw('players.outstanding_debt as total_debt'))
            ->selectRaw("{$missingSql} as missing_documents_count", $missingBindings)
            // Only the lookups the rows show, without their timestamps and
            // descriptions: serialising those (on the club clock) for every row
            // was most of a long page's time.
            ->with([
                'category:id,name,name_ar,name_fr,name_en',
                'position:id,name,abbreviation,branch_id',
                'otherPositions:positions.id,positions.name,positions.abbreviation,positions.branch_id',
                'status:id,name,name_ar,name_fr,name_en,sort_order,is_active,code',
            ]);

        $this->applyPlayerFilters($query, $request);

        // One branch selected: each row shows that registration. None or several: the main one, on players.*.
        $shownBranch = $this->selectedBranch($request);
        $this->withShownRegistration($query, $shownBranch);

        // Page size picked on the list; anything else falls back to 25.
        $perPage = in_array((int) $request->input('per_page'), [25, 50, 100, 200], true)
            ? (int) $request->input('per_page')
            : 25;

        $players = $query->orderBy('lastname')->orderBy('firstname')
            ->paginate($perPage)
            ->withQueryString();

        // The rows never show the age, and working it out (a date difference
        // on the club clock) was ~0.2 ms a row.
        $display = RegistrationDisplay::make();
        $players->getCollection()->each(function (Player $player) use ($display, $shownBranch, $money) {
            $player->setAppends(['fullname']);
            if (! $money) {
                $player->makeHidden('outstanding_debt');
            }
            if ($shownBranch !== null) {
                $display->overlay($player, $shownBranch)->unsetRelation('registrations');
            }
        });

        // Prefer the current-locale name, falling back to the base name.
        $locale = in_array(app()->getLocale(), ['ar', 'fr', 'en'], true) ? app()->getLocale() : 'en';

        // Every chart describes the same population the list is showing, but
        // each one ignores its OWN filter — otherwise picking a category
        // collapses the category chart to a single 100% slice and the user can
        // no longer switch category by clicking it.
        // Per registration: a two-branch player counts in both bars (the page says so).
        // Every chart is a closure: while a search is typed the page reloads only
        // the rows, and asks for the charts once the typing settles.
        $categoryStats = fn () => RegistrationCounts::byCategory(
            $this->statsQuery($request, 'category_id'),
            $this->filteredBranches($request),
            $this->chartsIncludeLeft($request),
        )
            ->map(fn (object $row) => ['category_id' => $row->key, 'name' => $row->name, 'count' => $row->total])
            ->values();

        // One branch: that registration's status. Otherwise once per person, overall.
        $statusCol = 'player_statuses.name_'.$locale;
        $statusStats = fn () => ($shownBranch !== null
            ? RegistrationCounts::byStatus($this->statsQuery($request, 'status'), [$shownBranch], includeLeft: true)
                ->map(fn (object $row) => ['status_id' => $row->key, 'name' => $row->name, 'count' => $row->total])
            : $this->statsQuery($request, 'status')
                ->leftJoin('player_statuses', 'player_statuses.id', '=', 'players.status_id')
                ->groupBy('players.status_id', 'player_statuses.name', $statusCol)
                ->selectRaw("players.status_id, COALESCE(NULLIF({$statusCol}, ''), player_statuses.name) as name, COUNT(*) as total")
                ->orderByDesc('total')
                ->get()
                ->map(fn ($row) => [
                    'status_id' => $row->status_id,
                    'name' => $row->name,
                    'count' => (int) $row->total,
                ]))
            ->values();

        $positionStats = fn () => ($shownBranch !== null
            ? RegistrationCounts::rows($this->statsQuery($request, 'position_id'), [$shownBranch], $this->chartsIncludeLeft($request))
                ->leftJoin('positions', 'positions.id', '=', 'reg.position_id')
                ->groupBy('reg.position_id', 'positions.name')
                ->selectRaw('reg.position_id as position_id, positions.name, COUNT(*) as total')
            : $this->statsQuery($request, 'position_id')
                ->leftJoin('positions', 'positions.id', '=', 'players.position_id')
                ->groupBy('players.position_id', 'positions.name')
                ->selectRaw('players.position_id, positions.name, COUNT(*) as total'))
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'position_id' => $row->position_id,
                'name' => $row->name,
                'count' => (int) $row->total,
            ])
            ->values();

        // Age buckets in SQL. This previously loaded every player's birthdate
        // into PHP and counted them in a loop on each request.
        $ageStats = fn () => $this->ageStats($request);

        $familyStats = fn () => $this->familyStats($request);

        // Lookup lists are closures: the page's filter reloads ask only for the
        // filter-dependent props, so these queries are skipped on every search.
        return Inertia::render('Players/Index', [
            'players' => $players,
            // A closure like the lookups below: the strip is unfiltered, so a
            // filter reload should not pay to recompute it.
            'strip' => fn (): array => app(ModuleStats::class)->players($money),
            // The debt column, card line and header show only with Finance → view.
            'canSeeMoney' => $money,
            'categories' => fn () => Category::with('branch:id,name,name_ar,name_fr,name_en')->orderBy('name')->get(['id', 'name', 'name_ar', 'name_fr', 'name_en', 'branch_id']),
            'branches' => fn () => Branch::orderBy('name')->get(),
            // positions feeds the bulk-edit field picker as well as the filter.
            // Its branch tells apart two sports' positions sharing a name.
            'positions' => fn () => Position::with('branch')->orderBy('name')->get(['id', 'name', 'branch_id']),
            'playerStatuses' => fn () => PlayerStatus::orderBy('sort_order')->get(),
            // Every family name on file, for the family filter's searchable list.
            'familyNames' => fn () => Player::query()
                ->where('archived', false)
                ->whereNotNull('lastname')
                ->where('lastname', '!=', '')
                ->groupBy('lastname')
                ->orderBy('lastname')
                ->selectRaw('lastname, COUNT(*) as total')
                ->get()
                ->map(fn ($row) => ['name' => $row->lastname, 'count' => (int) $row->total])
                ->values(),
            // The "missing type X" options: only types that can be missing, and
            // with one branch selected, only those that branch requires.
            'documentTypes' => fn () => DocumentType::query()
                ->where('is_active', true)
                ->where('is_required', true)
                ->when($this->selectedBranch($request), fn ($query, $branchId) => $query->whereHas('branches', fn ($branches) => $branches->whereKey($branchId)))
                ->ordered()
                ->get(['id', 'code', 'name', 'name_ar', 'name_fr', 'name_en']),
            'categoryStats' => $categoryStats,
            'statusStats' => $statusStats,
            'positionStats' => $positionStats,
            'ageStats' => $ageStats,
            'familyStats' => $familyStats,
            // Document completion of every player the list matches (all
            // pages, the rows' own filters). Needs documents/view, like the
            // player checklist; a closure so other partial reloads skip it.
            'documentStats' => fn (): ?array => $request->user()?->hasPermission('documents', 'view')
                ? app(DocumentStats::class)->summary($this->statsQuery($request), null, $this->selectedBranch($request))
                : null,
            // Multi-select filters come back as lists, whatever shape was sent.
            'filters' => ListFilter::echo($request, $this->filterSpecs(), ['search', 'archived', 'per_page']),
            // Default school year of the academic results printout.
            'currentSchoolYear' => Season::current()->startYear,
        ]);
    }

    public function show(Request $request, Player $player): Response
    {
        // Debts, subscriptions and payments are money: none of them is loaded or
        // sent without Finance → view, unless the viewer holds a money module
        // that owns them (Subscriptions or Transactions), which keeps its own
        // money as before (docs/superpowers/specs/2026-12-14-money-gate-design.md).
        $user = $request->user();
        $money = Money::canSee($user)
            || (bool) $user?->hasPermission('subscriptions', 'view')
            || (bool) $user?->hasPermission('transactions', 'view');

        $player->load([
            'category',
            'wilaya',
            'position',
            'otherPositions',
            'memberJob',
            'status',
            'branches',
            'registrations.branch',
            'registrations.category',
            'registrations.position',
            'registrations.status',
            'registrations.sportingStatus',
            'emergencyContacts',
            'achievements',
            // Only what the equipment card shows: an item's unit price and a
            // catalog's purchase price are money and never needed here.
            'equipmentRentals.equipmentItem:id,catalog_id,unique_identifier',
            'equipmentRentals.equipmentItem.catalog:id,name',
        ]);

        if ($money) {
            $player->load([
                'playerSubscriptions.subscription',
                'playerSubscriptions.transaction',
                'playerSubscriptions.payments',
            ]);
        } else {
            $player->makeHidden('outstanding_debt');
        }

        // Only students carry an education section; a worker's past school years
        // stay stored but are not sent, so the page has nothing to show.
        // Years come oldest first, each with its trimesters T1 → T3.
        if ($player->is_student) {
            $player->load(['academicYears.records', 'academicYears.school']);
        }

        // Instance-only append (not $appends on the model): is_overdue re-implements
        // EquipmentRental::getIsOverdueAttribute() so the page doesn't have to, without
        // making every serialized rental elsewhere carry the extra attribute.
        $player->equipmentRentals->each->append('is_overdue');

        // Each branch's past statuses, as `status_history` on its registration.
        app(StatusHistory::class)->attachTo($player->registrations);
        // Each branch's past categories, as `category_history` on its registration.
        app(CategoryHistory::class)->attachTo($player->registrations);

        $moneyProps = $money ? $this->moneyProps($player, $user) : null;
        $documents = $user?->hasPermission('documents', 'view') ? DocumentChecklist::forPlayer($player) : null;
        $mainBranchId = RegistrationDisplay::make()->main($player)?->branch_id;
        // Two branches or more: each branch's overview, so the badges, chips and
        // lines follow the page's branch switch (owner 2026-12-20).
        $overviews = app(PlayerOverview::class);
        $branchIds = $player->registrations->pluck('branch_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $overviewBranches = count($branchIds) > 1
            ? $overviews->forBranches($player, $user, $moneyProps, $documents, $branchIds)
            : null;

        return Inertia::render('Players/Show', [
            'player' => $player,
            // The choices of a hand-typed history line, inactive ones included: the past may use them.
            'playerStatuses' => PlayerStatus::orderBy('sort_order')->get(),
            // The tab the page opens on, and the ID it shows first.
            'mainBranchId' => $mainBranchId,
            // The training group of each branch card today, by branch id ({} when none).
            'playerGroups' => (object) $this->groupsByBranch($player),
            // The money block (debt, subscriptions, payments): absent without Finance → view.
            'canSeeMoney' => $money,
            ...($moneyProps ?? []),
            // The Overview tab: to-do, tiles and tab badges, each behind its right (spec 2026-12-20 §3).
            'overview' => $overviewBranches[$mainBranchId] ?? $overviews->build($player, $user, $moneyProps, $documents, $mainBranchId),
            // The same, per branch id; null for a player in one branch or none (the page then uses `overview`).
            'overviewBranches' => $overviewBranches === null ? null : (object) $overviewBranches,
            'certificateThresholds' => CertificateThresholds::all(),
            // Default school year for a new grade: the club's season, not the browser's clock.
            'currentSchoolYear' => Season::current()->startYear,
            // The school-year forms' institution picker: slim, and only where the
            // academic section shows (students).
            'institutions' => $player->is_student ? Institution::options() : [],
            // Owner decision: documents have their own permission. Without
            // documents/view the checklist is not even sent to the page.
            'documents' => $documents,
            // Free items (uniform, gift): their own right; absent without handouts → view.
            'handouts' => $request->user()?->hasPermission('handouts', 'view')
                ? app(HandoutRoster::class)->forPlayer($player)
                : null,
            // The attendance card fetches its own data (attendance.players.show);
            // the page only carries the status names and colours it draws with.
            'attendanceCodes' => $request->user()?->hasPermission('attendance', 'view')
                ? app(AttendanceStatusCatalog::class)->codes()
                : null,
        ]);
    }

    /**
     * The player page's money: payment history, payable subscriptions, debt and
     * the registers (with their balances). Only for a viewer with Finance → view.
     *
     * @return array<string, mixed>
     */
    private function moneyProps(Player $player, ?User $user): array
    {
        $transactions = Transaction::query()
            ->with([...Transaction::FINANCE_ACCOUNT_LABEL, ...TransactionTitle::RELATIONS])
            ->where('related_entity_type', 'Player')
            ->where('related_entity_id', $player->id)
            ->where('archived', false)
            ->orderByDesc('transaction_date')
            ->get()
            // is_player_payment: only those are corrected here; any other row opens the Correct page.
            ->each(fn (Transaction $transaction) => TransactionTitle::decorate($transaction)->append('is_player_payment'));

        $locked = Transaction::copyLockedIds($transactions->pluck('id'));
        // The last payment of a hand-over that left change takes it along when cancelled: the dialog says so.
        $ledger = app(PlayerChangeLedger::class);
        $cancelsChange = $ledger->changeCancellingIds($transactions);
        // The change the pencil shows and can lower (null: the row carries none).
        $carried = $ledger->changeCarried($cancelsChange, $transactions);
        $transactions->each(fn (Transaction $transaction) => $transaction->setAttribute('copy_locked', isset($locked[$transaction->id]))
            ->setAttribute('change_amount', $carried[$transaction->id] ?? null)
            ->setAttribute('cancels_change', ($cancelsChange[$transaction->id] ?? null) === 'source')
            ->setAttribute('cancels_change_direct', ($cancelsChange[$transaction->id] ?? null) === 'direct'));

        $financeAccounts = FinanceAccount::selectable()->get();
        $registers = new DefaultRegisterResolver($financeAccounts);

        // Registers carry their live balance: only for someone who may take a
        // payment here, or who sees the club's money anyway.
        $registersVisible = Money::canSee($user) || (bool) $user?->hasPermission('transactions', 'add');

        return [
            'transactions' => $transactions,
            'availableSubscriptions' => $this->availableSubscriptions($player, $registers),
            'totalDebt' => $player->calculateTotalDebt(),
            // What the club owes the player (spec 2026-12-18, P5).
            'changeOwed' => app(PlayerChangeLedger::class)->summary($player),
            'financeAccounts' => $registersVisible ? $financeAccounts : [],
            'defaultFinanceAccountId' => $registers->forPlayer($player)?->id,
        ];
    }

    /**
     * The subscription catalog this player may pay, with their status for each:
     * every subscription open to one of their active registrations (mandatory and optional),
     * plus any other subscription they are already assigned to, so existing
     * debts stay payable.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function availableSubscriptions(Player $player, DefaultRegisterResolver $registers): Collection
    {
        $assigned = $player->playerSubscriptions->keyBy('subscription_id');
        $display = RegistrationDisplay::make();

        return Subscription::query()
            ->where(fn ($query) => $query
                ->where(fn ($open) => $open->openTo($player))
                ->orWhereIn('id', $assigned->keys()->filter()))
            ->with(['branches:id', 'categories:id'])
            ->orderByDesc('year')
            ->orderBy('name')
            ->get()
            ->map(function (Subscription $s) use ($player, $assigned, $registers, $display) {
                $ps = $assigned->get($s->id);
                $owed = $s->amountFor($player, $display);

                return [
                    'subscription_id' => $s->id,
                    'player_subscription_id' => $ps?->id,
                    'name' => $s->name,
                    'year' => $s->year,
                    'year_label' => $s->year_label,
                    'is_mandatory' => (bool) $s->is_mandatory,
                    'is_exempt' => (bool) ($ps?->is_exempt ?? false),
                    'amount_owed' => $ps ? (float) $ps->amount_owed : $owed,
                    'amount_paid' => $ps ? (float) $ps->amount_paid : 0.0,
                    'remaining_amount' => $ps ? (float) $ps->remaining_amount : $owed,
                    'default_finance_account_id' => $registers->forSubscription($s, $player)?->id,
                ];
            })
            ->values();
    }

    /**
     * Next membership sequence per join year (years present in players + current year).
     *
     * @return array<int, int>
     */
    private function nextSequenceByYear(): array
    {
        $years = Player::query()->whereNotNull('join_year')->distinct()->pluck('join_year')
            ->push((int) now()->year)->unique();

        $map = [];
        foreach ($years as $year) {
            $map[(int) $year] = MembershipNumber::nextSequence((int) $year);
        }

        return $map;
    }

    /**
     * The training group each of the player's registrations is in today, by branch id.
     * A membership left in a group of another category does not count: a group
     * belongs to one category.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function groupsByBranch(Player $player): array
    {
        $groups = app(GroupMembership::class)->groupsOf($player->id, now()->toDateString());
        $shown = [];
        foreach ($player->registrations as $registration) {
            $group = $groups[(int) $registration->branch_id] ?? null;
            if ($group !== null && $group->category_id === (int) $registration->category_id) {
                $shown[(int) $registration->branch_id] = ['id' => $group->id, 'name' => $group->name];
            }
        }

        return $shown;
    }

    public function create(): Response
    {
        $geo = AlgeriaGeo::lists();

        return Inertia::render('Players/Create', [
            'categories' => Category::orderBy('name')->get(),
            'positions' => Position::with('branch')->orderBy('name')->get(),
            'playerStatuses' => PlayerStatus::where('is_active', true)->orWhere('code', 'left')->orderBy('sort_order')->get(),
            'sportingStatuses' => SportingStatus::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(),
            'jobs' => MemberJob::orderBy('name')->get(),
            'branches' => Branch::orderBy('name')->get(),
            // The Group field of the branch cards.
            'trainingGroups' => TrainingGroup::options(),
            'wilayas' => $geo['wilayas'],
            'communes' => $geo['communes'],
            'nextSequenceByYear' => $this->nextSequenceByYear(),
            'defaultJoinYear' => (int) now()->year,
        ]);
    }

    /** What a registration holds. These reach the player row only through RegistrationService. */
    private const REGISTRATION_FIELDS = ['category_id', 'position_id', 'status_id', 'left_at', 'licence_number', 'join_year'];

    /** @return array{0: array<string, mixed>, 1: ?array} the player's own fields, and the cards if any were sent */
    private function splitCards(array $validated): array
    {
        $cards = $validated['registrations'] ?? null;
        unset($validated['registrations']);

        if ($cards !== null) {
            foreach (self::REGISTRATION_FIELDS as $field) {
                unset($validated[$field]);
            }
            unset($validated['other_position_ids']);
        }

        return [$validated, $cards];
    }

    public function store(StorePlayerRequest $request, RegisterPlayerService $service, FileStorageService $files): RedirectResponse
    {
        [$attributes, $cards] = $this->splitCards($request->validated());
        $emergencyContacts = $attributes['emergency_contacts'] ?? [];
        $otherPositionIds = $attributes['other_position_ids'] ?? [];
        unset($attributes['emergency_contacts'], $attributes['picture'], $attributes['other_position_ids']);

        if ($request->hasFile('picture')) {
            $stored = $files->storeImage($request->file('picture'), 'players', 512);
            $attributes['picture_url'] = $stored['url'];
            $attributes['picture_filename'] = $stored['filename'];
        }

        // players.city is NOT NULL; an empty city is stored like the imports do.
        $attributes['city'] ??= 'Unknown';

        $player = $service->handle($attributes, $cards ?? []);

        // Only a club with no branches still sends these flat.
        if ($cards === null) {
            $player->otherPositions()->sync($otherPositionIds);

            // The main position can never also sit in the "other positions" pivot.
            if ($player->position_id) {
                $player->otherPositions()->detach($player->position_id);
            }
        }

        foreach ($emergencyContacts as $contact) {
            $player->emergencyContacts()->create($contact);
        }

        ActivityRecorder::record($request->user(), ActivityAction::PLAYER_REGISTERED, $player);

        return redirect()->route('players.show', $player)
            ->with('success', 'flash.player_created');
    }

    public function edit(Request $request, Player $player): Response
    {
        $player->load(['emergencyContacts', 'branches', 'otherPositions', 'registrations.branch']);
        // The form never shows the debt; without Finance → view it is not sent either.
        if (! Money::canSee($request->user())) {
            $player->makeHidden('outstanding_debt');
        }
        $geo = AlgeriaGeo::lists();

        return Inertia::render('Players/Edit', [
            'player' => $player,
            'categories' => Category::orderBy('name')->get(),
            'positions' => Position::with('branch')->orderBy('name')->get(),
            'playerStatuses' => PlayerStatus::where('is_active', true)->orWhere('code', 'left')->orderBy('sort_order')->get(),
            'sportingStatuses' => SportingStatus::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(),
            'jobs' => MemberJob::orderBy('name')->get(),
            'branches' => Branch::orderBy('name')->get(),
            // The Group field of the branch cards, and the group each card holds today.
            'trainingGroups' => TrainingGroup::options(),
            'playerGroups' => (object) $this->groupsByBranch($player),
            'wilayas' => $geo['wilayas'],
            'communes' => $geo['communes'],
            'nextSequenceByYear' => $this->nextSequenceByYear(),
            'defaultJoinYear' => (int) now()->year,
        ]);
    }

    public function update(UpdatePlayerRequest $request, Player $player, FileStorageService $files): RedirectResponse
    {
        [$validated, $cards] = $this->splitCards($request->validated());

        // The key must be PRESENT (not just non-null) to trigger a sync: Inertia's
        // forceFormData conversion drops empty arrays entirely, so a form that
        // clears every other position (or the emergency
        // contact) sends the field as '' — which ConvertEmptyStringsToNull turns
        // into a present-but-null key. Omitted entirely (e.g. another client
        // that never touches this field) must leave the existing rows untouched.
        $emergencyContactsPresent = array_key_exists('emergency_contacts', $validated);
        $emergencyContacts = $validated['emergency_contacts'] ?? [];
        $otherPositionIdsPresent = array_key_exists('other_position_ids', $validated);
        $otherPositionIds = $validated['other_position_ids'] ?? null;
        unset($validated['emergency_contacts'], $validated['picture'], $validated['other_position_ids']);

        if ($request->hasFile('picture')) {
            $files->delete($player->picture_filename);
            $stored = $files->storeImage($request->file('picture'), 'players', 512);
            $validated['picture_url'] = $stored['url'];
            $validated['picture_filename'] = $stored['filename'];
        }

        // Membership id encodes the join year (YYYYNNNNN). If the year changes,
        // regenerate the id for the new year so the two stay consistent. Only a
        // player with no cards: a registration keeps its own ID.
        if ($cards === null && ! empty($validated['join_year'])
            && (int) $validated['join_year'] !== (int) $player->join_year) {
            $validated['membership_id'] = MembershipNumber::generateUnique((int) $validated['join_year']);
        }

        // players.city is NOT NULL; an emptied city is stored like the imports do.
        if (array_key_exists('city', $validated)) {
            $validated['city'] ??= 'Unknown';
        }

        $player->update($validated);

        if ($cards !== null) {
            app(RegistrationService::class)->sync($player, $cards, $request->user());
        } else {
            if ($otherPositionIdsPresent) {
                $player->otherPositions()->sync($otherPositionIds ?? []);
            }

            // The main position can never also sit in the "other positions" pivot
            // (e.g. the main changed from MF to WG while WG was listed as "other").
            if ($player->position_id) {
                $player->otherPositions()->detach($player->position_id);
            }
        }

        if ($emergencyContactsPresent) {
            $player->emergencyContacts()->delete();
            foreach ($emergencyContacts as $contact) {
                PlayerEmergencyContact::create([
                    'player_id' => $player->id,
                    ...$contact,
                ]);
            }
        }

        return redirect()->route('players.show', $player)
            ->with('success', 'flash.player_updated');
    }

    public function destroy(Request $request, Player $player): RedirectResponse
    {
        // Archiving an already archived member changes nothing: no event then.
        if (! $player->archived) {
            DB::transaction(function () use ($request, $player) {
                $player->update(['archived' => true]);
                ActivityRecorder::record($request->user(), ActivityAction::PLAYER_ARCHIVED, $player);
            });
        }

        return redirect()->route('players.index')
            ->with('success', 'flash.player_archived');
    }

    public function restore(Player $player): RedirectResponse
    {
        $player->update(['archived' => false]);

        return back()->with('success', 'flash.player_restored');
    }

    public function forceDelete(Player $player, FileStorageService $files): RedirectResponse
    {
        if ($this->holdsTransactions([$player->id])) {
            return $this->hasTransactions();
        }

        $this->permanentlyDelete($player, $files);

        return redirect()->route('players.index', ['archived' => 1])
            ->with('success', 'flash.player_permanently_deleted');
    }

    public function bulkArchive(Request $request): RedirectResponse
    {
        $ids = $this->validatedIds($request);

        // A query update loads no models: pick out the members this call really
        // archives (not already archived) first, so each gets one event.
        DB::transaction(function () use ($request, $ids) {
            $archiving = Player::whereIn('id', $ids)->where('archived', false)->get(['id']);

            Player::whereIn('id', $ids)->update(['archived' => true]);

            foreach ($archiving as $player) {
                ActivityRecorder::record($request->user(), ActivityAction::PLAYER_ARCHIVED, $player);
            }
        });

        return back()->with('success', ['key' => 'flash.players_archived', 'params' => ['count' => count($ids)]]);
    }

    public function bulkRestore(Request $request): RedirectResponse
    {
        $ids = $this->validatedIds($request);
        Player::whereIn('id', $ids)->update(['archived' => false]);

        return back()->with('success', ['key' => 'flash.players_restored', 'params' => ['count' => count($ids)]]);
    }

    /**
     * Set one field on many players at once.
     *
     * The field is an allow-list (BulkUpdatePlayersRequest::FIELDS) and the
     * value is validated against whichever field was named, so this cannot be
     * steered into rewriting an arbitrary column.
     */
    public function bulkUpdate(BulkUpdatePlayersRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $ids = $data['ids'];
        $field = $data['field'];
        $value = $data['value'] ?? null;

        $registrations = app(RegistrationService::class);
        $changed = 0;

        DB::transaction(function () use ($ids, $field, $value, $data, $registrations, &$changed) {
            $players = Player::whereIn('id', $ids)->get();

            if ($field !== 'branches') {
                $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;

                $players->each(function (Player $player) use ($registrations, $field, $value, $branchId, &$changed) {
                    // A status belongs to one branch: a player with registrations
                    // but none there is left alone.
                    if ($field === 'status_id' && $branchId !== null
                        && $player->registrations()->exists()
                        && ! $player->registrations()->where('branch_id', $branchId)->exists()) {
                        return;
                    }

                    $changed += $registrations->setField($player, $field, $value ?: null, $branchId) ? 1 : 0;
                });

                return;
            }

            // The main branch first, so it adopts the player's existing ID.
            $branchIds = array_map('intval', (array) $value);
            $mainId = Branch::mainId();
            usort($branchIds, fn (int $a, int $b) => ($b === $mainId) <=> ($a === $mainId));
            $mode = $data['mode'] ?? 'replace';

            // The shared date is for a genuinely new registration only. Check it
            // before anything is written.
            if ($mode !== 'detach') {
                $registrations->assertSharedDate($players->flatMap(function (Player $player) use ($branchIds) {
                    $active = $player->registrations()->active()->pluck('branch_id')->map(fn ($id) => (int) $id)->all();

                    return array_map(fn (int $branchId) => [$player, $branchId], array_values(array_diff($branchIds, $active)));
                })->all(), $data['join_date'] ?? null);
            }

            // Branches are many-to-many, so "set" is ambiguous: replace the
            // whole set, add to it, or remove from it. Removing marks as left.
            $players->each(function (Player $player) use ($branchIds, $mode, $data, $registrations, &$changed) {
                $active = $player->registrations()->active()
                    ->pluck('branch_id')->map(fn ($id) => (int) $id)->all();

                if ($mode === 'detach') {
                    $changed += array_intersect($branchIds, $active) === [] ? 0 : 1;
                    $registrations->leave($player, $branchIds);

                    return;
                }
                $joining = array_diff($branchIds, $active);
                $leaving = $mode === 'replace' ? array_values(array_diff($active, $branchIds)) : [];
                $changed += $joining === [] && $leaving === [] ? 0 : 1;

                foreach ($joining as $branchId) {
                    $registrations->registerWithSharedDate($player, $branchId, $data['join_date'] ?? null);
                }
                $registrations->leave($player, $leaving);
            });
        });

        return back()->with('success', [
            'key' => 'flash.players_updated',
            'params' => ['count' => $changed],
        ]);
    }

    public function bulkForceDelete(Request $request, FileStorageService $files): RedirectResponse
    {
        $ids = $this->validatedIds($request);

        // All or nothing: one player with a transaction stops the batch.
        if ($this->holdsTransactions($ids)) {
            return $this->hasTransactions();
        }

        Player::whereIn('id', $ids)->get()->each(fn (Player $p) => $this->permanentlyDelete($p, $files));

        return back()->with('success', ['key' => 'flash.players_deleted', 'params' => ['count' => count($ids)]]);
    }

    public function export(Request $request): SymfonyResponse
    {
        $query = Player::query()->with(['category', 'position', 'otherPositions', 'branches', 'status', 'wilaya', 'memberJob']);
        $this->applyPlayerFilters($query, $request);
        $shownBranch = $this->selectedBranch($request);
        $this->withShownRegistration($query, $shownBranch);
        $display = RegistrationDisplay::make();
        // The debt column only with Finance → view.
        $money = Money::canSee($request->user());

        $rows = $query->orderBy('lastname')->orderBy('firstname')->get()->map(function (Player $p) use ($display, $shownBranch, $money) {
            $display->overlay($p, $shownBranch);

            return [
                $p->membership_id,
                $p->wilaya?->localized_name,
                $p->position?->abbreviation,
                $p->otherPositions->pluck('abbreviation')->implode(', '),
                $p->fullname,
                $p->category?->localized_name,
                $p->status?->localized_name,
                $p->is_student ? UiLang::get('student', 'student') : UiLang::get('worker', 'worker'),
                $p->join_year !== null ? (int) $p->join_year : null,
                ...($money ? [(float) $p->outstanding_debt] : []),
                collect($p->phones ?? [])->implode(' / '),
                $p->branches->map(fn (Branch $b) => $b->localized_name)->implode(' / '),
                $p->memberJob?->localized_name,
            ];
        });

        $headers = array_map(fn (string $key) => UiLang::get($key), [
            'col.membership_id', 'col.wilaya', 'col.main_position', 'col.other_positions',
            'col.full_name', 'col.category', 'col.status', 'col.player_type', 'col.join_year',
            ...($money ? ['col.debt'] : []),
            'col.phones', 'col.branches', 'col.job',
        ]);

        return Export::download(Export::format($request), 'players-'.now()->format('Y-m-d'), $headers, $rows->all(), UiLang::get('players', 'Players'));
    }

    /**
     * The filtered list as an A4 sheet: membership ID, name, birth date and
     * blood group. The header carries the branch logo when exactly one branch
     * is picked, the club logo otherwise.
     */
    public function printList(Request $request, PdfService $pdf): SymfonyResponse
    {
        $query = Player::query();
        $this->applyPlayerFilters($query, $request);
        $shownBranch = $this->selectedBranch($request);
        $this->withShownRegistration($query, $shownBranch);
        $display = RegistrationDisplay::make();
        $players = $query->orderBy('lastname')->orderBy('firstname')->get()
            ->each(fn (Player $player) => $display->overlay($player, $shownBranch));

        $spec = $this->filterSpecs();
        $branch = $shownBranch === null ? null : Branch::find($shownBranch);

        $categoryIds = array_filter(ListFilter::get($request, 'category_id', $spec['category_id']), 'ctype_digit');
        $categories = $categoryIds === [] ? [] : Category::whereIn('id', $categoryIds)->get()
            ->map(fn (Category $c) => $c->localized_name ?: $c->name)->all();

        $club = ClubHeader::data();
        $config = WebsiteConfig::singleton();
        // The header always reads the Arabic club name, whatever the app language.
        $names = ClubIdentity::name($config);

        $html = view('pdf.players-list', [
            'clubName' => $names['ar'] ?? reset($names),
            'shortName' => trim((string) $config->club_short_name),
            'logo' => Media::localFile($branch?->logo_url) ?? $club['logo'],
            'branch' => $branch?->localized_name,
            'categories' => $categories,
            'players' => $players,
            'printedOn' => now()->format('d/m/Y'),
        ])->render();

        return $pdf->stream($html, 'players-'.now()->format('Y-m-d').'.pdf', app()->getLocale() === 'ar');
    }

    /**
     * The filtered list as an A4 sheet of what each player still owes, laid out
     * like printList(): every listed player, complete ones included, with the
     * figures and the count per document type above the table. The route needs
     * documents → view; the list itself needs players → view too.
     */
    public function printDocuments(Request $request, PdfService $pdf): SymfonyResponse
    {
        abort_unless($request->user()?->hasPermission('players', 'view'), 403);

        $query = Player::query();
        $this->applyPlayerFilters($query, $request);
        $shownBranch = $this->selectedBranch($request);
        $this->withShownRegistration($query, $shownBranch);
        $display = RegistrationDisplay::make();
        $players = $query->orderBy('lastname')->orderBy('firstname')->get()
            ->loadMissing(MissingDocuments::WITH)
            ->each(fn (Player $player) => $display->overlay($player, $shownBranch));

        $spec = $this->filterSpecs();
        $ids = fn (string $key) => array_values(array_map('intval', array_filter(ListFilter::get($request, $key, $spec[$key]), 'ctype_digit')));
        $branchIds = $ids('branch_id');
        $categoryIds = $ids('category_id');

        $missing = new MissingDocuments;
        $rows = $players->map(fn (Player $player) => [
            'membership_id' => $player->membership_id,
            // Player::fullname, minus the nickname.
            'name' => Player::fullnameOf($player->lastname, $player->firstname, null, $player->father, $player->grandfather, $player->gender),
            'category' => $player->category?->localized_name,
            'groups' => $missing->of($player, $branchIds ?: null, $categoryIds ?: null),
        ]);

        $branch = $shownBranch === null ? null : Branch::find($shownBranch);
        $categories = $categoryIds === [] ? [] : Category::whereIn('id', $categoryIds)->get()
            ->map(fn (Category $c) => $c->localized_name ?: $c->name)->all();

        $club = ClubHeader::data();
        $config = WebsiteConfig::singleton();
        $names = ClubIdentity::name($config);

        $html = view('pdf.missing-documents', [
            'clubName' => $names['ar'] ?? reset($names),
            'shortName' => trim((string) $config->club_short_name),
            'logo' => Media::localFile($branch?->logo_url) ?? $club['logo'],
            'branch' => $branch?->localized_name,
            'categories' => $categories,
            'figures' => $missing->figures($rows->pluck('groups')),
            'rows' => $rows->map(fn (array $row) => [...$row, 'lines' => MissingDocuments::lines($row['groups'])])->all(),
            'printedOn' => now()->format('d/m/Y'),
        ])->render();

        return $pdf->stream($html, 'missing-documents-'.now()->format('Y-m-d').'.pdf', app()->getLocale() === 'ar');
    }

    /**
     * Base query for a stat block: the same population the list is showing,
     * minus its own dimension.
     *
     * `$except` names the filter this chart drives, so the chart keeps
     * offering its other options. Without it, filtering by category leaves
     * the category chart with a single slice and nothing to click.
     */
    private function statsQuery(Request $request, ?string $except = null): Builder
    {
        $filters = $request->query();
        unset($filters[$except]);

        // A fresh Request carrying only the remaining filters, so
        // applyPlayerFilters stays the single definition of what each means.
        $scoped = new Request($filters);

        // The status chart also drops the hide-Left default, so Left keeps a
        // slice the user can click to bring those players back.
        $query = Player::query();
        $this->applyPlayerFilters($query, $scoped, hideLeftByDefault: $except !== 'status');

        return $query->getQuery()->from('players');
    }

    /**
     * Age distribution bucketed by decade, in SQL. Bucket keys mirror the
     * `age` filter so a chip click round-trips.
     *
     * @return Collection<int, array{bucket:string,count:int}>
     */
    private function ageStats(Request $request): Collection
    {
        $today = Carbon::today();
        $at = fn (int $years) => $today->copy()->subYears($years)->toDateString();

        $bucket = "CASE
            WHEN players.birthdate IS NULL THEN 'unknown'
            WHEN players.birthdate > '{$at(10)}' THEN 'u10'
            WHEN players.birthdate > '{$at(20)}' THEN '10-19'
            WHEN players.birthdate > '{$at(30)}' THEN '20-29'
            WHEN players.birthdate > '{$at(40)}' THEN '30-39'
            ELSE '40+' END";

        $counts = $this->statsQuery($request, 'age')
            ->selectRaw("{$bucket} as bucket, COUNT(*) as total")
            ->groupBy(DB::raw($bucket))
            ->pluck('total', 'bucket');

        // Fixed order regardless of what the data happens to contain.
        return collect(['u10', '10-19', '20-29', '30-39', '40+', 'unknown'])
            ->map(fn ($key) => ['bucket' => $key, 'count' => (int) ($counts[$key] ?? 0)])
            ->filter(fn ($row) => $row['count'] > 0)
            ->values();
    }

    /**
     * Apply the shared list filters (used by index + export).
     */
    private function applyPlayerFilters($query, Request $request, bool $hideLeftByDefault = true): void
    {
        // Every select filter may carry several values (ListFilter): OR within
        // one filter, AND across filters. Each OR group sits in its own nested
        // where so it never leaks into the filters around it. Values outside a
        // filter's spec are ignored, exactly as the `filters` echo drops them.
        $spec = $this->filterSpecs();
        $pick = fn (string $key) => ListFilter::get($request, $key, $spec[$key]);
        $ids = fn (array $values) => array_values(array_map('intval', array_filter($values, 'ctype_digit')));

        $searching = $request->filled('search') && is_string($request->input('search'));
        if ($searching) {
            $query->search($request->input('search'));
        }

        if ($lastnames = $pick('lastname')) {
            // Picked from the list of names on file, so an exact match: "Ali"
            // must not also bring in "Benali".
            $query->whereIn('lastname', $lastnames);
        }

        if ($bloodGroups = $pick('blood_group')) {
            $query->whereIn('health_blood_group_rhesus', $bloodGroups);
        }

        $archivedView = $request->has('archived') && $request->boolean('archived');

        $statuses = $pick('status');

        // Branch, category and status go together: with a branch, all three hold on
        // that branch's registration. "Left the club" stays out of sight until a
        // status is picked. A search still finds them (the row shows its status),
        // and the archived view is its own bucket, shown whole.
        $query->listedWhere(
            branches: $ids($pick('branch_id')) ?: null,
            categories: $ids($pick('category_id')) ?: null,
            statuses: $ids($statuses) ?: null,
            noStatus: in_array('none', $statuses, true),
            hideLeft: $statuses === [] && $hideLeftByDefault && ! $searching && ! $archivedView,
        );

        if ($positionIds = $ids($pick('position_id'))) {
            // "Plays X" means a main position on any registration, or one of the others.
            $query->where(fn ($q) => $q->whereIn('position_id', $positionIds)
                ->orWhereHas('registrations', fn ($r) => $r->whereIn('position_id', $positionIds))
                ->orWhereHas('otherPositions', fn ($p) => $p->whereIn('positions.id', $positionIds)));
        }

        $wilayas = $pick('wilaya_id');
        if ($wilayas !== []) {
            // "none" finds the players whose wilaya was never set or was "Unknown"
            // before the P2 migration (the list's filter drops empty values, so
            // "no wilaya" needs a value of its own). It mixes with real ids.
            $none = in_array('none', $wilayas, true);
            $wilayaIds = $ids($wilayas);

            $query->where(function ($q) use ($none, $wilayaIds) {
                if ($none) {
                    $q->orWhereNull('wilaya_id');
                }
                if ($wilayaIds !== []) {
                    $q->orWhereIn('wilaya_id', $wilayaIds);
                }
            });
        }

        if ($documents = $pick('documents')) {
            $branchId = $this->selectedBranch($request);
            $query->where(function ($q) use ($documents, $branchId) {
                foreach ($documents as $filter) {
                    $q->orWhere(fn ($one) => $this->applyDocumentsFilter($one, $filter, $branchId));
                }
            });
        }

        if ($academic = $pick('academic')) {
            $latest = '('.PlayerAcademicRecord::latestOn20Sql().')';
            $pass = PlayerAcademicRecord::PASS_MARK_ON_20;

            $query->where('is_student', true)->where(function ($q) use ($academic, $latest, $pass) {
                foreach ($academic as $bucket) {
                    match ($bucket) {
                        'at_risk' => $q->orWhereRaw("{$latest} < ?", [$pass]),
                        'good' => $q->orWhereRaw("{$latest} >= ?", [$pass]),
                        'none' => $q->orWhereDoesntHave('academicRecords'),
                    };
                }
            });
        }

        if ($certificates = $pick('certificate')) {
            $currentYear = Season::current()->startYear;

            $query->where('is_student', true)->whereHas(
                'academicYears',
                fn ($year) => $year->where('academic_year', $currentYear)
                    ->whereHas('records', fn ($records) => $records->whereIn('certificate', $certificates)),
            );
        }

        if ($family = $pick('family_situation')) {
            // Parents status (owner 2026-12-18). Orphan = either parent deceased.
            $query->where(function ($q) use ($family) {
                foreach ($family as $situation) {
                    match ($situation) {
                        'orphan_father' => $q->orWhere('players.father_status', 'deceased'),
                        'orphan_mother' => $q->orWhere('players.mother_status', 'deceased'),
                        'orphan' => $q->orWhere(fn ($either) => $either
                            ->where('players.father_status', 'deceased')
                            ->orWhere('players.mother_status', 'deceased')),
                        'parents_apart' => $q->orWhereIn('players.parents_status', ['divorced', 'separated']),
                    };
                }
            });
        }

        if ($ages = $pick('age')) {
            $at = fn (int $years) => Carbon::today()->subYears($years);

            $query->where(function ($q) use ($ages, $at) {
                foreach ($ages as $bucket) {
                    match ($bucket) {
                        'unknown' => $q->orWhereNull('birthdate'),
                        'u10' => $q->orWhere('birthdate', '>', $at(10)),
                        '10-19' => $q->orWhere(fn ($b) => $b->where('birthdate', '<=', $at(10))->where('birthdate', '>', $at(20))),
                        '20-29' => $q->orWhere(fn ($b) => $b->where('birthdate', '<=', $at(20))->where('birthdate', '>', $at(30))),
                        '30-39' => $q->orWhere(fn ($b) => $b->where('birthdate', '<=', $at(30))->where('birthdate', '>', $at(40))),
                        '40+' => $q->orWhere('birthdate', '<=', $at(40)),
                    };
                }
            });
        }

        if ($request->has('archived')) {
            $query->where('archived', $request->boolean('archived'));
        } else {
            $query->where('archived', false);
        }
    }

    /**
     * Which values each multi-select filter can apply (ListFilter specs);
     * shared by applyPlayerFilters and the `filters` echo.
     *
     * @return array<string, string|list<string>>
     */
    private function filterSpecs(): array
    {
        return [
            'lastname' => ListFilter::TEXT,
            'blood_group' => ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'],
            'category_id' => ListFilter::IDS,
            'status' => 'ids|none',
            'position_id' => ListFilter::IDS,
            'branch_id' => ListFilter::IDS,
            'age' => ['unknown', 'u10', '10-19', '20-29', '30-39', '40+'],
            'wilaya_id' => 'ids|none',
            'academic' => ['at_risk', 'good', 'none'],
            'certificate' => AcademicCertificate::values(),
            // Same values as resources/js/lib/familySituation.js FAMILY_FILTERS.
            'family_situation' => ['orphan_father', 'orphan_mother', 'orphan', 'parents_apart'],
            // missing | expiring | missing-{documentTypeId}
            'documents' => '/^(missing|expiring|missing-[1-9]\d*)$/',
        ];
    }

    /** @return list<int>|null the branches the list is filtered on */
    private function filteredBranches(Request $request): ?array
    {
        $values = ListFilter::get($request, 'branch_id', $this->filterSpecs()['branch_id']);

        return array_values(array_map('intval', array_filter($values, 'ctype_digit'))) ?: null;
    }

    /** Whether the list is showing left people, so per-registration charts count them too. */
    private function chartsIncludeLeft(Request $request): bool
    {
        $statuses = ListFilter::get($request, 'status', $this->filterSpecs()['status']);

        return in_array((string) Player::leftStatusId(), $statuses, true)
            || ($request->filled('search') && is_string($request->input('search')))
            || ($request->has('archived') && $request->boolean('archived'));
    }

    /** The eager load behind RegistrationDisplay::overlay, only when one branch is shown. */
    private function withShownRegistration($query, ?int $branchId): void
    {
        if ($branchId !== null) {
            $query->with([
                'registrations:id,player_id,branch_id,membership_id,category_id,position_id,licence_number,status_id,left_at',
                'registrations.category:id,name,name_ar,name_fr,name_en',
                'registrations.position:id,name,abbreviation,branch_id',
                'registrations.status:id,name,name_ar,name_fr,name_en,sort_order,is_active,code',
            ]);
        }
    }

    /**
     * The biggest families in the current list (ignoring the family filter
     * itself, like the other charts), plus one "others" slice so the chart
     * still adds up to the whole list.
     *
     * @return list<array{name: string|null, count: int, others?: bool}>
     */
    private function familyStats(Request $request, int $top = 8): array
    {
        $rows = $this->statsQuery($request, 'lastname')
            ->whereNotNull('players.lastname')
            ->where('players.lastname', '!=', '')
            ->groupBy('players.lastname')
            ->selectRaw('players.lastname as name, COUNT(*) as total')
            ->orderByDesc('total')
            ->orderBy('players.lastname')
            ->limit($top)
            ->get();

        $stats = $rows->map(fn ($row) => ['name' => $row->name, 'count' => (int) $row->total])->all();

        $others = $this->statsQuery($request, 'lastname')->count() - array_sum(array_column($stats, 'count'));
        if ($others > 0) {
            $stats[] = ['name' => null, 'count' => $others, 'others' => true];
        }

        return $stats;
    }

    /**
     * missing | expiring | missing-{typeId}. Uses the SQL twin of the
     * checklist, so the list, its charts and the export agree with the
     * player page. An unknown value filters nothing.
     */
    private function applyDocumentsFilter($query, string $filter, ?int $branchId): void
    {
        if ($filter === 'missing') {
            [$sql, $bindings] = DocumentChecklist::missingCountSql(null, null, $branchId);
            $query->whereRaw("{$sql} > 0", $bindings);

            return;
        }

        if ($filter === 'expiring') {
            [$sql, $bindings] = DocumentChecklist::expiringSoonSql(null, $branchId);
            $query->whereRaw($sql, $bindings);

            return;
        }

        if (preg_match('/^missing-(\d+)$/', $filter, $match)) {
            [$sql, $bindings] = DocumentChecklist::missingCountSql(null, (int) $match[1], $branchId);
            $query->whereRaw("{$sql} > 0", $bindings);
        }
    }

    /** The branch the list's filter means: exactly one selected, otherwise none. */
    private function selectedBranch(Request $request): ?int
    {
        return RegistrationDisplay::singleBranch(ListFilter::get($request, 'branch_id', ListFilter::IDS));
    }

    /**
     * @return array<int, int>
     */
    private function validatedIds(Request $request): array
    {
        return $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'exists:players,id'],
        ])['ids'];
    }

    /**
     * Does any of these players have a transaction, cancelled ones included?
     * Then they cannot be permanently deleted: transactions are never deleted
     * and must keep pointing at a real player (spec 2026-12-16). Archive instead.
     *
     * @param  array<int, int>  $playerIds
     */
    private function holdsTransactions(array $playerIds): bool
    {
        // Both spellings of the link, as the player merge reads them.
        return Transaction::query()
            ->whereIn('related_entity_type', ['Player', Player::class])
            ->whereIn('related_entity_id', $playerIds)
            ->exists();
    }

    private function hasTransactions(): RedirectResponse
    {
        return back()->with('error', 'flash.player_has_transactions');
    }

    /**
     * Permanently remove a player and its owned records. Callers check
     * holdsTransactions() first.
     */
    private function permanentlyDelete(Player $player, FileStorageService $files): void
    {
        $documents = app(PlayerDocumentService::class);

        DB::transaction(function () use ($player, $documents) {
            $player->emergencyContacts()->delete();
            $player->achievements()->delete();
            $player->playerSubscriptions()->delete();
            $player->equipmentRentals()->delete();
            $documents->purgePlayerRecords($player);
            $player->delete();
        });

        $files->delete($player->picture_filename);
        // After the commit, so a deletion that rolled back never loses the scans.
        $documents->purgePlayerFiles($player->id);
    }
}
