<?php

namespace Tests\Feature\Players;

use App\Enums\AttendanceStatus;
use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Category;
use App\Models\DocumentType;
use App\Models\EquipmentCatalog;
use App\Models\EquipmentItem;
use App\Models\InjuryNote;
use App\Models\Player;
use App\Models\PlayerDocument;
use App\Models\Role;
use App\Models\TrainingSession;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

/** Spec 2026-12-20 §3: the overview's to-do, tiles and badges, each behind its own right. */
class PlayerOverviewTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // The attendance lines read the current season: a fixed day keeps every
        // "n days ago" below inside it, whatever day the suite runs.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00'));
    }

    #[Test]
    public function a_debt_is_the_first_to_do_line_with_its_oldest_unpaid_obligation(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $this->changeDebt($player, 'Old season', 1500, 2024);
        $this->changeDebt($player, 'New season', 2000, 2025);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo.0.type', 'debt')
                ->where('overview.todo.0.tab', 'money')
                ->where('overview.todo.0.amount', fn ($v) => (float) $v === 3500.0)
                ->where('overview.todo.0.name', 'Old season')
                ->where('overview.todo.0.since', fn ($v) => is_string($v) && strlen($v) === 10)
                ->where('overview.tiles.debt.amount', fn ($v) => (float) $v === 3500.0)
                ->where('overview.tiles.debt.last_payment', null)
                ->where('overview.badges.money', fn ($v) => (float) $v === 3500.0));
    }

    #[Test]
    public function change_owed_to_the_player_is_a_money_line(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo.0.type', 'change')
                ->where('overview.todo.0.amount', fn ($v) => (float) $v === 500.0)
                ->where('overview.tiles.debt.last_payment', fn ($v) => is_string($v)));
    }

    #[Test]
    public function the_last_payment_ignores_a_cancelled_one(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2000])->assertSessionHasNoErrors();
        Transaction::query()->latest('id')->first()->update(['cancelled_at' => now()]);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.tiles.debt.last_payment', null));
    }

    #[Test]
    public function without_money_rights_the_overview_holds_no_money(): void
    {
        $player = $this->changePlayer();
        $this->changeDebt($player, 'Season', 2000);
        $viewer = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id,
        ]);

        $this->actingAs($viewer)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', [])
                ->missing('overview.tiles.debt')
                ->missing('overview.tiles.attendance')
                ->missing('overview.tiles.documents')
                ->missing('overview.tiles.matches')
                ->missing('overview.badges.money'));
    }

    #[Test]
    public function missing_required_documents_are_listed_by_name(): void
    {
        DocumentType::create(['code' => 'ovx_doc', 'name' => 'Overview Doc', 'validity' => 'none', 'is_required' => true, 'is_active' => true, 'sort_order' => 1]);
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($line) => $line['type'] === 'documents'
                    && $line['tab'] === 'documents'
                    && $line['count'] >= 1
                    && count($line['names']) <= 3))
                ->where('overview.badges.documents', fn ($v) => $v >= 1)
                ->where('overview.tiles.documents.required', fn ($v) => $v >= 1));
    }

    #[Test]
    public function the_documents_tile_counts_only_required_documents(): void
    {
        DocumentType::query()->update(['is_active' => false]);
        DocumentType::create(['code' => 'ovx_owed', 'name' => 'Owed', 'validity' => 'none', 'is_required' => true, 'is_active' => true, 'sort_order' => 1]);
        $given = DocumentType::create(['code' => 'ovx_given', 'name' => 'Given', 'validity' => 'none', 'is_required' => true, 'is_active' => true, 'sort_order' => 2]);
        $optional = DocumentType::create(['code' => 'ovx_optional', 'name' => 'Optional', 'validity' => 'none', 'is_required' => false, 'is_active' => true, 'sort_order' => 3]);
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        foreach ([$given, $optional] as $type) {
            PlayerDocument::create(['player_id' => $player->id, 'document_type_id' => $type->id, 'state' => 'received', 'received_at' => now()->toDateString()]);
        }

        // An optional document received raises neither number: 1 of the 2 required.
        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.tiles.documents.required', 2)
                ->where('overview.tiles.documents.received', 1)
                ->where('overview.badges.documents', 1));
    }

    #[Test]
    public function equipment_not_returned_and_an_open_injury_are_listed(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $catalog = EquipmentCatalog::create(['name' => 'Training shirt', 'category' => 'Kit']);
        $item = EquipmentItem::create(['catalog_id' => $catalog->id, 'purchase_date' => '2026-01-01', 'quantity' => 1]);
        $player->equipmentRentals()->create(['equipment_item_id' => $item->id, 'type' => 'rental', 'quantity' => 1, 'checkout_date' => now()->subDays(3)]);
        // An injury spell is built from the marks; the note is only its detail, keyed by the spell's start.
        $start = now()->subDays(5)->toDateString();
        $this->mark($this->heldSession($start), $player, AttendanceStatus::NotTraining, 'injury');
        $this->mark($this->heldSession(now()->subDays(2)->toDateString()), $player, AttendanceStatus::AbsentExcused, 'injury');
        InjuryNote::create(['player_id' => $player->id, 'start_date' => $start, 'body_part' => 'Knee']);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($l) => $l['type'] === 'equipment' && $l['count'] === 1)
                    && collect($todo)->contains(fn ($l) => $l['type'] === 'injury' && $l['body_part'] === 'Knee' && $l['since'] === $start && $l['tab'] === 'attendance'))
                ->where('overview.badges.equipment', 1));
    }

    #[Test]
    public function an_open_spell_without_a_note_is_listed_without_a_body_part(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        // Begun weeks ago and still open today: still listed.
        $start = now()->subDays(45)->toDateString();
        $this->mark($this->heldSession($start), $player, AttendanceStatus::NotTraining, 'injury');

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($l) => $l['type'] === 'injury' && $l['body_part'] === null && $l['since'] === $start)));
    }

    #[Test]
    public function a_spell_closed_by_a_later_present_mark_is_not_listed(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $start = now()->subDays(10)->toDateString();
        $this->mark($this->heldSession($start), $player, AttendanceStatus::NotTraining, 'injury');
        $this->mark($this->heldSession(now()->subDays(3)->toDateString()), $player, AttendanceStatus::Present);
        // A note left without a return date does not reopen it.
        InjuryNote::create(['player_id' => $player->id, 'start_date' => $start, 'body_part' => 'Knee']);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->where('type', 'injury')->isEmpty()));
    }

    #[Test]
    public function an_injury_in_another_branch_is_not_listed_for_the_main_one(): void
    {
        $football = Branch::create(['name' => 'Football']);
        $swimming = Branch::create(['name' => 'Swimming']);
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $football->players()->attach($player->id, ['membership_id' => $player->membership_id]);
        $this->mark($this->heldSession(now()->subDays(4)->toDateString(), $football), $player, AttendanceStatus::Present);
        $start = now()->subDays(2)->toDateString();
        $this->mark($this->heldSession($start, $swimming), $player, AttendanceStatus::NotTraining, 'injury');
        InjuryNote::create(['player_id' => $player->id, 'branch_id' => $swimming->id, 'start_date' => $start, 'body_part' => 'Shoulder']);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('mainBranchId', $football->id)
                ->where('overview.todo', fn ($todo) => collect($todo)->where('type', 'injury')->isEmpty()));
    }

    #[Test]
    public function an_unexcused_streak_puts_attendance_on_the_list(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        // The default alert: 3 unexcused absences in a row (AttendanceSettings).
        foreach ([9, 6, 3] as $days) {
            $this->mark($this->heldSession(now()->subDays($days)->toDateString()), $player, AttendanceStatus::AbsentUnexcused);
        }

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($l) => $l['type'] === 'attendance' && $l['tab'] === 'attendance' && $l['tone'] === 'amber'))
                ->where('overview.tiles.attendance.at_risk', true)
                ->where('overview.badges.attendance.at_risk', true));
    }

    #[Test]
    public function a_player_with_nothing_to_do_has_an_empty_list_and_neutral_tiles(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->whereIn('type', ['debt', 'change', 'equipment', 'attendance', 'injury'])->isEmpty())
                ->where('overview.tiles.attendance.at_risk', false)
                ->where('overview.tiles.matches.appearances', 0));
    }

    #[Test]
    public function a_player_in_two_branches_gets_each_branchs_overview(): void
    {
        $football = Branch::create(['name' => 'Football']);
        $swimming = Branch::create(['name' => 'Swimming']);
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $football->players()->attach($player->id, ['membership_id' => 'F-'.$player->id]);
        $swimming->players()->attach($player->id, ['membership_id' => 'S-'.$player->id]);
        $start = now()->subDays(2)->toDateString();
        $this->mark($this->heldSession($start, $swimming), $player, AttendanceStatus::NotTraining, 'injury');

        $props = json_decode(json_encode($this->actingAs($admin)->get(route('players.show', $player))->viewData('page')['props']), true);
        $injured = fn (array $overview) => collect($overview['todo'])->contains(fn ($l) => $l['type'] === 'injury' && $l['since'] === $start);
        $branches = $props['overviewBranches'];

        // Each branch carries its own lines; the page's own overview is the main branch's.
        $this->assertEqualsCanonicalizing([$football->id, $swimming->id], array_map('intval', array_keys($branches)));
        $this->assertTrue($injured($branches[$swimming->id]));
        $this->assertFalse($injured($branches[$football->id]));
        $this->assertSame($props['mainBranchId'] === $swimming->id, $injured($props['overview']));
    }

    #[Test]
    public function a_player_in_one_branch_gets_no_branch_overviews(): void
    {
        $football = Branch::create(['name' => 'Football']);
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $football->players()->attach($player->id, ['membership_id' => $player->membership_id]);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page->where('overviewBranches', null));
    }

    #[Test]
    public function the_attendance_alert_reads_the_whole_season(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        // A streak over a month ago, this season: the Alerts page lists it, so the overview does too.
        foreach ([40, 37, 34] as $days) {
            $this->mark($this->heldSession(now()->subDays($days)->toDateString()), $player, AttendanceStatus::AbsentUnexcused);
        }

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($l) => $l['type'] === 'attendance'))
                ->where('overview.badges.attendance.at_risk', true));
    }

    #[Test]
    public function a_streak_from_last_season_raises_no_alert(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        // The season opened on 1 September 2026 (the default start month).
        foreach (['2026-08-20', '2026-08-24', '2026-08-28'] as $date) {
            $this->mark($this->heldSession($date), $player, AttendanceStatus::AbsentUnexcused);
        }

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->where('type', 'attendance')->isEmpty())
                ->where('overview.badges.attendance.at_risk', false));
    }

    private ?Category $sessionCategory = null;

    /** A held session (in a branch when given), for injury and attendance marks. */
    private function heldSession(string $date, ?Branch $branch = null): TrainingSession
    {
        $this->sessionCategory ??= Category::create(['name' => 'U15']);

        return TrainingSession::create([
            'branch_id' => $branch?->id, 'category_id' => $this->sessionCategory->id, 'date' => $date,
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => SessionKind::Regular, 'state' => SessionState::Held,
        ]);
    }

    private function mark(TrainingSession $session, Player $player, AttendanceStatus $status, ?string $reason = null): void
    {
        Attendance::create([
            'training_session_id' => $session->id, 'player_id' => $player->id,
            'category_id' => $session->category_id, 'status' => $status, 'reason' => $reason,
        ]);
    }
}
