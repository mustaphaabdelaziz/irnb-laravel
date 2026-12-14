<?php

namespace App\Http\Controllers;

use App\Enums\CoachKind;
use App\Models\BoardMember;
use App\Models\BoardRole;
use App\Models\Branch;
use App\Models\Coach;
use App\Models\FinanceAccount;
use App\Models\PaymentOrder;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use App\Services\Coaches\CoachLedger;
use App\Services\Coaches\CoachSessions;
use App\Services\Competitions\TeamAccess;
use App\Support\CoachMoney;
use App\Support\FinanceAccountLabel;
use App\Support\Season;
use App\Support\UiLang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The coaches list. Price, withholding and bank details are money: they are
 * sent only with Finance → view and saved only with Finance → edit.
 */
class CoachController extends Controller
{
    private const MONEY = ['is_paid', 'default_rate', 'withholding_rate', 'bank_name', 'rib'];

    public function index(Request $request): Response
    {
        $viewer = $request->user();
        $money = CoachMoney::canSee($viewer);
        $teams = DB::table('team_coaches')->join('teams', 'teams.id', '=', 'team_coaches.team_id')
            ->where('team_coaches.season_start_year', Season::current()->startYear)
            ->orderBy('teams.name')->get(['team_coaches.coach_id', 'teams.name'])
            ->groupBy('coach_id');
        $inUse = DB::table('team_coaches')->select('coach_id')
            ->union(DB::table('schedule_coaches')->select('coach_id'))
            ->union(DB::table('session_coaches')->select('coach_id'))
            ->pluck('coach_id')->map(fn ($id) => (int) $id)->flip();

        return Inertia::render('Coaches/Index', [
            'coaches' => Coach::query()->withPickerBranches()->orderBy('name')->get()->map(fn (Coach $coach) => [
                'id' => $coach->id,
                'kind' => $coach->kind->value,
                'name' => $coach->name,
                'phone' => $coach->phone,
                'player_id' => $coach->player_id,
                'board_member_id' => $coach->board_member_id,
                'user_id' => $coach->user_id,
                'is_active' => $coach->is_active,
                'notes' => $coach->notes,
                'link_lost' => $coach->hasLostLink(),
                'in_use' => isset($inUse[$coach->id]),
                'teams' => ($teams[$coach->id] ?? collect())->pluck('name')->values()->all(),
                ...self::branchProps($coach),
                // Paid / volunteer is a money status too (D3): no tag, no filter without Finance → view.
                ...($money ? [
                    'is_paid' => $coach->is_paid,
                    'default_rate' => $coach->default_rate,
                    'withholding_rate' => $coach->withholding_rate,
                    'bank_name' => $coach->bank_name,
                    'rib' => $coach->rib,
                ] : []),
            ])->values(),
            'options' => [
                'players' => $viewer->hasPermission('players', 'view') ? $this->players() : null,
                'boardMembers' => $this->boardMembers(),
                'users' => User::query()->where('is_active', true)->orderBy('lastname')->orderBy('firstname')->orderBy('name')
                    ->get(['id', 'name', 'firstname', 'lastname'])
                    ->map(fn (User $user) => ['value' => $user->id, 'label' => $user->fullname])->values()->all(),
            ],
            // The presence sheet's branch choice.
            'branches' => Branch::query()->orderBy('id')->get()->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->localized_name])->values(),
            'canSeeMoney' => $money,
            'canEditMoney' => CoachMoney::canEdit($viewer),
        ]);
    }

    /** One coach: weekly slots, teams this season, session lines of a date range (default: the season), unanswered past sessions. */
    public function show(Request $request, Coach $coach, CoachSessions $sessions, CoachLedger $ledgers): Response
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $season = Season::current();
        $from = $data['from'] ?? $season->start()->toDateString();
        $to = $data['to'] ?? $season->end()->toDateString();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $money = CoachMoney::canSee($request->user());
        $rows = $sessions->inRange($coach, $from, $to, $money);

        $ledgerProps = [];
        if ($money && $coach->is_paid) {
            $ledger = $ledgers->build($coach);
            $statement = CoachLedger::statement($ledger, $from, $to);
            $rows = array_map(fn (array $r) => $r + ['status' => $ledger['statuses']['s'.$r['line_id']] ?? null], $rows);
            unset($statement['items']);
            $ledgerProps = [
                'money' => ['balance' => $ledger['totals']['balance'], 'totals' => $ledger['totals'], 'range' => $statement],
                'canPay' => CoachMoney::canPay($request->user()),
                'payOptions' => [
                    'accounts' => FinanceAccount::selectable()
                        ->with(['branch:id,name,name_ar,name_fr,name_en', 'category:id,name,name_ar,name_fr,name_en'])->get()
                        ->map(fn (FinanceAccount $a) => ['id' => $a->id, 'label' => FinanceAccountLabel::for($a)])->values(),
                    'methods' => PaymentOrder::METHODS,
                    'canPaymentOrder' => $request->user()->hasPermission('payment_orders', 'add'),
                ],
            ];
        }

        return Inertia::render('Coaches/Show', [
            'coach' => [
                'id' => $coach->id, 'name' => $coach->name, 'kind' => $coach->kind->value, 'phone' => $coach->phone,
                'is_active' => $coach->is_active, 'notes' => $coach->notes, 'link_lost' => $coach->hasLostLink(),
                ...self::branchProps($coach->loadMissing('branches:id,name,name_ar,name_fr,name_en')),
                ...($money ? ['is_paid' => $coach->is_paid, 'default_rate' => $coach->default_rate, 'withholding_rate' => $coach->withholding_rate] : []),
            ],
            'slots' => $sessions->slots($coach, $money),
            'teams' => $coach->teams()->wherePivot('season_start_year', $season->startYear)->orderBy('teams.name')->get()
                ->map(fn (Team $team) => ['id' => $team->id, 'name' => $team->name, 'role' => $team->pivot->role])->values(),
            'range' => ['from' => $from, 'to' => $to],
            'sessions' => $rows,
            'totals' => CoachSessions::totals($rows),
            'unanswered' => $sessions->unanswered($coach),
            'canSeeMoney' => $money,
            ...$ledgerProps,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        $data = $this->validated($request);
        $branchIds = Arr::pull($data, 'branch_ids');
        DB::transaction(function () use ($data, $branchIds) {
            $coach = Coach::create($data);
            $coach->branches()->sync($branchIds ?? []);
        });

        return back()->with('success', 'flash.coach_created');
    }

    public function update(Request $request, Coach $coach): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        $data = $this->validated($request, $coach);
        $branchIds = Arr::pull($data, 'branch_ids');
        DB::transaction(function () use ($coach, $data, $branchIds) {
            $coach->update($data);
            if ($branchIds !== null) {
                $coach->branches()->sync($branchIds);
            }
        });

        return back()->with('success', 'flash.coach_updated');
    }

    public function destroy(Request $request, Coach $coach): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        if ($coach->isInUse()) {
            return back()->with('error', 'flash.coach_in_use');
        }
        $coach->delete();

        return back()->with('success', 'flash.coach_deleted');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Coach $coach = null): array
    {
        $editsMoney = CoachMoney::canEdit($request->user());
        if ($editsMoney) {
            $request->merge(['rib' => $request->filled('rib') ? preg_replace('/\s+/', '', (string) $request->input('rib')) : null]);
        }
        $kind = (string) $request->input('kind');

        $rules = [
            'kind' => ['required', Rule::enum(CoachKind::class)],
            'name' => ['exclude_unless:kind,external', 'required', 'string', 'max:200'],
            'player_id' => ['exclude_unless:kind,player', 'required', 'integer', 'exists:players,id', Rule::unique('coaches', 'player_id')->ignore($coach?->id)],
            'board_member_id' => ['exclude_unless:kind,board_member', 'required', 'integer', 'exists:board_members,id', Rule::unique('coaches', 'board_member_id')->ignore($coach?->id)],
            'user_id' => [Rule::requiredIf($kind === CoachKind::User->value), 'nullable', 'integer', 'exists:users,id', Rule::unique('coaches', 'user_id')->ignore($coach?->id)],
            'phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'branch_ids' => ['sometimes', 'array'],
            'branch_ids.*' => ['integer', 'distinct', 'exists:branches,id'],
        ];
        if ($editsMoney) {
            $rules += [
                'is_paid' => ['sometimes', 'boolean'],
                'default_rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
                'withholding_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
                'bank_name' => ['nullable', 'string', 'max:150'],
                'rib' => ['nullable', 'string', 'regex:/^\d{10,30}$/'],
            ];
        }

        $data = $request->validate($rules);
        $data['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : ($coach?->is_active ?? true);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        } else {
            $data['name'] = $coach?->name ?? '';
        }
        if ($editsMoney) {
            $data['is_paid'] = $request->has('is_paid') ? $request->boolean('is_paid') : ($coach?->is_paid ?? false);
            $data['withholding_rate'] = $data['withholding_rate'] ?? 0;
        } else {
            $data = array_diff_key($data, array_flip(self::MONEY));
        }

        return $data;
    }

    /** @return array{branch_ids: list<int>, branch_names: list<string>} the coach's branches in branch order */
    private static function branchProps(Coach $coach): array
    {
        $branches = $coach->branches->sortBy('id')->values();

        return [
            'branch_ids' => $branches->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'branch_names' => $branches->map(fn (Branch $b) => $b->localized_name)->all(),
        ];
    }

    /** @return list<array<string, mixed>> players still in the club, A–Z */
    private function players(): array
    {
        return Player::query()->where('archived', false)->notLeft()->with('category')
            ->orderBy('lastname')->orderBy('firstname')
            ->get(['id', 'category_id', 'membership_id', ...Player::NAME_COLUMNS])
            ->map(fn (Player $player) => [
                'value' => $player->id,
                'label' => $player->fullname,
                'description' => implode(' · ', array_filter([$player->membership_id, $player->category?->localized_name])),
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> active members of the current term, their role as description */
    private function boardMembers(): array
    {
        $labels = BoardRole::query()->whereNotNull('label')->where('label', '!=', '')->pluck('label', 'name');

        return BoardMember::query()->withPlayer()->inCurrentTerm()->where('status', 'active')
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(function (BoardMember $member) use ($labels) {
                $role = (string) $member->role;

                return ['value' => $member->id, 'label' => $member->name, 'description' => $role === '' ? '' : ($labels[$role] ?? UiLang::get($role, $role))];
            })->values()->all();
    }
}
