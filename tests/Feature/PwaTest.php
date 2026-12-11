<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebsiteConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PwaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function giveClubLogo(): void
    {
        Storage::disk('public')->putFileAs('logos', UploadedFile::fake()->image('club.png', 300, 200), 'club.png');
        WebsiteConfig::singleton()->update(['branding' => ['logo' => '/media/logos/club.png']]);
    }

    private function pngSize(string $bytes): array
    {
        $info = getimagesizefromstring($bytes);

        return [$info[0], $info[1], $info['mime']];
    }

    #[Test]
    public function icons_are_square_pngs_made_from_the_club_logo(): void
    {
        $this->giveClubLogo();

        foreach (['192' => 192, '512' => 512, '512-maskable' => 512] as $variant => $size) {
            $response = $this->get("/pwa/icon-{$variant}.png")->assertOk();
            $this->assertSame([$size, $size, 'image/png'], $this->pngSize(file_get_contents($response->baseResponse->getFile()->getPathname())));
        }
    }

    #[Test]
    public function without_a_logo_the_product_mark_is_used(): void
    {
        $response = $this->get('/pwa/icon-192.png')->assertOk();
        $this->assertSame([192, 192, 'image/png'], $this->pngSize(file_get_contents($response->baseResponse->getFile()->getPathname())));
    }

    #[Test]
    public function an_icon_is_generated_once_per_logo_and_size(): void
    {
        $this->giveClubLogo();
        $this->get('/pwa/icon-192.png')->assertOk();
        $this->get('/pwa/icon-192.png')->assertOk();

        $this->assertCount(1, Storage::disk('public')->files('pwa'));
    }

    #[Test]
    public function other_sizes_are_not_served(): void
    {
        $this->get('/pwa/icon-64.png')->assertNotFound();
    }

    #[Test]
    public function the_desktop_app_serves_no_icons(): void
    {
        config(['nativephp-internal.running' => true]);
        $this->get('/pwa/icon-192.png')->assertNotFound();
    }

    #[Test]
    public function the_manifest_names_the_club_and_opens_standalone(): void
    {
        WebsiteConfig::singleton()->update(['club_short_name' => 'IRNB', 'club_name' => ['ar' => 'اتحاد رياضي', 'fr' => 'Union sportive']]);

        $response = $this->get('/manifest.webmanifest')->assertOk();

        $this->assertStringContainsString('application/manifest+json', $response->headers->get('Content-Type'));
        $response->assertJson([
            'short_name' => 'IRNB',
            'display' => 'standalone',
            'start_url' => '/dashboard',
            'scope' => '/',
        ]);
        $this->assertContains($response->json('name'), ['اتحاد رياضي', 'Union sportive']);
        $this->assertSame(['192x192', '512x512', '512x512'], array_column($response->json('icons'), 'sizes'));
        $this->assertSame('maskable', $response->json('icons.2.purpose'));
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $response->json('theme_color'));
    }

    #[Test]
    public function pages_link_the_manifest_on_the_web_only(): void
    {
        $this->get('/login')->assertOk()->assertSee('rel="manifest"', false);

        config(['nativephp-internal.running' => true]);
        $this->get('/login')->assertOk()->assertDontSee('rel="manifest"', false);
        $this->get('/manifest.webmanifest')->assertNotFound();
    }

    #[Test]
    public function the_install_page_opens_without_signing_in_and_carries_a_qr_code(): void
    {
        $this->get('/install')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/Install')
                ->where('installUrl', route('install'))
                ->where('qrSvg', fn ($svg) => str_starts_with($svg, '<svg') && str_contains($svg, '<rect')));
    }

    #[Test]
    public function the_desktop_app_has_no_install_page(): void
    {
        config(['nativephp-internal.running' => true]);
        $this->get('/install')->assertNotFound();
    }

    #[Test]
    public function settings_carry_the_install_link_and_qr_on_the_web_only(): void
    {
        $admin = User::factory()->admin()->create(['email_verified_at' => now()]);

        $this->actingAs($admin)->get(route('settings.show'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('installUrl', fn ($url) => str_ends_with($url, '/install'))
                ->where('installQrSvg', fn ($svg) => str_starts_with($svg, '<svg')));

        config(['nativephp-internal.running' => true]);
        $this->actingAs($admin)->get(route('settings.show'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('installUrl', null)
                ->where('installQrSvg', null));
    }
}
