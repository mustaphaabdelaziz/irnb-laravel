# P5 — Change Owed to the Player Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** When a player pays more than is due, the extra is kept by default as change the club owes the player (or, if chosen, as a donation), and the change can later be given back in cash or used to pay the player's subscriptions and debts.

**Architecture:** The surplus becomes a `change_owed` income line in the same caisse and `payment_group` as the payment, plus a `player_change_owed` row. A new `PlayerChangeLedger` service settles these rows in two ways. "Give back" books a `change_returned` expense. "Use for payment" books subscription payments with method `change_owed` plus a `change_applied` expense, both in one new group. Each settlement is a `player_change_settlements` row. `TransactionCanceller` asks the ledger whether a cancel is allowed and what it undoes. The three change slugs count in caisse balances, the transactions list and the cash book. They are left out of every income/expense KPI through `Transaction::excludingChange()` / `countsInResults()`.

**Tech Stack:** Laravel 13, PHP 8.3, Inertia + Vue 3 (`<script setup>`), Tailwind, vue-i18n flat keys, mPDF (Blade receipts), PHPUnit 11, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-18-player-batch-dec-design.md`, sections "P5 — Change owed to the player", "Owner decisions", "Cross-cutting".

## Global Constraints

- Branch `feat/player-batch-p5` in worktree `D:\irnb-p1`, based on `main` after P2, P3 and P4 are merged. Git Bash: start each command with `cd /d/irnb-p1 && …`.
- Stage explicit files only (`git add path/one path/two`), never `git add -A` or `git add .`. The main checkout holds unrelated uncommitted work.
- Never run two PHPUnit processes at once. During a task use `php artisan test --filter=…`. Run the full suite once, in Task 10: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`.
- If a step changed Vue/JS assets, run `npm run build` before feature tests that render Inertia pages. Show-page tests also call `$this->withoutVite()`.
- Migrations must be desktop-safe: idempotent (`hasTable` / `hasColumn` / code checks), SQLite and MySQL compatible, and no seeders. The finance categories are DB rows, so a migration inserts them.
- i18n: flat dotted keys, insert-only, the same keys in ar/en/fr. Add them with `node scripts/i18n-add.mjs p5-keys.json`. `p5-keys.json` is a temp file in the worktree root: never stage it, and delete it right after. Check with `npm run i18n:check`. Use `t()`, never `te()`. No key may sit under an existing message key; the new `change.*` keys are safe because `change` is not a message.
- Never use Inertia `useForm` reserved field names (`progress`, `errors`, `processing`, …).
- No CDN or remote resource. Dark mode on every new element. Works at 320 px. Dialogs use `@/Components/Modal.vue`.
- Run `vendor/bin/pint` on changed PHP files before each commit.
- Money rules (owner decisions):
  - full cash enters the caisse;
  - surplus default is change owed;
  - the donation category is unchanged;
  - change slugs are excluded from revenue/expense KPIs but count in caisse balances;
  - new routes need Finance → add.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## File map

| File | Responsibility |
|---|---|
| `database/migrations/2026_12_18_500001_create_player_change_owed_tables.php` | the two tables, `players.change_owed` |
| `database/migrations/2026_12_18_500002_ensure_change_finance_categories.php` | CHO / CHR / CHA system categories |
| `app/Models/PlayerChangeOwed.php`, `app/Models/PlayerChangeSettlement.php` | rows, remaining, settled refresh |
| `app/Models/Transaction.php` | change constants, `excludingChange`, `countsInResults`, `isChangeLocked`, receipt lines by type, copy lock |
| `app/Services/Finance/PlayerPaymentRecorder.php` | surplus → change or donation |
| `app/Services/Finance/PlayerChangeLedger.php` (new) | give back, apply, cancel refusal/release, summary |
| `app/Services/Finance/TransactionCanceller.php` | change-aware cancel / bulk cancel / replace guards |
| `app/Http/Controllers/PlayerChangeController.php` (new) | `giveBack`, `apply` |
| `app/Reports/Finance/ChangeOwedReport.php` (new) | Reports center line |
| `resources/js/Pages/Players/Partials/ChangeOwedCard.vue` (new), `resources/js/lib/changeOwed.js` (new) | player page card, pure helpers |
| KPI queries (Task 7) | `FinanceService`, `FinanceController`, `ReportController`, `FinanceSection`, `FinanceStats`, `HeroStats`, `OverviewStats`, `ModuleStats`, `FinanceSummary` |

---

### Task 1: Data foundation (tables, categories, models, cache, merge)

**Files:**
- Create: `database/migrations/2026_12_18_500001_create_player_change_owed_tables.php`
- Create: `database/migrations/2026_12_18_500002_ensure_change_finance_categories.php`
- Create: `app/Models/PlayerChangeOwed.php`
- Create: `app/Models/PlayerChangeSettlement.php`
- Modify: `app/Models/Transaction.php`
- Modify: `app/Models/Player.php`
- Modify: `app/Support/LegacyFinanceCategory.php`
- Modify: `app/Support/TransactionTitle.php`
- Modify: `app/Services/Finance/RecalculatePlayerDebtService.php`
- Modify: `app/Services/Player/Merge/PlayerMerger.php`
- Modify: `app/Services/Player/Merge/MergePreview.php`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via script)
- Create: `tests/Feature/ChangeOwed/ChangeOwedDataTest.php`
- Create: `tests/Support/BuildsChangeOwed.php`
- Modify: `tests/Feature/PlayerMergerTest.php`

**Interfaces:**
- Consumes: nothing new.
- Produces:
  - `Transaction::CHANGE_OWED = 'change_owed'`, `CHANGE_RETURNED = 'change_returned'`, `CHANGE_APPLIED = 'change_applied'`, `CHANGE_CATEGORIES` (list of those three), `CHANGE_METHOD = 'change_owed'`.
  - `Transaction::excludingChange(EloquentBuilder|QueryBuilder $query, string $column = 'transactions.category'): EloquentBuilder|QueryBuilder`.
  - Eloquent scope `countsInResults()`, used as `Transaction::countsInResults()` or `->countsInResults()`.
  - `Transaction::isChangeLocked(): bool`.
  - `PlayerChangeOwed`: consts `OPEN`, `SETTLED`, `CANCELLED`; `remaining(): float`; `refreshSettled(): void`; `static openTotalFor(int $playerId): float`; relations `player()`, `sourceTransaction()`, `settlements()`.
  - `PlayerChangeSettlement`: consts `CASH_BACK = 'cash_back'`, `APPLIED = 'applied'`; relations `changeOwed()`, `transaction()`, `appliedTransaction()`, `user()`.
  - `players.change_owed` decimal, kept by `RecalculatePlayerDebtService::forPlayer()`.
  - UI keys `change_owed`, `change_returned`, `change_applied`.
  - Test trait `Tests\Support\BuildsChangeOwed` with `changeAdmin()`, `changePlayer()`, `changeDebt()`, `changeCaisse()`, `payWithSurplus()`.

- [ ] **Step 1: Create the branch**

```bash
cd /d/irnb-p1 && git status --short && git switch main && git pull --ff-only && git switch -c feat/player-batch-p5
```
Expected: `Switched to a new branch 'feat/player-batch-p5'`. If `git status` lists modified tracked files, stop and ask the coordinator.

- [ ] **Step 2: Write the shared test trait**

Create `tests/Support/BuildsChangeOwed.php`:

```php
<?php

namespace Tests\Support;

use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/** A player with manual debts, a caisse, and the player-page payment post (P5 change owed). */
trait BuildsChangeOwed
{
    private int $changeSeq = 0;

    protected function changeAdmin(): User
    {
        return User::factory()->admin()->create(['email_verified_at' => now(), 'preferred_lng' => 'en']);
    }

    protected function changePlayer(): Player
    {
        $this->changeSeq++;

        return Player::create([
            'membership_id' => '87'.str_pad((string) $this->changeSeq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'Change',
            'lastname' => 'Player'.$this->changeSeq,
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
    }

    protected function changeDebt(Player $player, string $label, float $owed, ?int $year = null): PlayerSubscription
    {
        return PlayerSubscription::create([
            'player_id' => $player->id, 'subscription_id' => null, 'transaction_id' => null,
            'label' => $label, 'year' => $year ?? (int) now()->year, 'status_at_time' => 'student',
            'is_mandatory' => true, 'amount_owed' => $owed, 'amount_paid' => 0,
        ]);
    }

    protected function changeCaisse(string $name = 'Change caisse'): FinanceAccount
    {
        return FinanceAccount::create([
            'name' => $name, 'type' => 'cash', 'is_active' => true, 'currency' => 'DZD', 'opening_balance' => 0,
        ]);
    }

    /** The payment form's post; $data wins over the defaults (category subscription, cash). */
    protected function payWithSurplus(User $user, Player $player, array $data): TestResponse
    {
        return $this->actingAs($user)->post(route('players.transactions.store', $player), $data + [
            'category' => 'subscription',
            'payment_method' => 'cash',
        ]);
    }
}
```

- [ ] **Step 3: Write the failing data test**

Create `tests/Feature/ChangeOwed/ChangeOwedDataTest.php`:

```php
<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceCategory;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\Transaction;
use App\Services\Finance\RecalculatePlayerDebtService;
use App\Support\LegacyFinanceCategory;
use App\Support\TransactionTitle;
use App\Support\UiLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChangeOwedDataTest extends TestCase
{
    use RefreshDatabase;

    private function player(): Player
    {
        return Player::create(['membership_id' => '8600000001', 'firstname' => 'Data', 'lastname' => 'Change']);
    }

    private function changeLine(Player $player, float $amount): Transaction
    {
        return Transaction::create([
            'amount' => $amount, 'transaction_date' => now(), 'transaction_type' => 'income',
            'category' => Transaction::CHANGE_OWED, 'payment_method' => 'cash', 'status' => 'Paid',
            'related_entity_type' => 'Player', 'related_entity_id' => $player->id,
        ]);
    }

    private function row(Player $player, Transaction $line, float $amount): PlayerChangeOwed
    {
        return PlayerChangeOwed::create([
            'player_id' => $player->id, 'amount' => $amount, 'settled_amount' => 0,
            'source_transaction_id' => $line->id, 'status' => PlayerChangeOwed::OPEN,
        ]);
    }

    #[Test]
    public function the_tables_and_the_cached_column_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('player_change_owed', [
            'player_id', 'amount', 'settled_amount', 'source_transaction_id', 'payment_group', 'status',
        ]));
        $this->assertTrue(Schema::hasColumns('player_change_settlements', [
            'player_change_owed_id', 'kind', 'amount', 'transaction_id', 'applied_transaction_id', 'user_id',
        ]));
        $this->assertTrue(Schema::hasColumn('players', 'change_owed'));
    }

    #[Test]
    public function the_three_change_categories_are_inactive_system_categories(): void
    {
        foreach ([['income', 'change_owed', 'CHO'], ['expense', 'change_returned', 'CHR'], ['expense', 'change_applied', 'CHA']] as [$type, $slug, $code]) {
            $category = LegacyFinanceCategory::resolve($type, $slug);
            $this->assertSame($code, $category->code, $slug);
            $this->assertFalse((bool) $category->is_active, $slug);
            $this->assertTrue((bool) $category->is_system, $slug);
        }
    }

    #[Test]
    public function the_category_migration_is_idempotent_and_restores_a_lost_category(): void
    {
        $migration = require database_path('migrations/2026_12_18_500002_ensure_change_finance_categories.php');

        $migration->up();
        $this->assertSame(1, FinanceCategory::where('code', 'CHO')->count());

        DB::table('finance_categories')->where('code', 'CHR')->delete();
        $migration->up();
        $this->assertSame(1, DB::table('finance_categories')->where('code', 'CHR')->count());
    }

    #[Test]
    public function a_change_line_is_filed_under_its_category_and_labelled(): void
    {
        $line = $this->changeLine($this->player(), 500);

        $this->assertSame('CHO', $line->fresh()->financeCategory->code);
        $bare = new Transaction(['category' => 'change_owed', 'transaction_type' => 'income']);
        $this->assertSame(UiLang::get('change_owed'), TransactionTitle::categoryLabel($bare));
    }

    #[Test]
    public function remaining_settled_and_the_open_total(): void
    {
        $player = $this->player();
        $row = $this->row($player, $this->changeLine($player, 500), 500);
        $this->assertSame(500.0, $row->remaining());

        PlayerChangeSettlement::create(['player_change_owed_id' => $row->id, 'kind' => PlayerChangeSettlement::CASH_BACK, 'amount' => 200]);
        $row->refreshSettled();
        $this->assertSame(300.0, $row->remaining());
        $this->assertSame(PlayerChangeOwed::OPEN, $row->status);
        $this->assertSame(300.0, PlayerChangeOwed::openTotalFor($player->id));

        PlayerChangeSettlement::create(['player_change_owed_id' => $row->id, 'kind' => PlayerChangeSettlement::CASH_BACK, 'amount' => 300]);
        $row->refreshSettled();
        $this->assertSame(PlayerChangeOwed::SETTLED, $row->status);
        $this->assertSame(0.0, PlayerChangeOwed::openTotalFor($player->id));
    }

    #[Test]
    public function the_player_cache_follows_the_open_change(): void
    {
        $player = $this->player();
        $row = $this->row($player, $this->changeLine($player, 500), 500);

        app(RecalculatePlayerDebtService::class)->forPlayer($player);
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);

        $row->update(['status' => PlayerChangeOwed::CANCELLED]);
        app(RecalculatePlayerDebtService::class)->forPlayer($player);
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function excluding_change_keeps_every_other_row(): void
    {
        $player = $this->player();
        $this->changeLine($player, 500);
        Transaction::create([
            'amount' => 100, 'transaction_date' => now(), 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ]);

        $this->assertSame(100.0, (float) Transaction::countsInResults()->sum('amount'));
        $this->assertSame(100.0, (float) Transaction::excludingChange(DB::table('transactions'))->sum('amount'));
        $this->assertSame(600.0, (float) Transaction::sum('amount'));
    }
}
```

- [ ] **Step 4: Run it to see it fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeOwedDataTest`
Expected: FAIL. The tests error with `Class "App\Models\PlayerChangeOwed" not found` or `Undefined constant App\Models\Transaction::CHANGE_OWED`.

- [ ] **Step 5: Create the tables migration**

Create `database/migrations/2026_12_18_500001_create_player_change_owed_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change owed to players (spec 2026-12-18, P5): what a player paid beyond
 * what was due, kept as change the club owes them, and how each part was
 * settled (given back in cash, or used for a payment). players.change_owed
 * caches the open total next to outstanding_debt. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('player_change_owed')) {
            Schema::create('player_change_owed', function (Blueprint $table) {
                $table->id();
                $table->foreignId('player_id')->constrained('players')->cascadeOnDelete();
                $table->decimal('amount', 12, 2);
                $table->decimal('settled_amount', 12, 2)->default(0);
                $table->foreignId('source_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->uuid('payment_group')->nullable();
                $table->string('status', 16)->default('open');
                $table->timestamps();
                $table->index(['player_id', 'status']);
            });
        }

        if (! Schema::hasTable('player_change_settlements')) {
            Schema::create('player_change_settlements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('player_change_owed_id')->constrained('player_change_owed')->cascadeOnDelete();
                $table->string('kind', 16);
                $table->decimal('amount', 12, 2);
                $table->foreignId('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->foreignId('applied_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('players', 'change_owed')) {
            Schema::table('players', function (Blueprint $table) {
                $table->decimal('change_owed', 12, 2)->default(0)->after('outstanding_debt');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('players', 'change_owed')) {
            Schema::table('players', fn (Blueprint $table) => $table->dropColumn('change_owed'));
        }
        Schema::dropIfExists('player_change_settlements');
        Schema::dropIfExists('player_change_owed');
    }
};
```

- [ ] **Step 6: Create the categories migration**

Create `database/migrations/2026_12_18_500002_ensure_change_finance_categories.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The built-in categories of change owed to players (spec 2026-12-18, P5).
 * They are system categories and inactive: the transaction form never offers
 * them, and only the change paths book on them (LegacyFinanceCategory maps
 * the slugs by code). For each code:
 * - a category with that code exists: nothing changes;
 * - otherwise it is added; when another row holds the name, the new one is
 *   named "<name> (<CODE>)" so the (type, name) unique index holds.
 * Idempotent.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        ['CHO', 'income', 'Change owed to players', 'باقٍ مستحق للاعبين', 'Monnaie due aux joueurs'],
        ['CHR', 'expense', 'Change given back to players', 'باقٍ أُرجع للاعبين', 'Monnaie rendue aux joueurs'],
        ['CHA', 'expense', 'Change used for player payments', 'باقٍ استُعمل في دفعات اللاعبين', 'Monnaie utilisée pour les paiements'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('finance_categories')) {
            return;
        }

        foreach (self::CATEGORIES as [$code, $type, $name, $ar, $fr]) {
            $ofType = fn () => DB::table('finance_categories')->where('type', $type);

            if ($ofType()->where('code', $code)->exists()) {
                continue;
            }

            $nameTaken = $ofType()->where('name', $name)->exists();
            DB::table('finance_categories')->insert([
                'type' => $type,
                'name' => $nameTaken ? "{$name} ({$code})" : $name,
                'name_ar' => $ar,
                'name_fr' => $fr,
                'name_en' => $name,
                'code' => $code,
                'color' => '#94a3b8',
                'sort_order' => ((int) $ofType()->max('sort_order')) + 1,
                'is_active' => false,
                'is_system' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Intentionally empty: never delete a category that may hold transactions.
    }
};
```

- [ ] **Step 7: Create the two models**

Create `app/Models/PlayerChangeOwed.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * What a player paid beyond what was due, kept as change the club owes them
 * (spec 2026-12-18, P5). Its source is the change_owed income line; each
 * give-back or use is a PlayerChangeSettlement. Remaining = amount − settled.
 */
class PlayerChangeOwed extends Model
{
    public const OPEN = 'open';

    public const SETTLED = 'settled';

    public const CANCELLED = 'cancelled';

    protected $table = 'player_change_owed';

    protected $fillable = [
        'player_id', 'amount', 'settled_amount', 'source_transaction_id', 'payment_group', 'status',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'settled_amount' => 'decimal:2',
        ];
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    public function sourceTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'source_transaction_id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(PlayerChangeSettlement::class);
    }

    /** What the club still owes on this line; nothing once cancelled. */
    public function remaining(): float
    {
        if ($this->status === self::CANCELLED) {
            return 0.0;
        }

        return round(max(0.0, (float) $this->amount - (float) $this->settled_amount), 2);
    }

    /** Settled = the sum of its settlements; open again when one was removed. */
    public function refreshSettled(): void
    {
        $settled = round((float) $this->settlements()->sum('amount'), 2);
        $status = match (true) {
            $this->status === self::CANCELLED => self::CANCELLED,
            (int) round($settled * 100) >= (int) round((float) $this->amount * 100) => self::SETTLED,
            default => self::OPEN,
        };

        $this->forceFill(['settled_amount' => $settled, 'status' => $status])->save();
    }

    /** The open change of one player, what players.change_owed caches. */
    public static function openTotalFor(int $playerId): float
    {
        return round((float) static::query()
            ->where('player_id', $playerId)
            ->where('status', self::OPEN)
            ->sum(DB::raw('amount - settled_amount')), 2);
    }
}
```

Create `app/Models/PlayerChangeSettlement.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of a change line settled (spec 2026-12-18, P5): given back in cash
 * (transaction_id = the change_returned expense) or used for a payment
 * (transaction_id = the change_applied expense, applied_transaction_id = the payment).
 */
class PlayerChangeSettlement extends Model
{
    public const CASH_BACK = 'cash_back';

    public const APPLIED = 'applied';

    protected $fillable = [
        'player_change_owed_id', 'kind', 'amount', 'transaction_id', 'applied_transaction_id', 'user_id',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function changeOwed(): BelongsTo
    {
        return $this->belongsTo(PlayerChangeOwed::class, 'player_change_owed_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function appliedTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'applied_transaction_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
```

- [ ] **Step 8: Teach `Transaction` the change slugs**

In `app/Models/Transaction.php`, add two imports after `use Illuminate\Database\Eloquent\Attributes\ObservedBy;`:

```php
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
```

and after `use Illuminate\Database\Eloquent\Relations\HasMany;`:

```php
use Illuminate\Database\Query\Builder as QueryBuilder;
```

Replace:

```php
    public const PLAYER_PAYMENT_CATEGORIES = ['subscription', 'donation', 'debt_payment'];
```

with:

```php
    public const PLAYER_PAYMENT_CATEGORIES = ['subscription', 'donation', 'debt_payment'];

    /**
     * Change owed to players (spec 2026-12-18, P5): money the club holds for a
     * player. Counted in caisse balances, never in income or expense figures.
     */
    public const CHANGE_OWED = 'change_owed';

    public const CHANGE_RETURNED = 'change_returned';

    public const CHANGE_APPLIED = 'change_applied';

    public const CHANGE_CATEGORIES = [self::CHANGE_OWED, self::CHANGE_RETURNED, self::CHANGE_APPLIED];

    /** The payment method of a payment made with change owed: no new cash came in. */
    public const CHANGE_METHOD = 'change_owed';
```

Then insert these methods right before the `copyLockedIds` docblock. Replace:

```php
    /**
     * Which of these transactions another module points at by id (a coach
```

with:

```php
    /**
     * Leave out change owed to players: income and expense figures count what
     * the club earned and spent, not money it holds for a player. Works on an
     * Eloquent or a plain query on the transactions table. A null slug stays in.
     */
    public static function excludingChange(EloquentBuilder|QueryBuilder $query, string $column = 'transactions.category'): EloquentBuilder|QueryBuilder
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, self::CHANGE_CATEGORIES));
    }

    /** Only rows that count in income / expense figures (see excludingChange). */
    public function scopeCountsInResults(EloquentBuilder $query): void
    {
        self::excludingChange($query);
    }

    /**
     * A line of the change ledger: the change itself, its give-back or use
     * expense, or a payment made with change. The ledger pairs them, so such a
     * line is only cancelled, never edited in its money or copied.
     */
    public function isChangeLocked(): bool
    {
        return in_array($this->category, self::CHANGE_CATEGORIES, true)
            || $this->payment_method === self::CHANGE_METHOD;
    }

    /**
     * Which of these transactions another module points at by id (a coach
```

- [ ] **Step 9: Map the slugs and label them**

In `app/Support/LegacyFinanceCategory.php` replace:

```php
            'event' => 'EVR', 'events' => 'EVR',
        ],
```

with:

```php
            'event' => 'EVR', 'events' => 'EVR',
            'change_owed' => 'CHO',
        ],
```

and replace:

```php
            'administrative' => 'ADM',
        ],
```

with:

```php
            'administrative' => 'ADM',
            'change_returned' => 'CHR',
            'change_applied' => 'CHA',
        ],
```

In `app/Support/TransactionTitle.php` replace:

```php
    private const SYSTEM_CATEGORY_SLUGS = ['subscription', 'donation', 'debt_payment'];
```

with:

```php
    private const SYSTEM_CATEGORY_SLUGS = [
        'subscription', 'donation', 'debt_payment',
        'change_owed', 'change_returned', 'change_applied',
    ];
```

- [ ] **Step 10: Cache the open change on the player**

In `app/Models/Player.php` replace:

```php
    protected $hidden = ['search_name'];
```

with:

```php
    protected $hidden = ['search_name', 'change_owed'];
```

and replace:

```php
            'outstanding_debt' => 'decimal:2',
```

with:

```php
            'outstanding_debt' => 'decimal:2',
            'change_owed' => 'decimal:2',
```

Replace the whole body of `app/Services/Finance/RecalculatePlayerDebtService.php` with:

```php
<?php

namespace App\Services\Finance;

use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerSubscription;
use Illuminate\Support\Facades\Schema;

class RecalculatePlayerDebtService
{
    /** players.change_owed exists: old data migrations call forPlayer() before it is added. */
    private static bool $tracksChange = false;

    /**
     * Recompute one subscription's amount_paid from its linked payments,
     * then refresh the owning player's cached outstanding_debt.
     */
    public function forSubscription(PlayerSubscription $sub): void
    {
        $paid = (float) $sub->payments()->where('archived', false)->sum('amount');
        $sub->forceFill(['amount_paid' => $paid])->saveQuietly();

        if ($sub->player) {
            $this->forPlayer($sub->player);
        }
    }

    /**
     * Recompute a player's cached outstanding_debt = sum of remaining over
     * their non-exempt obligations, and change_owed = their open change.
     */
    public function forPlayer(Player $player): void
    {
        $values = ['outstanding_debt' => $player->calculateTotalDebt()];
        if (self::tracksChange()) {
            $values['change_owed'] = PlayerChangeOwed::openTotalFor($player->id);
        }

        $player->forceFill($values)->saveQuietly();
    }

    /** Memoized only once true: a migration run may add the column mid-process. */
    private static function tracksChange(): bool
    {
        return self::$tracksChange = self::$tracksChange || Schema::hasColumn('players', 'change_owed');
    }
}
```

- [ ] **Step 11: Move change rows on a player merge**

In `app/Services/Player/Merge/PlayerMerger.php` replace:

```php
        ['player_handouts', 'player_id'],
    ];
```

with:

```php
        ['player_handouts', 'player_id'],
        ['player_change_owed', 'player_id'],
    ];
```

In `app/Services/Player/Merge/MergePreview.php` replace:

```php
        'player_duplicate_decisions.kept_player_id', 'player_handouts.player_id',
    ];
