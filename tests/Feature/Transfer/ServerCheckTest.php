<?php

namespace Tests\Feature\Transfer;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ServerCheckTest extends TestCase
{
    #[Test]
    public function it_reports_each_requirement_and_what_to_fix(): void
    {
        config(['app.debug' => true, 'app.url' => 'http://localhost']);

        $this->artisan('asirem:server-check')
            ->expectsOutputToContain('PHP '.PHP_VERSION)
            ->expectsOutputToContain('pdo_sqlite')
            ->expectsOutputToContain('Set APP_DEBUG=false')
            ->expectsOutputToContain('Set APP_URL=https://')
            ->assertFailed();
    }

    #[Test]
    public function a_ready_server_passes(): void
    {
        config(['app.debug' => false, 'app.url' => 'https://club.example']);

        if (! is_file(public_path('build/manifest.json'))) {
            $this->markTestSkipped('No public/build here: run npm run build.');
        }

        $this->artisan('asirem:server-check')
            ->expectsOutputToContain('All good')
            ->assertSuccessful();
    }
}
