<?php

namespace App\Http\Controllers;

use App\Http\Requests\Transaction\CancelTransactionRequest;
use App\Http\Requests\Transaction\StoreTransactionRequest;
use App\Models\BoardMeeting;
use App\Models\CoachPayment;
use App\Models\EquipmentItem;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FiscalYear;
use App\Models\PaymentOrder;
use App\Models\ServicePayment;
use App\Models\Player;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\TransactionRevision;
use App\Models\WebsiteConfig;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\Coaches\CoachLedger;
use App\Services\Dashboard\ModuleStats;
use App\Services\Finance\DefaultRegisterResolver;
use App\Services\Finance\PlayerChangeLedger;
use App\Services\Finance\TransactionCanceller;
use App\Services\Finance\TransactionChanges;
use App\Services\Finance\TransactionHistory;
use App\Services\Storage\FileStorageService;
use App\Services\Storage\PrivateFileStorage;
use App\Support\Export;
use App\Support\FinanceAccountLabel;
use App\Support\FiscalPeriod;
use App\Support\ListFilter;
use App\Support\TransactionTitle;
use App\Support\UiLang;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class TransactionController extends Controller
{
    /** Stored payment-method code => the i18n key the screens use (resources/js/lib/statusLabels.js). */
    public const PAYMENT_METHOD_KEYS = ['bank' => 'bank_transfer'];

    /** Page sizes the list offers; anything else falls back to the first. */
    private const PER_PAGE = [25, 50, 100, 200];

    /**
     * Select filters (query parameter => column); each takes several values.
     * Every one has a menu on the page. The old `category` slug filter is
     * gone — it had no control and no caller.
     */
    private const LIST_FILTER_COLUMNS = [
        'type' => 'transaction_type',
        'status' => 'status',
        'finance_category_id' => 'finance_category_id',
        'finance_account_id' => 'finance_account_id',
    ];

    /** Which values each select filter can apply (ListFilter specs). */
    private const LIST_FILTER_SPECS = [
        'type' => ['income', 'expense'],
        'status' => ['Paid', 'Partial', 'Unpaid', 'Exempt'],
        'finance_category_id' => ListFilter::IDS,
        'finance_account_id' => ListFilter::IDS,
        // Season keys or "all"; absent = the current season (see applyFilters).
        'fiscal_year' => 'ids|all',
    ];

    public function index(Request $request, ModuleStats $moduleStats): Response
    {
        $query = Transaction::query();
        $this->applyFilters($query, $request);

        $perPage = in_array((int) $request->input('per_page'), self::PER_PAGE, true)
            ? (int) $request->input('per_page')
            : self::PER_PAGE[0];

        $transactions = (clone $query)
            ->with(['recordedBy', 'receivedBy', ...TransactionTitle::RELATIONS, ...Transaction::FINANCE_ACCOUNT_LABEL, 'replacements:id,replaces_transaction_id'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (Transaction $transaction) => TransactionTitle::decorate($transaction)->append('is_player_payment'));

        $locked = Transaction::copyLockedIds($transactions->getCollection()->pluck('id'));
        // The last payment of a hand-over that left change takes it along when cancelled: the dialog says so.
        $cancelsChange = app(PlayerChangeLedger::class)->changeCancellingIds($transactions->getCollection());
        $transactions->getCollection()->each(fn (Transaction $transaction) => $transaction->setAttribute('copy_locked', isset($locked[$transaction->id]))
            ->setAttribute('cancels_change', ($cancelsChange[$transaction->id] ?? null) === 'source')
            ->setAttribute('cancels_change_direct', ($cancelsChange[$transaction->id] ?? null) === 'direct'));

        return Inertia::render('Transactions/Index', [
            'transactions' => $transactions,
            // Everything below until `filters` follows the filters, so the page reloads it with the list.
            'strip' => $moduleStats->transactions($query),
            'incomeByCategory' => $this->categoryStats($request, 'income'),
            'expenseByCategory' => $this->categoryStats($request, 'expense'),
            'byAccount' => $this->accountStats($request),
            // Select filters come back as lists, whatever shape was sent.
            // per_page echoes the size applied, never a refused one.
            'filters' => [
                ...ListFilter::echo($request, self::LIST_FILTER_SPECS, ['search', 'date_from', 'date_to', 'state']),
                'per_page' => (string) $perPage,
            ],
            // Lookups as closures so filter reloads (partial) skip these queries.
            // Every category, inactive too: old entries stay filterable, and the
            // categories manager needs each one's usage.
            'financeCategories' => fn () => FinanceCategory::withCount('transactions')
                ->orderBy('type')->orderBy('sort_order')->orderBy('name')->get(),
            'financeAccounts' => fn () => FinanceAccount::query()
                ->where('is_opening_fund', false)
                ->with([
                    'branch:id,name,name_ar,name_fr,name_en',
                    'category:id,name,name_ar,name_fr,name_en',
                ])
                ->orderBy('sort_order')->orderBy('name')->get(),
            'seasons' => fn () => $this->seasonOptions(),
            'currentSeason' => fn () => FiscalPeriod::currentKey(),
        ]);
    }

    public function export(Request $request): SymfonyResponse
    {
        $query = Transaction::query()->with(['recordedBy', ...TransactionTitle::RELATIONS, ...Transaction::FINANCE_ACCOUNT_LABEL]);
        $this->applyFilters($query, $request);

        // Same order as the list.
        $rows = $query->orderByDesc('transaction_date')->orderByDesc('id')->get()->map(fn (Transaction $t) => [
            $t->transaction_date,
            TransactionTitle::for($t),
            UiLang::get((string) $t->transaction_type, $t->transaction_type),
            // The category's own name, never the stored slug.
            $t->financeCategory?->localized_name ?? UiLang::get((string) $t->transaction_type),
            (float) $t->amount,
            $t->status ? UiLang::get(strtolower($t->status), $t->status) : null,
            $t->payment_method ? UiLang::get(self::PAYMENT_METHOD_KEYS[$t->payment_method] ?? $t->payment_method, $t->payment_method) : null,
            FinanceAccountLabel::for($t->financeAccount),
            $t->description,
            $t->recordedBy?->name,
        ])->all();

        $headers = array_map(fn (string $key) => UiLang::get($key), [
            'col.date', 'col.title', 'col.type', 'col.category', 'col.amount', 'col.status',
            'col.payment_method', 'col.cash_register', 'col.description', 'col.recorded_by',
        ]);

        return Export::download(Export::format($request), 'transactions-'.now()->format('Y-m-d'), $headers, $rows, UiLang::get('transactions', 'Transactions'));
    }

    public function show(Transaction $transaction): Response
    {
        // Eager-load the transaction relation too: PlayerSubscription appends
        // remaining_amount/payment_status accessors that read ->transaction (else N+1).
        $transaction->load([
            // Name columns only: the trace shows who, the page needs nothing else of the account.
            'recordedBy:id,name,firstname,lastname',
            'financeCategory',
            'supplier:id,name', 'boardMeeting:id,title,meeting_date,pv_number',
            ...TransactionTitle::RELATIONS,
            ...Transaction::FINANCE_ACCOUNT_LABEL,
            'playerSubscriptions.player',
            'playerSubscriptions.transaction',
        ]);

        TransactionTitle::decorate($transaction);
        $transaction->append('is_player_payment');
        $transaction->setAttribute('copy_locked', $this->linkRefusal($transaction) !== null);
        $cancelsChange = app(PlayerChangeLedger::class)->changeCancellingIds([$transaction])[$transaction->id] ?? null;
        $transaction->setAttribute('cancels_change', $cancelsChange === 'source');
        $transaction->setAttribute('cancels_change_direct', $cancelsChange === 'direct');

        $history = TransactionHistory::entries($transaction);

        return Inertia::render('Transactions/Show', [
            'transaction' => $transaction,
            // Recorded, edited, cancelled, printed: one list, oldest first.
            'history' => $history,
            'trace' => TransactionHistory::trace($history),
            'cancellation' => TransactionHistory::cancellation($transaction, $history),
            'group' => TransactionHistory::group($transaction),
            'season' => $this->season($transaction),
            // Its payment order (الأمر بالدفع), if one was made.
            'paymentOrder' => ($order = PaymentOrder::where('transaction_id', $transaction->id)->first(['id', 'year', 'number', 'is_legacy', 'legacy_reference']))
                ? ['id' => $order->id, 'reference' => $order->reference]
                : null,
        ]);
    }

    /**
     * The season a transaction is booked in and whether it is closed. Read
     * with a query, not the fiscalYear relation: once loaded, the relation
     * would be serialized over the `fiscal_year` column of the same name.
     *
     * @return ?array{label: string, closed: bool}
     */
    private function season(Transaction $transaction): ?array
    {
        if (! $transaction->fiscal_year) {
            return null;
        }

        $key = (int) $transaction->fiscal_year;

        return [
            'label' => FiscalPeriod::label($key),
            'closed' => FiscalYear::where('year', $key)->where('status', 'closed')->exists(),
        ];
    }

    public function create(): Response
    {
        return Inertia::render('Transactions/Create', $this->formOptions());
    }

    public function store(StoreTransactionRequest $request, PrivateFileStorage $receipts): RedirectResponse
    {
        $validated = $this->attributesFrom($request, $receipts);
        $validated['recorded_by_user_id'] = $request->user()?->id;

        try {
            $transaction = DB::transaction(function () use ($validated, $request) {
                $transaction = Transaction::create($validated);

                ActivityRecorder::record($request->user(), ActivityAction::TRANSACTION_RECORDED, $transaction, [
                    'amount' => (float) $transaction->amount,
                    'type' => $transaction->transaction_type,
                ]);

                return $transaction;
            });
        } catch (Throwable $e) {
            // Rejected (e.g. closed season): do not leave the upload orphaned.
            $receipts->delete($validated['receipt_filename'] ?? null);

            throw $e;
        }

        return redirect()->route('transactions.show', $transaction)
            ->with('success', 'flash.transaction_created');
    }

    /**
     * The validated form as fillable attributes: category slug from the chosen
     * category, an uploaded receipt stored privately. Form-only keys dropped.
     */
    private function attributesFrom(StoreTransactionRequest $request, PrivateFileStorage $receipts): array
    {
        $validated = Arr::except($request->validated(), ['receipt', 'reason', 'with_copy']);
        $validated['category'] = Str::slug(FinanceCategory::find($validated['finance_category_id'])->name, '_');

        if ($request->hasFile('receipt')) {
            // Receipts are private: only receiptFile() serves them, behind login.
            $stored = $receipts->store($request->file('receipt'), 'receipts');
            $validated['receipt_url'] = null;
            $validated['receipt_filename'] = $stored['path'];
        }

        return $validated;
    }

    public function edit(Transaction $transaction): Response|RedirectResponse
    {
        if ($transaction->archived) {
            return redirect()->route('transactions.show', $transaction)->with('error', 'flash.transaction_already_cancelled');
        }

        // The edit form pre-fills the title with the generated label when none is stored.
        TransactionTitle::decorate($transaction->load(TransactionTitle::RELATIONS));

        $coachLocked = CoachPayment::locksTransaction($transaction);

        return Inertia::render('Transactions/Edit', [
            'transaction' => $transaction,
            // A coach payment counts through it: amount and type are locked (see assertCoachPaymentKept).
            'coachLocked' => $coachLocked,
            // A payment order or an equipment lot points at it: amount, type and category are
            // locked. A coach's order keeps the coach rule (its category stays editable).
            'moneyLock' => $coachLocked ? null : $this->moneyLock($transaction),
            // The expense of a service payment (direct or through its order) keeps its supplier.
            'supplierLocked' => $this->supplierLocked($transaction),
            // A player payment keeps its type and category (see assertPlayerPaymentKind).
            'playerPayment' => $transaction->is_player_payment,
            ...$this->formOptions($transaction),
        ]);
    }

    public function update(StoreTransactionRequest $request, Transaction $transaction, PrivateFileStorage $receipts, FileStorageService $files, TransactionCanceller $canceller): RedirectResponse
    {
        $validated = $request->validated();
        // Only player links are edited on this form: a coach payment's expense keeps its coach.
        if ($transaction->related_entity_type !== null && $transaction->related_entity_type !== 'Player') {
            unset($validated['related_entity_type'], $validated['related_entity_id']);
        }
        unset($validated['receipt']);
        // A change line stays with its player, caisse, method and date: the change
        // ledger pairs them, and a pair must not split across two seasons.
        if ($transaction->isChangeLocked()) {
            unset($validated['related_entity_type'], $validated['related_entity_id'], $validated['finance_account_id'], $validated['payment_method'], $validated['transaction_date']);
        }
        // A service payment's expense keeps its supplier, like the service itself.
        if ($this->supplierLocked($transaction)) {
            unset($validated['supplier_id']);
        }
        $this->assertCoachPaymentKept($transaction, $validated);

        if ($transaction->archived) {
            return redirect()->route('transactions.show', $transaction)->with('error', 'flash.transaction_already_cancelled');
        }

        $this->assertPlayerPaymentKind($transaction, $validated);

        $financeCategory = FinanceCategory::find($validated['finance_category_id']);
        // The legacy slug follows the category only when it changes: a rename-by-edit would turn a donation into a non-player payment.
        $validated['category'] = (int) $validated['finance_category_id'] === (int) $transaction->finance_category_id
            ? $transaction->category
            : Str::slug($financeCategory->name, '_');

        // Money changed: the original is cancelled and a corrected copy recorded (spec 2026-12-16).
        // Runs before the receipt block below so an upload is never stored twice.
        if (! CoachPayment::locksTransaction($transaction) && $this->changesMoney($transaction, $validated)) {
            // A payment order or an equipment lot points at this row: a copy would leave it behind.
            if ($refusal = $this->linkRefusal($transaction)) {
                return back()->with('error', $refusal);
            }

            $reason = UiLang::get('tx.cancel_reason_edit');

            if ($transaction->is_player_payment) {
                // The upload is ignored here: the player path records no receipt file.
                $player = Player::findOrFail($transaction->related_entity_id);
                $created = $canceller->replacePlayerPayment($transaction, $player, Arr::only($validated, [
                    'amount', 'payment_method', 'description', 'finance_account_id', 'transaction_date',
                ]), $request->user(), $reason);
                $target = $created[0] ?? $transaction;
            } else {
                $attributes = $this->attributesFrom($request, $receipts);
                // Only player links are edited on this form: the copy keeps any other link.
                if ($transaction->related_entity_type !== null && $transaction->related_entity_type !== 'Player') {
                    $attributes['related_entity_type'] = $transaction->related_entity_type;
                    $attributes['related_entity_id'] = $transaction->related_entity_id;
                }
                try {
                    $target = $canceller->replace($transaction, $attributes, $request->user(), $reason);
                } catch (Throwable $e) {
                    $receipts->delete($attributes['receipt_filename'] ?? null);

                    throw $e;
                }
            }

            return redirect()->route('transactions.show', $target)->with('success', 'flash.transaction_edit_replaced');
        }

        $previousFile = null;

        if ($request->hasFile('receipt')) {
            $previousFile = $transaction->receipt_filename;

            $stored = $receipts->store($request->file('receipt'), 'receipts');
            $validated['receipt_url'] = null;
            $validated['receipt_filename'] = $stored['path'];
        }

        try {
            DB::transaction(function () use ($request, $transaction, $validated) {
                $before = TransactionChanges::snapshot($transaction);

                $transaction->update($validated);

                $changes = TransactionChanges::between($before, TransactionChanges::snapshot($transaction));

                if ($request->hasFile('receipt')) {
                    // The fact only: file names never reach the history.
                    $changes['receipt'] = ['replaced' => true];
                }

                // The form saved as it was: not an edit.
                if ($changes === []) {
                    return;
                }

                $log = ActivityRecorder::record($request->user(), ActivityAction::TRANSACTION_UPDATED, $transaction);

                TransactionRevision::create([
                    'transaction_id' => $transaction->id,
                    'activity_log_id' => $log->id,
                    'diff' => TransactionChanges::withLabels($changes),
                ]);
            });
        } catch (Throwable $e) {
            // Rejected (e.g. closed season): keep the old file, drop the new upload.
            $receipts->delete($validated['receipt_filename'] ?? null);

            throw $e;
        }

        // A corrected copy shares its original's file: while another row (a
        // cancelled one included) still points at it, the file stays.
        if ($previousFile && ! Transaction::where('receipt_filename', $previousFile)->whereKeyNot($transaction->id)->exists()) {
            // The previous file, wherever it lives: private, or public for a row the
            // receipts migration could not move.
            $receipts->delete($previousFile);
            $files->delete($previousFile);
        }

        return redirect()->route('transactions.show', $transaction)
            ->with('success', 'flash.transaction_updated');
    }

    /**
     * A coach payment froze its gross and net when it was recorded: the expense
     * it counts through keeps its amount, type and linked entity. The date, the
     * note, the register and the method stay editable; archiving still voids it.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertCoachPaymentKept(Transaction $transaction, array $validated): void
    {
        if (! CoachPayment::locksTransaction($transaction)) {
            return;
        }

        $errors = [];
        if (CoachLedger::cents($validated['amount']) !== CoachLedger::cents($transaction->amount)) {
            $errors['amount'] = __('validation.coach_payment_amount_locked');
        }
        if ($validated['transaction_type'] !== $transaction->transaction_type) {
            $errors['transaction_type'] = __('validation.coach_payment_type_locked');
        }
        $sentType = array_key_exists('related_entity_type', $validated) ? ($validated['related_entity_type'] ?: null) : $transaction->related_entity_type;
        $sentId = array_key_exists('related_entity_id', $validated) ? ($validated['related_entity_id'] ?: null) : $transaction->related_entity_id;
        if ($sentType !== $transaction->related_entity_type || (int) $sentId !== (int) $transaction->related_entity_id) {
            $errors['related_entity_id'] = __('validation.coach_payment_payee_locked');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * A player payment is recorded by the payment paths with its type and
     * category: an edit may change neither (its amount is corrected by cancel
     * + copy through the player path).
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertPlayerPaymentKind(Transaction $transaction, array $validated): void
    {
        if (! $transaction->is_player_payment) {
            return;
        }

        $errors = [];
        if ($validated['transaction_type'] !== $transaction->transaction_type) {
            $errors['transaction_type'] = __('validation.player_payment_kind_locked');
        }
        if ((int) $validated['finance_category_id'] !== (int) $transaction->finance_category_id) {
            $errors['finance_category_id'] = __('validation.player_payment_kind_locked');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** The uploaded receipt file (not the printed PDF receipt, which is transactions.receipt). */
    public function receiptFile(Transaction $transaction, PrivateFileStorage $receipts): StreamedResponse
    {
        $path = $transaction->receipt_filename;

        abort_unless($path && $receipts->exists($path), 404);

        return $receipts->serve($path, basename($path));
    }

    /** Cancel = archive with who/when/why; optionally record the corrected copy at once. */
    public function cancel(CancelTransactionRequest $request, Transaction $transaction, TransactionCanceller $canceller, PrivateFileStorage $receipts): RedirectResponse
    {
        $reason = (string) $request->validated('reason');

        if (! $request->boolean('with_copy')) {
            $canceller->cancel($transaction, $request->user(), $reason);

            return back()->with('success', 'flash.transaction_archived');
        }

        abort_unless($request->user()?->hasPermission('transactions', 'add'), 403);
        if ($refusal = $this->copyRefusal($transaction)) {
            return back()->with('error', $refusal);
        }

        $attributes = $this->attributesFrom($request, $receipts);

        try {
            $copy = $canceller->replace($transaction, $attributes, $request->user(), $reason);
        } catch (Throwable $e) {
            // Rejected (closed season, already cancelled): no orphan upload.
            $receipts->delete($attributes['receipt_filename'] ?? null);

            throw $e;
        }

        return redirect()->route('transactions.show', $copy)->with('success', 'flash.transaction_replaced');
    }

    /** The transaction form pre-filled from the original, saved as cancel + copy. */
    public function correct(Request $request, Transaction $transaction): Response|RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('transactions', 'add'), 403);

        $refusal = $transaction->archived ? 'flash.transaction_already_cancelled' : $this->copyRefusal($transaction);
        if ($refusal) {
            return redirect()->route('transactions.show', $transaction)->with('error', $refusal);
        }

        TransactionTitle::decorate($transaction->load(TransactionTitle::RELATIONS));

        return Inertia::render('Transactions/Correct', [
            'transaction' => $transaction,
            'reason' => (string) $request->query('reason', ''),
            ...$this->formOptions($transaction),
        ]);
    }

    /** Cancel several at once, with one reason. Closed-season rows are skipped, settled change refused; both counted. */
    public function bulkCancel(Request $request, TransactionCanceller $canceller): RedirectResponse
    {
        $validated = $request->validate([
            // exists on the array itself: one whereIn query, not one per id.
            'ids' => ['required', 'array', 'min:1', 'max:500', 'exists:transactions,id'],
            'ids.*' => ['integer', 'distinct'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        [$count, $skipped, $refused] = $canceller->cancelMany($validated['ids'], $request->user(), $validated['reason']);
        $params = ['count' => $count, 'skipped' => $skipped, 'refused' => $refused];
        $key = match (true) {
            $skipped > 0 && $refused > 0 => 'flash.transactions_archived_some_skipped_and_refused',
            $refused > 0 => 'flash.transactions_archived_some_change_refused',
            $skipped > 0 => 'flash.transactions_archived_some_skipped',
            default => 'flash.transactions_archived',
        };

        return back()->with($count === 0 ? 'error' : 'success', ['key' => $key, 'params' => $params]);
    }

    /**
     * Why this transaction cannot get a general corrected copy (a flash), or
     * null when it can. A player payment is corrected on the player page; a
     * row another module points at must not move (see linkRefusal).
     *
     * @return string|array{key: string, params: array<string, string>}|null
     */
    private function copyRefusal(Transaction $transaction): string|array|null
    {
        if ($transaction->isChangeLocked()) {
            return 'flash.transaction_locked_change';
        }

        return $transaction->is_player_payment
            ? 'flash.transaction_copy_player_page'
            : $this->linkRefusal($transaction);
    }

    /**
     * A coach payment, a payment order or an equipment lot points at this row
     * by its id: a copy would leave the link on the cancelled original. Such a
     * row is only cancelled; its money is not edited (a flash, or null).
     *
     * @return string|array{key: string, params: array<string, string>}|null
     */
    private function linkRefusal(Transaction $transaction): string|array|null
    {
        if (CoachPayment::locksTransaction($transaction)) {
            return 'flash.transaction_copy_coach_locked';
        }

        return match ($this->moneyLock($transaction)) {
            'payment_order' => [
                'key' => 'flash.transaction_locked_payment_order',
                'params' => ['reference' => PaymentOrder::where('transaction_id', $transaction->id)->first()?->reference ?? ''],
            ],
            'equipment' => 'flash.transaction_locked_equipment',
            'service' => 'flash.transaction_locked_service',
            'change' => 'flash.transaction_locked_change',
            default => null,
        };
    }

    /** A service payment's expense, direct or through its payment order, keeps its supplier. */
    private function supplierLocked(Transaction $transaction): bool
    {
        if ($this->moneyLock($transaction) === 'service') {
            return true;
        }
        $orderId = PaymentOrder::where('transaction_id', $transaction->id)->value('id');

        return $orderId !== null && ServicePayment::where('payment_order_id', $orderId)->exists();
    }

    /** Which module holds this expense by its id, besides a coach payment: 'payment_order', 'equipment', 'service', 'change' or null. */
    private function moneyLock(Transaction $transaction): ?string
    {
        return match (true) {
            $transaction->isChangeLocked() => 'change',
            PaymentOrder::where('transaction_id', $transaction->id)->exists() => 'payment_order',
            EquipmentItem::where('purchase_transaction_id', $transaction->id)->exists() => 'equipment',
            ServicePayment::where('transaction_id', $transaction->id)->exists() => 'service',
            default => null,
        };
    }

    /**
     * Does this edit change the money? Then it cancels and replaces instead of
     * editing in place. A player payment: the amount only (its type and
     * category are fixed by the payment path).
     */
    private function changesMoney(Transaction $transaction, array $validated): bool
    {
        $amount = CoachLedger::cents($validated['amount']) !== CoachLedger::cents($transaction->amount);

        if ($transaction->is_player_payment) {
            return $amount;
        }

        return $amount
            || $validated['transaction_type'] !== $transaction->transaction_type
            || (int) $validated['finance_category_id'] !== (int) $transaction->finance_category_id;
    }

    /**
     * The list filters, shared by the index, its statistics and its export so
     * the file always matches what the page shows.
     *
     * @param  Builder<Transaction>  $query
     */
    private function applyFilters(Builder $query, Request $request): void
    {
        // Active by default; «ملغاة» lists the cancelled ones, never mixed in.
        $query->where('archived', $request->input('state') === 'cancelled');

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $like = "%{$search}%";
            $query->where(fn (Builder $q) => $q
                ->whereFolded('title', $search)
                ->orWhereFolded('description', $search)
                // The category by its name in any language — never the stored
                // slug, a transliteration for Arabic names.
                ->orWhereIn('finance_category_id', FinanceCategory::query()
                    ->where(fn (Builder $c) => $c->whereFolded('name', $search)
                        ->orWhereFolded('name_ar', $search)
                        ->orWhere('name_fr', 'like', $like)
                        ->orWhere('name_en', 'like', $like))
                    ->select('id'))
                // A player's payments, found by any part of the name or the membership ID.
                ->orWhere(fn (Builder $p) => $p
                    ->where('related_entity_type', 'Player')
                    ->whereIn('related_entity_id', Player::query()->search($search)->select('id'))));
        }

        // Each may hold several values (key[]=a&key[]=b) or one scalar from
        // an old link: OR within a filter, AND across filters.
        foreach (self::LIST_FILTER_COLUMNS as $param => $column) {
            $values = ListFilter::get($request, $param, self::LIST_FILTER_SPECS[$param]);

            if ($values !== []) {
                $query->whereIn($column, $values);
            }
        }

        $from = $this->dateParam($request, 'date_from');
        $to = $this->dateParam($request, 'date_to');
        if ($from) {
            $query->whereDate('transaction_date', '>=', $from);
        }
        if ($to) {
            $query->whereDate('transaction_date', '<=', $to);
        }

        // Season: absent = the current one, unless a date range already says
        // which days to show; "all" = every season.
        $seasons = ListFilter::get($request, 'fiscal_year', self::LIST_FILTER_SPECS['fiscal_year']);
        if ($seasons === []) {
            if (! $from && ! $to) {
                $query->where('fiscal_year', FiscalPeriod::currentKey());
            }
        } elseif (! in_array('all', $seasons, true)) {
            $query->whereIn('fiscal_year', array_map('intval', $seasons));
        }
    }

    /** A real Y-m-d date from the query string, or null for anything else (a list, "2026-02-31"). */
    private function dateParam(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    /**
     * The list's population for one statistics card minus the filter that card
     * drives, so clicking a bar never empties its own card (as on Players).
     *
     * @return Builder<Transaction>
     */
    private function statsQuery(Request $request, string $except): Builder
    {
        $query = Transaction::query();
        $this->applyFilters($query, new Request(Arr::except($request->query(), [$except])));

        return $query;
    }

    /**
     * One side of the books by finance category, as amounts, largest first.
     *
     * @return list<array{key: int|null, label: string|null, count: float}>
     */
    private function categoryStats(Request $request, string $type): array
    {
        $rows = $this->statsQuery($request, 'finance_category_id')
            ->where('transaction_type', $type)
            ->toBase()
            ->groupBy('finance_category_id')
            ->selectRaw('finance_category_id, SUM(amount) as total')
            ->orderByDesc('total')
            ->get();
        $names = FinanceCategory::whereIn('id', $rows->pluck('finance_category_id')->filter())->get()->keyBy('id');

        return $rows->map(fn (object $row): array => [
            'key' => $row->finance_category_id ? (int) $row->finance_category_id : null,
            'label' => $names->get($row->finance_category_id)?->localized_name,
            'count' => round((float) $row->total, 2),
        ])->values()->all();
    }

    /**
     * Entries per caisse, most used first, labelled like the Caisses page.
     * The opening fund is left out, as in the caisse filter. A row with no
     * (or a vanished) caisse has a null label, like an uncategorised row in
     * the category cards, so the page names both with one fallback word.
     *
     * @return list<array{key: int|null, label: string|null, count: int}>
     */
    private function accountStats(Request $request): array
    {
        $rows = $this->statsQuery($request, 'finance_account_id')
            ->toBase()
            ->groupBy('finance_account_id')
            ->selectRaw('finance_account_id, COUNT(*) as total')
            ->orderByDesc('total')
            ->get();
        $accounts = FinanceAccount::query()
            ->with(['branch:id,name,name_ar,name_fr,name_en', 'category:id,name,name_ar,name_fr,name_en'])
            ->whereIn('id', $rows->pluck('finance_account_id')->filter())
            ->get()->keyBy('id');

        return $rows
            ->reject(fn (object $row): bool => (bool) $accounts->get($row->finance_account_id)?->is_opening_fund)
            ->map(fn (object $row): array => [
                'key' => $row->finance_account_id ? (int) $row->finance_account_id : null,
                'label' => FinanceAccountLabel::for($accounts->get($row->finance_account_id)) ?: null,
                'count' => (int) $row->total,
            ])->values()->all();
    }

    /**
     * Seasons the filter offers: every fiscal-year row plus the current
     * season, newest first, labelled "2026/2027".
     *
     * @return list<array{value: string, label: string}>
     */
    private function seasonOptions(): array
    {
        return FiscalYear::query()->pluck('year')
            ->map(fn ($year) => (int) $year)
            ->push(FiscalPeriod::currentKey())
            ->unique()->sortDesc()->values()
            ->map(fn (int $key) => ['value' => (string) $key, 'label' => FiscalPeriod::label($key)])
            ->all();
    }

    /**
     * Shared Create/Edit form props. Players carry enough to tell two people
     * with the same name apart (membership ID, category, birth year, photo);
     * the transaction's own player stays selectable on edit even once archived.
     */
    private function formOptions(?Transaction $transaction = null): array
    {
        $financeAccounts = FinanceAccount::selectable()->get();
        $registers = new DefaultRegisterResolver($financeAccounts);
        $ownPlayerId = $transaction?->related_entity_type === 'Player' ? $transaction->related_entity_id : null;

        return [
            // Active categories, plus the entry's own one if it was deactivated since.
            'financeCategories' => FinanceCategory::query()
                ->where(fn (Builder $q) => $q->where('is_active', true)
                    ->when($transaction?->finance_category_id, fn (Builder $q, $id) => $q->orWhere('id', $id)))
                ->orderBy('type')->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'type', 'name', 'name_ar', 'name_fr', 'name_en', 'color']),
            // Active suppliers, plus the entry's own one if it was deactivated since.
            'suppliers' => Supplier::query()
                ->where(fn (Builder $q) => $q->where('is_active', true)
                    ->when($transaction?->supplier_id, fn (Builder $q, $id) => $q->orWhere('id', $id)))
                ->orderBy('name')
                ->get(['id', 'name', 'bank_name', 'rib']),
            'boardMeetings' => BoardMeeting::query()
                ->whereNull('cancelled_at')
                ->orderByDesc('meeting_date')
                ->limit(200)
                ->get(['id', 'title', 'meeting_date', 'pv_number']),
            'clubCcp' => WebsiteConfig::query()->first()?->banking_info['ccp'] ?? null,
            'players' => Player::query()
                ->where(fn (Builder $q) => $q->where('archived', false)
                    ->when($ownPlayerId, fn (Builder $q) => $q->orWhere('id', $ownPlayerId)))
                ->with([
                    'branches:id,name,name_ar,name_fr,name_en',
                    'category:id,name,name_ar,name_fr,name_en',
                    'registrations:id,player_id,branch_id,category_id,status_id,join_date,legacy_join_year',
                ])
                ->orderBy('lastname')->orderBy('firstname')
                ->get([
                    'id', ...Player::NAME_COLUMNS,
                    'membership_id', 'category_id', 'birthdate', 'picture_url', 'picture_filename',
                    'outstanding_debt', 'archived',
                ])
                ->map(fn (Player $player) => [
                    'id' => $player->id,
                    'name' => $player->fullname,
                    'fullname' => $player->fullname,
                    'membership_id' => $player->membership_id,
                    'category' => $player->category?->localized_name,
                    'birth_year' => $player->birthdate?->year,
                    'picture_url' => $player->picture_url,
                    'branches' => $player->branches->map(fn ($branch) => $branch->localized_name)->values(),
                    'outstanding_debt' => (float) $player->outstanding_debt,
                    'default_finance_account_id' => $registers->forPlayer($player)?->id,
                ]),
            'financeAccounts' => $financeAccounts,
            // Where a new entry starts: exactly the server's own default for an
            // entry without a player (DefaultRegisterResolver) — null leaves the
            // select blank. Never the Fonds Initial, never a bank by fallback.
            'defaultFinanceAccountId' => $registers->for(null, null)?->id,
            // An entry booked on an account the pickers hide (the Fonds Initial,
            // an inactive caisse) keeps showing it — read-only — instead of a blank select.
            'lockedAccount' => $transaction?->finance_account_id && ! $financeAccounts->contains('id', $transaction->finance_account_id)
                ? FinanceAccount::query()
                    ->with(['branch:id,name,name_ar,name_fr,name_en', 'category:id,name,name_ar,name_fr,name_en'])
                    ->find($transaction->finance_account_id, ['id', 'branch_id', 'category_id', 'name', 'type', 'is_treasury', 'is_opening_fund'])
                : null,
        ];
    }
}