```

with:

```php
        'player_duplicate_decisions.kept_player_id', 'player_handouts.player_id',
        'player_change_owed.player_id',
    ];
```

(`PlayerMerger` already calls `$this->debts->forPlayer($keeper)` after moving rows. That now refreshes `change_owed` too.)

Add to `tests/Feature/PlayerMergerTest.php`. First, add the imports after `use App\Models\Player;`:

```php
use App\Models\PlayerChangeOwed;
```

and after `use App\Models\PlayerDuplicateDecision;`:

```php
use App\Models\Transaction;
```

(skip any import that is already there). Then add this test method before the class's closing `}`:

```php
    #[Test]
    public function change_owed_moves_to_the_keeper(): void
    {
        $keeper = $this->player();
        $duplicate = $this->player();
        $line = Transaction::create([
            'amount' => 300, 'transaction_date' => '2026-10-01', 'transaction_type' => 'income',
            'category' => 'change_owed', 'payment_method' => 'cash', 'status' => 'Paid',
            'related_entity_type' => 'Player', 'related_entity_id' => $duplicate->id,
        ]);
        PlayerChangeOwed::create([
            'player_id' => $duplicate->id, 'amount' => 300, 'settled_amount' => 0,
            'source_transaction_id' => $line->id, 'status' => PlayerChangeOwed::OPEN,
        ]);

        $this->merge($keeper, $duplicate);

        $this->assertSame(1, PlayerChangeOwed::where('player_id', $keeper->id)->count());
        $this->assertSame(300.0, (float) $keeper->fresh()->change_owed);
        $this->assertNothingPointsAt($duplicate->id);
    }
```

- [ ] **Step 12: Add the i18n keys**

Write `D:\irnb-p1\p5-keys.json`:

```json
{
    "change_owed": { "ar": "باقٍ مستحق للاعب", "fr": "Monnaie due au joueur", "en": "Change owed to the player" },
    "change_returned": { "ar": "إرجاع الباقي", "fr": "Monnaie rendue", "en": "Change given back" },
    "change_applied": { "ar": "باقٍ استُعمل في دفعة", "fr": "Monnaie utilisée pour un paiement", "en": "Change used for a payment" },
    "dup.count.player_change_owed": { "ar": "الباقي المستحق", "fr": "Monnaie due", "en": "Change owed" }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs p5-keys.json && rm p5-keys.json && npm run i18n:check`
Expected: the script reports the keys added, and `i18n:check` ends with no missing keys (exit 0).

- [ ] **Step 13: Run the tests**

Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeOwedDataTest|PlayerMergerTest|PlayerMergeRulesTest|SalaryCategoryMigrationTest|LegacyFinanceCategory'`
Expected: PASS for all (`Tests: N passed`).

- [ ] **Step 14: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint database/migrations/2026_12_18_500001_create_player_change_owed_tables.php database/migrations/2026_12_18_500002_ensure_change_finance_categories.php app/Models/PlayerChangeOwed.php app/Models/PlayerChangeSettlement.php app/Models/Transaction.php app/Models/Player.php app/Support/LegacyFinanceCategory.php app/Support/TransactionTitle.php app/Services/Finance/RecalculatePlayerDebtService.php app/Services/Player/Merge/PlayerMerger.php app/Services/Player/Merge/MergePreview.php tests/Feature/ChangeOwed/ChangeOwedDataTest.php tests/Support/BuildsChangeOwed.php tests/Feature/PlayerMergerTest.php
git add database/migrations/2026_12_18_500001_create_player_change_owed_tables.php database/migrations/2026_12_18_500002_ensure_change_finance_categories.php app/Models/PlayerChangeOwed.php app/Models/PlayerChangeSettlement.php app/Models/Transaction.php app/Models/Player.php app/Support/LegacyFinanceCategory.php app/Support/TransactionTitle.php app/Services/Finance/RecalculatePlayerDebtService.php app/Services/Player/Merge/PlayerMerger.php app/Services/Player/Merge/MergePreview.php resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/ChangeOwed/ChangeOwedDataTest.php tests/Support/BuildsChangeOwed.php tests/Feature/PlayerMergerTest.php
git commit -m "feat(change): tables, categories and models for change owed to players

player_change_owed + player_change_settlements, players.change_owed cache,
inactive system categories CHO/CHR/CHA, Transaction change helpers,
merge moves change rows.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Record the surplus as change owed (default) or a donation

**Files:**
- Modify: `app/Services/Finance/PlayerPaymentRecorder.php` (full replacement)
- Modify: `app/Http/Controllers/PlayerTransactionController.php`
- Modify: `resources/js/Pages/Players/Show.vue`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via script)
- Create: `tests/Feature/ChangeOwed/ChangeOwedRecordingTest.php`
- Modify: `tests/Feature/PlayerPaymentFlowTest.php`, `tests/Feature/SubscriptionDiscountTest.php`, `tests/Feature/MultiSubscriptionPaymentTest.php`, `tests/Feature/DebtPaymentTest.php`

**Interfaces:**
- Consumes: `PlayerChangeOwed` (Task 1), `Transaction::CHANGE_OWED` (Task 1), `BuildsChangeOwed` (Task 1).
- Produces:
  - `PlayerPaymentRecorder::SURPLUS_CHANGE = 'change'` and `SURPLUS_DONATION = 'donation'`.
  - `subscription(PlayerSubscription $sub, Player $player, float $amount, ?string $method, ?string $description, ?int $userId, ?int $financeAccountId, ?DateTimeInterface $date = null, string $surplus = self::SURPLUS_DONATION): array`.
  - `group(Collection $subs, Player $player, float $amount, ?string $method, ?string $description, ?int $userId, ?int $financeAccountId, ?DateTimeInterface $date = null, string $surplus = self::SURPLUS_DONATION): array`.
  - `debt(Player $player, float $amount, ?string $method, ?string $description, ?int $userId, ?int $financeAccountId, ?DateTimeInterface $date = null, string $surplus = self::SURPLUS_DONATION): array`.
  - The recorder default stays donation, so corrections (`replacePlayerPayment`) and demo seeders behave as before. Only the controller defaults to change.
  - Request field `surplus_mode` (`change`|`donation`, default `change`) on `players.transactions.store`.

- [ ] **Step 1: Write the failing recording test**

Create `tests/Feature/ChangeOwed/ChangeOwedRecordingTest.php`:

```php
<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\PlayerChangeOwed;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeOwedRecordingTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    #[Test]
    public function a_surplus_on_one_subscription_becomes_change_owed_by_default(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'finance_account_id' => $caisse->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $lines = Transaction::where('related_entity_id', $player->id)->orderBy('id')->get();
        $this->assertSame(['subscription', 'change_owed'], $lines->pluck('category')->all());
        $this->assertSame([2000.0, 500.0], $lines->map(fn (Transaction $t) => (float) $t->amount)->all());
        $this->assertCount(1, $lines->pluck('payment_group')->filter()->unique());
        $this->assertNotNull($lines[1]->payment_group);
        $this->assertSame(0, Transaction::where('category', 'donation')->count());

        $row = PlayerChangeOwed::sole();
        $this->assertSame(500.0, (float) $row->amount);
        $this->assertSame(PlayerChangeOwed::OPEN, $row->status);
        $this->assertEquals($lines[1]->id, $row->source_transaction_id);
        $this->assertSame($lines[1]->payment_group, $row->payment_group);
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);
        $this->assertSame(0.0, (float) $player->fresh()->outstanding_debt);
        // Full cash is in the caisse: the change is money held, still there.
        $this->assertSame(2500.0, (float) $caisse->fresh()->current_balance);
    }

    #[Test]
    public function the_donation_choice_keeps_the_old_split(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'surplus_mode' => 'donation'])
            ->assertSessionHasNoErrors();

        $this->assertSame(500.0, (float) Transaction::where('category', 'donation')->sum('amount'));
        $this->assertSame(0, PlayerChangeOwed::count());
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function several_subscriptions_keep_what_is_left_as_change_in_the_same_group(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $a = $this->changeDebt($player, 'A', 1000);
        $b = $this->changeDebt($player, 'B', 500);

        $this->payWithSurplus($admin, $player, [
            'payables' => [['player_subscription_id' => $a->id], ['player_subscription_id' => $b->id]],
            'amount' => 1800,
        ])->assertSessionHasNoErrors();

        $lines = Transaction::where('related_entity_id', $player->id)->orderBy('id')->get();
        $this->assertSame(['subscription', 'subscription', 'change_owed'], $lines->pluck('category')->all());
        $this->assertSame(300.0, (float) $lines->last()->amount);
        $this->assertCount(1, $lines->pluck('payment_group')->unique());
        $this->assertSame($lines->last()->payment_group, PlayerChangeOwed::sole()->payment_group);
    }

    #[Test]
    public function a_debt_payment_keeps_what_is_left_as_change(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $this->changeDebt($player, 'Old', 2000, 2024);

        $this->payWithSurplus($admin, $player, ['category' => 'debt_payment', 'amount' => 2600])
            ->assertSessionHasNoErrors();

        $this->assertSame(600.0, (float) Transaction::where('category', 'change_owed')->sum('amount'));
        $this->assertSame(600.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function an_exact_payment_creates_no_change(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2000])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, PlayerChangeOwed::count());
        $this->assertSame(0, Transaction::where('category', 'change_owed')->count());
    }

    #[Test]
    public function an_unknown_surplus_mode_is_refused(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'surplus_mode' => 'gift'])
            ->assertSessionHasErrors('surplus_mode');

        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function the_donation_category_is_unchanged(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->payWithSurplus($admin, $player, ['category' => 'donation', 'amount' => 700])
            ->assertSessionHasNoErrors();

        $this->assertSame(700.0, (float) Transaction::where('category', 'donation')->sum('amount'));
        $this->assertSame(0, PlayerChangeOwed::count());
    }
}
```

- [ ] **Step 2: Run it to see it fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeOwedRecordingTest`
Expected: FAIL. `a_surplus_on_one_subscription_becomes_change_owed_by_default` fails because it gets `['subscription', 'donation']`, and `an_unknown_surplus_mode_is_refused` fails with "Session is missing expected key [errors]".

- [ ] **Step 3: Replace `PlayerPaymentRecorder`**

Replace the whole of `app/Services/Finance/PlayerPaymentRecorder.php` with:

```php
<?php

namespace App\Services\Finance;

use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlayerPaymentRecorder
{
    /** What is paid beyond what is due becomes change the club owes the player (spec 2026-12-18, P5). */
    public const SURPLUS_CHANGE = 'change';

    /** What is paid beyond what is due becomes a donation from the player. */
    public const SURPLUS_DONATION = 'donation';

    /**
     * Record a subscription payment. Any amount beyond the subscription's remaining
     * balance is split off (a change_owed line or a donation, see $surplus) and
     * shares the payment's group, so both print on one receipt.
     *
     * @return list<Transaction> the created transactions, the subscription payment first
     */
    public function subscription(
        PlayerSubscription $sub,
        Player $player,
        float $amount,
        ?string $method,
        ?string $description,
        ?int $userId,
        ?int $financeAccountId,
        ?DateTimeInterface $date = null,
        string $surplus = self::SURPLUS_DONATION,
    ): array {
        return DB::transaction(function () use ($sub, $player, $amount, $method, $description, $userId, $financeAccountId, $date, $surplus) {
            $created = [];
            // remaining_amount is discount- and exemption-aware: only what is
            // genuinely still owed may land on the subscription, the rest is surplus.
            $remaining = (float) $sub->remaining_amount;
            $subPortion = min($amount, $remaining);
            $surplusPortion = round($amount - $subPortion, 2);

            if ($subPortion > 0) {
                // Status is judged against what is owed after any discount, so paying
                // the net in full stamps the payment Paid rather than Partial.
                $status = app(ResolvePaymentStatusService::class)
                    ->handle((float) $sub->amount_paid + $subPortion, (float) $sub->net_owed);

                $transaction = Transaction::create([
                    'amount' => $subPortion,
                    'transaction_date' => $date ?? now(),
                    'transaction_type' => 'income',
                    'category' => 'subscription',
                    'description' => $description,
                    'payment_method' => $method ?? 'cash',
                    'related_entity_type' => 'Player',
                    'related_entity_id' => $player->id,
                    'player_subscription_id' => $sub->id,
                    'recorded_by_user_id' => $userId,
                    'finance_account_id' => $financeAccountId,
                    'status' => $status,
                ]);

                $sub->update(['transaction_id' => $transaction->id]);
                $created[] = $transaction;
            }

            if ($surplusPortion > 0) {
                $created[] = $this->surplus($player, $surplusPortion, $surplus, $method, $description, $userId, $financeAccountId, $date);
            }

            // The payment and its surplus are one hand-over of money: one receipt.
            if (count($created) > 1) {
                $this->groupLines($created);
            }

            return $created;
        });
    }

    /**
     * Pay several subscriptions with one amount, in the order given: each is paid
     * in full before the next, so only the last one reached can end up partial.
     * What is left after all of them is surplus (see $surplus). The transactions
     * share a payment group, printed as one receipt.
     *
     * @param  Collection<int, PlayerSubscription>  $subs
     * @return list<Transaction>
     */
    public function group(
        Collection $subs,
        Player $player,
        float $amount,
        ?string $method,
        ?string $description,
        ?int $userId,
        ?int $financeAccountId,
        ?DateTimeInterface $date = null,
        string $surplus = self::SURPLUS_DONATION,
    ): array {
        $created = [];
        $left = $amount;

        foreach ($subs as $sub) {
            $portion = round(min($left, max(0.0, (float) $sub->remaining_amount)), 2);
            if ($portion <= 0) {
                continue;
            }

            array_push($created, ...$this->subscription($sub, $player, $portion, $method, $description, $userId, $financeAccountId, $date));
            $left = round($left - $portion, 2);
        }

        if ($left > 0) {
            $created[] = $this->surplus($player, $left, $surplus, $method, $description, $userId, $financeAccountId, $date);
        }

        if (count($created) > 1) {
            $this->groupLines($created);
        }

        return $created;
    }

    /**
     * «دفع دين»: the amount settles the player's unpaid obligations oldest season
     * first (see group); what is left over is surplus on the same receipt.
     *
     * @return list<Transaction>
     */
    public function debt(
        Player $player,
        float $amount,
        ?string $method,
        ?string $description,
        ?int $userId,
        ?int $financeAccountId,
        ?DateTimeInterface $date = null,
        string $surplus = self::SURPLUS_DONATION,
    ): array {
        return DB::transaction(fn () => $this->group(
            $this->unpaidOldestFirst($player),
            $player,
            $amount,
            $method,
            $description,
            $userId,
            $financeAccountId,
            $date,
            $surplus,
        ));
    }

    /**
     * The obligations a debt payment settles, in the order it settles them:
     * oldest season first, then the order they were added. Exempt and settled
     * ones are left out (their remaining amount is zero).
     *
     * @return Collection<int, PlayerSubscription>
     */
    public function unpaidOldestFirst(Player $player): Collection
    {
        return $player->playerSubscriptions()
            ->orderBy('year')
            ->orderBy('id')
            ->get()
            ->filter(fn (PlayerSubscription $sub) => (float) $sub->remaining_amount > 0)
            ->values();
    }

    public function playerLevel(
        Player $player,
        string $category,
        float $amount,
        ?string $method,
        ?string $description,
        ?int $userId,
        ?int $financeAccountId,
        ?DateTimeInterface $date = null,
    ): Transaction {
        return Transaction::create([
            'amount' => $amount,
            'transaction_date' => $date ?? now(),
            'transaction_type' => 'income',
            'category' => $category,
            'description' => $description,
            'payment_method' => $method ?? 'cash',
            'related_entity_type' => 'Player',
            'related_entity_id' => $player->id,
            'player_subscription_id' => null,
            'recorded_by_user_id' => $userId,
            'finance_account_id' => $financeAccountId,
            'status' => 'Paid',
        ]);
    }

    /**
     * What was paid beyond what was due. Change: an income change_owed line in
     * the same caisse (the full cash is in it) plus the row the club settles
     * later. Donation: a player-level donation, as before.
     */
    private function surplus(
        Player $player,
        float $amount,
        string $mode,
        ?string $method,
        ?string $description,
        ?int $userId,
        ?int $financeAccountId,
        ?DateTimeInterface $date,
    ): Transaction {
        if ($mode !== self::SURPLUS_CHANGE) {
            return $this->playerLevel($player, 'donation', $amount, $method, $description, $userId, $financeAccountId, $date);
        }

        $line = $this->playerLevel($player, Transaction::CHANGE_OWED, $amount, $method, $description, $userId, $financeAccountId, $date);

        PlayerChangeOwed::create([
            'player_id' => $player->id,
            'amount' => $amount,
            'settled_amount' => 0,
            'source_transaction_id' => $line->id,
            'status' => PlayerChangeOwed::OPEN,
        ]);

        return $line;
    }

    /**
     * One payment group for these lines; a change row follows its line's group.
     *
     * @param  list<Transaction>  $created
     */
    private function groupLines(array $created): void
    {
        $ids = array_map(fn (Transaction $t) => $t->id, $created);
        $group = (string) Str::uuid();

        Transaction::whereKey($ids)->update(['payment_group' => $group]);
        PlayerChangeOwed::whereIn('source_transaction_id', $ids)->update(['payment_group' => $group]);
    }
}
```

- [ ] **Step 4: Take `surplus_mode` in the controller**

In `app/Http/Controllers/PlayerTransactionController.php`:

Replace:

```php
            'is_exempt' => ['nullable', 'boolean'],
            'finance_account_id' => [
                'nullable',
                'integer',
                Rule::exists('finance_accounts', 'id')->where('is_active', true),
            ],
        ]);

        $userId = $request->user()?->id;
