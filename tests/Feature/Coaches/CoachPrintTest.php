<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\CoachAdjustment;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPrintTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: \App\Models\Coach, 1: \App\Models\CoachPayment} */
    private function seedMoney(): array
    {
        $coach = $this->paidCoach('1000', ['name' => 'Karim Coach']);
        $u15 = $this->category();
        $this->line($this->training($u15, '2026-10-20', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->adjustment($coach, '2026-11-20', '-100', 'Late twice');
        $payment = $this->expensePayment($coach, '2026-11-15', '1500', '10');

        return [$coach, $payment];
    }

    /** Runs the request with PdfService mocked; returns the html and file name it was given. */
    private function capture(User $user, string $url): \ArrayObject
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html, string $filename) use ($seen) {
                $seen['html'] = $html;
                $seen['file'] = $filename;

                return response('pdf');
            });
        });
        $this->actingAs($user)->get($url)->assertOk();

        return $seen;
    }

    #[Test]
    public function the_statement_prints_opening_items_and_closing(): void
    {
        [$coach] = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('coaches.statement', [$coach, 'from' => '2026-11-01', 'to' => '2026-11-30']));

        $html = $seen['html'];
        $this->assertStringContainsString('Karim Coach', $html);
        $this->assertStringContainsString('Late twice', $html);
        $this->assertStringContainsString('1 000,00', $html); // opening
        $this->assertStringContainsString('400,00', $html);   // closing
        $this->assertStringContainsString('2026-11-10', $html);
        $this->assertStringNotContainsString('2026-10-20', $html);
        $this->assertSame("coach-statement-{$coach->id}-2026-11-01-2026-11-30.pdf", $seen['file']);
    }

    #[Test]
    public function the_slip_prints_gross_withheld_net_and_words(): void
    {
        [$coach, $payment] = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('coaches.payments.slip', [$coach, $payment]));

        $html = $seen['html'];
        foreach (['1 500,00', '150,00', '1 350,00', 'Karim Coach'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame("coach-payment-{$payment->id}.pdf", $seen['file']);
    }

    #[Test]
    public function a_slip_of_another_coach_is_not_found(): void
    {
        [, $payment] = $this->seedMoney();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('coaches.payments.slip', [$this->paidCoach(), $payment]))->assertNotFound();
    }

    #[Test]
    public function prints_need_finance_view_and_coaches_view(): void
    {
        [$coach, $payment] = $this->seedMoney();

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.statement', [$coach, 'from' => '2026-11-01', 'to' => '2026-11-30']))->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view']]))->get(route('coaches.payments.slip', [$coach, $payment]))->assertForbidden();
    }

    private function statementHtml(\App\Models\Coach $coach, string $from = '2026-11-01', string $to = '2026-11-30'): string
    {
        return $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('coaches.statement', [$coach, 'from' => $from, 'to' => $to]))['html'];
    }

    #[Test]
    public function a_bonus_row_never_borrows_a_session_time_from_the_same_numbered_line(): void
    {
        $coach = $this->paidCoach('1000', ['name' => 'Karim Coach']);
        $line = $this->line($this->training($this->category(), '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        // The same id as the session line, set explicitly so it holds on every database.
        $bonus = CoachAdjustment::forceCreate(['id' => $line->id, 'coach_id' => $coach->id, 'date' => '2026-11-22', 'amount' => '300', 'reason' => 'Season bonus']);
        $this->assertSame($line->id, $bonus->id);

        $html = $this->statementHtml($coach);

        $this->assertStringContainsString('Season bonus', $html);
        $this->assertSame(1, substr_count($html, '18:00–19:30'));
        $this->assertStringContainsString('<bdo dir="ltr">2026-11-22</bdo>', $html);
    }

    #[Test]
    public function void_and_pending_payments_show_their_state_and_a_negative_closing_is_an_advance(): void
    {
        $coach = $this->paidCoach('1000', ['name' => 'Karim Coach']);
        $void = $this->expensePayment($coach, '2026-11-05', '700');
        $void->transaction->update(['archived' => true]);
        $this->orderPayment($coach, '2026-11-06', '800', PaymentOrder::DRAFT);
        $this->expensePayment($coach, '2026-11-07', '500');

        $html = $this->statementHtml($coach);

        $this->assertStringContainsString('Cancelled', $html);
        $this->assertStringContainsString('Awaiting the payment order', $html);
        $this->assertStringContainsString('class="void"', $html);
        $this->assertStringContainsString('Advance', $html);
        $this->assertStringNotContainsString('Closing balance', $html);
    }

    #[Test]
    public function the_slip_shows_the_balance_after_the_payment_only_once_it_counts(): void
    {
        $coach = $this->paidCoach('1000', ['name' => 'Karim Coach']);
        $this->line($this->training($this->category(), '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $counted = $this->expensePayment($coach, '2026-11-15', '400');
        $pending = $this->orderPayment($coach, '2026-11-16', '300', PaymentOrder::DRAFT);
        $void = $this->expensePayment($coach, '2026-11-17', '200');
        $void->transaction->update(['archived' => true]);
        $user = User::factory()->admin()->create(['preferred_lng' => 'en']);
        // One mock for the three requests: the route keeps its first controller instance.
        $html = new \ArrayObject;
        $this->mock(PdfService::class, fn (MockInterface $mock) => $mock->shouldReceive('stream')->times(3)
            ->andReturnUsing(function (string $page) use ($html) {
                $html[] = $page;

                return response('pdf');
            }));
        foreach ([$counted, $pending, $void] as $payment) {
            $this->actingAs($user)->get(route('coaches.payments.slip', [$coach, $payment]))->assertOk();
        }

        $this->assertStringContainsString('Balance after this payment', $html[0]);
        $this->assertStringContainsString('600,00', $html[0]);
        $this->assertStringNotContainsString('Balance after this payment', $html[1]);
        $this->assertStringNotContainsString('Balance after this payment', $html[2]);
    }

    #[Test]
    public function the_statement_heads_the_sessions_column_details(): void
    {
        [$coach] = $this->seedMoney();

        $html = $this->statementHtml($coach);

        $this->assertMatchesRegularExpression('/<th>Details<\/th>.*<th>Reason<\/th>/s', $html);
        $this->assertSame(1, substr_count($html, '<th>Reason</th>')); // the deductions table only
    }

    #[Test]
    public function an_unpaid_coach_has_no_statement(): void
    {
        $volunteer = $this->coach(['is_paid' => false]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('coaches.statement', [$volunteer, 'from' => '2026-11-01', 'to' => '2026-11-30']))->assertNotFound();
    }

    #[DataProvider('locales')]
    #[Test]
    public function both_pdfs_render_in_every_language(string $locale): void
    {
        [$coach, $payment] = $this->seedMoney();
        $user = User::factory()->admin()->create(['preferred_lng' => $locale]);

        $this->actingAs($user)->get(route('coaches.statement', [$coach, 'from' => '2026-10-01', 'to' => '2026-12-31']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($user)->get(route('coaches.payments.slip', [$coach, $payment]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public static function locales(): array
    {
        return [['ar'], ['fr'], ['en']];
    }
}
