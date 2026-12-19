<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\ReceiptPrint;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pdf\PdfService;
use App\Services\Player\RegistrationService;
use App\Support\PermissionMap;
use App\Support\UiLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * P4 (spec 2026-12-18): the payments of several ticked subscriptions on one
 * 80 mm statement (كشف الدفعات). A statement, not a receipt: nothing logged,
 * no verify code, no ORIGINAL/DUPLICATA.
 */
class PaymentsStatementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['email_verified_at' => now(), 'name' => 'Cashier One']);
    }

    private function player(): Player
    {
        $player = Player::create([
            'membership_id' => '8100000001',
            'firstname' => 'Yacine', 'lastname' => 'Brahimi',
            'is_student' => true, 'outstanding_debt' => 0,
        ]);
        // Registered through the service: the first registration carries the player's ID.
        app(RegistrationService::class)->register($player, ['branch_id' => Branch::create(['name' => 'Football'])->id]);

        return $player;
    }

    private function line(Player $player, string $label, float $owed, bool $exempt = false): PlayerSubscription
    {
        return PlayerSubscription::create([
            'player_id' => $player->id, 'subscription_id' => null, 'transaction_id' => null,
            'label' => $label, 'year' => (int) now()->year, 'status_at_time' => 'student',
            'is_mandatory' => true, 'is_exempt' => $exempt, 'amount_owed' => $owed, 'amount_paid' => 0,
        ]);
    }

    private function payment(Player $player, PlayerSubscription $line, float $amount, string $date, string $method = 'cash'): Transaction
    {
        return Transaction::create([
            'amount' => $amount,
            'transaction_date' => $date,
            'transaction_type' => 'income',
            'category' => 'subscription',
            'payment_method' => $method,
            'status' => 'Paid',
            'related_entity_type' => 'Player',
            'related_entity_id' => $player->id,
            'player_subscription_id' => $line->id,
            'fiscal_year' => (int) substr($date, 0, 4),
        ]);
    }

    /** Prints the statement with mPDF swapped for a spy; returns the HTML it was given. */
    private function statementHtml(Player $player, array $ids): string
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('streamRoll')->once()->andReturnUsing(function (string $html) use ($seen) {
                $seen['html'] = $html;

                return response('%PDF-spy', 200, ['Content-Type' => 'application/pdf']);
            });
        });

        $this->actingAs($this->admin)
            ->get(route('players.payments-statement', ['player' => $player, 'subs' => $ids]))
            ->assertOk();

        return $seen['html'];
    }

    #[Test]
    public function the_statement_is_a_real_80mm_pdf_and_is_not_logged_as_a_receipt(): void
    {
        $player = $this->player();
        $line = $this->line($player, 'Annual fee', 10000);
        $this->payment($player, $line, 3000, '2026-09-01');

        $response = $this->actingAs($this->admin)
            ->get(route('players.payments-statement', ['player' => $player, 'subs' => [$line->id]]));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        // 80mm = 226.77pt wide; the height follows the content.
        $this->assertMatchesRegularExpression('#/MediaBox \[0 0 226\.77\d* [\d.]+\]#', $response->getContent());
        $this->assertSame(0, ReceiptPrint::count());
    }

    #[Test]
    public function it_lists_each_ticked_subscription_with_its_live_payments_in_date_order_and_the_totals(): void
    {
        $player = $this->player();
        $annual = $this->line($player, 'Annual fee', 10000);
        $transport = $this->line($player, 'Transport fee', 4000);
        $kit = $this->line($player, 'Kit fee', 2500);
        $grant = $this->line($player, 'Scholarship line', 3000, exempt: true);

        // Recorded out of order: the statement lists them by date.
        $this->payment($player, $annual, 2000, '2026-10-01', 'cheque');
        $this->payment($player, $annual, 3000, '2026-09-01');
        $this->payment($player, $transport, 1500, '2026-09-15');
        $this->payment($player, $kit, 2500, '2026-09-20');
        // Cancelled: never a payment.
        $this->payment($player, $transport, 999, '2026-09-16')->update(['archived' => true]);

        $html = $this->statementHtml($player, [$annual->id, $transport->id, $grant->id]);

        $this->assertStringContainsString(__('Payments statement'), $html);
        $this->assertStringContainsString(__('This statement is not a receipt.'), $html);
        $this->assertStringContainsString($player->fullname, $html);
        $this->assertStringContainsString('8100000001', $html);
        $this->assertStringContainsString('Football', $html);

        // Annual: due 10,000; 3,000 then 2,000 (by date); 5,000 left.
        $this->assertStringContainsString('Annual fee', $html);
        $this->assertStringContainsString('10,000.00', $html);
        $this->assertStringContainsString('3,000.00', $html);
        $this->assertLessThan(strpos($html, '2026-10-01'), strpos($html, '2026-09-01'));
        $this->assertStringContainsString(UiLang::get('cheque', 'cheque'), $html);

        // Transport: 1,500 paid, 2,500 left; the cancelled 999 is not listed.
        $this->assertStringContainsString('Transport fee', $html);
        $this->assertStringContainsString('1,500.00', $html);
        $this->assertStringContainsString('2,500.00', $html);
        $this->assertStringNotContainsString('999.00', $html);

        // Exempt line: shown as exempt, adds nothing to what is left.
        $this->assertStringContainsString('Scholarship line', $html);
        $this->assertStringContainsString(__('Exempt'), $html);

        // Not ticked: not printed.
        $this->assertStringNotContainsString('Kit fee', $html);

        // Totals: paid 3,000 + 2,000 + 1,500 = 6,500; left 5,000 + 2,500 = 7,500.
        $this->assertStringContainsString('6,500.00', $html);
        $this->assertStringContainsString('7,500.00', $html);
        $this->assertStringContainsString('Cashier One', $html);

        // Not a receipt.
        $this->assertStringNotContainsString('<barcode', $html);
        $this->assertStringNotContainsString(__('ORIGINAL'), $html);
        $this->assertSame(0, ReceiptPrint::count());
    }

    #[Test]
    public function another_players_subscription_or_an_empty_pick_is_not_found(): void
    {
        $player = $this->player();
        $own = $this->line($player, 'Annual fee', 10000);
        $other = Player::create([
            'membership_id' => '8100000002', 'firstname' => 'Other', 'lastname' => 'Player',
            'is_student' => true, 'outstanding_debt' => 0,
        ]);
        $foreign = $this->line($other, 'Their fee', 5000);

        $get = fn (array $query) => $this->actingAs($this->admin)
            ->get(route('players.payments-statement', ['player' => $player, ...$query]));

        $get(['subs' => [$foreign->id]])->assertNotFound();
        $get(['subs' => [$own->id, $foreign->id]])->assertNotFound();
        $get([])->assertNotFound();
        $get(['subs' => ['abc']])->assertNotFound();
        $this->assertSame(0, ReceiptPrint::count());
    }

    #[Test]
    public function the_statement_needs_the_transactions_view_right(): void
    {
        // Bound before any request: the router caches the controller it builds.
        $this->mock(PdfService::class, fn (MockInterface $mock) => $mock->shouldReceive('streamRoll')->once()
            ->andReturn(response('%PDF-spy', 200, ['Content-Type' => 'application/pdf'])));

        $player = $this->player();
        $line = $this->line($player, 'Annual fee', 10000);
        $actor = fn (array $permissions) => User::factory()->create([
            'privileges' => ['user'],
            'is_active' => true,
            'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => $permissions])->id,
        ]);
        $url = route('players.payments-statement', ['player' => $player, 'subs' => [$line->id]]);

        // Players and Finance → view, no Transactions: no statement, as for a single ticket.
        $this->actingAs($actor(['players' => Role::ACTIONS, 'finance' => ['view']]))->get($url)->assertForbidden();
        $this->actingAs($actor(['transactions' => ['view']]))->get($url)->assertOk();

        $this->assertSame(['transactions', 'view'], PermissionMap::resolve('players.payments-statement'));
    }

    #[Test]
    public function a_percentage_discount_shows_the_net_owed_and_the_remaining_after_it(): void
    {
        $player = $this->player();
        $line = $this->line($player, 'Discounted fee', 10000);
        $line->update(['discount_type' => 'percent', 'discount_value' => 20]);
        $this->payment($player, $line, 3000, '2026-09-01');

        $html = $this->statementHtml($player, [$line->id]);

        // Due 8,000 after 20 % off (not 10,000); 3,000 paid; 5,000 left.
        $this->assertStringContainsString('8,000.00', $html);
        $this->assertStringNotContainsString('10,000.00', $html);
        $this->assertStringContainsString('5,000.00', $html);
    }

    #[Test]
    public function the_linked_subscription_name_wins_over_the_line_label(): void
    {
        $player = $this->player();
        $subscription = Subscription::create([
            'name' => 'Catalog name', 'year' => 2026, 'amount_student' => 5000, 'amount_worker' => 5000,
            'is_mandatory' => true, 'is_active' => true,
        ]);
        $line = $this->line($player, 'Old line label', 5000);
        $line->update(['subscription_id' => $subscription->id]);

        $html = $this->statementHtml($player, [$line->id]);

        $this->assertStringContainsString('Catalog name', $html);
        $this->assertStringNotContainsString('Old line label', $html);
        $this->assertStringContainsString(Subscription::seasonLabel(2026), $html);
    }

    #[Test]
    public function a_previous_debt_shows_its_plain_year_as_the_season(): void
    {
        $player = $this->player();
        $debt = $this->line($player, 'Previous debt', 1000);
        $debt->update(['year' => 2019]);

        $html = $this->statementHtml($player, [$debt->id]);
        $this->assertStringContainsString(__('Season'), $html);
        $this->assertStringContainsString('2019', $html);
    }

    #[Test]
    public function an_exceptional_subscription_shows_no_season_row(): void
    {
        $player = $this->player();
        $exceptional = Subscription::create([
            'name' => 'Club t-shirt', 'kind' => Subscription::KIND_EXCEPTIONAL, 'year' => null,
            'amount_student' => 800, 'amount_worker' => 800, 'is_mandatory' => false, 'is_active' => true,
        ]);
        $shirt = $this->line($player, 'Shirt', 800);
        $shirt->update(['subscription_id' => $exceptional->id, 'year' => 2026]);

        $html = $this->statementHtml($player, [$shirt->id]);
        $this->assertStringContainsString('Club t-shirt', $html);
        $this->assertStringNotContainsString(__('Season'), $html);
    }
}