```

with:

```php
            'is_exempt' => ['nullable', 'boolean'],
            'finance_account_id' => [
                'nullable',
                'integer',
                Rule::exists('finance_accounts', 'id')->where('is_active', true),
            ],
            // What is paid beyond what is due: change owed to the player (default) or a donation.
            'surplus_mode' => ['nullable', 'string', 'in:change,donation'],
        ]);

        $surplus = ($validated['surplus_mode'] ?? null) === 'donation'
            ? PlayerPaymentRecorder::SURPLUS_DONATION
            : PlayerPaymentRecorder::SURPLUS_CHANGE;
        $userId = $request->user()?->id;
```

Replace:

```php
                        ? $this->payments->subscription($single, $player, $amount, $method, $description, $userId, $financeAccountId)
                        : $this->payments->group($subs, $player, $amount, $method, $description, $userId, $financeAccountId),
```

with:

```php
                        ? $this->payments->subscription($single, $player, $amount, $method, $description, $userId, $financeAccountId, surplus: $surplus)
                        : $this->payments->group($subs, $player, $amount, $method, $description, $userId, $financeAccountId, surplus: $surplus),
```

Replace:

```php
                $this->payments->debt($player, $amount, $method, $description, $userId, $financeAccountId),
```

with:

```php
                $this->payments->debt($player, $amount, $method, $description, $userId, $financeAccountId, surplus: $surplus),
```

- [ ] **Step 5: Update the four tests that expect a donation from an overpayment**

The default is now change, so these tests must ask for a donation explicitly.

`tests/Feature/PlayerPaymentFlowTest.php`, inside `overpayment_splits_the_excess_into_a_donation`, replace:

```php
                'amount' => 2500,
                'payment_method' => 'cash',
            ])
```

with:

```php
                'amount' => 2500,
                'payment_method' => 'cash',
                'surplus_mode' => 'donation',
            ])
```

(If that text is not unique in the file, make the edit inside that method only.)

`tests/Feature/SubscriptionDiscountTest.php`, inside `paying_more_than_the_net_splits_the_excess_into_a_donation`, replace:

```php
            'amount' => 2000,
            'category' => 'subscription',
            'payment_method' => 'cash',
        ])->assertRedirect();

        $this->assertSame(1600.0, (float) $sub->fresh()->amount_paid, 'only the net lands on the sub');
```

with:

```php
            'amount' => 2000,
            'category' => 'subscription',
            'payment_method' => 'cash',
            'surplus_mode' => 'donation',
        ])->assertRedirect();

        $this->assertSame(1600.0, (float) $sub->fresh()->amount_paid, 'only the net lands on the sub');
```

`tests/Feature/MultiSubscriptionPaymentTest.php`, replace:

```php
        $this->pay([['player_subscription_id' => $a->id], ['player_subscription_id' => $b->id]], ['amount' => 1800]);
```

with:

```php
        $this->pay([['player_subscription_id' => $a->id], ['player_subscription_id' => $b->id]], ['amount' => 1800, 'surplus_mode' => 'donation']);
```

`tests/Feature/DebtPaymentTest.php`, replace the helper:

```php
    private function payDebt(Player $player, float $amount): TestResponse
    {
        return $this->actingAs($this->admin())
            ->post(route('players.transactions.store', $player), [
                'amount' => $amount,
                'category' => 'debt_payment',
                'payment_method' => 'cash',
            ]);
    }
```

with:

```php
    private function payDebt(Player $player, float $amount, array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin())
            ->post(route('players.transactions.store', $player), [
                'amount' => $amount,
                'category' => 'debt_payment',
                'payment_method' => 'cash',
                ...$extra,
            ]);
    }
```

and in `an_amount_above_the_total_debt_becomes_a_donation_in_the_same_receipt` replace:

```php
        $this->payDebt($player, 2600)->assertRedirect()->assertSessionHasNoErrors();
```

with:

```php
        $this->payDebt($player, 2600, ['surplus_mode' => 'donation'])->assertRedirect()->assertSessionHasNoErrors();
```

- [ ] **Step 6: Run the payment tests**

Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeOwedRecordingTest|PlayerPaymentFlowTest|SubscriptionDiscountTest|MultiSubscriptionPaymentTest|DebtPaymentTest|ActivityMoneyEventsTest|CashRegisterManagementTest|ClosedSeasonLockTest|PlayersMoneyGateTest|PlayerLevelPaymentTest|DefaultRegisterRegistrationTest|SubscriptionBillingTest|TransactionCorrectionLinkTest|TransactionHistoryTest|TransactionSeasonYearTest|TransactionTitleFlowTest'`
Expected: PASS. If another test there fails only because an overpayment now produces `change_owed` instead of `donation`, add `'surplus_mode' => 'donation'` to that test's post data and run again. Change nothing else.

- [ ] **Step 7: The surplus choice in the payment form**

In `resources/js/Pages/Players/Show.vue`, replace:

```js
    description: '',
    is_exempt: false,
});
```

with:

```js
    description: '',
    is_exempt: false,
    // What is paid beyond what is due: change owed to the player (default) or a donation.
    surplus_mode: 'change',
});
```

Replace:

```html
                        <p v-if="paymentForm.category !== 'donation' && allocation.extra > 0" data-help="payment-donation-warning" class="mt-1 text-xs text-amber-700 dark:text-amber-400">
                            {{ t('payment_extra_donation', { amount: formatMoney(allocation.extra) }) }}
                        </p>
```

with:

```html
                        <fieldset v-if="paymentForm.category !== 'donation' && allocation.extra > 0" data-help="payment-surplus" class="mt-2 rounded-lg bg-amber-50 p-3 text-sm dark:bg-amber-900/20">
                            <legend class="sr-only">{{ t('change.surplus_title', { amount: formatMoney(allocation.extra) }) }}</legend>
                            <p class="text-xs font-medium text-amber-800 dark:text-amber-300">{{ t('change.surplus_title', { amount: formatMoney(allocation.extra) }) }}</p>
                            <label class="mt-2 flex items-start gap-2 text-slate-700 dark:text-slate-200">
                                <input v-model="paymentForm.surplus_mode" type="radio" value="change" class="mt-0.5 border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                <span>{{ t('change.surplus_change') }}</span>
                            </label>
                            <label class="mt-1 flex items-start gap-2 text-slate-700 dark:text-slate-200">
                                <input v-model="paymentForm.surplus_mode" type="radio" value="donation" class="mt-0.5 border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                <span>{{ t('change.surplus_donation') }}</span>
                            </label>
                            <InputError :message="paymentForm.errors.surplus_mode" class="mt-1" />
                        </fieldset>
```

(`paymentForm.reset()` after a successful save puts `surplus_mode` back to `'change'`. The old key `payment_extra_donation` stays in the catalogs, insert-only.)

- [ ] **Step 8: Add the i18n keys**

Write `D:\irnb-p1\p5-keys.json`:

```json
{
    "change.surplus_title": { "ar": "المبلغ يزيد عن المستحق بـ {amount}. ماذا نفعل بالزائد؟", "fr": "Le montant dépasse ce qui est dû de {amount}. Que faire du surplus ?", "en": "The amount is {amount} more than what is due. What happens to the extra?" },
    "change.surplus_change": { "ar": "باقٍ مستحق للاعب (يُرجَع له أو يُستعمل لاحقًا)", "fr": "Monnaie due au joueur (rendue ou utilisée plus tard)", "en": "Change owed to the player (given back or used later)" },
    "change.surplus_donation": { "ar": "تبرع من اللاعب", "fr": "Don du joueur", "en": "Donation from the player" }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs p5-keys.json && rm p5-keys.json && npm run i18n:check && npm run build`
Expected: keys added, i18n check exit 0, `vite build` ends with `✓ built in …`.

- [ ] **Step 9: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Services/Finance/PlayerPaymentRecorder.php app/Http/Controllers/PlayerTransactionController.php tests/Feature/ChangeOwed/ChangeOwedRecordingTest.php tests/Feature/PlayerPaymentFlowTest.php tests/Feature/SubscriptionDiscountTest.php tests/Feature/MultiSubscriptionPaymentTest.php tests/Feature/DebtPaymentTest.php
git add app/Services/Finance/PlayerPaymentRecorder.php app/Http/Controllers/PlayerTransactionController.php resources/js/Pages/Players/Show.vue resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/ChangeOwed/ChangeOwedRecordingTest.php tests/Feature/PlayerPaymentFlowTest.php tests/Feature/SubscriptionDiscountTest.php tests/Feature/MultiSubscriptionPaymentTest.php tests/Feature/DebtPaymentTest.php
git commit -m "feat(change): a payment surplus becomes change owed by default

surplus_mode change|donation on the player payment form; the change is a
change_owed income line in the same caisse and group plus an open
player_change_owed row. Corrections keep the donation split.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

(Add any other test file Step 6 made you touch to both the pint and the `git add` lists.)

---

### Task 3: Receipts show "Change owed to you"

**Files:**
- Modify: `app/Services/Finance/ReceiptData.php`
- Modify: `resources/views/pdf/receipt-ticket.blade.php`
- Modify: `resources/views/pdf/receipt.blade.php`
- Modify: `lang/ar.json`, `lang/fr.json`
- Create: `tests/Feature/ChangeOwed/ChangeOwedReceiptTest.php`

**Interfaces:**
- Consumes: `Transaction::CHANGE_OWED` (Task 1), the surplus recording (Task 2), `BuildsChangeOwed`.
- Produces: `ReceiptData::build()` now also returns `'changeOwed' => float`, the sum of the `change_owed` lines printed.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/ChangeOwed/ChangeOwedReceiptTest.php`:

```php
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
```

- [ ] **Step 2: Run it to see it fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeOwedReceiptTest`
Expected: FAIL. Two tests fail with "Failed asserting that '…' contains "Change owed to you"".

- [ ] **Step 3: Compute the change in `ReceiptData`**

In `app/Services/Finance/ReceiptData.php` replace:

```php
            'total' => $grouped ? round((float) $lines->sum('amount'), 2) : (float) $transaction->amount,
        ];
```

with:

```php
            'total' => $grouped ? round((float) $lines->sum('amount'), 2) : (float) $transaction->amount,
            // Paid beyond what was due and kept as change the club owes the player (spec 2026-12-18, P5).
            'changeOwed' => round((float) collect($grouped ? $lines : [$transaction])
                ->where('category', Transaction::CHANGE_OWED)
                ->sum('amount'), 2),
        ];
```

- [ ] **Step 4: Print it on both receipts**

In `resources/views/pdf/receipt-ticket.blade.php` replace:

```blade
        <div class="amount">{{ $money($total) }}</div>
```

with:

```blade
        <div class="amount">{{ $money($total) }}</div>
        @if (($changeOwed ?? 0) > 0)
            <div class="amount-label">{{ __('Change owed to you') }}: {{ $money($changeOwed) }}</div>
        @endif
```

In `resources/views/pdf/receipt.blade.php` replace:

```blade
            <td><span class="amount">{{ $money($total) }}</span></td>
        </tr>
```

with:

```blade
            <td><span class="amount">{{ $money($total) }}</span></td>
        </tr>
        @if (($changeOwed ?? 0) > 0)
            <tr>
                <td class="label">{{ __('Change owed to you') }}</td>
                <td>{{ $money($changeOwed) }}</td>
            </tr>
        @endif
```

In `lang/ar.json` replace:

```json
    "Amount paid": "المبلغ المدفوع",
```

with:

```json
    "Amount paid": "المبلغ المدفوع",
    "Change owed to you": "الباقي المستحق لك",
```

In `lang/fr.json` replace:

```json
    "Amount paid": "Montant versé",
```

with:

```json
    "Amount paid": "Montant versé",
    "Change owed to you": "Monnaie qui vous est due",
```

(English uses the key itself, like "Amount paid".)

- [ ] **Step 5: Run the receipt tests**

Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeOwedReceiptTest|ReceiptPrintTest|MultiSubscriptionPaymentTest'`
Expected: PASS.

- [ ] **Step 6: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Services/Finance/ReceiptData.php tests/Feature/ChangeOwed/ChangeOwedReceiptTest.php
git add app/Services/Finance/ReceiptData.php resources/views/pdf/receipt-ticket.blade.php resources/views/pdf/receipt.blade.php lang/ar.json lang/fr.json tests/Feature/ChangeOwed/ChangeOwedReceiptTest.php
git commit -m "feat(change): receipts show the change owed to the player

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Give the change back

**Files:**
- Create: `app/Services/Finance/PlayerChangeLedger.php`
- Create: `app/Http/Controllers/PlayerChangeController.php`
- Modify: `routes/web.php`
- Modify: `config/permissions.php`
- Modify: `lang/{ar,en,fr}/validation.php`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via script)
- Create: `tests/Feature/ChangeOwed/ChangeGiveBackTest.php`

