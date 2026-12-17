<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Support\UiLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionStateFilterTest extends TestCase
{
    use RefreshDatabase;

    private function tx(float $amount, bool $cancelled = false): Transaction
    {
        $tx = Transaction::create([
            'title' => 'T'.$amount, 'amount' => $amount, 'transaction_date' => now()->toDateString(),
            'transaction_type' => 'income', 'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ]);
        if ($cancelled) {
            $tx->update(['archived' => true, 'cancelled_at' => now(), 'cancel_reason' => 'Dup']);
        }

        return $tx;
    }

    #[Test]
    public function the_list_shows_active_rows_by_default_and_cancelled_on_demand(): void
    {
        $live = $this->tx(100);
        $gone = $this->tx(40, cancelled: true);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('transactions.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transactions.data.0.id', $live->id)
                ->count('transactions.data', 1));

        $this->actingAs($admin)->get(route('transactions.index', ['state' => 'cancelled']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.state', 'cancelled')
                ->where('transactions.data.0.id', $gone->id)
                ->where('transactions.data.0.cancel_reason', 'Dup')
                ->count('transactions.data', 1));
    }

    #[Test]
    public function the_show_page_gives_the_reason(): void
    {
        $gone = $this->tx(40, cancelled: true);

        $this->actingAs(User::factory()->admin()->create())->get(route('transactions.show', $gone))
            ->assertInertia(fn (Assert $page) => $page->where('cancellation.reason', 'Dup'));
    }

    #[Test]
    public function the_edit_reason_is_a_translated_word_in_every_locale(): void
    {
        foreach (['ar', 'fr', 'en'] as $locale) {
            $this->assertNotSame('tx.cancel_reason_edit', UiLang::get('tx.cancel_reason_edit', null, $locale));
        }
        $this->assertSame('تعديل', UiLang::get('tx.cancel_reason_edit', null, 'ar'));
    }
}
