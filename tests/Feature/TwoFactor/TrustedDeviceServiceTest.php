<?php

namespace Tests\Feature\TwoFactor;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
