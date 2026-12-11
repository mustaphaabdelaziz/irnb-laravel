<?php

namespace Tests\Feature\TwoFactor;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminTwoFactorResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.two_factor.enabled' => true]);
    }

    private function userWithTwoFactor(array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        $user->forceFill([
            'two_factor_method' => 'app',
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['h1', 'h2'],
            'two_factor_confirmed_at' => now(),
        ])->save();
        $user->trustedDevices()->create(['token_hash' => hash('sha256', 't'), 'label' => 'x', 'expires_at' => now()->addDay()]);

        return $user;
    }

    #[Test]
    public function a_superadmin_resets_everything_and_it_is_recorded(): void
    {
        $admin = User::factory()->create(['privileges' => ['superadmin']]);
        $target = $this->userWithTwoFactor();

        $this->actingAs($admin)->post(route('users.two-factor-reset', $target))->assertSessionHas('success', 'flash.two_factor_reset');

        $fresh = $target->fresh();
        $this->assertNull($fresh->two_factor_method);
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertSame(0, $fresh->trustedDevices()->count());
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_RESET)->exists());
    }

    #[Test]
    public function the_reset_signs_the_lost_phone_out_of_remember_me(): void
    {
        $admin = User::factory()->create(['privileges' => ['superadmin']]);
        $target = $this->userWithTwoFactor();
        $target->forceFill(['remember_token' => 'abc123'])->save();

        $this->actingAs($admin)->post(route('users.two-factor-reset', $target));

        $this->assertNull($target->fresh()->remember_token);
    }

    #[Test]
    public function a_user_without_the_edit_right_is_refused(): void
    {
        $plain = User::factory()->create();
        $target = $this->userWithTwoFactor();

        $this->actingAs($plain)->post(route('users.two-factor-reset', $target))->assertForbidden();
        $this->assertNotNull($target->fresh()->two_factor_secret);
    }

    #[Test]
    public function only_a_superadmin_resets_a_superadmin(): void
    {
        $editor = User::factory()->create(['privileges' => ['admin']]);
        $boss = $this->userWithTwoFactor(['privileges' => ['superadmin']]);

        $this->actingAs($editor)->post(route('users.two-factor-reset', $boss))->assertSessionHas('error', 'flash.two_factor_reset_forbidden');
        $this->assertNotNull($boss->fresh()->two_factor_secret);
    }

    #[Test]
    public function the_route_404s_while_the_switch_is_off(): void
    {
        config(['auth.two_factor.enabled' => false]);
        $admin = User::factory()->create(['privileges' => ['superadmin']]);

        $this->actingAs($admin)->post(route('users.two-factor-reset', User::factory()->create()))->assertNotFound();
    }
}