**Interfaces:**
- Consumes: `PlayerChangeOwed`, `PlayerChangeSettlement`, `Transaction::CHANGE_RETURNED`, `RecalculatePlayerDebtService::forPlayer()`, `PlayerPaymentRecorder` (Tasks 1–2).
- Produces:
  - `PlayerChangeLedger::giveBack(Player $player, float $amount, ?int $accountId, ?string $description, ?User $user): Transaction`. It returns the `change_returned` expense and settles rows oldest first.
  - `PlayerChangeLedger::cents(float|int|string|null $value): int` (public static).
  - Private helpers reused by later tasks: `openRows(Player): Collection`, `assertWithinChange(Collection, float): void`, `settle(Collection $rows, float $amount, string $kind, int $transactionId, ?int $appliedId, ?User $user): void`, `defaultRegisterId(Player): ?int`.
  - Route `POST /players/{player}/change/give-back`, named `players.change.give-back`, permission `['finance','add']`.
  - `PlayerChangeController::giveBack`.
  - Validation keys `validation.change_none_open` and `validation.change_amount_too_high` (`:max`).
  - Flash `flash.change_given_back`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/ChangeOwed/ChangeGiveBackTest.php`:

```php
<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeGiveBackTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    /** A player who paid $paid on a $owed debt into a fresh caisse. @return array{0: User, 1: Player, 2: FinanceAccount} */
    private function owedPlayer(float $paid = 2500, float $owed = 2000): array
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        $debt = $this->changeDebt($player, 'Season', $owed);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => $paid, 'finance_account_id' => $caisse->id])
            ->assertSessionHasNoErrors();

        return [$admin, $player->fresh(), $caisse];
    }

    private function giveBack(User $user, Player $player, array $data)
    {
        return $this->actingAs($user)->post(route('players.change.give-back', $player), $data);
    }

    private function actor(array $permissions): User
    {
        return User::factory()->create([
            'privileges' => ['user'],
            'is_active' => true,
            'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => $permissions])->id,
        ]);
    }

    #[Test]
    public function give_back_books_a_change_returned_expense_and_settles_the_change(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();

        $this->giveBack($admin, $player, ['amount' => 300, 'finance_account_id' => $caisse->id])
            ->assertRedirect(route('players.show', $player))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'flash.change_given_back');

        $expense = Transaction::where('category', 'change_returned')->sole();
        $this->assertSame('expense', $expense->transaction_type);
        $this->assertSame(300.0, (float) $expense->amount);
        $this->assertEquals($caisse->id, $expense->finance_account_id);
        $this->assertEquals($player->id, $expense->related_entity_id);
        $this->assertSame('CHR', $expense->financeCategory->code);

        $row = PlayerChangeOwed::sole();
        $this->assertSame(300.0, (float) $row->settled_amount);
        $this->assertSame(PlayerChangeOwed::OPEN, $row->status);
        $settlement = PlayerChangeSettlement::sole();
        $this->assertSame(PlayerChangeSettlement::CASH_BACK, $settlement->kind);
        $this->assertEquals($expense->id, $settlement->transaction_id);
        $this->assertEquals($admin->id, $settlement->user_id);

        $this->assertSame(200.0, (float) $player->fresh()->change_owed);
        $this->assertSame(2200.0, (float) $caisse->fresh()->current_balance);
    }

    #[Test]
    public function giving_back_all_of_it_settles_the_line(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();

        $this->giveBack($admin, $player, ['amount' => 500, 'finance_account_id' => $caisse->id])->assertSessionHasNoErrors();

        $this->assertSame(PlayerChangeOwed::SETTLED, PlayerChangeOwed::sole()->status);
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function the_oldest_change_is_settled_first(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        foreach (['A', 'B'] as $label) {
            $debt = $this->changeDebt($player, $label, 1000);
            $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 1100, 'finance_account_id' => $caisse->id])
                ->assertSessionHasNoErrors();
        }

        $this->giveBack($admin, $player, ['amount' => 150, 'finance_account_id' => $caisse->id])->assertSessionHasNoErrors();

        $rows = PlayerChangeOwed::orderBy('id')->get();
        $this->assertSame([100.0, 50.0], $rows->map(fn ($r) => (float) $r->settled_amount)->all());
        $this->assertSame([PlayerChangeOwed::SETTLED, PlayerChangeOwed::OPEN], $rows->pluck('status')->all());
        $this->assertSame(2, PlayerChangeSettlement::count());
    }

    #[Test]
    public function more_than_the_change_is_refused(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();

        $this->giveBack($admin, $player, ['amount' => 600, 'finance_account_id' => $caisse->id])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, Transaction::where('category', 'change_returned')->count());
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function a_player_with_no_change_is_refused(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->giveBack($admin, $player, ['amount' => 10])->assertSessionHasErrors('amount');
    }

    #[Test]
    public function finance_add_is_required(): void
    {
        [, $player, $caisse] = $this->owedPlayer();

        $this->giveBack($this->actor(['players' => ['view'], 'transactions' => ['view', 'add']]), $player, ['amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertForbidden();

        $this->giveBack($this->actor(['players' => ['view'], 'finance' => ['view', 'add']]), $player, ['amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(400.0, (float) $player->fresh()->change_owed);
    }
}
```

- [ ] **Step 2: Run it to see it fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeGiveBackTest`
Expected: FAIL with `Route [players.change.give-back] not defined.`

- [ ] **Step 3: Create the ledger (give back part)**

Create `app/Services/Finance/PlayerChangeLedger.php`:

```php
<?php

namespace App\Services\Finance;

use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The change a club owes a player (what they paid beyond what was due, kept
 * as change rather than a donation) and how it is settled: given back in
 * cash, or used to pay their subscriptions and debts (spec 2026-12-18, P5).
 * Rows are settled oldest first.
 */
class PlayerChangeLedger
{
    public function __construct(
        private readonly PlayerPaymentRecorder $payments,
        private readonly RecalculatePlayerDebtService $debts,
    ) {}

    /** Hand change back in cash: a change_returned expense out of the caisse. */
    public function giveBack(Player $player, float $amount, ?int $accountId, ?string $description, ?User $user): Transaction
    {
        $expense = DB::transaction(function () use ($player, $amount, $accountId, $description, $user) {
            $rows = $this->openRows($player);
            $this->assertWithinChange($rows, $amount);

            $expense = Transaction::create([
                'amount' => round($amount, 2),
                'transaction_date' => now(),
                'transaction_type' => 'expense',
                'category' => Transaction::CHANGE_RETURNED,
                'description' => $description,
                'payment_method' => 'cash',
                'related_entity_type' => 'Player',
                'related_entity_id' => $player->id,
                'recorded_by_user_id' => $user?->id,
                'finance_account_id' => $accountId ?? $this->defaultRegisterId($player),
                'status' => 'Paid',
            ]);

            $this->settle($rows, $amount, PlayerChangeSettlement::CASH_BACK, $expense->id, null, $user);

            ActivityRecorder::record($user, ActivityAction::TRANSACTION_RECORDED, $expense, [
                'amount' => (float) $expense->amount,
                'type' => 'expense',
            ]);

            return $expense;
        });

        $this->debts->forPlayer($player);

        return $expense;
    }

    /** Money compared in whole cents, never as floats. */
    public static function cents(float|int|string|null $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    /** The player's open change lines, oldest first, locked for this settlement. */
    private function openRows(Player $player): Collection
    {
        return PlayerChangeOwed::query()
            ->where('player_id', $player->id)
            ->where('status', PlayerChangeOwed::OPEN)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function assertWithinChange(Collection $rows, float $amount): void
    {
        $open = round((float) $rows->sum(fn (PlayerChangeOwed $row) => $row->remaining()), 2);

        if ($open <= 0) {
            throw ValidationException::withMessages(['amount' => __('validation.change_none_open')]);
        }
        if (self::cents($amount) > self::cents($open)) {
            throw ValidationException::withMessages([
                'amount' => __('validation.change_amount_too_high', ['max' => number_format($open, 2)]),
            ]);
        }
    }

    /** One settlement per row reached, oldest row first, until the amount is used. */
    private function settle(Collection $rows, float $amount, string $kind, int $transactionId, ?int $appliedId, ?User $user): void
    {
        $left = self::cents($amount);

        foreach ($rows as $row) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, self::cents($row->remaining()));
            if ($take <= 0) {
                continue;
            }

            PlayerChangeSettlement::create([
                'player_change_owed_id' => $row->id,
                'kind' => $kind,
                'amount' => $take / 100,
                'transaction_id' => $transactionId,
                'applied_transaction_id' => $appliedId,
                'user_id' => $user?->id,
            ]);
            $row->refreshSettled();
            $left -= $take;
        }
    }

    /** Where change leaves when the form left the caisse empty: the player's default register. */
    private function defaultRegisterId(Player $player): ?int
    {
        $player->loadMissing('registrations');

        return DefaultRegisterResolver::load()->forPlayer($player)?->id;
    }
}
```

- [ ] **Step 4: Controller, route, permission**

Create `app/Http/Controllers/PlayerChangeController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Services\Finance\PlayerChangeLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Settle the change the club owes a player (spec 2026-12-18, P5). Finance → add. */
class PlayerChangeController extends Controller
{
    public function __construct(private readonly PlayerChangeLedger $ledger) {}

    public function giveBack(Request $request, Player $player): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'finance_account_id' => ['nullable', 'integer', Rule::exists('finance_accounts', 'id')->where('is_active', true)],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->ledger->giveBack(
            $player,
            (float) $validated['amount'],
            isset($validated['finance_account_id']) ? (int) $validated['finance_account_id'] : null,
            $validated['description'] ?? null,
            $request->user(),
        );

        return redirect()->route('players.show', $player)->with('success', 'flash.change_given_back');
    }
}
```

In `routes/web.php` replace:

```php
use App\Http\Controllers\PlayerTransactionController;
```

with:

```php
use App\Http\Controllers\PlayerChangeController;
use App\Http\Controllers\PlayerTransactionController;
```

(pint re-sorts imports if needed). Then replace:

```php
    Route::post('/players/{player}/transactions/{transaction}/cancel', [PlayerTransactionController::class, 'cancel'])->name('players.transactions.cancel');
```

with:

```php
    Route::post('/players/{player}/transactions/{transaction}/cancel', [PlayerTransactionController::class, 'cancel'])->name('players.transactions.cancel');

    // Change the club owes a player (spec 2026-12-18 P5): give it back, or use it for a payment.
    Route::post('/players/{player}/change/give-back', [PlayerChangeController::class, 'giveBack'])->name('players.change.give-back');
```

In `config/permissions.php` replace:

```php
        'players.transactions.cancel' => ['transactions', 'delete'],
```

with:

```php
        'players.transactions.cancel' => ['transactions', 'delete'],
        // Settling change owed to a player moves caisse money: Finance → add.
        'players.change.give-back' => ['finance', 'add'],
```

- [ ] **Step 5: Messages**

In `lang/en/validation.php` replace:

```php
    'coach_payment_type_locked' => "A coach payment uses this expense, so it stays an expense. Cancel, then pay again from the coach's page.",
```

with:

```php
    'coach_payment_type_locked' => "A coach payment uses this expense, so it stays an expense. Cancel, then pay again from the coach's page.",
    'change_none_open' => 'This player has no change owed to settle.',
    'change_amount_too_high' => 'The amount is more than the change owed (at most :max).',
```

In `lang/ar/validation.php` replace:

```php
    'coach_payment_type_locked' => 'هذا المصروف مرتبط بدفعة لمدرب ويبقى مصروفًا. ألغِ العملية وادفع من جديد من صفحة المدرب.',
```

with:

```php
    'coach_payment_type_locked' => 'هذا المصروف مرتبط بدفعة لمدرب ويبقى مصروفًا. ألغِ العملية وادفع من جديد من صفحة المدرب.',
    'change_none_open' => 'لا يوجد باقٍ مستحق لهذا اللاعب.',
    'change_amount_too_high' => 'المبلغ أكبر من الباقي المستحق (على الأكثر :max).',
```

In `lang/fr/validation.php` replace:

```php
    'coach_payment_type_locked' => "Un paiement d'entraîneur utilise cette dépense : elle reste une dépense. Annulez et payez à nouveau depuis la page de l'entraîneur.",
```

with:

```php
    'coach_payment_type_locked' => "Un paiement d'entraîneur utilise cette dépense : elle reste une dépense. Annulez et payez à nouveau depuis la page de l'entraîneur.",
    'change_none_open' => "Ce joueur n'a pas de monnaie due à régler.",
    'change_amount_too_high' => 'Le montant dépasse la monnaie due (au plus :max).',
```

Write `D:\irnb-p1\p5-keys.json`:

```json
{
    "flash.change_given_back": { "ar": "سُجّل إرجاع الباقي للاعب.", "fr": "La monnaie rendue au joueur est enregistrée.", "en": "Change given back to the player recorded." }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs p5-keys.json && rm p5-keys.json && npm run i18n:check`
Expected: exit 0.

- [ ] **Step 6: Run the tests**

Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeGiveBackTest|PermissionMiddleware|RoutePermission'`
Expected: PASS. (The second and third filters pick up any route-to-permission coverage tests. If none exist, only `ChangeGiveBackTest` runs.)

- [ ] **Step 7: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Services/Finance/PlayerChangeLedger.php app/Http/Controllers/PlayerChangeController.php routes/web.php config/permissions.php lang/en/validation.php lang/ar/validation.php lang/fr/validation.php tests/Feature/ChangeOwed/ChangeGiveBackTest.php
git add app/Services/Finance/PlayerChangeLedger.php app/Http/Controllers/PlayerChangeController.php routes/web.php config/permissions.php lang/en/validation.php lang/ar/validation.php lang/fr/validation.php resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/ChangeOwed/ChangeGiveBackTest.php
git commit -m "feat(change): give the change back to the player

PlayerChangeLedger::giveBack books a change_returned expense and settles
the open lines oldest first; route players.change.give-back (Finance add).

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Use the change for a payment

**Files:**
- Modify: `app/Services/Finance/PlayerChangeLedger.php`
- Modify: `app/Http/Controllers/PlayerChangeController.php`
- Modify: `routes/web.php`, `config/permissions.php`
- Modify: `app/Models/Transaction.php` (`receiptLines`)
- Modify: `resources/js/lib/statusLabels.js`, `tests/js/statusLabels.test.mjs`
- Modify: `lang/{ar,en,fr}/validation.php`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via script)
- Create: `tests/Feature/ChangeOwed/ChangeApplyTest.php`

**Interfaces:**
- Consumes:
  - `PlayerChangeLedger` private helpers `openRows`, `assertWithinChange`, `settle`, `defaultRegisterId` (Task 4).
  - `PlayerPaymentRecorder::group(Collection $subs, Player $player, float $amount, ?string $method, ?string $description, ?int $userId, ?int $financeAccountId, ...)` (Task 2).
  - `Transaction::CHANGE_APPLIED` and `CHANGE_METHOD` (Task 1).
- Produces:
  - `PlayerChangeLedger::apply(Player $player, array $playerSubscriptionIds, float $amount, ?int $accountId, ?string $description, ?User $user): array`. It returns `list<Transaction>`: the payments first, the `change_applied` expense last, all sharing one new `payment_group`.
  - Route `POST /players/{player}/change/apply`, named `players.change.apply`, permission `['finance','add']`.
  - Request fields `player_subscription_ids[]`, `amount`, `finance_account_id`, `description`.
  - `Transaction::receiptLines()` lists only lines of the receipt's own type.
  - JS `STATUS_KEYS.payment_method.change_owed = 'change_owed'`, left out of `paymentMethodOptions()` unless it is the current value.
  - Validation keys `validation.change_more_than_due` (`:max`) and `validation.change_not_this_player`.
  - Flash `flash.change_applied`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/ChangeOwed/ChangeApplyTest.php`:

```php
<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeApplyTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    /** 500 of change (2500 paid on 2000) in a fresh caisse. @return array{0: User, 1: Player, 2: FinanceAccount} */
    private function owedPlayer(): array
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'finance_account_id' => $caisse->id])
            ->assertSessionHasNoErrors();

        return [$admin, $player->fresh(), $caisse];
    }

    private function apply(User $user, Player $player, array $data)
    {
        return $this->actingAs($user)->post(route('players.change.apply', $player), $data);
    }

    #[Test]
    public function the_change_pays_the_ticked_line_with_no_new_cash(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $next = $this->changeDebt($player, 'Next season', 800);

        $this->apply($admin, $player, ['player_subscription_ids' => [$next->id], 'amount' => 500, 'finance_account_id' => $caisse->id])
            ->assertRedirect(route('players.show', $player))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'flash.change_applied');

        $payment = Transaction::where('player_subscription_id', $next->id)->sole();
        $this->assertSame('income', $payment->transaction_type);
        $this->assertSame('subscription', $payment->category);
        $this->assertSame(Transaction::CHANGE_METHOD, $payment->payment_method);
        $this->assertSame(500.0, (float) $payment->amount);

        $expense = Transaction::where('category', 'change_applied')->sole();
        $this->assertSame('expense', $expense->transaction_type);
        $this->assertSame(500.0, (float) $expense->amount);
        $this->assertEquals($caisse->id, $expense->finance_account_id);
        $this->assertEquals($caisse->id, $payment->finance_account_id);
        $this->assertNotNull($payment->payment_group);
        $this->assertSame($payment->payment_group, $expense->payment_group);

        $settlement = PlayerChangeSettlement::sole();
        $this->assertSame(PlayerChangeSettlement::APPLIED, $settlement->kind);
        $this->assertEquals($expense->id, $settlement->transaction_id);
        $this->assertEquals($payment->id, $settlement->applied_transaction_id);
        $this->assertSame(PlayerChangeOwed::SETTLED, PlayerChangeOwed::sole()->status);

        $this->assertSame(500.0, (float) $next->fresh()->amount_paid);
        $this->assertSame(300.0, (float) $player->fresh()->outstanding_debt);
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
        // Net cash zero: the caisse still holds what was paid at first.
        $this->assertSame(2500.0, (float) $caisse->fresh()->current_balance);
        // The receipt of the payment lists the payment, not the expense.
        $this->assertSame([$payment->id], $payment->receiptLines()->pluck('id')->all());
    }

    #[Test]
    public function the_change_pays_lines_in_the_order_ticked(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $a = $this->changeDebt($player, 'A', 300);
        $b = $this->changeDebt($player, 'B', 300);

        $this->apply($admin, $player, ['player_subscription_ids' => [$b->id, $a->id], 'amount' => 400, 'finance_account_id' => $caisse->id])
            ->assertSessionHasNoErrors();

        $this->assertSame(300.0, (float) $b->fresh()->amount_paid);
        $this->assertSame(100.0, (float) $a->fresh()->amount_paid);
        $this->assertSame(100.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function more_than_the_ticked_lines_owe_is_refused(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $small = $this->changeDebt($player, 'Small', 300);

        $this->apply($admin, $player, ['player_subscription_ids' => [$small->id], 'amount' => 500, 'finance_account_id' => $caisse->id])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, Transaction::where('category', 'change_applied')->count());
    }

    #[Test]
    public function more_than_the_change_is_refused(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $big = $this->changeDebt($player, 'Big', 800);

        $this->apply($admin, $player, ['player_subscription_ids' => [$big->id], 'amount' => 600, 'finance_account_id' => $caisse->id])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0.0, (float) $big->fresh()->amount_paid);
    }

    #[Test]
    public function another_players_line_is_refused(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $other = $this->changeDebt($this->changePlayer(), 'Not his', 800);

        $this->apply($admin, $player, ['player_subscription_ids' => [$other->id], 'amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertSessionHasErrors('player_subscription_ids');

        $this->assertSame(0.0, (float) $other->fresh()->amount_paid);
    }

    #[Test]
    public function finance_add_is_required(): void
    {
        [, $player, $caisse] = $this->owedPlayer();
        $next = $this->changeDebt($player, 'Next', 800);
        $clerk = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => ['view'], 'transactions' => ['view', 'add']]])->id,
        ]);

        $this->apply($clerk, $player, ['player_subscription_ids' => [$next->id], 'amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertForbidden();
    }
}
```

Append to `tests/js/statusLabels.test.mjs`:

```js
test('change owed is a payment method label but never offered in a form', async () => {
    const { paymentMethodOptions, STATUS_KEYS } = await import('../../resources/js/lib/statusLabels.js');
    assert.equal(STATUS_KEYS.payment_method.change_owed, 'change_owed');
    assert.ok(!paymentMethodOptions().includes('change_owed'));
    assert.deepEqual(paymentMethodOptions('change_owed').at(-1), 'change_owed');
});
```

(`STATUS_KEYS` is already exported: `export const STATUS_KEYS = {` at line 9 of `statusLabels.js`.)

- [ ] **Step 2: Run them to see them fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeApplyTest`
Expected: FAIL with `Route [players.change.apply] not defined.`
Run: `cd /d/irnb-p1 && npm run test:js`
Expected: the new test fails (`change_owed` is not in `STATUS_KEYS.payment_method`).

- [ ] **Step 3: `apply()` in the ledger**

In `app/Services/Finance/PlayerChangeLedger.php` add these imports after `use App\Models\PlayerChangeSettlement;`:

```php
use App\Models\PlayerSubscription;
```

and after `use Illuminate\Support\Facades\DB;`:

```php
use Illuminate\Support\Str;
```

Then insert this method right after `giveBack()` (before `public static function cents`):

```php
    /**
     * Pay the player's own obligations with their change, in the order given:
     * subscription/debt payments with method «change owed», and a
     * change_applied expense of the same amount, same caisse, same new group.
     * Net cash zero.
     *
     * @param  list<int>  $playerSubscriptionIds
     * @return list<Transaction> the payments, then the change_applied expense
     */
    public function apply(Player $player, array $playerSubscriptionIds, float $amount, ?int $accountId, ?string $description, ?User $user): array
    {
        $created = DB::transaction(function () use ($player, $playerSubscriptionIds, $amount, $accountId, $description, $user) {
            $rows = $this->openRows($player);
            $this->assertWithinChange($rows, $amount);

            $byId = PlayerSubscription::whereIn('id', $playerSubscriptionIds)->get()->keyBy('id');
            $subs = collect($playerSubscriptionIds)
                ->map(fn ($id) => $byId->get((int) $id))
                ->filter()
                ->unique('id')
                ->values();
            if ($subs->contains(fn (PlayerSubscription $sub) => (int) $sub->player_id !== (int) $player->id)) {
                throw ValidationException::withMessages(['player_subscription_ids' => __('validation.change_not_this_player')]);
            }

            $subs = $subs->filter(fn (PlayerSubscription $sub) => (float) $sub->remaining_amount > 0)->values();
            $due = round((float) $subs->sum(fn (PlayerSubscription $sub) => (float) $sub->remaining_amount), 2);
            if ($subs->isEmpty() || self::cents($amount) > self::cents($due)) {
                throw ValidationException::withMessages([
                    'amount' => __('validation.change_more_than_due', ['max' => number_format($due, 2)]),
                ]);
            }

            $accountId ??= $this->defaultRegisterId($player);
            $amount = round($amount, 2);
            // amount ≤ due: group() leaves no surplus.
            $payments = $this->payments->group($subs, $player, $amount, Transaction::CHANGE_METHOD, $description, $user?->id, $accountId);

            $expense = Transaction::create([
                'amount' => $amount,
                'transaction_date' => now(),
                'transaction_type' => 'expense',
                'category' => Transaction::CHANGE_APPLIED,
                'description' => $description,
                'payment_method' => Transaction::CHANGE_METHOD,
                'related_entity_type' => 'Player',
                'related_entity_id' => $player->id,
                'recorded_by_user_id' => $user?->id,
                'finance_account_id' => $accountId,
                'status' => 'Paid',
            ]);

            // One group for the pair: cancelling either side cancels both (TransactionCanceller).
            Transaction::whereKey([...array_map(fn (Transaction $t) => $t->id, $payments), $expense->id])
                ->update(['payment_group' => (string) Str::uuid()]);

            $this->settle($rows, $amount, PlayerChangeSettlement::APPLIED, $expense->id, $payments[0]->id, $user);

            ActivityRecorder::record($user, ActivityAction::PAYMENT_RECORDED, $payments[0], ['amount' => $amount]);

            return [...$payments, $expense];
        });

        $this->debts->forPlayer($player);

        return $created;
    }
```

- [ ] **Step 4: Controller action, route, permission**

In `app/Http/Controllers/PlayerChangeController.php` add after `giveBack()`:

```php
    public function apply(Request $request, Player $player): RedirectResponse
    {
        $validated = $request->validate([
            // In the order the change pays them.
            'player_subscription_ids' => ['required', 'array', 'min:1', 'max:50'],
            'player_subscription_ids.*' => ['integer', 'distinct', 'exists:player_subscriptions,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'finance_account_id' => ['nullable', 'integer', Rule::exists('finance_accounts', 'id')->where('is_active', true)],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->ledger->apply(
            $player,
            array_map('intval', $validated['player_subscription_ids']),
            (float) $validated['amount'],
            isset($validated['finance_account_id']) ? (int) $validated['finance_account_id'] : null,
            $validated['description'] ?? null,
            $request->user(),
        );

        return redirect()->route('players.show', $player)->with('success', 'flash.change_applied');
    }
```

In `routes/web.php` replace:

```php
    Route::post('/players/{player}/change/give-back', [PlayerChangeController::class, 'giveBack'])->name('players.change.give-back');
```

with:

```php
    Route::post('/players/{player}/change/give-back', [PlayerChangeController::class, 'giveBack'])->name('players.change.give-back');
    Route::post('/players/{player}/change/apply', [PlayerChangeController::class, 'apply'])->name('players.change.apply');
```

In `config/permissions.php` replace:

```php
        'players.change.give-back' => ['finance', 'add'],
```

with:

```php
        'players.change.give-back' => ['finance', 'add'],
        'players.change.apply' => ['finance', 'add'],
```

- [ ] **Step 5: A receipt prints only its own side of the books**

In `app/Models/Transaction.php` replace:

```php
            ->where('payment_group', $this->payment_group)
            ->where('archived', (bool) $this->archived)
```

with:

```php
            ->where('payment_group', $this->payment_group)
            ->where('archived', (bool) $this->archived)
            // A payment made with change shares its group with the change_applied expense: not printed.
            ->where('transaction_type', $this->transaction_type)
```

- [ ] **Step 6: Payment method label in JS**

In `resources/js/lib/statusLabels.js` replace:

```js
    payment_method: { cash: 'cash', bank: 'bank_transfer', ccp: 'ccp', baridimob: 'baridimob', cheque: 'cheque', other: 'other' },
```

with:

```js
    // change_owed: a payment made with change the club owed the player (never offered in a form).
    payment_method: { cash: 'cash', bank: 'bank_transfer', ccp: 'ccp', baridimob: 'baridimob', cheque: 'cheque', other: 'other', change_owed: 'change_owed' },
```

and replace:

```js
    const codes = Object.keys(STATUS_KEYS.payment_method);
```

with:

```js
    const codes = Object.keys(STATUS_KEYS.payment_method).filter((code) => code !== 'change_owed');
```

- [ ] **Step 7: Messages**

In `lang/en/validation.php` replace:

```php
    'change_amount_too_high' => 'The amount is more than the change owed (at most :max).',
```

with:

```php
    'change_amount_too_high' => 'The amount is more than the change owed (at most :max).',
    'change_more_than_due' => 'The amount is more than what the ticked lines owe (at most :max).',
    'change_not_this_player' => "These lines are not this player's.",
```

In `lang/ar/validation.php` replace:

```php
    'change_amount_too_high' => 'المبلغ أكبر من الباقي المستحق (على الأكثر :max).',
```

with:

```php
    'change_amount_too_high' => 'المبلغ أكبر من الباقي المستحق (على الأكثر :max).',
    'change_more_than_due' => 'المبلغ أكبر مما على السطور المختارة (على الأكثر :max).',
    'change_not_this_player' => 'هذه السطور ليست لهذا اللاعب.',
```

In `lang/fr/validation.php` replace:

```php
    'change_amount_too_high' => 'Le montant dépasse la monnaie due (au plus :max).',
```

with:

```php
    'change_amount_too_high' => 'Le montant dépasse la monnaie due (au plus :max).',
    'change_more_than_due' => 'Le montant dépasse ce que doivent les lignes cochées (au plus :max).',
    'change_not_this_player' => 'Ces lignes ne sont pas à ce joueur.',
```

Write `D:\irnb-p1\p5-keys.json`:

```json
{
    "flash.change_applied": { "ar": "استُعمل الباقي في الدفع.", "fr": "La monnaie a servi au paiement.", "en": "The change was used for the payment." }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs p5-keys.json && rm p5-keys.json && npm run i18n:check`
Expected: exit 0. (`i18n:check` also checks that the new `STATUS_KEYS` value `change_owed` exists. Task 1 added it.)

- [ ] **Step 8: Run the tests**

Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeApplyTest|ChangeGiveBackTest|ReceiptPrintTest|MultiSubscriptionPaymentTest'`
Expected: PASS.
Run: `cd /d/irnb-p1 && npm run test:js`
Expected: all `node --test` tests pass (`# fail 0`).

- [ ] **Step 9: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Services/Finance/PlayerChangeLedger.php app/Http/Controllers/PlayerChangeController.php routes/web.php config/permissions.php app/Models/Transaction.php lang/en/validation.php lang/ar/validation.php lang/fr/validation.php tests/Feature/ChangeOwed/ChangeApplyTest.php
git add app/Services/Finance/PlayerChangeLedger.php app/Http/Controllers/PlayerChangeController.php routes/web.php config/permissions.php app/Models/Transaction.php resources/js/lib/statusLabels.js tests/js/statusLabels.test.mjs lang/en/validation.php lang/ar/validation.php lang/fr/validation.php resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/ChangeOwed/ChangeApplyTest.php
git commit -m "feat(change): use the change to pay subscriptions and debts

Payments with method change_owed plus a change_applied expense in one
group, same caisse; net cash zero. Receipts print one side of the books.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: Cancel rules and edit locks

**Files:**
- Modify: `app/Services/Finance/PlayerChangeLedger.php`
- Modify: `app/Services/Finance/TransactionCanceller.php` (full replacement)
- Modify: `app/Http/Controllers/TransactionController.php`
- Modify: `app/Models/Transaction.php` (`copyLockedIds`)
- Modify: `resources/js/Pages/Transactions/Partials/TransactionForm.vue`
- Modify: `lang/{ar,en,fr}/validation.php`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via script)
- Create: `tests/Feature/ChangeOwed/ChangeCancelTest.php`

