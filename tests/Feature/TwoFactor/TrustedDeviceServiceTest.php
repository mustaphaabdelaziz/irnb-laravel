<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use App\Services\TwoFactor\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrustedDeviceServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_placeholder_email_is_not_a_real_email(): void
    {
        $this->assertTrue(User::factory()->make(['email' => 'karim@example.com'])->hasRealEmail());
        $this->assertFalse(User::factory()->make(['email' => 'karim@local.invalid'])->hasRealEmail());
        $this->assertFalse(User::factory()->make(['email' => 'KARIM@LOCAL.INVALID'])->hasRealEmail());
        $this->assertFalse(User::factory()->make(['email' => null])->hasRealEmail());
        $this->assertFalse(User::factory()->make(['email' => '  '])->hasRealEmail());
    }

    #[Test]
    public function the_channel_follows_method_email_and_confirmed_app(): void
    {
        $withEmail = User::factory()->create();
        $this->assertSame('email', $withEmail->twoFactorChannel());

        $noEmail = User::factory()->create(['email' => 'x@local.invalid']);
        $this->assertSame('enroll', $noEmail->twoFactorChannel());

        $noEmail->forceFill(['two_factor_secret' => 'SECRET', 'two_factor_confirmed_at' => now()])->save();
        $this->assertSame('app', $noEmail->fresh()->twoFactorChannel());

        $withEmail->forceFill(['two_factor_secret' => 'SECRET', 'two_factor_confirmed_at' => now(), 'two_factor_method' => 'app'])->save();
        $this->assertSame('app', $withEmail->fresh()->twoFactorChannel());

        $withEmail->forceFill(['two_factor_method' => 'email'])->save();
        $this->assertSame('email', $withEmail->fresh()->twoFactorChannel());
    }

    #[Test]
    public function secrets_are_encrypted_and_hidden(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_secret' => 'SECRET', 'two_factor_recovery_codes' => ['a', 'b']])->save();

        $raw = \DB::table('users')->where('id', $user->id)->value('two_factor_secret');
        $this->assertNotSame('SECRET', $raw);
        $this->assertSame('SECRET', $user->fresh()->two_factor_secret);
        $this->assertSame(['a', 'b'], $user->fresh()->two_factor_recovery_codes);
        $this->assertArrayNotHasKey('two_factor_secret', $user->fresh()->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $user->fresh()->toArray());
    }

    private function requestWithCookie(?string $token): Request
    {
        $request = Request::create('/login', 'POST', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36', 'REMOTE_ADDR' => '10.0.0.7']);
        if ($token !== null) {
            $request->cookies->set(app(TrustedDeviceService::class)->cookieName(), $token);
        }

        return $request;
    }

    #[Test]
    public function trust_stores_only_a_hash_and_queues_a_30_day_cookie(): void
    {
        $user = User::factory()->create();
        $service = app(TrustedDeviceService::class);

        $device = $service->trust($user, $this->requestWithCookie(null));

        $cookie = collect(\Cookie::getQueuedCookies())->first(fn ($c) => $c->getName() === $service->cookieName());
        $this->assertNotNull($cookie);
        $this->assertSame(40, strlen($cookie->getValue()));
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame(hash('sha256', $cookie->getValue()), $device->token_hash);
        $this->assertSame('Chrome · Windows', $device->label);
        $this->assertSame('10.0.0.7', $device->ip);
        $this->assertTrue($device->expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()));
    }

    #[Test]
    public function current_matches_only_a_live_row_of_the_same_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $service = app(TrustedDeviceService::class);
        $device = $user->trustedDevices()->create([
            'token_hash' => hash('sha256', 'tok'), 'label' => 'x', 'expires_at' => now()->addDay(),
        ]);

        $this->assertTrue($service->current($user, $this->requestWithCookie('tok'))->is($device));
        $this->assertNull($service->current($other, $this->requestWithCookie('tok')));
        $this->assertNull($service->current($user, $this->requestWithCookie('nope')));
        $this->assertNull($service->current($user, $this->requestWithCookie(null)));

        $device->update(['expires_at' => now()->subSecond()]);
        $this->assertNull($service->current($user, $this->requestWithCookie('tok')));
    }

    #[Test]
    public function revoke_others_keeps_one_or_none_and_prune_drops_expired(): void
    {
        $user = User::factory()->create();
        $service = app(TrustedDeviceService::class);
        $make = fn (string $t, $exp) => $user->trustedDevices()->create(['token_hash' => hash('sha256', $t), 'label' => $t, 'expires_at' => $exp]);
        $keep = $make('a', now()->addDay());
        $make('b', now()->addDay());
        $make('c', now()->subDay());

        $service->pruneExpired($user);
        $this->assertSame(['a', 'b'], $user->trustedDevices()->orderBy('label')->pluck('label')->all());

        $service->revokeOthers($user, $keep);
        $this->assertSame(['a'], $user->trustedDevices()->pluck('label')->all());

        $service->revokeOthers($user, null);
        $this->assertSame(0, $user->trustedDevices()->count());
    }

    #[Test]
    public function touching_a_device_keeps_its_expiry(): void
    {
        $user = User::factory()->create();
        $expires = now()->addDays(20)->startOfSecond();
        $device = $user->trustedDevices()->create(['token_hash' => hash('sha256', 'z'), 'label' => 'x', 'expires_at' => $expires]);

        $this->travel(1)->hours();
        app(TrustedDeviceService::class)->touch($device->fresh());

        $this->assertSame($expires->timestamp, $device->fresh()->expires_at->timestamp);
    }
}
