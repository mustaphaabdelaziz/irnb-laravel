<?php

namespace App\Http\Controllers;

use App\Enums\CoachKind;
use App\Models\BoardMember;
use App\Models\BoardRole;
use App\Models\Coach;
use App\Models\Player;
use App\Models\User;
use App\Services\Competitions\TeamAccess;
use App\Support\Season;
use App\Support\UiLang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $money = $viewer->hasPermission('finance', 'view');
        $teams = DB::table('team_coaches')->join('teams', 'teams.id', '=', 'team_coaches.team_id')
            ->where('team_coaches.season_start_year', Season::current()->startYear)
            ->orderBy('teams.name')->get(['team_coaches.coach_id', 'teams.name'])
            ->groupBy('coach_id');
        $inUse = DB::table('team_coaches')->distinct()->pluck('coach_id')->map(fn ($id) => (int) $id)->flip();

        return Inertia::render('Coaches/Index', [
            'coaches' => Coach::query()->orderBy('name')->get()->map(fn (Coach $coach) => [
                'id' => $coach->id,
                'kind' => $coach->kind->value,
                'name' => $coach->name,
                'phone' => $coach->phone,
                'player_id' => $coach->player_id,
                'board_member_id' => $coach->board_member_id,
                'user_id' => $coach->user_id,
                'is_paid' => $coach->is_paid,
                'is_active' => $coach->is_active,
                'notes' => $coach->notes,
                'link_lost' => $coach->hasLostLink(),
                'in_use' => isset($inUse[$coach->id]),
                'teams' => ($teams[$coach->id] ?? collect())->pluck('name')->values()->all(),
                ...($money ? [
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
            'canSeeMoney' => $money,
            'canEditMoney' => $this->editsMoney($viewer),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        Coach::create($this->validated($request));

        return back()->with('success', 'flash.coach_created');
    }

    public function update(Request $request, Coach $coach): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        $coach->update($this->validated($request, $coach));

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

    /** Money is edited only by someone who can both see and edit Finance. */
    private function editsMoney(User $user): bool
    {
        return $user->hasPermission('finance', 'view') && $user->hasPermission('finance', 'edit');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Coach $coach = null): array
    {
        $editsMoney = $this->editsMoney($request->user());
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
