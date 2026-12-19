<?php

namespace Tests\Feature;

use App\Models\CountryState;
use App\Support\AlgeriaGeo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AlgeriaGeoTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_lists_every_coded_wilaya_with_both_names(): void
    {
        $wilayas = AlgeriaGeo::lists()['wilayas'];

        $this->assertCount(58, $wilayas);
        $ghardaia = collect($wilayas)->firstWhere('code', '47');
        $this->assertSame(['id', 'code', 'name', 'ar_name', 'localized_name'], array_keys($ghardaia));
        $this->assertSame('Ghardaïa', $ghardaia['name']);
        $this->assertSame('غرداية', $ghardaia['ar_name']);
    }

    #[Test]
    public function communes_are_keyed_by_the_wilaya_row_id(): void
    {
        $ghardaia = CountryState::query()->where('code', '47')->firstOrFail();
        $communes = AlgeriaGeo::lists()['communes'];

        $this->assertArrayHasKey($ghardaia->id, $communes);
        $this->assertNotEmpty($communes[$ghardaia->id]);
    }

    #[Test]
    public function an_uncoded_stray_row_is_left_out(): void
    {
        CountryState::query()->create([
            'country_id' => CountryState::query()->where('code', '01')->value('country_id'),
            'external_id' => null,
            'code' => null,
            'name' => 'Stray Legacy Row',
            'ar_name' => null,
        ]);

        $wilayas = AlgeriaGeo::lists()['wilayas'];

        $this->assertCount(58, $wilayas);
        $this->assertFalse(collect($wilayas)->contains(fn ($w) => $w['name'] === 'Stray Legacy Row'));
    }
}
