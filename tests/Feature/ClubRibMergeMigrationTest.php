<?php

namespace Tests\Feature;

use App\Models\WebsiteConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClubRibMergeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function runMigration(): void
    {
        (require database_path('migrations/2026_11_30_100000_merge_club_account_number_into_rib.php'))->up();
    }

    #[Test]
    public function a_lone_account_number_becomes_the_rib(): void
    {
        WebsiteConfig::singleton()->update(['banking_info' => ['bank_name' => 'BDL', 'account_number' => '00500185418091141018']]);

        $this->runMigration();

        $banking = WebsiteConfig::singleton()->fresh()->banking_info;
        $this->assertSame('00500185418091141018', $banking['rib']);
        $this->assertArrayNotHasKey('account_number', $banking);
        $this->assertSame('BDL', $banking['bank_name']);
    }

    #[Test]
    public function an_existing_rib_wins_over_the_duplicate(): void
    {
        WebsiteConfig::singleton()->update(['banking_info' => [
            'account_number' => '111', 'rib' => '00500185418091141018', 'ccp' => ['account_number' => '0012345678', 'key' => '90'],
        ]]);

        $this->runMigration();

        $banking = WebsiteConfig::singleton()->fresh()->banking_info;
        $this->assertSame('00500185418091141018', $banking['rib']);
        $this->assertArrayNotHasKey('account_number', $banking);
        $this->assertSame('0012345678', $banking['ccp']['account_number'], 'CCP number is untouched');
    }
}
