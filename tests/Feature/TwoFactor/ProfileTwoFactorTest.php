<?php

namespace Tests\Feature\TwoFactor;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\TwoFactor\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ProfileTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.two_factor.enabled' => true]);
    }

    #[Test]
    public function the_section_is_hidden_and_routes_404_when_the_switch_is_off(): void
    {
        config(['auth.two_factor.enabled' => false]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('twoFactor', null));
        $this->actingAs($user)->post(route('profile.two-factor.app.start'))->assertNotFound();
    }

    #[Test]
    public function the_profile_shows_the_summary(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('twoFactor.channel', 'email')
                ->where('twoFactor.hasRealEmail', true)
                ->where('twoFactor.appConfirmed', false)
                ->where('twoFactor.recoveryLeft', 0)
                ->where('twoFactor.setup', null)
                ->has('twoFactor.devices', 0));
    }

    #[Test]
    public function setting_up_the_app_needs_a_right_code_and_gives_recovery_codes(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('profile.two-factor.app.start'))->assertRedirect();

        $secret = null;
        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(function (AssertableInertia $page) use (&$secret) {
                $page->has('twoFactor.setup.qr');
                $secret = $page->toArray()['props']['twoFactor']['setup']['secret'];
            });
        $this->assertNull($user->fresh()->two_factor_secret, 'nothing saved before confirm');

        $this->actingAs($user)->post(route('profile.two-factor.app.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');

        $this->actingAs($user)->post(route('profile.two-factor.app.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertSessionHas('two_factor_recovery_codes', fn ($codes) => count($codes) === 8);

        $fresh = $user->fresh();
        $this->assertSame($secret, $fresh->two_factor_secret);
        $this->assertSame('app', $fresh->twoFactorChannel());
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_METHOD_CHANGED)->exists());
    }

    #[Test]
    public function setup_can_be_cancelled(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('profile.two-factor.app.start'));
        $this->actingAs($user)->delete(route('profile.two-factor.app.cancel'));

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('twoFactor.setup', null));
    }

    #[Test]
    public function switching_method_checks_what_the_user_has(): void
    {
        $user = User::factory()->create(['email' => 'x@local.invalid']);
        $this->actingAs($user)->post(route('profile.two-factor.method'), ['method' => 'email'])->assertSessionHas('error');
        $this->actingAs($user)->post(route('profile.two-factor.method'), ['method' => 'app'])->assertSessionHas('error');

        $other = User::factory()->create();
        $other->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($other)->post(route('profile.two-factor.method'), ['method' => 'app'])->assertSessionHas('success');
        $this->assertSame('app', $other->fresh()->twoFactorChannel());
        $this->actingAs($other)->post(route('profile.two-factor.method'), ['method' => 'email']);
        $this->assertSame('email', $other->fresh()->twoFactorChannel());
    }

    #[Test]
    public function new_recovery_codes_need_the_current_password(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.two-factor.recovery-codes'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->actingAs($user)->post(route('profile.two-factor.recovery-codes'), ['password' => 'password'])
            ->assertSessionHas('two_factor_recovery_codes', fn ($codes) => count($codes) === 8);
    }

    #[Test]
    public function devices_can_be_removed_one_by_one_or_all_others(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $make = fn (User $u, string $t) => $u->trustedDevices()->create(['token_hash' => hash('sha256', $t), 'label' => $t, 'expires_at' => now()->addDay()]);
        $current = $make($user, 'cur');
        $a = $make($user, 'a');
        $make($user, 'b');
        $foreign = $make($other, 'f');

        $this->actingAs($user)->delete(route('profile.two-factor.devices.destroy', $foreign))->assertNotFound();
        $this->actingAs($user)->delete(route('profile.two-factor.devices.destroy', $a))->assertSessionHas('success');
        $this->assertModelMissing($a);
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_DEVICE_REVOKED)->exists());

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), 'cur');
        $this->actingAs($user)->delete(route('profile.two-factor.devices.destroy-others'));
        $this->assertSame([$current->id], $user->trustedDevices()->pluck('id')->all());
    }

    #[Test]
    public function changing_the_password_removes_the_other_devices(): void
    {
        $user = User::factory()->create();
        $make = fn (string $t) => $user->trustedDevices()->create(['token_hash' => hash('sha256', $t), 'label' => $t, 'expires_at' => now()->addDay()]);
        $current = $make('cur');
        $make('old');

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), 'cur');
        $this->actingAs($user)->put(route('password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasNoErrors();

        $this->assertSame([$current->id], $user->trustedDevices()->pluck('id')->all());
    }
}