**Interfaces:**
- Consumes: `PlayerChangeLedger` (Tasks 4–5), `Transaction::isChangeLocked()` (Task 1).
- Produces:
  - `PlayerChangeLedger::cancelRefusal(Transaction $transaction): ?string`, a translated message or null.
  - `PlayerChangeLedger::release(Transaction $transaction): Collection<int, Transaction>`. It undoes the ledger effect and returns the live lines that must be cancelled with this one.
  - `TransactionCanceller` constructor gains `PlayerChangeLedger $change`. Its `cancel`, `cancelMany`, `replace` and `replacePlayerPayment` signatures are unchanged.
  - `TransactionController::moneyLock()` can return `'change'`.
  - Flash `flash.transaction_locked_change`; UI key `tx.locked_by_change`.
  - Validation keys `validation.change_owed_settled` and `validation.change_line_locked`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/ChangeOwed/ChangeCancelTest.php`:

```php
<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\PlayerChangeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeCancelTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    private User $admin;

    private Player $player;

    private FinanceAccount $caisse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // 500 of change: 2500 paid on a 2000 debt.
        $this->admin = $this->changeAdmin();
        $this->player = $this->changePlayer();
        $this->caisse = $this->changeCaisse();
        $debt = $this->changeDebt($this->player, 'Season', 2000);
        $this->payWithSurplus($this->admin, $this->player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'finance_account_id' => $this->caisse->id])
            ->assertSessionHasNoErrors();
    }

    private function changeLine(): Transaction
    {
        return Transaction::where('category', 'change_owed')->sole();
    }

    private function cancelOnPlayerPage(Transaction $transaction)
    {
        return $this->actingAs($this->admin)->post(route('players.transactions.cancel', [$this->player, $transaction]), ['reason' => 'Mistake']);
    }

    private function giveBack(float $amount): Transaction
    {
        return app(PlayerChangeLedger::class)->giveBack($this->player, $amount, $this->caisse->id, null, $this->admin);
    }

    /** @return list<Transaction> */
    private function applyTo(PlayerSubscription $sub, float $amount): array
    {
        return app(PlayerChangeLedger::class)->apply($this->player, [$sub->id], $amount, $this->caisse->id, null, $this->admin);
    }

    #[Test]
    public function cancelling_unsettled_change_cancels_the_change_row(): void
    {
        $this->cancelOnPlayerPage($this->changeLine())->assertSessionHasNoErrors();

        $this->assertTrue((bool) $this->changeLine()->archived);
        $this->assertSame(PlayerChangeOwed::CANCELLED, PlayerChangeOwed::sole()->status);
        $this->assertSame(0.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2000.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function change_already_given_back_cannot_be_cancelled(): void
    {
        $this->giveBack(100);

        $this->cancelOnPlayerPage($this->changeLine())->assertSessionHasErrors('reason');

        $this->assertFalse((bool) $this->changeLine()->archived);
        $this->assertSame(PlayerChangeOwed::OPEN, PlayerChangeOwed::sole()->status);
    }

    #[Test]
    public function cancelling_a_give_back_reopens_the_change(): void
    {
        $expense = $this->giveBack(500);
        $this->assertSame(PlayerChangeOwed::SETTLED, PlayerChangeOwed::sole()->status);

        $this->cancelOnPlayerPage($expense)->assertSessionHasNoErrors();

        $this->assertSame(0, PlayerChangeSettlement::count());
        $this->assertSame(PlayerChangeOwed::OPEN, PlayerChangeOwed::sole()->status);
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2500.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function cancelling_a_payment_made_with_change_cancels_its_expense_too(): void
    {
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment, $expense] = $this->applyTo($next, 500);

        $this->cancelOnPlayerPage($payment)->assertSessionHasNoErrors();

        $this->assertTrue((bool) $payment->fresh()->archived);
        $this->assertTrue((bool) $expense->fresh()->archived);
        $this->assertSame(0, PlayerChangeSettlement::count());
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(0.0, (float) $next->fresh()->amount_paid);
        $this->assertSame(800.0, (float) $this->player->fresh()->outstanding_debt);
        $this->assertSame(2500.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function cancelling_the_change_applied_expense_cancels_the_payment_too(): void
    {
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment, $expense] = $this->applyTo($next, 500);

        $this->actingAs($this->admin)->post(route('transactions.cancel', $expense), ['reason' => 'Mistake'])
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) $payment->fresh()->archived);
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
    }

    #[Test]
    public function bulk_cancel_skips_settled_change_and_takes_pairs_together(): void
    {
        $this->giveBack(100);
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment, $expense] = $this->applyTo($next, 200);

        $this->actingAs($this->admin)->post(route('transactions.bulkCancel'), [
            'ids' => [$this->changeLine()->id, $payment->id],
            'reason' => 'Bulk',
        ]);

        $this->assertFalse((bool) $this->changeLine()->archived, 'settled change is refused');
        $this->assertTrue((bool) $payment->fresh()->archived);
        $this->assertTrue((bool) $expense->fresh()->archived, 'the pair leaves together');
        $this->assertSame(400.0, (float) $this->player->fresh()->change_owed);
    }

    #[Test]
    public function a_payment_made_with_change_cannot_be_edited_on_the_player_page(): void
    {
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment] = $this->applyTo($next, 500);

        $this->actingAs($this->admin)->put(route('players.transactions.update', [$this->player, $payment]), ['amount' => 300])
            ->assertSessionHasErrors('amount');

        $this->assertFalse((bool) $payment->fresh()->archived);
    }

    #[Test]
    public function the_transactions_page_locks_change_lines(): void
    {
        $line = $this->changeLine();

        $this->actingAs($this->admin)->get(route('transactions.edit', $line))
            ->assertInertia(fn (Assert $page) => $page->where('moneyLock', 'change'));

        $this->actingAs($this->admin)->get(route('transactions.correct', $line))
            ->assertRedirect(route('transactions.show', $line))
            ->assertSessionHas('error', 'flash.transaction_locked_change');

        $this->assertArrayHasKey($line->id, Transaction::copyLockedIds([$line->id]));
    }
}
```

- [ ] **Step 2: Run it to see it fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeCancelTest`
Expected: FAIL. For example, `cancelling_unsettled_change_cancels_the_change_row` fails because it gets `open`, not `cancelled`, and `change_already_given_back_cannot_be_cancelled` fails with "Session is missing expected key [errors]".

- [ ] **Step 3: `cancelRefusal()` and `release()` in the ledger**

In `app/Services/Finance/PlayerChangeLedger.php`, insert before `public static function cents`:

```php
    /** Why this line cannot be cancelled now (a message), or null. */
    public function cancelRefusal(Transaction $transaction): ?string
    {
        if ($transaction->category !== Transaction::CHANGE_OWED) {
            return null;
        }

        $row = PlayerChangeOwed::where('source_transaction_id', $transaction->id)->first();

        // Change already given back or used cannot vanish with its payment.
        return $row && (float) $row->settled_amount > 0 ? __('validation.change_owed_settled') : null;
    }

    /**
     * Undo what this line did to the change ledger, just before it is
     * cancelled, and return the live lines that must be cancelled with it.
     * - the change itself: its row is cancelled (cancelRefusal() ran first);
     * - a give-back: its settlements go, the change reopens;
     * - a payment made with change or its change_applied expense: the pair
     *   leaves together, its settlements go, the change reopens.
     *
     * @return Collection<int, Transaction>
     */
    public function release(Transaction $transaction): Collection
    {
        if ($transaction->category === Transaction::CHANGE_OWED) {
            PlayerChangeOwed::where('source_transaction_id', $transaction->id)
                ->update(['status' => PlayerChangeOwed::CANCELLED, 'updated_at' => now()]);

            return collect();
        }

        if ($transaction->category === Transaction::CHANGE_RETURNED) {
            $this->dropSettlements(PlayerChangeSettlement::where('transaction_id', $transaction->id)->get());

            return collect();
        }

        if (! $transaction->isChangeLocked() || ! $transaction->payment_group) {
            return collect();
        }

        $siblings = Transaction::query()
            ->where('payment_group', $transaction->payment_group)
            ->where('archived', false)
            ->whereKeyNot($transaction->id)
            ->get();
        $expenseIds = collect([$transaction])->merge($siblings)
            ->where('category', Transaction::CHANGE_APPLIED)
            ->pluck('id');

        $this->dropSettlements(PlayerChangeSettlement::whereIn('transaction_id', $expenseIds)->get());

        return $siblings->values();
    }

    /** @param  Collection<int, PlayerChangeSettlement>  $settlements */
    private function dropSettlements(Collection $settlements): void
    {
        if ($settlements->isEmpty()) {
            return;
        }

        $rowIds = $settlements->pluck('player_change_owed_id')->unique();
        PlayerChangeSettlement::whereKey($settlements->modelKeys())->delete();
        PlayerChangeOwed::whereKey($rowIds)->get()->each->refreshSettled();
    }
```

- [ ] **Step 4: Replace `TransactionCanceller`**

Replace the whole of `app/Services/Finance/TransactionCanceller.php` with:

```php
<?php

namespace App\Services\Finance;

use App\Models\FiscalYear;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\FinanceService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The only way a transaction leaves the books: cancelled (kept, with who,
 * when and why), never deleted. A corrected copy may replace it and points
 * back at it through replaces_transaction_id. Lines of the change ledger
 * (spec 2026-12-18, P5) are only cancelled, through PlayerChangeLedger.
 */
class TransactionCanceller
{
    public function __construct(
        private readonly PlayerPaymentRecorder $payments,
        private readonly RecalculatePlayerDebtService $debts,
        private readonly FinanceService $finance,
        private readonly PlayerChangeLedger $change,
    ) {}

    public function cancel(Transaction $transaction, ?User $user, string $reason, bool $log = true, bool $refreshPlayer = true): void
    {
        $linked = DB::transaction(function () use ($transaction, $user, $reason, $log) {
            // Read again, locked: a double submit must not cancel (and replace)
            // twice, even when both requests reach this line at once (MySQL).
            if (Transaction::whereKey($transaction->id)->lockForUpdate()->value('archived')) {
                throw ValidationException::withMessages(['reason' => __('validation.transaction_already_cancelled')]);
            }

            if ($refusal = $this->change->cancelRefusal($transaction)) {
                throw ValidationException::withMessages(['reason' => $refusal]);
            }

            $linked = $this->change->release($transaction);

            $this->archive($transaction, $user, $reason, $log);
            // A payment made with change and its change_applied expense leave together.
            $linked->each(fn (Transaction $other) => $this->archive($other, $user, $reason, $log));

            return $linked;
        });

        // Rows tied to a subscription are covered by the observer; a payment on
        // the player alone (debt, donation, change) only moves the player here.
        if ($refreshPlayer) {
            $this->refreshPlayers([$transaction, ...$linked->all()]);
        }
    }

    /** Archive one row; the observer locks closed seasons and recomputes balances and debt. */
    private function archive(Transaction $transaction, ?User $user, string $reason, bool $log): void
    {
        $transaction->update([
            'archived' => true,
            'cancelled_at' => now(),
            'cancelled_by' => $user?->id,
            'cancel_reason' => $reason,
        ]);

        if ($log) {
            // No free text in the log: the reason stays on the row.
            ActivityRecorder::record($user, ActivityAction::TRANSACTION_CANCELLED, $transaction, [
                'amount' => (float) $transaction->amount,
            ]);
        }
    }

    /**
     * Recompute the debt and change of each distinct player the given rows belong to.
     *
     * @param  iterable<Transaction>  $transactions
     */
    private function refreshPlayers(iterable $transactions): void
    {
        $ids = collect($transactions)
            ->filter(fn (Transaction $tx) => $tx->related_entity_type === 'Player' && $tx->related_entity_id)
            ->pluck('related_entity_id')
            ->unique();

        Player::whereIn('id', $ids)->get()->each(fn (Player $player) => $this->debts->forPlayer($player));
    }

    /**
     * Cancel several at once. Rows in a closed season, and change already
     * given back or used, are skipped and counted rather than failing the
     * batch; already-cancelled ones are ignored. A change pair leaves whole.
     *
     * @param  list<int>  $ids
     * @return array{0: int, 1: int} [cancelled, skipped]
     */
    public function cancelMany(array $ids, ?User $user, string $reason): array
    {
        $transactions = Transaction::whereIn('id', $ids)->where('archived', false)->get();
        $closedYears = FiscalYear::where('status', 'closed')
            ->whereIn('year', $transactions->pluck('fiscal_year')->filter()->unique())
            ->pluck('year')
            ->all();
        [$skipped, $cancellable] = $transactions->partition(fn (Transaction $tx) => in_array((int) $tx->fiscal_year, $closedYears, true));
        [$refused, $cancellable] = $cancellable->partition(fn (Transaction $tx) => $this->change->cancelRefusal($tx) !== null);

        $cancellable = DB::transaction(function () use ($cancellable, $user, $reason) {
            // Read again, locked: a row another request cancelled meanwhile is
            // left alone (no second reason, no second log entry).
            $live = Transaction::whereKey($cancellable->modelKeys())->where('archived', false)
                ->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $cancellable = $cancellable->filter(fn (Transaction $tx) => in_array((int) $tx->id, $live, true))->values();

            // The change ledger undoes its part; a change pair joins the batch whole.
            $linked = $cancellable->flatMap(fn (Transaction $tx) => $this->change->release($tx)->all());
            $cancellable = (new EloquentCollection([...$cancellable->all(), ...$linked->all()]))->unique('id')->values();

            // One query instead of one observer round per row; totals are
            // recomputed once below.
            Transaction::whereKey($cancellable->modelKeys())->where('archived', false)->update([
                'archived' => true,
                'cancelled_at' => now(),
                'cancelled_by' => $user?->id,
                'cancel_reason' => $reason,
            ]);

            foreach ($cancellable as $transaction) {
                ActivityRecorder::record($user, ActivityAction::TRANSACTION_CANCELLED, $transaction, [
                    'amount' => (float) $transaction->amount,
                ]);
            }

            $this->finance->recomputeAccountBalances();
            FiscalYear::whereIn('id', $cancellable->pluck('fiscal_year_id')->filter()->unique())
                ->get()
                ->each(fn (FiscalYear $year) => $this->finance->recomputeYear($year));
            PlayerSubscription::whereIn('id', $cancellable->pluck('player_subscription_id')->filter()->unique())
                ->get()
                ->each(fn (PlayerSubscription $sub) => $this->debts->forSubscription($sub));

            return $cancellable;
        });

        $this->refreshPlayers($cancellable);

        return [$cancellable->count(), $skipped->count() + $refused->count()];
    }

    /** Cancel a general transaction and record its corrected copy, in one go. */
    public function replace(Transaction $original, array $attributes, ?User $user, string $reason): Transaction
    {
        $this->assertNotChangeLocked($original);

        return DB::transaction(function () use ($original, $attributes, $user, $reason) {
            $this->cancel($original, $user, $reason);

            // No new file chosen: the copy keeps the original's receipt.
            if (empty($attributes['receipt_filename'])) {
                $attributes['receipt_filename'] = $original->receipt_filename;
                $attributes['receipt_url'] = $original->getRawOriginal('receipt_url');
            }

            $copy = Transaction::create([
                ...$attributes,
                'recorded_by_user_id' => $user?->id,
                'replaces_transaction_id' => $original->id,
                'payment_group' => $original->payment_group,
            ]);

            ActivityRecorder::record($user, ActivityAction::TRANSACTION_RECORDED, $copy, [
                'amount' => (float) $copy->amount,
                'type' => $copy->transaction_type,
            ]);

            return $copy;
        });
    }

    /**
     * Cancel a player payment and record its correction through the payment
     * paths, so the subscription split and the debt stay right.
     *
     * @param  array{amount: float|string, payment_method?: ?string, description?: ?string, finance_account_id?: int|string|null, transaction_date?: ?string}  $copy
     * @return list<Transaction>
     */
    public function replacePlayerPayment(Transaction $original, Player $player, array $copy, ?User $user, string $reason): array
    {
        $this->assertNotChangeLocked($original);

        // The payment paths only write player income: an expense or a general
        // row linked to a player would come back as income (the Correct page fixes those).
        if (! $original->is_player_payment) {
            throw new InvalidArgumentException("Transaction #{$original->id} is not a player payment.");
        }

        $created = DB::transaction(function () use ($original, $player, $copy, $user, $reason) {
            // One event for the edit (PAYMENT_EDITED below), not a cancellation plus a new payment.
            $this->cancel($original, $user, $reason, log: false, refreshPlayer: false);

            $amount = (float) $copy['amount'];
            $method = $copy['payment_method'] ?? null;
            $description = $copy['description'] ?? null;
            $userId = $user?->id;
            $accountId = ! empty($copy['finance_account_id']) ? (int) $copy['finance_account_id'] : $original->finance_account_id;
            // The correction keeps the day the money came in, unless the form changed it.
            $date = ! empty($copy['transaction_date']) ? Carbon::parse($copy['transaction_date']) : $original->transaction_date;

            if ($original->category === 'subscription' && $original->player_subscription_id) {
                $sub = PlayerSubscription::find($original->player_subscription_id);
                // amount_paid was recomputed (minus the cancelled row) by the observer.
                $created = $sub
                    ? $this->payments->subscription($sub->refresh(), $player, $amount, $method, $description, $userId, $accountId, $date)
                    : [];
            } elseif ($original->category === 'debt_payment' && ! $original->player_subscription_id) {
                $created = $this->payments->debt($player, $amount, $method, $description, $userId, $accountId, $date);
            } else {
                $created = [$this->payments->playerLevel($player, $original->category, $amount, $method, $description, $userId, $accountId, $date)];
            }

            if ($created !== []) {
                $link = ['replaces_transaction_id' => $original->id];
                // Only a real group: an original paid alone must not wipe the
                // group a split correction has just given its new rows.
                if ($original->payment_group) {
                    $link['payment_group'] = $original->payment_group;
                }
                Transaction::whereKey(array_map(fn (Transaction $t) => $t->id, $created))->update($link);

                ActivityRecorder::record($user, ActivityAction::PAYMENT_EDITED, $created[0], [
                    'amount' => round(array_sum(array_map(fn (Transaction $t) => (float) $t->amount, $created)), 2),
                ]);
            }

            return $created;
        });

        $this->debts->forPlayer($player);

        return $created;
    }

    /** A change line is paired by the ledger: cancel it, never copy or edit its money. */
    private function assertNotChangeLocked(Transaction $transaction): void
    {
        if ($transaction->isChangeLocked()) {
            throw ValidationException::withMessages(['amount' => __('validation.change_line_locked')]);
        }
    }
}
```

