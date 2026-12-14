<?php

namespace Tests\Feature\MoneyGate;

use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Role;
use App\Models\User;
use App\Services\Help\HelpLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

/**
 * Money gate on the smaller surfaces: the "unpaid" badge (D3), the board
 * calendar's subscription due dates, an activity's cost and the payment help
 * articles. Each: no money without Finance → view, unchanged with it.
 */
class OthersMoneyGateTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private function actor(array $permissions): User
    {
        return User::factory()->create(['privileges' => ['user'], 'role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    private function charge(Player $player, float $owed, ?string $due = null): PlayerSubscription
    {
        return PlayerSubscription::create([
            'player_id' => $player->id, 'subscription_id' => null, 'label' => 'Fee', 'year' => 2026,
            'status_at_time' => 'student', 'is_mandatory' => true, 'amount_owed' => $owed, 'amount_paid' => 0, 'due_date' => $due,
        ]);
    }

    private function activity(array $attributes = []): Activity
    {
        return Activity::create($attributes + [
            'title' => 'Blood drive', 'activity_type_id' => ActivityType::first()->id, 'starts_on' => '2026-02-14', 'cost' => '5000.00',
        ]);
    }

    #[Test]
    public function the_unpaid_badge_is_only_sent_with_finance_view(): void
    {
        $team = $this->team();
        $p = $this->player($this->categoryOf($team));
        $this->charge($p, 900);
        $this->onRoster($team, 2026, [$p]);
        $game = $this->game($team);

        $this->actingAs($this->actor(['games' => ['view']]))->get(route('games.show', $game))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('candidates.0.flags.no_licence')
                ->missing('candidates.0.flags.unpaid')
                ->missing('candidates.0.flags.debt'));

        $this->actingAs($this->actor(['games' => ['view'], 'finance' => ['view']]))->get(route('games.show', $game))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('candidates.0.flags.unpaid', true)
                ->where('candidates.0.flags.debt', 900));
    }

    #[Test]
    public function the_board_calendar_drops_subscription_due_dates_without_finance_view(): void
    {
        $player = Player::create(['membership_id' => 'B1', 'firstname' => 'Sara', 'lastname' => 'Amari']);
        $this->charge($player, 1000, now()->startOfMonth()->addDays(9)->toDateString());
        $month = now()->format('Y-m');

        $this->actingAs($this->actor(['board' => ['view']]))->get(route('board.calendar', ['month' => $month]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Board/Calendar')
                ->has('events', 0)
                ->where('showSubscriptions', false));

        $this->actingAs($this->actor(['board' => ['view'], 'finance' => ['view']]))->get(route('board.calendar', ['month' => $month]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.kind', 'subscription')
                ->where('events.0.amount', 1000)
                ->where('showSubscriptions', true));
    }

    #[Test]
    public function an_activitys_cost_is_only_sent_with_finance_view(): void
    {
        $activity = $this->activity();
        $plain = $this->actor(['activities' => ['view', 'edit']]);
        $money = $this->actor(['activities' => ['view', 'edit'], 'finance' => ['view']]);

        $this->actingAs($plain)->get(route('activities.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('activities.data.0.id', $activity->id)->missing('activities.data.0.cost'));
        $this->actingAs($plain)->get(route('activities.show', $activity))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('activity.id', $activity->id)->missing('activity.cost'));
        $this->actingAs($plain)->get(route('activities.edit', $activity))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('activity.cost')->where('canSeeMoney', false));

        $this->actingAs($money)->get(route('activities.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('activities.data.0.cost', '5000.00'));
        $this->actingAs($money)->get(route('activities.show', $activity))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('activity.cost', '5000.00'));
        $this->actingAs($money)->get(route('activities.edit', $activity))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('activity.cost', '5000.00')->where('canSeeMoney', true));
    }

    #[Test]
    public function saving_an_activity_without_finance_view_keeps_or_ignores_the_cost(): void
    {
        $activity = $this->activity();
        $plain = $this->actor(['activities' => ['view', 'add', 'edit']]);
        $payload = ['title' => 'Renamed', 'activity_type_id' => $activity->activity_type_id, 'starts_on' => '2026-02-14'];

        $this->actingAs($plain)->put(route('activities.update', $activity), $payload + ['cost' => null])->assertSessionHasNoErrors();
        $this->assertSame('5000.00', $activity->fresh()->cost);
        $this->assertSame('Renamed', $activity->fresh()->title);

        $this->actingAs($plain)->post(route('activities.store'), ['title' => 'New', 'cost' => '99'] + $payload)->assertSessionHasNoErrors();
        $this->assertNull(Activity::where('title', 'New')->sole()->cost);

        $money = $this->actor(['activities' => ['view', 'edit'], 'finance' => ['view']]);
        $this->actingAs($money)->put(route('activities.update', $activity), $payload + ['cost' => '7000'])->assertSessionHasNoErrors();
        $this->assertSame('7000.00', $activity->fresh()->cost);
    }

    #[Test]
    public function payment_help_articles_follow_the_money_modules_not_players(): void
    {
        $library = app(HelpLibrary::class);
        $players = $this->actor(['players' => ['view', 'edit']]);
        $transactions = $this->actor(['players' => ['view'], 'transactions' => ['view']]);
        $subscriptions = $this->actor(['players' => ['view'], 'subscriptions' => ['view']]);

        foreach (['ar', 'fr', 'en'] as $locale) {
            $this->assertNull($library->find('subscriptions/take-payment', $players, $locale));
            $this->assertNull($library->find('subscriptions/fix-payment', $players, $locale));
            $this->assertNull($library->find('subscriptions/previous-debt', $players, $locale));

            $this->assertNotNull($library->find('subscriptions/take-payment', $transactions, $locale));
            $this->assertNotNull($library->find('subscriptions/fix-payment', $transactions, $locale));
            $this->assertNotNull($library->find('subscriptions/previous-debt', $subscriptions, $locale));
        }
    }
}
