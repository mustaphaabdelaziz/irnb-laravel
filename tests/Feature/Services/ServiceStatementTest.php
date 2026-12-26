<?php

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\User;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServiceStatementTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Trips 1 500 (Nov), 1 500 and 1 800 (Dec); paid 1 000 in November and 2 000 in December. */
    private function seedMoney(): Service
    {
        $service = $this->service();
        $this->trip($service, '2026-11-10');
        $this->trip($service, '2026-12-02');
        $this->trip($service, '2026-12-09', '1800');
        $this->expensePayment($service, '2026-11-20', '1000');
        $this->expensePayment($service, '2026-12-15', '2000');

        return $service;
    }

    /** Runs the request with PdfService mocked; returns the html, file name and direction it was given. */
    private function capture(User $user, string $url): \ArrayObject
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html, string $filename, ?bool $rtl = null) use ($seen) {
                $seen['html'] = $html;
                $seen['file'] = $filename;
                $seen['rtl'] = $rtl;

                return response('pdf');
            });
        });
        $this->actingAs($user)->get($url)->assertOk();

        return $seen;
    }

    #[Test]
    public function the_statement_prints_the_periods_trips_payments_and_balances(): void
    {
        $service = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('services.statement', [$service, 'from' => '2026-12-01', 'to' => '2026-12-31']));

        $html = $seen['html'];
        $this->assertStringContainsString('Bus natation', $html);
        $this->assertStringContainsString('Transport Amine', $html);
        $this->assertStringContainsString('2026-12-02', $html);
        $this->assertStringContainsString('2026-12-09', $html);
        $this->assertStringContainsString('2026-12-15', $html);
        $this->assertStringNotContainsString('2026-11-10', $html);
        $this->assertStringNotContainsString('2026-11-20', $html);
        $this->assertStringContainsString('500,00', $html);    // opening: 1 500 − 1 000
        $this->assertStringContainsString('3 300,00', $html);  // trips in December
        $this->assertStringContainsString('2 000,00', $html);  // paid in December
        $this->assertStringContainsString('1 800,00', $html);  // closing: 4 800 − 3 000
        $this->assertStringContainsString('Unpaid', $html);    // the 12-09 trip
        $this->assertStringContainsString('dir="ltr"', $html);
        $this->assertFalse($seen['rtl']);
        $this->assertSame("service-statement-{$service->id}-2026-12-01-2026-12-31.pdf", $seen['file']);
    }

    #[Test]
    public function the_arabic_statement_is_right_to_left(): void
    {
        $service = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'ar']),
            route('services.statement', [$service, 'from' => '2026-12-01', 'to' => '2026-12-31']));

        $this->assertStringContainsString('<body dir="rtl">', $seen['html']);
        $this->assertTrue($seen['rtl']);
    }

    #[Test]
    public function a_reversed_range_is_put_back_in_order(): void
    {
        $service = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('services.statement', [$service, 'from' => '2026-12-31', 'to' => '2026-12-01']));

        $this->assertSame("service-statement-{$service->id}-2026-12-01-2026-12-31.pdf", $seen['file']);
    }

    #[Test]
    public function a_bad_period_is_a_validation_error_not_a_crash(): void
    {
        $service = $this->seedMoney();
        $admin = User::factory()->admin()->create();
        $url = route('services.statement', $service);

        foreach ([[], ['from' => '2026-12-01'], ['from' => '01/12/2026', 'to' => '2026-12-31'], ['from' => ['x'], 'to' => '2026-12-31'], ['from' => '2026-02-31', 'to' => '2026-12-31']] as $query) {
            $status = $this->actingAs($admin)->get($url.'?'.http_build_query($query))->getStatusCode();
            $this->assertContains($status, [302, 422], json_encode($query));
        }
    }

    #[Test]
    public function the_statement_needs_finance_view_and_services_view(): void
    {
        $service = $this->seedMoney();
        $url = route('services.statement', [$service, 'from' => '2026-12-01', 'to' => '2026-12-31']);

        $this->actingAs($this->userWith(['services' => ['view', 'add', 'edit', 'delete']]))->get($url)->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view']]))->get($url)->assertForbidden();
    }
}