- [ ] **Step 5: Lock change lines on the Transactions page**

In `app/Http/Controllers/TransactionController.php`:

Replace:

```php
        unset($validated['receipt']);
        $this->assertCoachPaymentKept($transaction, $validated);
```

with:

```php
        unset($validated['receipt']);
        // A change line stays with its player, caisse and method: the change ledger pairs them.
        if ($transaction->isChangeLocked()) {
            unset($validated['related_entity_type'], $validated['related_entity_id'], $validated['finance_account_id'], $validated['payment_method']);
        }
        $this->assertCoachPaymentKept($transaction, $validated);
```

Replace:

```php
    private function copyRefusal(Transaction $transaction): string|array|null
    {
        return $transaction->is_player_payment
```

with:

```php
    private function copyRefusal(Transaction $transaction): string|array|null
    {
        if ($transaction->isChangeLocked()) {
            return 'flash.transaction_locked_change';
        }

        return $transaction->is_player_payment
```

Replace:

```php
            'equipment' => 'flash.transaction_locked_equipment',
            default => null,
```

with:

```php
            'equipment' => 'flash.transaction_locked_equipment',
            'change' => 'flash.transaction_locked_change',
            default => null,
```

Replace:

```php
    /** Which module holds this expense by its id, besides a coach payment: 'payment_order', 'equipment' or null. */
    private function moneyLock(Transaction $transaction): ?string
    {
        return match (true) {
```

with:

```php
    /** Which module holds this row, besides a coach payment: 'change', 'payment_order', 'equipment' or null. */
    private function moneyLock(Transaction $transaction): ?string
    {
        return match (true) {
            $transaction->isChangeLocked() => 'change',
```

In `app/Models/Transaction.php` (`copyLockedIds`), replace:

```php
            ->merge(EquipmentItem::whereIn('purchase_transaction_id', $ids)->pluck('purchase_transaction_id'))
```

with:

```php
            ->merge(EquipmentItem::whereIn('purchase_transaction_id', $ids)->pluck('purchase_transaction_id'))
            // Change ledger lines (spec 2026-12-18, P5): the ledger pairs them.
            ->merge(static::whereIn('id', $ids)
                ->where(fn ($q) => $q->whereIn('category', self::CHANGE_CATEGORIES)->orWhere('payment_method', self::CHANGE_METHOD))
                ->pluck('id'))
```

In `resources/js/Pages/Transactions/Partials/TransactionForm.vue` replace:

```js
const lockHint = computed(() => ({ payment_order: 'tx.locked_by_payment_order', equipment: 'tx.locked_by_equipment' })[props.moneyLock] || null);
```

with:

```js
const lockHint = computed(() => ({ payment_order: 'tx.locked_by_payment_order', equipment: 'tx.locked_by_equipment', change: 'tx.locked_by_change' })[props.moneyLock] || null);
```

- [ ] **Step 6: Messages**

In `lang/en/validation.php` replace:

```php
    'change_not_this_player' => "These lines are not this player's.",
```

with:

```php
    'change_not_this_player' => "These lines are not this player's.",
    'change_owed_settled' => 'Part of this change was already given back or used. Cancel that first.',
    'change_line_locked' => 'This line is part of change owed to a player: it can only be cancelled.',
```

In `lang/ar/validation.php` replace:

```php
    'change_not_this_player' => 'هذه السطور ليست لهذا اللاعب.',
```

with:

```php
    'change_not_this_player' => 'هذه السطور ليست لهذا اللاعب.',
    'change_owed_settled' => 'جزء من هذا الباقي أُرجع أو استُعمل. ألغِ ذلك أولًا.',
    'change_line_locked' => 'هذا السطر جزء من باقٍ مستحق للاعب: يمكن إلغاؤه فقط.',
```

In `lang/fr/validation.php` replace:

```php
    'change_not_this_player' => 'Ces lignes ne sont pas à ce joueur.',
```

with:

```php
    'change_not_this_player' => 'Ces lignes ne sont pas à ce joueur.',
    'change_owed_settled' => "Une partie de cette monnaie a déjà été rendue ou utilisée. Annulez cela d'abord.",
    'change_line_locked' => 'Cette ligne fait partie de la monnaie due à un joueur : elle peut seulement être annulée.',
```

Write `D:\irnb-p1\p5-keys.json`:

```json
{
    "flash.transaction_locked_change": { "ar": "هذه المعاملة جزء من باقٍ مستحق للاعب: لا يتغيّر مبلغها ولا نوعها ولا فئتها ولا تُصحَّح بنسخة. يمكن إلغاؤها فقط.", "fr": "Cette transaction fait partie de la monnaie due à un joueur : son montant, son type et sa catégorie ne changent pas et elle ne reçoit pas de copie corrigée. Elle peut seulement être annulée.", "en": "This transaction is part of change owed to a player: its amount, type and category don't change and it gets no corrected copy. It can only be cancelled." },
    "tx.locked_by_change": { "ar": "مقفل: جزء من باقٍ مستحق للاعب. يمكن إلغاء المعاملة فقط.", "fr": "Verrouillé : fait partie de la monnaie due à un joueur. La transaction peut seulement être annulée.", "en": "Locked: part of change owed to a player. The transaction can only be cancelled." }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs p5-keys.json && rm p5-keys.json && npm run i18n:check && npm run build`
Expected: exit 0 and `✓ built in …`.

- [ ] **Step 7: Run the cancel and transaction tests**

Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeCancelTest|ChangeApplyTest|ChangeGiveBackTest|TransactionCancel|TransactionCorrection|TransactionHistory|TransactionCancelRoutesTest|ClosedSeasonLockTest|CoachLedgerTest|PaymentOrder|Equipment.*Expense'`
Expected: PASS.

- [ ] **Step 8: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Services/Finance/PlayerChangeLedger.php app/Services/Finance/TransactionCanceller.php app/Http/Controllers/TransactionController.php app/Models/Transaction.php lang/en/validation.php lang/ar/validation.php lang/fr/validation.php tests/Feature/ChangeOwed/ChangeCancelTest.php
git add app/Services/Finance/PlayerChangeLedger.php app/Services/Finance/TransactionCanceller.php app/Http/Controllers/TransactionController.php app/Models/Transaction.php resources/js/Pages/Transactions/Partials/TransactionForm.vue lang/en/validation.php lang/ar/validation.php lang/fr/validation.php resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/ChangeOwed/ChangeCancelTest.php
git commit -m "feat(change): cancel rules and edit locks for change lines

Settled change refuses to cancel; cancelling a give-back or a change pair
removes its settlements and reopens the change; pairs leave together, also
in bulk. Change lines are cancel-only on the Transactions page.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 7: Keep change out of income/expense KPIs (but in caisse balances)

**Files:**
- Modify: `app/Services/FinanceService.php`
- Modify: `app/Http/Controllers/FinanceController.php`
- Modify: `app/Http/Controllers/ReportController.php`
- Modify: `app/Services/LiteraryReport/Sections/FinanceSection.php`
- Modify: `app/Services/Dashboard/FinanceStats.php`
- Modify: `app/Services/Dashboard/HeroStats.php`
- Modify: `app/Services/Dashboard/OverviewStats.php`
- Modify: `app/Services/Dashboard/ModuleStats.php`
- Modify: `app/Reports/Finance/FinanceSummary.php`
- Create: `tests/Feature/ChangeOwed/ChangeOwedKpiTest.php`

**Interfaces:**
- Consumes: `Transaction::excludingChange()`, scope `countsInResults()`, `Transaction::CHANGE_CATEGORIES` (Task 1).
- Produces:
  - `FinanceService::yearTotals(int $year): array{income: float, expense: float, net: float, change: float}`, where `change` = change income − change expense.
  - Closing balance = opening + net + change.
- Left untouched on purpose (they keep the change):
  - `recomputeAccountBalances`, the HeroStats treasury tile, FinanceStats accounts and treasury;
  - CashBook, TransactionsJournal;
  - the Transactions list rows and its category/account breakdowns;
  - recent activity, BudgetVsActual (it reads active categories only, and the change categories are inactive).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/ChangeOwed/ChangeOwedKpiTest.php`:

```php
<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\FiscalYear;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Dashboard\DashboardFilters;
use App\Services\Dashboard\FinanceStats;
use App\Services\Dashboard\HeroStats;
use App\Services\Dashboard\OverviewStats;
use App\Services\FinanceService;
use App\Services\LiteraryReport\Sections\FinanceSection;
use App\Services\Pdf\PdfService;
use App\Support\FiscalPeriod;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Change owed to players is money held, not earned or spent. The fixture:
 * a 1000 donation and a 200 expense (counted), 900 of change kept and 500
 * of it given back (held). Results: income 1000, expense 200, net 800.
 * The caisse holds 1000 − 200 + 900 − 500 = 1200.
 */
class ChangeOwedKpiTest extends TestCase
{
    use RefreshDatabase;

    private FinanceAccount $caisse;

    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-05-14 10:00:00');
        $this->year = FiscalPeriod::keyForDate('2026-05-02');

        $this->caisse = FinanceAccount::create(['name' => 'KPI caisse', 'type' => 'cash', 'is_active' => true, 'currency' => 'DZD', 'opening_balance' => 0]);
        $this->entry('income', 'donation', 1000);
        $this->entry('expense', 'supplies', 200);
        $this->entry('income', 'change_owed', 900);
        $this->entry('expense', 'change_returned', 500);
    }

    private function entry(string $type, string $category, float $amount): Transaction
    {
        return Transaction::create([
            'title' => $category, 'amount' => $amount, 'transaction_date' => '2026-05-02',
            'transaction_type' => $type, 'category' => $category, 'payment_method' => 'cash', 'status' => 'Paid',
            'finance_account_id' => $this->caisse->id,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['preferred_lng' => 'en', 'email_verified_at' => now()]);
    }

    private function filters(): DashboardFilters
    {
        return DashboardFilters::fromRequest(Request::create('/dashboard', 'GET'));
    }

    #[Test]
    public function the_caisse_holds_the_change_but_the_season_does_not_count_it(): void
    {
        $this->assertSame(1200.0, (float) $this->caisse->fresh()->current_balance);

        $totals = app(FinanceService::class)->yearTotals($this->year);
        $this->assertEquals(['income' => 1000.0, 'expense' => 200.0, 'net' => 800.0, 'change' => 400.0], $totals);

        $season = FiscalYear::where('year', $this->year)->sole();
        $this->assertSame(1000.0, (float) $season->total_income);
        $this->assertSame(200.0, (float) $season->total_expense);

        $closed = app(FinanceService::class)->closeYear($season, $this->admin());
        $this->assertSame(1200.0, (float) $closed->closing_balance, 'closing = opening + net + change held');
    }

    #[Test]
    public function the_finance_page_counts_results_only(): void
    {
        $this->actingAs($this->admin())->get(route('finance.index', ['year' => $this->year]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('allTime.income', fn ($v) => (float) $v === 1000.0)
                ->where('allTime.expense', fn ($v) => (float) $v === 200.0)
                ->where('detail.income_by_category', fn ($rows) => (float) collect($rows)->sum('total') === 1000.0)
                ->where('detail.expense_by_category', fn ($rows) => (float) collect($rows)->sum('total') === 200.0));
    }

    #[Test]
    public function the_transactions_tiles_and_the_summary_report_count_results_only(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('strip', function ($strip) {
                $tiles = collect($strip)->pluck('value', 'key')->map(fn ($v) => (float) $v);

                return $tiles['tx_income'] === 1000.0 && $tiles['tx_expense'] === 200.0 && $tiles['tx_net'] === 800.0;
            }));

        $props = [];
        $this->actingAs($admin)->get(route('reports.view', ['finance', 'summary']))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });
        $kpi = collect($props['summary'])->pluck('value', 'label')->map(fn ($v) => (float) $v);
        $this->assertSame(1000.0, $kpi['reports.kpi.income']);
        $this->assertSame(200.0, $kpi['reports.kpi.expense']);
    }

    #[Test]
    public function the_dashboard_counts_results_only_and_the_treasury_keeps_the_change(): void
    {
        $summary = collect(app(FinanceStats::class)->get($this->filters())['summary'])->keyBy('key');
        $this->assertSame(600.0, (float) $summary['avg_transaction']['value']);
        $this->assertSame(200.0, (float) $summary['largest_expense']['value']);

        $hero = collect(app(HeroStats::class)->get($this->filters()))->keyBy('key');
        $this->assertSame(800.0, (float) $hero['net_cash_flow']['value']);

        $cash = app(OverviewStats::class)->get($this->filters())['cashFlow'];
        $this->assertSame(1000.0, (float) collect($cash['income'])->last());
        $this->assertSame(200.0, (float) collect($cash['expense'])->last());
    }

    #[Test]
    public function the_literary_and_financial_reports_count_results_only(): void
    {
        $section = app(FinanceSection::class)->build(CarbonImmutable::parse('2025-09-01'), CarbonImmutable::parse('2026-08-31'));
        $this->assertEquals(1000.0, $section['income']);
        $this->assertEquals(200.0, $section['expense']);

        $seen = new ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html) use ($seen) {
                $seen['html'] = $html;

                return response('%PDF-spy', 200, ['Content-Type' => 'application/pdf']);
            });
        });
        $this->actingAs($this->admin())->get(route('reports.financial', ['year' => $this->year]))->assertOk();

        $this->assertStringContainsString('1,000.00', $seen['html']);
        $this->assertStringNotContainsString('1,900.00', $seen['html']);
        $this->assertStringNotContainsString('Change owed to players', $seen['html']);
    }
}
```

- [ ] **Step 2: Run it to see it fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeOwedKpiTest`
Expected: FAIL. The totals assertion shows `income => 1900` and the `change` key is missing.

- [ ] **Step 3: Season totals and closing balance**

In `app/Services/FinanceService.php` replace:

```php
     * @return array{income: float, expense: float, net: float}
     */
    public function yearTotals(int $year): array
    {
        $base = Transaction::query()->where('archived', false)->where('fiscal_year', $year);
        $income = (float) (clone $base)->where('transaction_type', 'income')->sum('amount');
        $expense = (float) (clone $base)->where('transaction_type', 'expense')->sum('amount');

        return ['income' => $income, 'expense' => $expense, 'net' => $income - $expense];
    }
```

with:

```php
     * Change owed to players (spec 2026-12-18, P5) is money held, not earned
     * or spent: out of income and expense, but its net is in `change` so the
     * closing balance still equals the cash in the caisses.
     *
     * @return array{income: float, expense: float, net: float, change: float}
     */
    public function yearTotals(int $year): array
    {
        $base = Transaction::query()->where('archived', false)->where('fiscal_year', $year);
        $results = (clone $base)->countsInResults();
        $income = (float) (clone $results)->where('transaction_type', 'income')->sum('amount');
        $expense = (float) (clone $results)->where('transaction_type', 'expense')->sum('amount');
        $held = (clone $base)->whereIn('category', Transaction::CHANGE_CATEGORIES);
        $change = (float) (clone $held)->where('transaction_type', 'income')->sum('amount')
            - (float) (clone $held)->where('transaction_type', 'expense')->sum('amount');

        return ['income' => $income, 'expense' => $expense, 'net' => $income - $expense, 'change' => round($change, 2)];
    }
```

Replace (in `recomputeYear`):

```php
            $fiscalYear->closing_balance = (float) $fiscalYear->opening_balance + $t['net'];
```

with:

```php
            $fiscalYear->closing_balance = (float) $fiscalYear->opening_balance + $t['net'] + $t['change'];
```

Replace (in `closeYear`):

```php
            $closing = (float) $fiscalYear->opening_balance + $t['net'];
```

with:

```php
            $closing = (float) $fiscalYear->opening_balance + $t['net'] + $t['change'];
```

- [ ] **Step 4: Finance page**

In `app/Http/Controllers/FinanceController.php` replace:

```php
                'income' => (float) Transaction::where('archived', false)->where('transaction_type', 'income')->sum('amount'),
                'expense' => (float) Transaction::where('archived', false)->where('transaction_type', 'expense')->sum('amount'),
```

with:

```php
                'income' => (float) Transaction::countsInResults()->where('archived', false)->where('transaction_type', 'income')->sum('amount'),
                'expense' => (float) Transaction::countsInResults()->where('archived', false)->where('transaction_type', 'expense')->sum('amount'),
```

Replace:

```php
        $byCategory = DB::table('transactions')
            ->where('archived', false)
            ->where('fiscal_year', $year)
            ->groupBy('transaction_type', 'finance_category_id')
            ->selectRaw('transaction_type as type, finance_category_id as category_id, SUM(amount) as total, COUNT(*) as count')
```

with:

```php
        $byCategory = Transaction::excludingChange(DB::table('transactions'))
            ->where('archived', false)
            ->where('fiscal_year', $year)
            ->groupBy('transaction_type', 'finance_category_id')
            ->selectRaw('transaction_type as type, finance_category_id as category_id, SUM(amount) as total, COUNT(*) as count')
```

Replace:

```php
        $monthlyRows = DB::table('transactions')
            ->where('archived', false)->where('fiscal_year', $year)
```

with:

```php
        $monthlyRows = Transaction::excludingChange(DB::table('transactions'))
            ->where('archived', false)->where('fiscal_year', $year)
```

- [ ] **Step 5: Financial summary PDF and literary report**

In `app/Http/Controllers/ReportController.php` replace:

```php
        $base = Transaction::query()->where('archived', false)->where('fiscal_year', $year);
```

with:

```php
        // Change owed to players is money held, not income or expense (spec 2026-12-18, P5).
        $base = Transaction::query()->countsInResults()->where('archived', false)->where('fiscal_year', $year);
```

and replace:

```php
        $byCategory = DB::table('transactions')
            ->where('archived', false)
            ->where('fiscal_year', $year)
            ->groupBy('transaction_type', 'finance_category_id')
            ->selectRaw('transaction_type, finance_category_id, SUM(amount) as total')
```

with:

```php
        $byCategory = Transaction::excludingChange(DB::table('transactions'))
            ->where('archived', false)
            ->where('fiscal_year', $year)
            ->groupBy('transaction_type', 'finance_category_id')
            ->selectRaw('transaction_type, finance_category_id, SUM(amount) as total')
```

In `app/Services/LiteraryReport/Sections/FinanceSection.php` replace:

```php
        $base = Transaction::query()
            ->where('archived', false)
```

with:

```php
        $base = Transaction::query()
            ->countsInResults()
            ->where('archived', false)
```

- [ ] **Step 6: Dashboard**

In `app/Services/Dashboard/FinanceStats.php` replace **both** occurrences (in `previousWindow()` and `windowed()`) of:

```php
            Transaction::query()->where('transactions.archived', false),
```

with:

```php
            Transaction::query()->countsInResults()->where('transactions.archived', false),
```

