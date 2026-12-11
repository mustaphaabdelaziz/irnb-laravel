<?php

namespace Tests\Feature\TwoFactor;

use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\NewLoginNotification;
use App\Notifications\TwoFactorCodeNotification;
use App\Services\Activity\ActivityAction;
use App\Services\TwoFactor\EmailCodeService;
use App\Services\TwoFactor\RecoveryCodeService;
use App\Services\TwoFactor\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class LoginChallengeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.two_factor.enabled' => true]);
        Notification::fake();
    }

    private function login(User $user, array $extra = [])
    {
        return $this->post('/login', ['username' => $user->username, 'password' => 'password'] + $extra);
    }

    private function emailedCode(User $user): string
    {
        return Notification::sent($user, TwoFactorCodeNotification::class)->last()->code;
    }

    #[Test]
    public function switch_off_logs_in_as_before(): void
    {
        config(['auth.two_factor.enabled' => false]);
        $user = User::factory()->create();

        $this->login($user)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function desktop_never_asks(): void
    {
        config(['nativephp-internal.running' => true]);
        $user = User::factory()->create();

        $this->login($user)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function a_new_device_is_challenged_and_the_email_code_finishes_login(): void
    {
        $user = User::factory()->create();

        $this->login($user)->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $this->get(route('two-factor.challenge'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Auth/TwoFactorChallenge')->where('channel', 'email'));
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 1);

        // A refresh does not send a second mail.
        $this->get(route('two-factor.challenge'));
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 1);

        $response = $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)]);

        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $response->assertCookie(app(TrustedDeviceService::class)->cookieName());
        $this->assertSame(1, $user->trustedDevices()->count());
        $this->assertNotNull($user->fresh()->logged_in_at);
        Notification::assertSentTo($user, NewLoginNotification::class);
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::USER_LOGGED_IN)->exists());
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_DEVICE_TRUSTED)->exists());
    }

    #[Test]
    public function a_trusted_device_is_not_asked_again(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $token = $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)])
            ->getCookie(app(TrustedDeviceService::class)->cookieName())->getValue();
        $this->post('/logout');

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), $token);
        $this->login($user)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function another_users_device_cookie_does_not_count(): void
    {
        $owner = User::factory()->create();
        $owner->trustedDevices()->create(['token_hash' => hash('sha256', 'tok'), 'label' => 'x', 'expires_at' => now()->addDay()]);
        $user = User::factory()->create();

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), 'tok');
        $this->login($user)->assertRedirect(route('two-factor.challenge'));
    }

    #[Test]
    public function five_wrong_codes_send_the_user_back_to_login(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $wrong = $this->emailedCode($user) === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 4; $i++) {
            $this->post(route('two-factor.verify'), ['code' => $wrong])->assertSessionHasErrors('code');
        }
        $this->post(route('two-factor.verify'), ['code' => $wrong])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');

        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[Test]
    public function an_old_pending_login_expires(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->travel(11)->minutes();

        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    }

    #[Test]
    public function the_challenge_page_needs_a_pending_login(): void
    {
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    }

    #[Test]
    public function an_app_user_types_the_app_code(): void
    {
        $g = new Google2FA;
        $secret = $g->generateSecretKey(32);
        $user = User::factory()->create();
        $user->forceFill(['two_factor_method' => 'app', 'two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        $this->login($user);
        $this->get(route('two-factor.challenge'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('channel', 'app')->where('canUseEmail', true));
        Notification::assertNotSentTo($user, TwoFactorCodeNotification::class);

        $this->post(route('two-factor.verify'), ['code' => $g->getCurrentOtp($secret)])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function an_app_user_may_ask_for_an_email_code_instead(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_method' => 'app', 'two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

        $this->login($user);
        $this->get(route('two-factor.challenge', ['use' => 'email']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('channel', 'email'));

        $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)])
            ->assertRedirect(route('dashboard', absolute: false));
    }

    #[Test]
    public function a_recovery_code_works_once_and_is_recorded(): void
    {
        $user = User::factory()->create();
        $codes = app(RecoveryCodeService::class)->generate($user);

        $this->login($user);
        $this->post(route('two-factor.verify'), ['recovery_code' => $codes[0]])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertTrue(ActivityLog::query()->where('action', ActivityAction::TWO_FACTOR_RECOVERY_USED)->exists());
        $this->post('/logout');

        $this->login($user);
        $this->post(route('two-factor.verify'), ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    #[Test]
    public function a_user_without_email_links_an_app_and_gets_recovery_codes(): void
    {
        $user = User::factory()->create(['email' => 'nomail@local.invalid']);

        $this->login($user);
        $secret = null;
        $this->get(route('two-factor.challenge'))
            ->assertInertia(function (AssertableInertia $page) use (&$secret) {
                $page->where('channel', 'enroll')->has('enroll.qr')->has('enroll.secret');
                $secret = $page->toArray()['props']['enroll']['secret'];
            });

        $response = $this->post(route('two-factor.enroll'), ['code' => (new Google2FA)->getCurrentOtp($secret)]);

        $response->assertRedirect(route('profile.edit'));
        $response->assertSessionHas('two_factor_recovery_codes', fn ($codes) => count($codes) === 8);
        $this->assertAuthenticatedAs($user);
        $this->assertSame('app', $user->fresh()->twoFactorChannel());
        $this->assertSame($secret, $user->fresh()->two_factor_secret);
        Notification::assertNotSentTo($user, NewLoginNotification::class);
    }

    #[Test]
    public function remember_me_survives_the_challenge(): void
    {
        $user = User::factory()->create();
        $this->login($user, ['remember' => 'on']);
        $this->get(route('two-factor.challenge'));

        $response = $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)]);

        $response->assertCookie(\Auth::guard('web')->getRecallerName());
    }

    #[Test]
    public function a_user_disabled_between_password_and_code_is_refused(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $code = $this->emailedCode($user);
        $user->forceFill(['is_active' => false])->save();

        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    #[Test]
    public function resend_respects_the_cooldown(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));

        $this->post(route('two-factor.resend'));
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 1);

        $this->travel(61)->seconds();
        $this->post(route('two-factor.resend'));
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 2);
    }

    #[Test]
    public function log_in_as_does_not_challenge(): void
    {
        $admin = User::factory()->create(['privileges' => ['superadmin']]);
        $target = User::factory()->create();

        $this->actingAs($admin)->post(route('users.impersonate', $target))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($target);
    }

    private function lockOut(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('two-factor.verify'), ['code' => '000000']);
        }
    }

    #[Test]
    public function a_correct_code_is_refused_once_the_limit_is_used(): void
    {
        $g = new Google2FA;
        $secret = $g->generateSecretKey(32);
        $user = User::factory()->create();
        $user->forceFill(['two_factor_method' => 'app', 'two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $this->lockOut();

        $this->login($user);
        $this->post(route('two-factor.verify'), ['code' => $g->getCurrentOtp($secret)])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    #[Test]
    public function a_locked_out_user_gets_no_new_email(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $this->lockOut();
        $before = Notification::sent($user, TwoFactorCodeNotification::class)->count();

        $this->login($user);
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));

        $this->assertSame($before, Notification::sent($user, TwoFactorCodeNotification::class)->count());
    }

    #[Test]
    public function wrong_recovery_and_email_codes_share_the_limit(): void
    {
        $user = User::factory()->create();
        app(RecoveryCodeService::class)->generate($user);
        $this->login($user);
        $this->get(route('two-factor.challenge'));

        $this->post(route('two-factor.verify'), ['recovery_code' => 'WRONG-CODE'])->assertSessionHasErrors('recovery_code');
        $this->post(route('two-factor.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(route('two-factor.verify'), ['recovery_code' => 'WRONG-CODE'])->assertSessionHasErrors('recovery_code');
        $this->post(route('two-factor.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(route('two-factor.verify'), ['recovery_code' => 'WRONG-CODE'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    #[Test]
    public function the_page_says_so_when_the_hourly_cap_blocks_the_first_email(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            app(EmailCodeService::class)->send($user);
            $this->travel(61)->seconds();
        }
        $sent = Notification::sent($user, TwoFactorCodeNotification::class)->count();

        $this->login($user);
        $this->get(route('two-factor.challenge'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('mailFailed', true)->where('resendIn', fn ($v) => $v > 0));

        $this->assertSame($sent, Notification::sent($user, TwoFactorCodeNotification::class)->count());
    }

    private function assertRecallerDays(\Illuminate\Testing\TestResponse $response, bool $thirty): void
    {
        $cookie = $response->getCookie(\Auth::guard('web')->getRecallerName());
        $this->assertNotNull($cookie);
        $days = ($cookie->getExpiresTime() - time()) / 86400;
        if ($thirty) {
            $this->assertGreaterThan(29, $days);
            $this->assertLessThan(31, $days);
        } else {
            $this->assertGreaterThan(31, $days);
        }
    }

    #[Test]
    public function remember_me_lasts_thirty_days_after_the_challenge(): void
    {
        $user = User::factory()->create();
        $this->login($user, ['remember' => 'on']);
        $this->get(route('two-factor.challenge'));

        $this->assertRecallerDays($this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)]), true);
    }

    #[Test]
    public function remember_me_lasts_thirty_days_on_a_trusted_device(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $this->get(route('two-factor.challenge'));
        $token = $this->post(route('two-factor.verify'), ['code' => $this->emailedCode($user)])
            ->getCookie(app(TrustedDeviceService::class)->cookieName())->getValue();
        $this->post('/logout');

        $this->withCookie(app(TrustedDeviceService::class)->cookieName(), $token);
        $this->assertRecallerDays($this->login($user, ['remember' => 'on']), true);
    }

    #[Test]
    public function remember_me_is_unchanged_while_the_switch_is_off(): void
    {
        config(['auth.two_factor.enabled' => false]);
        $user = User::factory()->create();

        $this->assertRecallerDays($this->login($user, ['remember' => 'on']), false);
    }
}
