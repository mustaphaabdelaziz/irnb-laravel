<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\BoardMember;
use App\Models\Coach;
use App\Models\User;
use App\Services\Player\Merge\PlayerMerger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\TestCase;

class CoachModelTest extends TestCase
{
    use AttendanceFixtures, RefreshDatabase;

    #[Test]
    public function an_outside_coach_keeps_the_typed_name_and_phone(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua', 'phone' => '0550000001']);

        $this->assertSame('Walid Karboua', $coach->fresh()->name);
        $this->assertSame('0550000001', $coach->fresh()->phone);
        $this->assertFalse($coach->fresh()->is_paid);
        $this->assertTrue($coach->fresh()->is_active);
    }

    #[Test]
    public function a_player_coach_copies_the_players_name_and_first_phone_and_follows_a_rename(): void
    {
        $player = $this->player($this->category(), ['phones' => ['0660000002']]);
        $coach = Coach::create(['kind' => CoachKind::Player, 'player_id' => $player->id, 'name' => '']);

        $this->assertSame($player->fullname, $coach->fresh()->name);
        $this->assertSame('0660000002', $coach->fresh()->phone);

        $player->update(['firstname' => 'Renamed']);
        $this->assertSame($player->fresh()->fullname, $coach->fresh()->name);
    }

    #[Test]
    public function a_board_member_coach_follows_the_members_player(): void
    {
        $player = $this->player($this->category());
        $member = BoardMember::create(['name' => $player->fullname, 'player_id' => $player->id, 'role' => 'member']);
        $coach = Coach::create(['kind' => CoachKind::BoardMember, 'board_member_id' => $member->id, 'name' => '']);

        $this->assertSame($player->fullname, $coach->fresh()->name);

        $player->update(['lastname' => 'Newname']);
        $this->assertSame($player->fresh()->fullname, $coach->fresh()->name);
    }

    #[Test]
    public function a_user_coach_follows_a_user_rename(): void
    {
        $user = User::factory()->create(['firstname' => 'Samir', 'lastname' => 'Coach']);
        $coach = Coach::create(['kind' => CoachKind::User, 'user_id' => $user->id, 'name' => '']);

        $this->assertSame('Samir Coach', $coach->fresh()->name);

        $user->update(['lastname' => 'Trainer']);
        $this->assertSame('Samir Trainer', $coach->fresh()->name);
    }

    #[Test]
    public function changing_the_kind_drops_the_other_links_but_keeps_the_login(): void
    {
        $player = $this->player($this->category());
        $user = User::factory()->create();
        $coach = Coach::create(['kind' => CoachKind::Player, 'player_id' => $player->id, 'user_id' => $user->id, 'name' => '']);

        $coach->update(['kind' => CoachKind::External, 'name' => 'Typed Name']);

        $coach->refresh();
        $this->assertNull($coach->player_id);
        $this->assertSame($user->id, $coach->user_id);
        $this->assertSame('Typed Name', $coach->name);
    }

    #[Test]
    public function a_deleted_player_leaves_the_name_and_marks_the_link_lost(): void
    {
        $player = $this->player($this->category());
        $coach = Coach::create(['kind' => CoachKind::Player, 'player_id' => $player->id, 'name' => '']);
        $name = $coach->fresh()->name;

        $player->delete();

        $coach->refresh();
        $this->assertNull($coach->player_id);
        $this->assertSame($name, $coach->name);
        $this->assertTrue($coach->hasLostLink());
    }

    #[Test]
    public function merging_players_moves_the_coach_link_to_the_keeper(): void
    {
        $category = $this->category();
        $keeper = $this->player($category);
        $duplicate = $this->player($category, ['firstname' => 'Duplicata']);
        $coach = Coach::create(['kind' => CoachKind::Player, 'player_id' => $duplicate->id, 'name' => '']);

        app(PlayerMerger::class)->merge($keeper, $duplicate, [], User::factory()->admin()->create());

        $this->assertSame($keeper->id, $coach->fresh()->player_id);
        $this->assertSame($keeper->fresh()->fullname, $coach->fresh()->name);
    }

    #[Test]
    public function renaming_a_board_member_without_a_player_renames_its_coach(): void
    {
        $member = BoardMember::create(['name' => 'Old Name', 'role' => 'member']);
        $coach = Coach::create(['kind' => CoachKind::BoardMember, 'board_member_id' => $member->id, 'name' => '']);
        $this->assertSame('Old Name', $coach->fresh()->name);

        $member->update(['name' => 'New Name']);

        $this->assertSame('New Name', $coach->fresh()->name);
    }
}