Run: `cd /d/irnb-p1 && grep -c "countsInResults()->where('transactions.archived', false)" app/Services/Dashboard/FinanceStats.php`
Expected: `2`.

In `app/Services/Dashboard/HeroStats.php` (`netCashFlow`) replace:

```php
        $base = fn () => BranchScope::transactions(
            Transaction::query()->where('archived', false),
            $filters->branchId,
        );
```

with:

```php
        // Change owed to players is held, not earned or spent; the treasury tile keeps it.
        $base = fn () => BranchScope::transactions(
            Transaction::query()->countsInResults()->where('archived', false),
            $filters->branchId,
        );
```

In `app/Services/Dashboard/OverviewStats.php` (`cashFlow`) replace:

```php
        $rows = BranchScope::transactions(
            Transaction::query()->where('archived', false),
            $filters->branchId,
        )
            ->selectRaw("{$bucket} as bucket, transaction_type, SUM(amount) as total")
```

with:

```php
        $rows = BranchScope::transactions(
            Transaction::query()->countsInResults()->where('archived', false),
            $filters->branchId,
        )
            ->selectRaw("{$bucket} as bucket, transaction_type, SUM(amount) as total")
```

In `app/Services/Dashboard/ModuleStats.php` (`transactions`) replace:

```php
        $row = (clone $filtered)->toBase()
            ->reorder()
```

with:

```php
        // Change owed to players is held, not income or expense (spec 2026-12-18, P5).
        $row = Transaction::excludingChange((clone $filtered)->toBase())
            ->reorder()
```

and add `use App\Models\Transaction;` to that file's imports if it is not already there. Check with `grep -n "^use App\\\\Models\\\\Transaction;" app/Services/Dashboard/ModuleStats.php`.

- [ ] **Step 7: Reports center summary**

In `app/Reports/Finance/FinanceSummary.php` run:

```bash
cd /d/irnb-p1 && sed -i 's/\$this->transactions(\$filters)/$this->results($filters)/g' app/Reports/Finance/FinanceSummary.php && grep -c 'results($filters)' app/Reports/Finance/FinanceSummary.php
```
Expected: `7`: one each in rows, totals and summary, three in charts (months, byMethod, byAccount), and one in incomeExpense.

Then add the import after `use App\Services\Dashboard\Support\MonthBucket;`:

```php
use Illuminate\Database\Eloquent\Builder;
```

and add this method before the `incomeExpense` docblock. Replace:

```php
    /**
     * The Transactions screen's own income / expense / net tiles, so the two
```

with:

```php
    /** The counted entries: change owed to players is money held, not income or expense. */
    private function results(ReportFilters $filters): Builder
    {
        return $this->transactions($filters)->countsInResults();
    }

    /**
     * The Transactions screen's own income / expense / net tiles, so the two
```

- [ ] **Step 8: Run the KPI and existing finance tests**

Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeOwedKpiTest|FinanceReportsTest|FinanceSectionTest|FinanceStatsTest|HeroStatsTest|DashboardPageTest|TransactionsIndexTest|TransactionFinanceCategoryTest|FiscalYear|FinanceService|HelpDemoFinanceSeederTest|HelpDemoEquipmentSeederTest|FinancialSummary'`
Expected: PASS.

- [ ] **Step 9: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Services/FinanceService.php app/Http/Controllers/FinanceController.php app/Http/Controllers/ReportController.php app/Services/LiteraryReport/Sections/FinanceSection.php app/Services/Dashboard/FinanceStats.php app/Services/Dashboard/HeroStats.php app/Services/Dashboard/OverviewStats.php app/Services/Dashboard/ModuleStats.php app/Reports/Finance/FinanceSummary.php tests/Feature/ChangeOwed/ChangeOwedKpiTest.php
git add app/Services/FinanceService.php app/Http/Controllers/FinanceController.php app/Http/Controllers/ReportController.php app/Services/LiteraryReport/Sections/FinanceSection.php app/Services/Dashboard/FinanceStats.php app/Services/Dashboard/HeroStats.php app/Services/Dashboard/OverviewStats.php app/Services/Dashboard/ModuleStats.php app/Reports/Finance/FinanceSummary.php tests/Feature/ChangeOwed/ChangeOwedKpiTest.php
git commit -m "feat(change): change owed stays out of income and expense figures

Season totals, finance page, dashboard, transactions tiles, summary report,
financial PDF and literary report leave the change slugs out; caisse
balances and the closing balance keep them.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 8: Reports center line "Change owed"

**Files:**
- Create: `app/Reports/Finance/ChangeOwedReport.php`
- Modify: `app/Reports/ReportRegistry.php`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via script)
- Create: `tests/Feature/ChangeOwed/ChangeOwedReportTest.php`

**Interfaces:**
- Consumes: `PlayerChangeOwed` (Task 1), `PlayerChangeLedger::giveBack()` (Task 4), the trait `App\Reports\Concerns\FiltersPlayers::branchFilter()` (multi filter `branch_id`), and `Player::scopeRegisteredWhere(branches: …)`.
- Produces: report key `change_owed` under category `finance`, module `finance`, route `reports.view` `['finance', 'change_owed']`. Rows: `player_id`, `membership_id`, `name`, `phone`, `lines`, `owed`, `settled`, `remaining`, `since`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/ChangeOwed/ChangeOwedReportTest.php`:

```php
<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\Finance\PlayerChangeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\Support\BuildsDuplicatePlayers;
use Tests\TestCase;

class ChangeOwedReportTest extends TestCase
{
    use BuildsChangeOwed;
    use BuildsDuplicatePlayers;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->changeAdmin();
    }

    /** A player with $change of open change. */
    private function owing(float $change): Player
    {
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 1000);
        $this->payWithSurplus($this->admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 1000 + $change])
            ->assertSessionHasNoErrors();

        return $player->fresh();
    }

    private function report(User $user, array $query = []): array
    {
        $props = [];
        $this->actingAs($user)->get(route('reports.view', ['finance', 'change_owed', ...$query]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    #[Test]
    public function it_lists_players_with_open_change_and_the_total(): void
    {
        $open = $this->owing(500);
        $settled = $this->owing(300);
        app(PlayerChangeLedger::class)->giveBack($settled, 300, null, null, $this->admin);

        $props = $this->report($this->admin);

        $this->assertSame(1, $props['rows']['total']);
        $row = collect($props['rows']['data'])->first();
        $this->assertSame($open->membership_id, $row['membership_id']);
        $this->assertEquals(500, $row['remaining']);
        $this->assertEquals(500, $row['owed']);
        $this->assertEquals(0, $row['settled']);
        $this->assertEquals(1, $row['lines']);
        $kpi = collect($props['summary'])->pluck('value', 'label');
        $this->assertEquals(1, $kpi['reports.kpi.change_players']);
        $this->assertEquals(500, $kpi['reports.kpi.change_total']);
    }

    #[Test]
    public function the_branch_filter_keeps_that_branchs_players(): void
    {
        $a = $this->branch('Football');
        $b = $this->branch('Handball');
        $this->registration($this->owing(500), $a);
        $this->registration($this->owing(300), $b);

        $props = $this->report($this->admin, ['branch_id' => [$a]]);

        $this->assertSame(1, $props['rows']['total']);
        $this->assertEquals(500, collect($props['rows']['data'])->first()['remaining']);
    }

    #[Test]
    public function it_needs_finance_view(): void
    {
        $user = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['subscriptions' => ['view']]])->id,
        ]);

        $this->actingAs($user)->get(route('reports.view', ['finance', 'change_owed']))->assertForbidden();
    }
}
```

- [ ] **Step 2: Run it to see it fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeOwedReportTest`
Expected: FAIL. The page returns 404 because report `change_owed` is unknown.

- [ ] **Step 3: Write the report**

Create `app/Reports/Finance/ChangeOwedReport.php`:

```php
<?php

namespace App\Reports\Finance;

use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Reports\Column;
use App\Reports\Concerns\FiltersPlayers;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Support\Collection;

/**
 * Players the club owes change to (spec 2026-12-18, P5): what they paid
 * beyond what was due and kept as change, minus what was given back or used.
 * With no filter, the remaining total equals the sum of players' change_owed.
 */
class ChangeOwedReport extends Report
{
    use FiltersPlayers;

    /** @var array<string, Collection<int, array<string, mixed>>> */
    private array $memo = [];

    public function key(): string
    {
        return 'change_owed';
    }

    public function category(): string
    {
        return 'finance';
    }

    public function module(): string
    {
        return 'finance';
    }

    public function icon(): string
    {
        return 'wallet';
    }

    public function filters(): array
    {
        return [$this->branchFilter()];
    }

    public function columns(): array
    {
        return [
            new Column('membership_id', 'col.membership_id'),
            new Column('name', 'col.full_name'),
            new Column('phone', 'col.phone'),
            new Column('lines', 'reports.col.change_lines', Column::NUMBER),
            new Column('owed', 'reports.col.change_owed', Column::MONEY, true),
            new Column('settled', 'reports.col.change_settled', Column::MONEY, true),
            new Column('remaining', 'reports.col.remaining', Column::MONEY, true),
            new Column('since', 'reports.col.change_since', Column::DATE),
        ];
    }

    public function sortable(): array
    {
        return ['name' => 'name', 'remaining' => 'remaining', 'since' => 'since'];
    }

    public function defaultSort(): array
    {
        return ['remaining', 'desc'];
    }

    public function landscape(): bool
    {
        return false;
    }

    public function rows(ReportFilters $filters): Collection
    {
        return $this->memo[serialize($filters->values())] ??= $this->build($filters);
    }

    public function totals(ReportFilters $filters): array
    {
        $rows = $this->rows($filters);

        return [
            'owed' => round($rows->sum('owed'), 2),
            'settled' => round($rows->sum('settled'), 2),
            'remaining' => round($rows->sum('remaining'), 2),
        ];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = $this->rows($filters);

        return [
            ['label' => 'reports.kpi.change_players', 'value' => $rows->count(), 'format' => 'number'],
            ['label' => 'reports.kpi.change_total', 'value' => round($rows->sum('remaining'), 2), 'format' => 'money'],
        ];
    }

    /** One row per player with open change. */
    private function build(ReportFilters $filters): Collection
    {
        $branches = $filters->filled('branch_id') ? $filters->get('branch_id') : null;

        $groups = PlayerChangeOwed::query()
            ->where('status', PlayerChangeOwed::OPEN)
            ->when($branches !== null, fn ($query) => $query->whereIn(
                'player_id',
                Player::query()->select('players.id')->registeredWhere(branches: $branches),
            ))
            ->groupBy('player_id')
            ->selectRaw('player_id, COUNT(*) as line_count, SUM(amount) as owed, SUM(settled_amount) as settled, MIN(created_at) as since')
            ->toBase()
            ->get();

        $players = Player::query()
            ->whereIn('id', $groups->pluck('player_id'))
            ->get(['id', 'membership_id', 'phones', ...Player::NAME_COLUMNS])
            ->keyBy('id');

        return $groups->map(function (object $group) use ($players) {
            $player = $players->get($group->player_id);

            return [
                'player_id' => (int) $group->player_id,
                'membership_id' => $player?->membership_id,
                'name' => $player?->fullname,
                'phone' => collect($player?->phones ?? [])->filter()->first(),
                'lines' => (int) $group->line_count,
                'owed' => round((float) $group->owed, 2),
                'settled' => round((float) $group->settled, 2),
                'remaining' => round((float) $group->owed - (float) $group->settled, 2),
                'since' => $group->since ? substr((string) $group->since, 0, 10) : null,
            ];
        })->values();
    }
}
```

In `app/Reports/ReportRegistry.php` replace:

```php
        OutstandingPayments::class,
```

with:

```php
        OutstandingPayments::class,
        ChangeOwedReport::class,
```

and add the import `use App\Reports\Finance\ChangeOwedReport;` next to the other `App\Reports\Finance\…` imports.

- [ ] **Step 4: i18n**

Write `D:\irnb-p1\p5-keys.json`:

```json
{
    "reports.finance.change_owed.title": { "ar": "الباقي المستحق للاعبين", "fr": "Monnaie due aux joueurs", "en": "Change owed to players" },
    "reports.finance.change_owed.description": { "ar": "اللاعبون الذين يدين لهم النادي بباقٍ: المبلغ والمسدَّد والمتبقي.", "fr": "Les joueurs à qui le club doit de la monnaie : montant, réglé et reste.", "en": "Players the club owes change to: amount, settled and remaining." },
    "reports.col.change_lines": { "ar": "عدد السطور", "fr": "Lignes", "en": "Lines" },
    "reports.col.change_owed": { "ar": "الباقي", "fr": "Monnaie due", "en": "Change owed" },
    "reports.col.change_settled": { "ar": "المسدَّد", "fr": "Réglé", "en": "Settled" },
    "reports.col.change_since": { "ar": "منذ", "fr": "Depuis", "en": "Since" },
    "reports.kpi.change_players": { "ar": "لاعبون لهم باقٍ", "fr": "Joueurs concernés", "en": "Players owed change" },
    "reports.kpi.change_total": { "ar": "مجموع الباقي المستحق", "fr": "Total dû", "en": "Total owed" }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs p5-keys.json && rm p5-keys.json && npm run i18n:check`
Expected: exit 0.

- [ ] **Step 5: Run the report tests**

Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeOwedReportTest|ReportsCenterTest|ReportCategoriesMirrorTest|FinanceReportsTest'`
Expected: PASS. If a report test counts the registered reports, add one to its expected count. That is the only change allowed.

- [ ] **Step 6: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Reports/Finance/ChangeOwedReport.php app/Reports/ReportRegistry.php tests/Feature/ChangeOwed/ChangeOwedReportTest.php
git add app/Reports/Finance/ChangeOwedReport.php app/Reports/ReportRegistry.php resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/ChangeOwed/ChangeOwedReportTest.php
git commit -m "feat(change): Reports center line for change owed to players

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 9: Player page card "Club owes the player"

**Files:**
- Modify: `app/Services/Finance/PlayerChangeLedger.php` (`summary`)
- Modify: `app/Http/Controllers/PlayerController.php` (`moneyProps`)
- Create: `resources/js/lib/changeOwed.js`
- Create: `tests/js/changeOwed.test.mjs`
- Create: `resources/js/Pages/Players/Partials/ChangeOwedCard.vue`
- Modify: `resources/js/Pages/Players/Show.vue`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via script)
- Create: `tests/Feature/ChangeOwed/ChangeOwedPlayerPageTest.php`

**Interfaces:**
- Consumes:
  - routes `players.change.give-back` and `players.change.apply` (Tasks 4–5) with fields `amount`, `finance_account_id`, `description`, `player_subscription_ids[]`;
  - `PlayerChangeOwed`, `PlayerChangeSettlement`;
  - Show.vue props `financeAccounts`, `defaultFinanceAccountId`, `canSeeMoney`, and the computed `subscriptions` (= `player.player_subscriptions`, items with `id`, `year`, `remaining_amount`, `label`, `subscription{name, year_label}`).
- Produces:
  - `PlayerChangeLedger::summary(Player $player): array{total: float, lines: list<array{id: int, date: ?string, amount: float, settled: float, remaining: float, status: string, settlements: list<array{id: int, kind: string, amount: float, date: ?string, by: ?string}>}>}`.
  - Inertia prop `changeOwed`, sent only with the money block.
  - JS `round2(value)`, `openObligations(subs)` returning `[{id, due, name, year}]` oldest first, and `applyCap(changeTotal, picked)`.

- [ ] **Step 1: Write the failing tests**

Create `tests/js/changeOwed.test.mjs`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { applyCap, openObligations, round2 } from '../../resources/js/lib/changeOwed.js';

test('round2 rounds money to cents', () => {
    assert.equal(round2('10.005'), 10.01);
    assert.equal(round2(null), 0);
});

test('open obligations: only what still owes, oldest season first, then the order added', () => {
    const subs = [
        { id: 3, year: 2026, remaining_amount: '300.00', label: 'C' },
        { id: 1, year: 2025, remaining_amount: '0.00', label: 'Paid' },
        { id: 2, year: 2025, remaining_amount: '200.00', subscription: { name: 'Annual', year_label: '2024/2025' } },
    ];
    assert.deepEqual(openObligations(subs), [
        { id: 2, due: 200, name: 'Annual', year: '2024/2025' },
        { id: 3, due: 300, name: 'C', year: 2026 },
    ]);
});

test('the change pays at most what it holds and what the ticked lines owe', () => {
    assert.equal(applyCap(500, [{ due: 200 }, { due: 100 }]), 300);
    assert.equal(applyCap(250, [{ due: 200 }, { due: 100 }]), 250);
    assert.equal(applyCap(500, []), 0);
});
```

Create `tests/Feature/ChangeOwed/ChangeOwedPlayerPageTest.php`:

```php
<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\Role;
use App\Models\User;
use App\Services\Finance\PlayerChangeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeOwedPlayerPageTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    #[Test]
    public function the_player_page_sends_the_change_and_its_settlements(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])->assertSessionHasNoErrors();
        app(PlayerChangeLedger::class)->giveBack($player, 200, null, null, $admin);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('changeOwed.total', fn ($v) => (float) $v === 300.0)
                ->has('changeOwed.lines', 1)
                ->where('changeOwed.lines.0.status', 'open')
                ->where('changeOwed.lines.0.remaining', fn ($v) => (float) $v === 300.0)
                ->where('changeOwed.lines.0.settlements.0.kind', 'cash_back')
                ->where('changeOwed.lines.0.settlements.0.amount', fn ($v) => (float) $v === 200.0)
                ->missing('player.change_owed'));
    }

    #[Test]
    public function without_money_rights_no_change_is_sent(): void
    {
        $player = $this->changePlayer();
        $viewer = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id,
        ]);

        $this->actingAs($viewer)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page->missing('changeOwed'));
    }

    #[Test]
    public function cancelled_change_is_not_listed(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])->assertSessionHasNoErrors();
        $line = \App\Models\Transaction::where('category', 'change_owed')->sole();
        $this->actingAs($admin)->post(route('players.transactions.cancel', [$player, $line]), ['reason' => 'Mistake'])->assertSessionHasNoErrors();

        $summary = app(PlayerChangeLedger::class)->summary($player);

        $this->assertSame(0.0, $summary['total']);
        $this->assertSame([], $summary['lines']);
    }
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `cd /d/irnb-p1 && npm run test:js`
Expected: FAIL with `Cannot find module '…/resources/js/lib/changeOwed.js'`.
Run: `cd /d/irnb-p1 && php artisan test --filter=ChangeOwedPlayerPageTest`
Expected: FAIL. The props have no `changeOwed`, and `summary()` is undefined.

- [ ] **Step 3: `summary()` and the prop**

In `app/Services/Finance/PlayerChangeLedger.php`, insert before `public static function cents`:

```php
    /**
     * What the player page shows: the open total, and each live change line
     * (newest first) with how it was settled.
     *
     * @return array{total: float, lines: list<array<string, mixed>>}
     */
    public function summary(Player $player): array
    {
        $rows = PlayerChangeOwed::query()
            ->where('player_id', $player->id)
            ->where('status', '!=', PlayerChangeOwed::CANCELLED)
            ->with(['settlements' => fn ($query) => $query->orderBy('id'), 'settlements.user:id,name'])
            ->orderByDesc('id')
            ->get();

        return [
            'total' => round((float) $rows->sum(fn (PlayerChangeOwed $row) => $row->remaining()), 2),
            'lines' => $rows->map(fn (PlayerChangeOwed $row) => [
                'id' => $row->id,
                'date' => $row->created_at?->toDateString(),
                'amount' => (float) $row->amount,
                'settled' => (float) $row->settled_amount,
                'remaining' => $row->remaining(),
                'status' => $row->status,
                'settlements' => $row->settlements->map(fn (PlayerChangeSettlement $settlement) => [
                    'id' => $settlement->id,
                    'kind' => $settlement->kind,
                    'amount' => (float) $settlement->amount,
                    'date' => $settlement->created_at?->toDateString(),
                    'by' => $settlement->user?->name,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }
```

In `app/Http/Controllers/PlayerController.php` (`moneyProps`) replace:

```php
            'totalDebt' => $player->calculateTotalDebt(),
```

with:

```php
            'totalDebt' => $player->calculateTotalDebt(),
            // What the club owes the player (spec 2026-12-18, P5).
            'changeOwed' => app(PlayerChangeLedger::class)->summary($player),
```

and add `use App\Services\Finance\PlayerChangeLedger;` to the imports.

- [ ] **Step 4: Pure helpers**

Create `resources/js/lib/changeOwed.js`:

