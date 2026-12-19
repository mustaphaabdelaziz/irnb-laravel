<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Branch;
use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Services\Player\CategoryPlacement;
use App\Services\Player\RegistrationService;
use App\Support\Season;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CategoryPlacementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $foot;

    private Category $minime;   // 13–14

    private Category $cadet;    // 15–16

    private Category $senior;   // 17+

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->foot = Branch::create(['name' => 'Football', 'code' => 'FB']);
        $this->minime = Category::create(['name' => 'Minime', 'branch_id' => $this->foot->id, 'min_age' => 13, 'max_age' => 14]);
        $this->cadet = Category::create(['name' => 'Cadet', 'branch_id' => $this->foot->id, 'min_age' => 15, 'max_age' => 16]);
        $this->senior = Category::create(['name' => 'Senior', 'branch_id' => $this->foot->id, 'min_age' => 17]);
    }

    private function player(?string $birthdate, Category $category): BranchRegistration
    {
        $player = Player::create(['membership_id' => 'CP-'.++$this->n, 'firstname' => 'P'.$this->n, 'lastname' => 'Test', 'join_year' => 2020, 'birthdate' => $birthdate]);

        return app(RegistrationService::class)->register($player, ['branch_id' => $this->foot->id, 'category_id' => $category->id]);
    }

    private function review(int $startYear = 2026): array
    {
        return app(CategoryPlacement::class)->review(Season::forStartYear($startYear));
    }

    #[Test]
    public function age_is_season_start_year_minus_birth_year(): void
    {
        $placement = app(CategoryPlacement::class);
        $this->assertSame(16, $placement->ageIn(Season::forStartYear(2026), CarbonImmutable::parse('2010-12-31')));
        $this->assertNull($placement->ageIn(Season::forStartYear(2026), null));
    }

    #[Test]
    public function a_player_who_fits_is_not_proposed(): void
    {
        $this->player('2010-05-01', $this->cadet); // 16

        $this->assertSame([], $this->review()['proposals']);
    }

    #[Test]
    public function an_aged_out_player_is_proposed_up_and_next_season_shifts_by_one(): void
    {
        $registration = $this->player('2011-05-01', $this->minime); // 15 in 2026

        $row = $this->review()['proposals'][0];
        $this->assertSame($registration->id, $row['registration_id']);
        $this->assertSame('up', $row['direction']);
        $this->assertSame($this->cadet->id, $row['target_category_id']);
        $this->assertSame(15, $row['age']);
        $this->assertSame([], $this->review(2025)['proposals'], 'in 2025-26 he is 14 and still fits');
    }

    #[Test]
    public function a_too_young_player_is_proposed_down(): void
    {
        $this->player('2013-01-01', $this->senior); // 13

        $row = $this->review()['proposals'][0];
        $this->assertSame('down', $row['direction']);
        $this->assertSame($this->minime->id, $row['target_category_id']);
    }

    #[Test]
    public function an_open_top_category_never_moves_anyone_out(): void
    {
        $this->player('1980-01-01', $this->senior);

        $this->assertSame(['proposals' => [], 'choose' => [], 'cantDecide' => []], $this->review());
    }

    #[Test]
    public function a_category_without_rule_is_skipped_both_ways(): void
    {
        $free = Category::create(['name' => 'Free', 'branch_id' => $this->foot->id]);
        $this->player('2016-01-01', $free); // 10, no category fits, but Free has no rule

        $this->assertSame(['proposals' => [], 'choose' => [], 'cantDecide' => []], $this->review());
    }

    #[Test]
    public function two_fitting_categories_make_a_choose_row(): void
    {
        $u15 = Category::create(['name' => 'U15', 'branch_id' => $this->foot->id, 'min_age' => 14, 'max_age' => 15]);
        $this->player('2011-01-01', $this->minime); // 15: Cadet and U15 fit

        $review = $this->review();
        $this->assertSame([], $review['proposals']);
        $this->assertNull($review['choose'][0]['target_category_id']);
        $this->assertEqualsCanonicalizing([$this->cadet->id, $u15->id], $review['choose'][0]['candidate_ids']);
    }

    #[Test]
    public function no_fit_and_no_birthdate_go_to_cant_decide(): void
    {
        $this->player('2016-01-01', $this->minime); // 10: nothing fits
        $this->player(null, $this->minime);

        $reasons = array_column($this->review()['cantDecide'], 'reason');
        $this->assertEqualsCanonicalizing(['no_fit', 'no_birthdate'], $reasons);
    }

    #[Test]
    public function locked_left_and_inactive_targets_are_left_out(): void
    {
        $locked = $this->player('2011-01-01', $this->minime);
        $locked->forceFill(['category_locked' => true])->save();
        $left = $this->player('2011-01-01', $this->minime);
        app(RegistrationService::class)->leave($left->player, [$this->foot->id], '2026-06-01');

        $this->assertSame([], $this->review()['proposals']);

        $this->cadet->update(['is_active' => false]);
        $this->player('2011-01-01', $this->minime);
        $this->assertSame('no_fit', $this->review()['cantDecide'][0]['reason']);
    }

    #[Test]
    public function the_branch_filter_and_the_count(): void
    {
        $this->player('2011-01-01', $this->minime);
        $this->player(null, $this->minime);
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);

        $this->assertSame(2, app(CategoryPlacement::class)->mismatchCount(Season::forStartYear(2026)));
        $this->assertSame([], app(CategoryPlacement::class)->review(Season::forStartYear(2026), $swim->id)['proposals']);
    }

    #[Test]
    public function the_count_matches_the_review_at_the_year_edges_in_two_queries(): void
    {
        $unruled = Category::create(['name' => 'Loisir', 'branch_id' => $this->foot->id]);
        $this->player('2012-12-31', $this->minime);  // 14: fits
        $this->player('2013-01-01', $this->minime);  // 13: fits
        $this->player('2011-12-31', $this->minime);  // 15: out
        $this->player('2014-01-01', $this->minime);  // 12: out (no_fit)
        $this->player('2010-01-01', $this->cadet);   // 16: fits
        $this->player('2009-12-31', $this->cadet);   // 17: out
        $this->player('1990-06-15', $this->senior);  // open top: fits
        $this->player('2012-06-15', $this->senior);  // 14: out
        $this->player(null, $this->cadet);            // no birthdate: out
        $this->player('2000-01-01', $unruled);        // no rule: never counted
        $locked = $this->player('2011-06-15', $this->minime);
        $locked->update(['category_locked' => true]);  // locked: never counted

        $review = $this->review();
        $total = count($review['proposals']) + count($review['choose']) + count($review['cantDecide']);
        $this->assertSame(5, $total);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $this->assertSame($total, app(CategoryPlacement::class)->mismatchCount(Season::forStartYear(2026)));
        $this->assertSame(2, $queries);
    }

    #[Test]
    public function archived_players_are_left_out(): void
    {
        $registration = $this->player('2011-01-01', $this->minime); // 15: would be proposed
        Player::whereKey($registration->player_id)->update(['archived' => true]);

        $this->assertSame(['proposals' => [], 'choose' => [], 'cantDecide' => []], $this->review());
        $this->assertSame(0, app(CategoryPlacement::class)->mismatchCount(Season::forStartYear(2026)));
    }
}
