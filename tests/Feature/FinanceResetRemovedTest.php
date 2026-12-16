<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** "Start fresh" deleted every transaction; nothing may do that any more (spec 2026-12-16). */
class FinanceResetRemovedTest extends TestCase
{
    #[Test]
    public function the_reset_route_and_command_are_gone(): void
    {
        $this->assertFalse(Route::has('finance.reset'));
        $this->assertArrayNotHasKey('finance:reset', Artisan::all());
        $this->assertFalse(class_exists(\App\Services\Finance\FinanceResetService::class));
    }
}