```js
// Pure helpers of the "Club owes the player" card (tests/js/changeOwed.test.mjs).

/** Money rounded to cents; anything not a number is 0. */
export const round2 = (value) => Math.round((Number(value) || 0) * 100) / 100;

/**
 * The player's obligations that still owe something, in the debt order:
 * oldest season first, then the order they were added.
 */
export function openObligations(subs) {
    return (subs ?? [])
        .filter((s) => round2(s.remaining_amount) > 0)
        .slice()
        .sort((a, b) => ((a.year ?? 0) - (b.year ?? 0)) || (a.id - b.id))
        .map((s) => ({
            id: s.id,
            due: round2(s.remaining_amount),
            name: s.subscription?.name || s.label || null,
            year: s.subscription ? (s.subscription.year_label || null) : s.year,
        }));
}

/** The most the change can pay: what it holds, and no more than the ticked lines owe. */
export function applyCap(changeTotal, picked) {
    const due = round2((picked ?? []).reduce((sum, o) => sum + (Number(o.due) || 0), 0));

    return Math.min(round2(changeTotal), due);
}
```

- [ ] **Step 5: The card**

Create `resources/js/Pages/Players/Partials/ChangeOwedCard.vue`:

```vue
<script setup>
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import IconButton from '@/Components/IconButton.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import { useCurrency } from '@/Composables/useCurrency';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useFinanceAccountLabel } from '@/Composables/useFinanceAccountLabel';
import { applyCap, openObligations, round2 } from '@/lib/changeOwed';

// What the club owes this player (paid beyond what was due, kept as change)
// and the two ways to settle it (spec 2026-12-18, P5). Hidden with no line.
const props = defineProps({
    player: { type: Object, required: true },
    changeOwed: { type: Object, required: true },
    obligations: { type: Array, default: () => [] },
    financeAccounts: { type: Array, default: () => [] },
    defaultFinanceAccountId: { type: [Number, String], default: '' },
});

const { t } = useI18n();
const { can } = useCan();
const { currencyLabel } = useCurrency();
const { formatMoney } = useFormatMoney();
const { accountLabel } = useFinanceAccountLabel();

const total = computed(() => round2(props.changeOwed?.total));
const lines = computed(() => props.changeOwed?.lines ?? []);
const canSettle = computed(() => total.value > 0 && can('finance', 'add'));
const open = computed(() => openObligations(props.obligations));

const obligationLabel = (o) => `${o.name || t('previous_debt')} (${o.year || t('subscription_kind_exceptional')})`;
const settlementLabel = (s) => (s.kind === 'applied' ? t('change.settled_applied') : t('change.settled_cash_back'));
const selectClass = 'mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100';

// --- Give back ---
const showGiveBack = ref(false);
const giveBackForm = useForm({ amount: '', finance_account_id: '', description: '' });

function openGiveBack() {
    giveBackForm.clearErrors();
    giveBackForm.amount = String(total.value);
    giveBackForm.finance_account_id = props.defaultFinanceAccountId || '';
    giveBackForm.description = '';
    showGiveBack.value = true;
}

function submitGiveBack() {
    giveBackForm.post(route('players.change.give-back', props.player.id), {
        preserveScroll: true,
        onSuccess: () => { showGiveBack.value = false; },
    });
}

// --- Use for payment: tick order = pay order, as in the payment form ---
const showUse = ref(false);
const pickedIds = ref([]);
const picked = computed(() => pickedIds.value.map((id) => open.value.find((o) => o.id === id)).filter(Boolean));
const cap = computed(() => applyCap(total.value, picked.value));
const applyForm = useForm({ amount: '', finance_account_id: '', description: '' });

function openUse() {
    applyForm.clearErrors();
    pickedIds.value = [];
    applyForm.amount = '';
    applyForm.finance_account_id = props.defaultFinanceAccountId || '';
    applyForm.description = '';
    showUse.value = true;
}

function togglePick(id) {
    const index = pickedIds.value.indexOf(id);
    if (index === -1) pickedIds.value.push(id);
    else pickedIds.value.splice(index, 1);
}

// Each tick proposes the most the change can pay; the user may lower it.
watch(pickedIds, () => {
    applyForm.amount = cap.value > 0 ? String(cap.value) : '';
}, { deep: true });

function submitUse() {
    applyForm
        .transform((data) => ({ ...data, player_subscription_ids: [...pickedIds.value] }))
        .post(route('players.change.apply', props.player.id), {
            preserveScroll: true,
            onSuccess: () => { showUse.value = false; },
        });
}
</script>

<template>
    <div v-if="lines.length" data-help="player-change-owed" class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <p class="text-sm text-slate-500 dark:text-slate-400">{{ t('change.card_title') }}</p>
        <p class="mt-2 text-3xl font-bold" :class="total > 0 ? 'text-amber-700 dark:text-amber-400' : 'text-slate-500 dark:text-slate-400'">
            {{ formatMoney(total) }} <span class="text-base font-normal text-slate-400 dark:text-slate-400">{{ currencyLabel }}</span>
        </p>
        <div v-if="canSettle" class="mt-4 flex flex-wrap gap-2">
            <IconButton icon="restore" :label="t('change.give_back')" data-help="player-change-give-back" @click="openGiveBack" />
            <IconButton v-if="open.length" icon="money" :label="t('change.use_for_payment')" variant="primary" data-help="player-change-use" @click="openUse" />
        </div>
        <ul class="mt-4 divide-y divide-slate-100 text-sm dark:divide-slate-800">
            <li v-for="line in lines" :key="line.id" class="py-2">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                    <span class="text-slate-700 dark:text-slate-200"><bdi dir="ltr">{{ line.date }}</bdi> · {{ formatMoney(line.amount) }}</span>
                    <span class="text-xs font-semibold" :class="line.status === 'open' ? 'text-amber-700 dark:text-amber-400' : 'text-emerald-700 dark:text-emerald-400'">
                        {{ line.status === 'open' ? t('change.remaining', { amount: formatMoney(line.remaining) }) : t('change.status_settled') }}
                    </span>
                </div>
                <p v-for="s in line.settlements" :key="s.id" class="mt-0.5 break-words text-xs text-slate-500 dark:text-slate-400">
                    {{ settlementLabel(s) }} · {{ formatMoney(s.amount) }} · <bdi dir="ltr">{{ s.date }}</bdi><span v-if="s.by"> · {{ s.by }}</span>
                </p>
            </li>
        </ul>

        <Modal :show="showGiveBack" max-width="md" @close="showGiveBack = false">
            <form class="p-6" @submit.prevent="submitGiveBack">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('change.give_back_title') }}</h2>
                <div class="mt-4 space-y-4">
                    <div>
                        <InputLabel :value="t('amount')" />
                        <TextInput v-model="giveBackForm.amount" type="number" step="0.01" min="0.01" :max="total" class="mt-1 w-full" required />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('change.at_most', { amount: formatMoney(total) }) }}</p>
                        <InputError :message="giveBackForm.errors.amount" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('change.register_out')" />
                        <select v-model="giveBackForm.finance_account_id" :class="selectClass">
                            <option value="" disabled>{{ t('select_cash_register') }}</option>
                            <option v-for="account in financeAccounts" :key="account.id" :value="account.id">{{ accountLabel(account) }}</option>
                        </select>
                        <InputError :message="giveBackForm.errors.finance_account_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('description')" />
                        <textarea v-model="giveBackForm.description" rows="2" :class="selectClass" />
                    </div>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showGiveBack = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="giveBackForm.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <Modal :show="showUse" max-width="md" @close="showUse = false">
            <form class="p-6" @submit.prevent="submitUse">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('change.use_title') }}</h2>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">{{ t('change.use_hint') }}</p>
                <div class="mt-4 space-y-4">
                    <div>
                        <InputLabel :value="t('change.pick_debts')" />
                        <ul class="mt-1 space-y-1">
                            <li v-for="o in open" :key="o.id">
                                <label class="flex items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-slate-50 dark:hover:bg-slate-800">
                                    <span class="flex min-w-0 items-center gap-2">
                                        <input type="checkbox" :checked="pickedIds.includes(o.id)" class="rounded border-slate-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" @change="togglePick(o.id)" />
                                        <span v-if="pickedIds.includes(o.id)" class="text-xs font-semibold text-primary-600 dark:text-primary-300">#{{ pickedIds.indexOf(o.id) + 1 }}</span>
                                        <span class="truncate text-slate-700 dark:text-slate-200">{{ obligationLabel(o) }}</span>
                                    </span>
                                    <span class="shrink-0 tabular-nums text-slate-500 dark:text-slate-400">{{ formatMoney(o.due) }}</span>
                                </label>
                            </li>
                        </ul>
                        <InputError :message="applyForm.errors.player_subscription_ids" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('amount')" />
                        <TextInput v-model="applyForm.amount" type="number" step="0.01" min="0.01" :max="cap || undefined" class="mt-1 w-full" required />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('change.at_most', { amount: formatMoney(cap) }) }}</p>
                        <InputError :message="applyForm.errors.amount" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('change.register')" />
                        <select v-model="applyForm.finance_account_id" :class="selectClass">
                            <option value="" disabled>{{ t('select_cash_register') }}</option>
                            <option v-for="account in financeAccounts" :key="account.id" :value="account.id">{{ accountLabel(account) }}</option>
                        </select>
                        <InputError :message="applyForm.errors.finance_account_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('description')" />
                        <textarea v-model="applyForm.description" rows="2" :class="selectClass" />
                    </div>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showUse = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="applyForm.processing || !picked.length">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>
    </div>
</template>
```

(The payment and its `change_applied` expense both book on the chosen caisse, so the label is a plain "Cash register" (`change.register`), not the payment form's "Cash register receiving the income".)

- [ ] **Step 6: Mount it on the player page**

In `resources/js/Pages/Players/Show.vue`:

Replace:

```js
import HandoutsSection from '@/Pages/Players/Partials/HandoutsSection.vue';
```

with:

```js
import HandoutsSection from '@/Pages/Players/Partials/HandoutsSection.vue';
import ChangeOwedCard from '@/Pages/Players/Partials/ChangeOwedCard.vue';
```

Replace:

```js
    totalDebt: { type: Number, default: 0 },
```

with:

```js
    totalDebt: { type: Number, default: 0 },
    // What the club owes the player (change kept from a payment); null without the money block.
    changeOwed: { type: Object, default: null },
```

Replace (end of the debt card):

```html
                            <IconButton icon="money" :label="t('add_payment')" variant="primary" data-help="player-add-payment" @click="showPaymentModal = true" />
                        </div>
                    </div>
```

with:

```html
                            <IconButton icon="money" :label="t('add_payment')" variant="primary" data-help="player-add-payment" @click="showPaymentModal = true" />
                        </div>
                    </div>

                    <ChangeOwedCard
                        v-if="canSeeMoney && changeOwed"
                        :player="player"
                        :change-owed="changeOwed"
                        :obligations="subscriptions"
                        :finance-accounts="financeAccounts"
                        :default-finance-account-id="defaultFinanceAccountId"
                    />
```

(P3/P4 changed other parts of `Show.vue`. These anchors are the import line, the prop line and the debt-card button, which those packages do not touch. If an anchor is not unique, add the next unique line around it.)

- [ ] **Step 7: i18n**

Write `D:\irnb-p1\p5-keys.json`:

```json
{
    "change.card_title": { "ar": "يدين النادي للاعب", "fr": "Le club doit au joueur", "en": "Club owes the player" },
    "change.give_back": { "ar": "إرجاع الباقي", "fr": "Rendre la monnaie", "en": "Give back" },
    "change.give_back_title": { "ar": "إرجاع الباقي للاعب", "fr": "Rendre la monnaie au joueur", "en": "Give the change back" },
    "change.use_for_payment": { "ar": "استعماله في دفعة", "fr": "Utiliser pour un paiement", "en": "Use for payment" },
    "change.use_title": { "ar": "استعمال الباقي لدفع الاشتراكات والديون", "fr": "Utiliser la monnaie pour payer", "en": "Use the change to pay" },
    "change.use_hint": { "ar": "اختر ما يُدفع، بالترتيب. لا يدخل مال جديد إلى الصندوق.", "fr": "Cochez ce qu'elle paie, dans l'ordre. Aucun argent nouveau n'entre en caisse.", "en": "Tick what it pays, in order. No new money enters the cash register." },
    "change.pick_debts": { "ar": "الاشتراكات والديون", "fr": "Abonnements et dettes", "en": "Subscriptions and debts" },
    "change.at_most": { "ar": "على الأكثر {amount}", "fr": "Au plus {amount}", "en": "At most {amount}" },
    "change.register_out": { "ar": "الصندوق الذي يخرج منه المال", "fr": "Caisse d'où sort l'argent", "en": "Cash register paying out" },
    "change.register": { "ar": "الصندوق", "fr": "Caisse", "en": "Cash register" },
    "change.remaining": { "ar": "المتبقي {amount}", "fr": "Reste {amount}", "en": "{amount} left" },
    "change.status_settled": { "ar": "مسدَّد", "fr": "Réglé", "en": "Settled" },
    "change.settled_cash_back": { "ar": "أُرجع نقدًا", "fr": "Rendu en espèces", "en": "Given back in cash" },
    "change.settled_applied": { "ar": "استُعمل في دفعة", "fr": "Utilisé pour un paiement", "en": "Used for a payment" }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs p5-keys.json && rm p5-keys.json && npm run i18n:check && npm run build`
Expected: exit 0 and `✓ built in …`.

- [ ] **Step 8: Run the tests**

Run: `cd /d/irnb-p1 && npm run test:js`
Expected: `# fail 0`.
Run: `cd /d/irnb-p1 && php artisan test --filter='ChangeOwedPlayerPageTest|PlayersMoneyGateTest|PlayerShow'`
Expected: PASS.

- [ ] **Step 9: Visual check (dark mode, 320 px)**

Start the app the way the project usually does (`php artisan serve --port=2026 --no-reload` plus the built assets). Open a player who has open change. Check:

- light and dark mode;
- browser width 320 px: the card does not overflow, the buttons wrap, and both modals scroll;
- the surplus radio box in the payment modal appears only when the amount exceeds what is due.

Stop the server you started.

- [ ] **Step 10: Pint and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Services/Finance/PlayerChangeLedger.php app/Http/Controllers/PlayerController.php tests/Feature/ChangeOwed/ChangeOwedPlayerPageTest.php
git add app/Services/Finance/PlayerChangeLedger.php app/Http/Controllers/PlayerController.php resources/js/lib/changeOwed.js tests/js/changeOwed.test.mjs resources/js/Pages/Players/Partials/ChangeOwedCard.vue resources/js/Pages/Players/Show.vue resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/ChangeOwed/ChangeOwedPlayerPageTest.php
git commit -m "feat(change): player page card to give back or use the change

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 10: Help article and final verification

**Files:**
- Modify: `resources/help/ar/subscriptions/take-payment.md`
- Modify: `resources/help/en/subscriptions/take-payment.md`
- Modify: `resources/help/fr/subscriptions/take-payment.md`

**Interfaces:**
- Consumes: the UI texts from Tasks 2 and 9 (`change.surplus_change`, `change.surplus_donation`, `change.card_title`, `change.give_back`, `change.use_for_payment`).
- Produces: the updated payment article in ar/en/fr.

- [ ] **Step 1: Update the English article**

In `resources/help/en/subscriptions/take-payment.md` replace:

```
keywords: [payment, pay, add payment, settle, take money, receipt, cash register, subscription, debt]
```

with:

```
keywords: [payment, pay, add payment, settle, take money, receipt, cash register, subscription, debt, change, change owed, give back, surplus]
```

and replace:

```
:::tip
The player paid more than the total? Type the whole amount. An orange line appears under it: the extra is recorded as a donation from the player.
:::
```

with:

```
:::tip
The player paid more than the total? Type the whole amount. A box appears under it. Leave “Change owed to the player (given back or used later)”: the club keeps the extra as change it owes him, and the receipt shows “Change owed to you”. Or choose “Donation from the player”. Either way, all the money goes into the cash register.
:::

:::tip
What the club owes him shows on his page, under “Club owes the player”. “Give back” records the cash you hand back to him. “Use for payment” pays his subscriptions or debts with it, with no new money.
:::
```

- [ ] **Step 2: Update the Arabic article**

In `resources/help/ar/subscriptions/take-payment.md` replace:

```
keywords: [دفعة, دفع, إضافة دفعة, تسديد, استلام المال, وصل, صندوق, اشتراك, دين]
```

with:

```
keywords: [دفعة, دفع, إضافة دفعة, تسديد, استلام المال, وصل, صندوق, اشتراك, دين, باقي, الباقي, إرجاع الباقي, زائد]
```

and replace:

```
:::tip
دفع اللاعب أكثر من الإجمالي؟ اكتب المبلغ كله. يظهر تحته سطر برتقالي: ما زاد يُسجَّل تبرعًا من اللاعب.
:::
```

with:

```
:::tip
دفع اللاعب أكثر من الإجمالي؟ اكتب المبلغ كله. يظهر تحته مربع. اترك «باقٍ مستحق للاعب (يُرجَع له أو يُستعمل لاحقًا)»: يحتفظ النادي بالزائد باقيًا يدين به للاعب، ويظهر في الوصل «الباقي المستحق لك». أو اختر «تبرع من اللاعب». في الحالتين يدخل المال كله إلى الصندوق.
:::

:::tip
ما يدين به النادي للاعب يظهر في صفحته تحت «يدين النادي للاعب». «إرجاع الباقي» يسجّل المال الذي تعيده له نقدًا. «استعماله في دفعة» يدفع به اشتراكاته أو ديونه دون مال جديد.
:::
```

- [ ] **Step 3: Update the French article**

In `resources/help/fr/subscriptions/take-payment.md` replace:

```
keywords: [paiement, payer, ajouter un paiement, règlement, encaisser, reçu, caisse, abonnement, dette]
```

with:

```
keywords: [paiement, payer, ajouter un paiement, règlement, encaisser, reçu, caisse, abonnement, dette, monnaie, monnaie due, rendre la monnaie, surplus]
```

and replace:

```
:::tip
Le joueur a payé plus que le total ? Tapez tout le montant. Une ligne orange s'affiche en dessous : ce qui dépasse est enregistré comme don du joueur.
:::
```

with:

```
:::tip
Le joueur a payé plus que le total ? Tapez tout le montant. Un encadré s'affiche en dessous. Laissez « Monnaie due au joueur (rendue ou utilisée plus tard) » : le club garde le surplus comme monnaie qu'il lui doit, et le reçu affiche « Monnaie qui vous est due ». Ou choisissez « Don du joueur ». Dans les deux cas, tout l'argent entre dans la caisse.
:::

:::tip
Ce que le club lui doit s'affiche sur sa page, sous « Le club doit au joueur ». « Rendre la monnaie » enregistre l'argent que vous lui rendez. « Utiliser pour un paiement » paie ses abonnements ou ses dettes avec, sans argent nouveau.
:::
```

- [ ] **Step 4: Help checks**

Run: `cd /d/irnb-p1 && php artisan test --filter=HelpContentTest`
Expected: PASS.

- [ ] **Step 5: Commit the help**

```bash
cd /d/irnb-p1 && git add resources/help/ar/subscriptions/take-payment.md resources/help/en/subscriptions/take-payment.md resources/help/fr/subscriptions/take-payment.md
git commit -m "docs(help): payment article explains change owed and donation

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

- [ ] **Step 6: Full verification**

Run each command in turn (never two PHPUnit runs at once):

```bash
cd /d/irnb-p1 && npm run i18n:check
cd /d/irnb-p1 && npm run test:js
cd /d/irnb-p1 && npm run build
cd /d/irnb-p1 && vendor/bin/pint --test
cd /d/irnb-p1 && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit
```
Expected:

- i18n check exits 0;
- `# fail 0`;
- `✓ built in …`;
- pint reports no files to fix (`PASS`);
- PHPUnit ends with `OK (… tests, … assertions)`.

If a test written before P5 fails only because an overpayment now produces `change_owed`, add `'surplus_mode' => 'donation'` to its post. Then commit that file alone:

```bash
git commit -m "test: pin donation surplus in <file>

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

Any other failure is a real bug: fix it in the task it belongs to.

- [ ] **Step 7: Check the branch**

Run: `cd /d/irnb-p1 && git status --short && git log --oneline main..HEAD`
Expected: no tracked changes, and 10–11 commits listed. Report back to the coordinator. Do not merge or push: the coordinator does that.

---

## Deploy notes (for the coordinator)

- `php artisan migrate` adds the tables, the `players.change_owed` column and the three inactive system categories. No backfill is needed: until the first payment with a surplus, every player's change is 0.
- Before this change, an overpayment was always a donation. Old donations stay donations; nothing is converted.
- Desktop: the migrations are idempotent, with no seeding.
