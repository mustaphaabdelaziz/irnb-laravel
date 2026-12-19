<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use App\Services\Player\Merge\FieldMerge;
use App\Services\Player\Merge\PlayerMerger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsDuplicatePlayers;
use Tests\TestCase;

/** The parents status merges like the other player fields (FieldMerge). */
class PlayerMergeFamilyTest extends TestCase
{
    use BuildsDuplicatePlayers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function merge(Player $keeper, Player $duplicate, array $choices = []): void
    {
        app(PlayerMerger::class)->merge($keeper, $duplicate, $choices, User::factory()->admin()->create());
    }

    #[Test]
    public function the_duplicate_fills_in_what_the_keeper_lacks(): void
    {
        $keeper = $this->player(['lastname' => 'بن علي', 'father_status' => 'alive']);
        $duplicate = $this->player(['lastname' => 'بن علي', 'mother_status' => 'deceased', 'parents_status' => 'divorced']);

        $this->merge($keeper, $duplicate);

        $keeper->refresh();
        $this->assertSame('alive', $keeper->father_status);
        $this->assertSame('deceased', $keeper->mother_status);
        $this->assertSame('divorced', $keeper->parents_status);
    }

    #[Test]
    public function differing_values_are_the_users_choice(): void
    {
        $keeper = $this->player(['lastname' => 'بن علي', 'father_status' => 'alive', 'mother_status' => 'alive', 'parents_status' => 'married']);
        $duplicate = $this->player(['lastname' => 'بن علي', 'father_status' => 'deceased', 'mother_status' => 'alive', 'parents_status' => 'separated']);

        $rows = collect(app(FieldMerge::class)->diff($keeper, $duplicate))->keyBy('field');
        $this->assertSame('choose', $rows['father_status']['mode']);
        $this->assertSame('same', $rows['mother_status']['mode']);
        $this->assertSame('choose', $rows['parents_status']['mode']);

        $this->merge($keeper, $duplicate, ['father_status' => 'duplicate']);

        $keeper->refresh();
        $this->assertSame('deceased', $keeper->father_status);
        $this->assertSame('alive', $keeper->mother_status);
        $this->assertSame('married', $keeper->parents_status);
    }
}
