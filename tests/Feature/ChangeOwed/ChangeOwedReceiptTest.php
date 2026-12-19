<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\Transaction;
use App\Models\User;
use App\Services\Pdf\PdfService;
use ArrayObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeOwedReceiptTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    private function capture(string $method): ArrayObject
    {
        $seen = new ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen, $method) {
            $mock->shouldReceive($method)->andReturnUsing(function (string $html) use ($seen) {
                $seen[] = $html;

                return response('%PDF-spy', 200, ['Content-Type' => 'application/pdf']);
            });
        });

        return $seen;
    }

    /** @return array{0: User, 1: Transaction} */
    private function paid(float $amount): array
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => $amount, 'finance_account_id' => $this->changeCaisse()->id])
            ->assertSessionHasNoErrors();

        return [$admin, Transaction::where('category', 'subscription')->sole()];
    }

    #[Test]
    public function the_ticket_shows_the_change_owed(): void
    {
        [$admin, $payment] = $this->paid(2500);
        $seen = $this->capture('streamRoll');

        $this->actingAs($admin)->get(route('transactions.ticket', $payment))->assertOk();

        $this->assertStringContainsString('Change owed to you', $seen[0]);
        $this->assertStringContainsString('500.00', $seen[0]);
        $this->assertStringContainsString('2,500.00', $seen[0]);
    }

    #[Test]
    public function the_a4_receipt_shows_the_change_owed(): void
    {
        [$admin, $payment] = $this->paid(2500);
        $seen = $this->capture('stream');

        $this->actingAs($admin)->get(route('transactions.receipt', $payment))->assertOk();

        $this->assertStringContainsString('Change owed to you', $seen[0]);
        $this->assertStringContainsString('500.00', $seen[0]);
    }

    #[Test]
    public function a_payment_without_surplus_shows_no_change_line(): void
    {
        [$admin, $payment] = $this->paid(2000);
        $seen = $this->capture('streamRoll');

        $this->actingAs($admin)->get(route('transactions.ticket', $payment))->assertOk();

        $this->assertStringNotContainsString('Change owed to you', $seen[0]);
    }
}
