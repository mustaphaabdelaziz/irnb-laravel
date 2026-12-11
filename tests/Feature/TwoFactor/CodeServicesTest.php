<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use App\Services\TwoFactor\AuthenticatorService;
use App\Services\TwoFactor\EmailCodeService;
use App\Services\TwoFactor\RecoveryCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class CodeServicesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_email_code_is_sent_verified_once_and_expires(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $service = app(EmailCodeService::class);

        $this->assertTrue($service->send($user));

        $code = null;
        Notification::assertSentTo($user, TwoFactorCodeNotification::class, function ($n) use (&$code) {
            $code = $n->code;

            return true;
        });
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $this->assertFalse($service->verify($user, '000000' === $code ? '111111' : '000000'));
        $this->assertTrue($service->verify($user, $code));
        $this->assertFalse($service->verify($user, $code), 'a code works once');

        $service->send($user);
        Notification::assertSentToTimes($user, TwoFactorCodeNotification::class, 2);
        $this->travel(11)->minutes();
        $second = Notification::sent($user, TwoFactorCodeNotification::class)->last()->code;
        $this->assertFalse($service->verify($user, $second), 'expired after 10 minutes');
    }

    #[Test]
    public function sending_waits_60_seconds_and_stops_after_5_an_hour(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $service = app(EmailCodeService::class);

        $this->assertSame(0, $service->secondsUntilNextSend($user));
        $service->send($user);
        $this->assertGreaterThan(0, $service->secondsUntilNextSend($user));

        for ($i = 0; $i < 4; $i++) {
            $this->travel(61)->seconds();
            $this->assertSame(0, $service->secondsUntilNextSend($user));
            $service->send($user);
        }

        $this->travel(61)->seconds();
        $this->assertGreaterThan(60, $service->secondsUntilNextSend($user), 'hourly cap reached');
    }

    #[Test]
    public function a_mail_failure_returns_false_and_leaves_no_code(): void
    {
        $user = User::factory()->create();
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('smtp down'));
        $service = app(EmailCodeService::class);

        $this->assertFalse($service->send($user));
        $this->assertFalse($service->verify($user, '123456'));
    }

    #[Test]
    public function an_app_code_works_within_one_step_and_never_twice(): void
    {
        $user = User::factory()->create();
        $service = app(AuthenticatorService::class);
        $g = new Google2FA;
        $secret = $service->newSecret();

        $this->assertFalse($service->verify($user, $secret, '12345'));
        $this->assertTrue($service->verify($user, $secret, $g->getCurrentOtp($secret)));
        $this->assertFalse($service->verify($user, $secret, $g->getCurrentOtp($secret)), 'replay refused');

        $other = User::factory()->create();
        $previous = $g->oathTotp($secret, $g->getTimestamp() - 1);
        $this->assertTrue($service->verify($other, $secret, $previous), 'one step back accepted');
        $tooOld = $g->oathTotp($secret, $g->getTimestamp() - 3);
        $this->assertFalse($service->verify(User::factory()->create(), $secret, $tooOld));
    }

    #[Test]
    public function the_next_step_code_is_accepted_once(): void
    {
        $user = User::factory()->create();
        $service = app(AuthenticatorService::class);
        $g = new Google2FA;
        $secret = $service->newSecret();
        $next = $g->oathTotp($secret, $g->getTimestamp() + 1);

        $this->assertTrue($service->verify($user, $secret, $next));
        $this->assertFalse($service->verify($user, $secret, $next), 'replay of the +1 step refused');
    }

    #[Test]
    public function the_qr_is_an_inline_svg(): void
    {
        $user = User::factory()->create(['username' => 'karim']);
        $svg = app(AuthenticatorService::class)->qrSvg($user, app(AuthenticatorService::class)->newSecret());

        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringNotContainsString('<?xml', $svg);
    }

    #[Test]
    public function recovery_codes_are_hashed_and_work_once(): void
    {
        $user = User::factory()->create();
        $service = app(RecoveryCodeService::class);

        $codes = $service->generate($user);
        $this->assertCount(8, $codes);
        $this->assertMatchesRegularExpression('/^[0-9A-F]{5}-[0-9A-F]{5}$/', $codes[0]);
        $this->assertNotContains($codes[0], $user->fresh()->two_factor_recovery_codes);
        $this->assertSame(8, $service->remaining($user->fresh()));

        $typed = strtolower(str_replace('-', '', $codes[0]));
        $this->assertTrue($service->consume($user->fresh(), $typed), 'case and dash do not matter');
        $this->assertFalse($service->consume($user->fresh(), $codes[0]), 'used once');
        $this->assertSame(7, $service->remaining($user->fresh()));
        $this->assertFalse($service->consume($user->fresh(), 'FFFFF-FFFFF'));
    }
}
