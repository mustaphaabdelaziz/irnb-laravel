<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\ActivityFileController;
use App\Http\Controllers\ActivityPhotoController;
use App\Http\Controllers\ActivityTypeController;
use App\Http\Controllers\AttendanceAlertsController;
use App\Http\Controllers\AttendanceCalendarController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceCustomStatusController;
use App\Http\Controllers\AttendanceGridController;
use App\Http\Controllers\AttendanceGroupController;
use App\Http\Controllers\AttendanceInjuryController;
use App\Http\Controllers\AttendancePeriodSheetController;
use App\Http\Controllers\AttendancePlayerController;
use App\Http\Controllers\AttendanceRankingController;
use App\Http\Controllers\AttendanceSettingsController;
use App\Http\Controllers\AttendanceSheetController;
use App\Http\Controllers\AttendanceStatsController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BoardCommitteeController;
use App\Http\Controllers\BoardCommitteeMemberController;
use App\Http\Controllers\BoardController;
use App\Http\Controllers\BoardMeetingController;
use App\Http\Controllers\BoardMemberController;
use App\Http\Controllers\BoardRoleController;
use App\Http\Controllers\BoardTaskController;
use App\Http\Controllers\BoardTermController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CoachAdjustmentController;
use App\Http\Controllers\CoachController;
use App\Http\Controllers\CoachLegacyNameController;
use App\Http\Controllers\CoachPaymentController;
use App\Http\Controllers\CoachPresenceSheetController;
use App\Http\Controllers\CoachPrintController;
use App\Http\Controllers\CompetitionController;
use App\Http\Controllers\CompetitionSquadController;
use App\Http\Controllers\CompetitionSuspensionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentTypeController;
use App\Http\Controllers\EquipmentCatalogController;
use App\Http\Controllers\EquipmentCategoryController;
use App\Http\Controllers\EquipmentItemController;
use App\Http\Controllers\EquipmentOutController;
use App\Http\Controllers\FinanceAccountController;
use App\Http\Controllers\FinanceCategoryController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FiscalYearController;
use App\Http\Controllers\GameCallUpController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\GameFormatController;
use App\Http\Controllers\GameLineupController;
use App\Http\Controllers\GamePlayerStatsController;
use App\Http\Controllers\GameReportController;
use App\Http\Controllers\GameSheetController;
use App\Http\Controllers\GameStatsController;
use App\Http\Controllers\HandoutController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\InstitutionController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\JoinDateController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\LiteraryReportController;
use App\Http\Controllers\MailEntryController;
use App\Http\Controllers\MailEntryPrintController;
use App\Http\Controllers\MailSourceController;
use App\Http\Controllers\MemberJobController;
use App\Http\Controllers\MembershipIdController;
use App\Http\Controllers\MissionOrderController;
use App\Http\Controllers\MissionOrderPrintController;
use App\Http\Controllers\OpenWhatsAppController;
use App\Http\Controllers\OpponentController;
use App\Http\Controllers\PaymentOrderController;
use App\Http\Controllers\PaymentOrderPrintController;
use App\Http\Controllers\PlayerAcademicRecordController;
use App\Http\Controllers\PlayerAcademicYearController;
use App\Http\Controllers\PlayerCategoryMoveController;
use App\Http\Controllers\PlayerChangeController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\PlayerDocumentController;
use App\Http\Controllers\PlayerDuplicateController;
use App\Http\Controllers\PlayerHandoutController;
use App\Http\Controllers\PlayerImportController;
use App\Http\Controllers\PlayerMergeController;
use App\Http\Controllers\PlayerPaymentsStatementController;
use App\Http\Controllers\PlayerPrintController;
use App\Http\Controllers\PlayerStatusController;
use App\Http\Controllers\PlayerSubscriptionController;
use App\Http\Controllers\PlayerTransactionController;
use App\Http\Controllers\PositionController;
use App\Http\Controllers\Profile\TwoFactorController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseOrderPrintController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\RegistrationStatusChangeController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportsCenterController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\ServiceBulkController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\ServiceLinkOptionsController;
use App\Http\Controllers\ServicePaymentController;
use App\Http\Controllers\ServicePrintController;
use App\Http\Controllers\ServiceTripController;
use App\Http\Controllers\SessionCoachController;
use App\Http\Controllers\SportingStatusController;
use App\Http\Controllers\StorageLocationController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TeamCoachController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TeamRosterController;
use App\Http\Controllers\TrainingSessionController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransactionImportController;
use App\Http\Controllers\UserActivityController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VenueController;
use App\Http\Controllers\WebsiteConfigController;
use App\Reports\ReportRegistry;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

Route::get('/', [PublicController::class, 'home'])->name('home');

// Installable web app (phones and computers). Off in the desktop app.
Route::get('/pwa/icon-{variant}.png', [PwaController::class, 'icon'])
    ->where('variant', '192|512|512-maskable')->name('pwa.icon')->withoutMiddleware('web');
Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest')->withoutMiddleware('web');
Route::get('/install', [PwaController::class, 'install'])->name('install');

// Serve public-disk files (logos, uploads) inside the desktop app, where the
// public/storage symlink that a normal web server would use does not exist.
// Uses /media (not /storage — that path is taken by the framework's local-disk
// "serve" route, which points at the private disk and would 404 these files).
Route::get('/media/{path}', function (string $path) {
    $decoded = str_replace('\\', '/', rawurldecode($path));

    // Reject NTFS alternate-data-stream / drive-letter syntax and raw control
    // characters up front, before any other check, on both the path as routed
    // and its decoded form. On Windows, "receipts::$INDEX_ALLOCATION/a.pdf"
    // (or "receipts:$I30:$INDEX_ALLOCATION/a.pdf") opens the receipts/
    // directory itself and resolves "a.pdf" inside it — confirmed with a
    // direct file_exists() probe — even though the segment string
    // "receipts::$INDEX_ALLOCATION" never equals "receipts", so a plain
    // equality check against the folder-name list below would miss it. No
    // legitimate stored path contains a colon or a control character.
    foreach ([$path, $decoded] as $candidate) {
        abort_if(str_contains($candidate, ':'), 404);
        abort_if((bool) preg_match('/[\x00-\x1F]/', $candidate), 404);
    }
    abort_if(str_contains($path, '..'), 404);

    // minutes/ and receipts/ now live only on the private disk (Tasks 12 and
    // 13), served solely by their authenticated routes. Refuse every spelling
    // of those folders here — case, doubled slashes, "./" segments, percent
    // encoding — so a file an old upload left behind in public/minutes/ or
    // public/receipts/ (unreferenced by any row, hence never moved by their
    // migration) can never be served through this public route.
    $normalised = ltrim($decoded, '/');
    $segments = array_values(array_filter(explode('/', $normalised), fn ($segment) => $segment !== '' && $segment !== '.'));
    // Defence in depth: cut at the first ':' before comparing, so even
    // without the guard above, "receipts::$INDEX_ALLOCATION" still reduces
    // to "receipts".
    $first = strtolower(explode(':', $segments[0] ?? '', 2)[0]);
    abort_if(in_array($first, ['minutes', 'receipts'], true), 404);

    // Windows 8.3 short filenames: NTFS also answers to an auto-generated
    // "~1"-suffixed alias of a long folder name (e.g. "RECEIP~1" for
    // "receipts"), which opens the same directory as the full name even
    // though the segment string never equals "receipts". Refuse any first
    // segment containing "~" outright — no legitimate stored folder name
    // uses one.
    abort_if(str_contains($first, '~'), 404);

    abort_unless(Storage::disk('public')->exists($path), 404);

    return response()->file(Storage::disk('public')->path($path));
    // Without the session: an image is not a visit. Answering with a session cookie,
    // a logo requested just before logging in could arrive after the login and put
    // the guest cookie back, and back() could land on the image.
})->where('path', '.*')->name('media.public')->withoutMiddleware('web');

// Language switch
Route::get('/lang/{locale}', [LanguageController::class, 'switch'])->name('lang.switch');

// Reachable by a logged-in but not-yet-approved member (outside the approval gate).
Route::middleware('auth')->get('/account/pending', fn () => Inertia::render('Auth/Pending'))
    ->name('account.pending');

// Back to the admin's own account after "log in as" — whatever the viewed
// user's approval or permissions are.
Route::middleware('auth')->post('/impersonate/leave', [ImpersonationController::class, 'destroy'])
    ->name('impersonate.leave');

// The manual: open to every signed-in user (no `permission` middleware);
// HelpLibrary filters articles by module. /help/login is for people who
// can't sign in yet.
Route::get('/help/login', [HelpController::class, 'login'])->name('help.login');
Route::middleware(['auth', 'approved'])->group(function () {
    Route::get('/help', [HelpController::class, 'index'])->name('help.index');
    Route::get('/help/panel', [HelpController::class, 'panel'])->name('help.panel');
    Route::get('/help/search-index', [HelpController::class, 'searchIndex'])->name('help.search-index');
    Route::get('/help/{topic}/{slug}', [HelpController::class, 'show'])
        ->where(['topic' => '[a-z0-9-]+', 'slug' => '[a-z0-9-]+'])
        ->name('help.show');
});

// Desktop app: open a WhatsApp chat in the OS browser (see OpenWhatsAppController).
// No `permission` middleware — it only opens wa.me for a number already on screen.
Route::middleware(['auth', 'approved', 'desktop'])
    ->post('/desktop/whatsapp', OpenWhatsAppController::class)
    ->name('desktop.whatsapp');

// Authenticated routes — require an approved, active account.
// The `permission` middleware enforces per-module (view/add/edit/delete) access
// derived from each route name via config/permissions.php.
Route::middleware(['auth', 'approved', 'permission'])->group(function () {

    // Dashboard
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // Profile
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    // The signed-in user's own activity: self-only, no users/view needed (unguarded).
    Route::get('/profile/activity', [UserActivityController::class, 'mine'])->name('profile.activity');
    // Profile → Security: own two-step sign-in (self-only, unguarded; 404 while the switch is off).
    Route::middleware('two-factor')->prefix('profile/two-factor')->name('profile.two-factor.')->group(function () {
        Route::post('/method', [TwoFactorController::class, 'method'])->name('method');
        Route::post('/app', [TwoFactorController::class, 'startApp'])->name('app.start');
        Route::delete('/app', [TwoFactorController::class, 'cancelApp'])->name('app.cancel');
        Route::post('/app/confirm', [TwoFactorController::class, 'confirmApp'])->name('app.confirm');
        Route::post('/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('recovery-codes');
        Route::delete('/devices', [TwoFactorController::class, 'destroyOtherDevices'])->name('devices.destroy-others');
        Route::delete('/devices/{device}', [TwoFactorController::class, 'destroyDevice'])->name('devices.destroy');
    });

    // Player bulk import + export + bulk actions (declared before the resource so the static paths win)
    Route::get('/players/import/template', [PlayerImportController::class, 'template'])->name('players.import.template');
    Route::post('/players/import', [PlayerImportController::class, 'store'])->name('players.import.store');
    Route::get('/players/export', [PlayerController::class, 'export'])->name('players.export');
    Route::get('/players/print-list', [PlayerController::class, 'printList'])->name('players.print-list');
    Route::get('/players/print-documents', [PlayerController::class, 'printDocuments'])->name('players.print-documents');
    Route::post('/players/bulk-archive', [PlayerController::class, 'bulkArchive'])->name('players.bulkArchive');
    Route::post('/players/bulk-restore', [PlayerController::class, 'bulkRestore'])->name('players.bulkRestore');
    Route::post('/players/bulk-force-delete', [PlayerController::class, 'bulkForceDelete'])->name('players.bulkForceDelete');
    Route::post('/players/bulk-update', [PlayerController::class, 'bulkUpdate'])->name('players.bulkUpdate');
    Route::get('/players/board-table', [PlayerPrintController::class, 'boardTable'])->name('players.board-table');
    Route::get('/players/academic-results', [PlayerPrintController::class, 'academicResults'])->name('players.academic-results');

    // Join date correction queue (before the resource so the static path wins)
    Route::get('/players/join-dates', [JoinDateController::class, 'index'])->name('players.join-dates.index');
    Route::put('/players/join-dates', [JoinDateController::class, 'bulkUpdate'])->name('players.join-dates.bulk-update');
    Route::put('/players/join-dates/{registration}', [JoinDateController::class, 'update'])->name('players.join-dates.update');
    // Possible duplicate players (before the resource so the static path wins)
    Route::get('/players/duplicates', [PlayerDuplicateController::class, 'index'])->name('players.duplicates.index');
    Route::post('/players/duplicates/dismiss', [PlayerDuplicateController::class, 'dismiss'])->name('players.duplicates.dismiss');
    Route::get('/players/duplicates/merge', [PlayerMergeController::class, 'show'])->name('players.duplicates.merge');
    Route::post('/players/duplicates/merge', [PlayerMergeController::class, 'store'])->name('players.duplicates.merge.store');
    Route::delete('/players/duplicates/{decision}', [PlayerDuplicateController::class, 'restore'])->name('players.duplicates.restore');

    // Category age moves (before the resource so the static path wins); Players → edit (config/permissions.php).
    Route::get('/players/category-moves', [PlayerCategoryMoveController::class, 'index'])->name('players.category-moves.index');
    Route::post('/players/category-moves', [PlayerCategoryMoveController::class, 'apply'])->name('players.category-moves.apply');
    Route::post('/players/registrations/{registration}/category-lock', [PlayerCategoryMoveController::class, 'lock'])->name('players.category-lock');

    // Players
    Route::resource('players', PlayerController::class);
    Route::delete('/players/{player}/registrations/{registration}', [RegistrationController::class, 'destroy'])->name('players.registrations.destroy');
    // Status history lines typed by hand: Players → edit for all three (config/permissions.php).
    Route::post('/players/{player}/registrations/{registration}/status-changes', [RegistrationStatusChangeController::class, 'store'])->name('players.status-changes.store');
    Route::put('/players/{player}/status-changes/{statusChange}', [RegistrationStatusChangeController::class, 'update'])->name('players.status-changes.update');
    Route::delete('/players/{player}/status-changes/{statusChange}', [RegistrationStatusChangeController::class, 'destroy'])->name('players.status-changes.destroy');
    Route::put('/players/{player}/restore', [PlayerController::class, 'restore'])->name('players.restore');
    Route::delete('/players/{player}/force', [PlayerController::class, 'forceDelete'])->name('players.forceDelete');

    // Player transactions (nested)
    Route::post('/players/{player}/transactions', [PlayerTransactionController::class, 'store'])->name('players.transactions.store');
    Route::put('/players/{player}/transactions/{transaction}', [PlayerTransactionController::class, 'update'])->name('players.transactions.update');
    Route::post('/players/{player}/transactions/{transaction}/cancel', [PlayerTransactionController::class, 'cancel'])->name('players.transactions.cancel');

    // Change the club owes a player (spec 2026-12-18 P5): give it back, or use it for a payment.
    Route::post('/players/{player}/change/give-back', [PlayerChangeController::class, 'giveBack'])->name('players.change.give-back');
    Route::post('/players/{player}/change/apply', [PlayerChangeController::class, 'apply'])->name('players.change.apply');

    // Player subscription obligation lines (add manual/previous debt, edit amount/exempt, remove assignment)
    Route::post('/players/{player}/subscriptions', [PlayerSubscriptionController::class, 'store'])->name('players.subscriptions.store');
    Route::put('/players/{player}/subscriptions/{playerSubscription}', [PlayerSubscriptionController::class, 'update'])->name('players.subscriptions.update');
    Route::delete('/players/{player}/subscriptions/{playerSubscription}', [PlayerSubscriptionController::class, 'destroy'])->name('players.subscriptions.destroy');
    // Payments statement: the ticked subscriptions' payments on one 80 mm ticket. Transactions → view (config/permissions.php).
    Route::get('/players/{player}/payments-statement', PlayerPaymentsStatementController::class)->name('players.payments-statement');

    // Student players' school years and their trimester grades. {academicRecord}
    // resolves through Player::academicRecords() (has-many-through the years).
    Route::scopeBindings()->group(function () {
        Route::post('/players/{player}/academic-records', [PlayerAcademicRecordController::class, 'store'])->name('players.academic-records.store');
        Route::put('/players/{player}/academic-records/{academicRecord}', [PlayerAcademicRecordController::class, 'update'])->name('players.academic-records.update');
        Route::delete('/players/{player}/academic-records/{academicRecord}', [PlayerAcademicRecordController::class, 'destroy'])->name('players.academic-records.destroy');
        Route::put('/players/{player}/academic-years/{academicYear}', [PlayerAcademicYearController::class, 'update'])->name('players.academic-years.update');
        Route::delete('/players/{player}/academic-years/{academicYear}', [PlayerAcademicYearController::class, 'destroy'])->name('players.academic-years.destroy');
    });

    // Player documents — every name is players.documents.*, gated by the `documents`
    // module (config/permissions.php). Files are served from the private disk only.
    Route::post('/players/{player}/documents', [PlayerDocumentController::class, 'store'])->name('players.documents.store');
    Route::post('/players/{player}/documents/exempt', [PlayerDocumentController::class, 'exempt'])->name('players.documents.exempt');
    Route::put('/players/{player}/documents/{document}', [PlayerDocumentController::class, 'update'])->name('players.documents.update');
    Route::delete('/players/{player}/documents/{document}', [PlayerDocumentController::class, 'destroy'])->name('players.documents.destroy');
    Route::delete('/players/{player}/documents/{document}/exempt', [PlayerDocumentController::class, 'unexempt'])->name('players.documents.unexempt');
    Route::post('/players/{player}/documents/{document}/files', [PlayerDocumentController::class, 'storeFiles'])->name('players.documents.files.store');
    Route::get('/players/{player}/documents/files/{file}', [PlayerDocumentController::class, 'showFile'])->name('players.documents.files.show');
    Route::get('/players/{player}/documents/files/{file}/download', [PlayerDocumentController::class, 'downloadFile'])->name('players.documents.files.download');
    Route::delete('/players/{player}/documents/files/{file}', [PlayerDocumentController::class, 'destroyFile'])->name('players.documents.files.destroy');

    // Subscriptions
    // Before the resource: otherwise "manual-debts" is read as a {subscription} id.
    Route::get('/subscriptions/manual-debts', [SubscriptionController::class, 'manualDebts'])->name('subscriptions.manual-debts');
    Route::resource('subscriptions', SubscriptionController::class);
    Route::post('/subscriptions/{subscription}/assign', [SubscriptionController::class, 'assign'])->name('subscriptions.assign');
    Route::post('/subscriptions/{subscription}/assign-one', [SubscriptionController::class, 'assignOne'])->name('subscriptions.assignOne');
    Route::get('/subscriptions/{subscription}/export', [SubscriptionController::class, 'export'])->name('subscriptions.export');
    Route::get('/subscriptions/{subscription}/print-list', [SubscriptionController::class, 'printList'])->name('subscriptions.print-list');

    // Handouts: free items given to players (uniform, gift). Own module `handouts`.
    Route::resource('handouts', HandoutController::class);
    Route::post('/handouts/{handout}/assign', [HandoutController::class, 'assign'])->name('handouts.assign');
    Route::post('/handouts/{handout}/assign-one', [HandoutController::class, 'assignOne'])->name('handouts.assignOne');
    Route::get('/handouts/{handout}/export', [HandoutController::class, 'export'])->name('handouts.export');
    Route::get('/handouts/{handout}/print-list', [HandoutController::class, 'printList'])->name('handouts.print-list');
    // {playerHandout} must belong to {handout} (Handout::playerHandouts()).
    Route::scopeBindings()->group(function () {
        Route::put('/handouts/{handout}/players/{playerHandout}', [HandoutController::class, 'updateRow'])->name('handouts.players.update');
        Route::delete('/handouts/{handout}/players/{playerHandout}', [HandoutController::class, 'destroyRow'])->name('handouts.players.destroy');
        Route::put('/players/{player}/handouts/{playerHandout}', [PlayerHandoutController::class, 'update'])->name('players.handouts.update');
    });

    // Transactions (export/import declared before the resource so the static paths win)
    Route::get('/transactions/export', [TransactionController::class, 'export'])->name('transactions.export');
    Route::get('/transactions/import/template', [TransactionImportController::class, 'template'])->name('transactions.import.template');
    Route::post('/transactions/import', [TransactionImportController::class, 'store'])->name('transactions.import.store');
    // Before the resource so "bulk-cancel" is not read as a {transaction} id.
    // Transactions are never deleted (spec 2026-12-16): cancelled instead, so the resource has no destroy.
    Route::post('/transactions/bulk-cancel', [TransactionController::class, 'bulkCancel'])->name('transactions.bulkCancel');
    Route::resource('transactions', TransactionController::class)->except(['destroy']);
    Route::post('/transactions/{transaction}/cancel', [TransactionController::class, 'cancel'])->name('transactions.cancel');
    Route::get('/transactions/{transaction}/correct', [TransactionController::class, 'correct'])->name('transactions.correct');
    // Printed receipts: every print is logged (ORIGINAL, then DUPLICATA n°X) with the code its QR carries.
    Route::get('/transactions/{transaction}/receipt', [ReceiptController::class, 'a4'])->name('transactions.receipt');
    Route::get('/transactions/{transaction}/ticket', [ReceiptController::class, 'ticket'])->name('transactions.ticket');
    Route::get('/receipts/verify', [ReceiptController::class, 'verify'])->name('receipts.verify');
    // The uploaded receipt file — private: this (auth + transactions/view) is the only way to read it.
    Route::get('/transactions/{transaction}/receipt-file', [TransactionController::class, 'receiptFile'])->name('transactions.receipt-file.show');

    // Payment orders (الأمر بالدفع): never deleted — cancelled instead, so the routes have no destroy.
    Route::resource('payment-orders', PaymentOrderController::class)->except(['destroy'])->parameters(['payment-orders' => 'paymentOrder']);
    Route::post('/payment-orders/{paymentOrder}/approve', [PaymentOrderController::class, 'approve'])->name('payment-orders.approve');
    Route::post('/payment-orders/{paymentOrder}/pay', [PaymentOrderController::class, 'pay'])->name('payment-orders.pay');
    Route::post('/payment-orders/{paymentOrder}/cancel', [PaymentOrderController::class, 'cancel'])->name('payment-orders.cancel');
    Route::get('/payment-orders/{paymentOrder}/print/{form}', [PaymentOrderPrintController::class, 'show'])
        ->whereIn('form', ['payment', 'transfer', 'cash'])->name('payment-orders.print');
    Route::post('/transactions/{transaction}/payment-order', [PaymentOrderController::class, 'fromExpense'])->name('transactions.payment-order.store');

    // Purchase orders (سند طلب): never deleted — cancelled instead, so the routes have no destroy.
    Route::resource('purchase-orders', PurchaseOrderController::class)->except(['destroy'])->parameters(['purchase-orders' => 'purchaseOrder']);
    Route::post('/purchase-orders/{purchaseOrder}/send', [PurchaseOrderController::class, 'send'])->name('purchase-orders.send');
    Route::post('/purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'receive'])->name('purchase-orders.receive');
    Route::post('/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');
    Route::post('/purchase-orders/{purchaseOrder}/payment-order', [PurchaseOrderController::class, 'paymentOrder'])->name('purchase-orders.payment-order.store');
    Route::get('/purchase-orders/{purchaseOrder}/print', [PurchaseOrderPrintController::class, 'show'])->name('purchase-orders.print');

    // Secretariat → mail register (سجل البريد): never deleted — cancelled instead, so the routes have no destroy.
    // The print tick box (absence letter, convocation, purchase order): look the document's entry up, or register it.
    Route::get('/mail/sources/{type}/{id}', [MailSourceController::class, 'show'])
        ->whereIn('type', ['absence-letter', 'game', 'purchase-order'])->whereNumber('id')->name('mail.sources.show');
    Route::post('/mail/sources/{type}/{id}', [MailSourceController::class, 'store'])
        ->whereIn('type', ['absence-letter', 'game', 'purchase-order'])->whereNumber('id')->name('mail.sources.store');
    Route::resource('mail', MailEntryController::class)->except(['destroy'])->parameters(['mail' => 'mailEntry']);
    Route::post('/mail/{mailEntry}/cancel', [MailEntryController::class, 'cancel'])->name('mail.cancel');
    // The scanned letter — private: this (auth + mail/view) is the only way to read it.
    Route::get('/mail/{mailEntry}/scan', [MailEntryController::class, 'scan'])->name('mail.scan');
    // An outgoing entry with a text, printed as a letter on the letterhead.
    Route::get('/mail/{mailEntry}/print', MailEntryPrintController::class)->name('mail.print');

    // Secretariat → mission orders (أوامر المهمة): never deleted — cancelled instead, so the routes have no destroy.
    // "Add a team": a team's coaches and players of the season, as rows for the form.
    Route::get('/missions/team-members/{team}', [MissionOrderController::class, 'teamMembers'])->name('missions.team-members');
    Route::resource('missions', MissionOrderController::class)->except(['destroy'])->parameters(['missions' => 'missionOrder']);
    Route::post('/missions/{missionOrder}/cancel', [MissionOrderController::class, 'cancel'])->name('missions.cancel');
    // The Print buttons take the order's mail-register reference here; the PDF routes only look it up.
    Route::post('/missions/{missionOrder}/register', [MissionOrderController::class, 'register'])->name('missions.register');
    // One sheet per traveler: every traveler in one PDF, or one traveler's sheet.
    Route::get('/missions/{missionOrder}/print', [MissionOrderPrintController::class, 'all'])->name('missions.print');
    Route::get('/missions/{missionOrder}/print/{traveler}', [MissionOrderPrintController::class, 'traveler'])
        ->whereNumber('traveler')->name('missions.print-traveler');

    // Finance — year-grouped dashboard (view open to approved members)
    Route::get('/finance', [FinanceController::class, 'index'])->name('finance.index');
    Route::get('/finance/registers', [CashRegisterController::class, 'index'])->name('finance.registers.index');
    Route::post('/finance/transfers', [CashRegisterController::class, 'transfer'])->name('finance.transfers.store');

    // PDF documents
    Route::get('/players/{player}/card', [ReportController::class, 'playerCard'])->name('players.card');
    Route::get('/players/{player}/academic-report', [ReportController::class, 'academicReport'])->name('players.academic-report');
    Route::get('/reports/financial', [ReportController::class, 'financialSummary'])->name('reports.financial');

    // Reports center. Unguarded at route level (config/permissions.php): each
    // report checks its own module's view right in the controller. The
    // category constraint keeps /reports/financial (above) out of {category}.
    Route::get('/reports', [ReportsCenterController::class, 'hub'])->name('reports.hub');
    Route::get('/reports/{category}', [ReportsCenterController::class, 'category'])
        ->whereIn('category', ReportRegistry::CATEGORIES)->name('reports.category');
    Route::get('/reports/{category}/{report}', [ReportsCenterController::class, 'show'])
        ->whereIn('category', ReportRegistry::CATEGORIES)->where('report', '[a-z_]+')->name('reports.view');
    Route::get('/reports/{category}/{report}/download', [ReportsCenterController::class, 'download'])
        ->whereIn('category', ReportRegistry::CATEGORIES)->where('report', '[a-z_]+')->name('reports.download');

    // Equipment — catalog (equipment list) import/export declared before the resource so the static paths win
    Route::get('/equipment/catalogs/export', [EquipmentCatalogController::class, 'export'])->name('equipment.catalogs.export');
    Route::get('/equipment/catalogs/import/template', [EquipmentCatalogController::class, 'importTemplate'])->name('equipment.catalogs.import.template');
    Route::post('/equipment/catalogs/import', [EquipmentCatalogController::class, 'import'])->name('equipment.catalogs.import');
    Route::post('/equipment/catalogs/bulk-delete', [EquipmentCatalogController::class, 'bulkDestroy'])->name('equipment.catalogs.bulk-destroy');
    Route::resource('equipment/catalogs', EquipmentCatalogController::class)->names('equipment.catalogs');
    Route::post('/equipment/stock/receive', [EquipmentItemController::class, 'receive'])->name('equipment.stock.receive');
    Route::post('/equipment/items/{item}/split', [EquipmentItemController::class, 'split'])->name('equipment.stock.split');
    Route::post('/equipment/items', [EquipmentItemController::class, 'store'])->name('equipment.items.store');
    Route::get('/equipment/items/preview-serial', [EquipmentItemController::class, 'previewSerial'])->name('equipment.items.preview-serial');
    Route::get('/equipment/items/import/template', [EquipmentItemController::class, 'importTemplate'])->name('equipment.items.import.template');
    Route::get('/equipment/catalogs/{catalog}/items/export', [EquipmentItemController::class, 'export'])->name('equipment.items.export');
    Route::post('/equipment/catalogs/{catalog}/items/import', [EquipmentItemController::class, 'import'])->name('equipment.items.import');
    Route::post('/equipment/items/bulk-delete', [EquipmentItemController::class, 'bulkDestroy'])->name('equipment.items.bulk-destroy');
    Route::put('/equipment/items/{item}', [EquipmentItemController::class, 'update'])->name('equipment.items.update');
    Route::delete('/equipment/items/{item}', [EquipmentItemController::class, 'destroy'])->name('equipment.items.destroy');
    Route::post('/equipment/items/rent', [EquipmentItemController::class, 'rent'])->name('equipment.items.rent');
    Route::post('/equipment/rentals/{rental}/return', [EquipmentItemController::class, 'returnItem'])->name('equipment.rentals.return');
    Route::post('/equipment/items/{item}/repair', [EquipmentItemController::class, 'repair'])->name('equipment.items.repair');
    Route::post('/equipment/items/{item}/complete-repair', [EquipmentItemController::class, 'completeRepair'])->name('equipment.items.complete-repair');
    Route::post('/equipment/items/{item}/mark-lost', [EquipmentItemController::class, 'markLost'])->name('equipment.items.mark-lost');
    Route::post('/equipment/items/{item}/mark-found', [EquipmentItemController::class, 'markFound'])->name('equipment.items.mark-found');
    Route::get('/equipment/inventory', [EquipmentItemController::class, 'inventory'])->name('equipment.inventory');
    Route::get('/equipment/out', EquipmentOutController::class)->name('equipment.out');
    Route::get('/equipment/items/{item}/history', [EquipmentItemController::class, 'history'])->name('equipment.items.history');

    // Periodic inventory / stock-take sessions (count -> reconcile -> report)
    Route::get('/equipment/stocktake', [InventoryController::class, 'index'])->name('inventory.index');
    Route::post('/equipment/stocktake', [InventoryController::class, 'store'])->name('inventory.store');
    Route::get('/equipment/stocktake/{session}/export', [InventoryController::class, 'export'])->name('inventory.export');
    Route::get('/equipment/stocktake/{session}/report', [ReportController::class, 'inventoryReport'])->name('inventory.report');
    Route::get('/equipment/stocktake/{session}', [InventoryController::class, 'show'])->name('inventory.show');
    Route::put('/equipment/stocktake/{session}/counts', [InventoryController::class, 'counts'])->name('inventory.counts');
    Route::post('/equipment/stocktake/{session}/complete', [InventoryController::class, 'complete'])->name('inventory.complete');
    Route::post('/equipment/stocktake/{session}/participants', [InventoryController::class, 'participants'])->name('inventory.participants');
    Route::delete('/equipment/stocktake/{session}', [InventoryController::class, 'destroy'])->name('inventory.destroy');

    // Management routes — each is governed by the `permission` middleware on the
    // parent group (module derived from the route name). No blanket admin gate.
    Route::group([], function () {
        // User / member management
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        // Activity pages (users/view). The static path comes before any /users/{user} route.
        Route::get('/users/activity', [UserActivityController::class, 'index'])->name('users.activity.index');
        Route::get('/users/{user}/activity', [UserActivityController::class, 'show'])->name('users.activity.show');
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::post('/users/{user}/approve', [UserController::class, 'approve'])->name('users.approve');
        Route::post('/users/{user}/password', [UserController::class, 'resetPassword'])->name('users.password');
        Route::post('/users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggleActive');
        // Clear a user's two-step sign-in (users/edit, derived from the name; 404 while the switch is off).
        Route::post('/users/{user}/two-factor-reset', [UserController::class, 'resetTwoFactor'])
            ->middleware('two-factor')->name('users.two-factor-reset');
        // Log in as this user (admin/superadmin privilege only, checked in the controller).
        Route::post('/users/{user}/impersonate', [ImpersonationController::class, 'store'])->name('users.impersonate');

        // Settings - lookup tables
        Route::resource('categories', CategoryController::class)->except(['show', 'create', 'edit']);
        Route::post('/categories/{category}/active', [CategoryController::class, 'toggleActive'])->name('categories.toggle-active');
        Route::get('/branches/{branch}/categories', [CategoryController::class, 'show'])->name('categories.show');
        Route::resource('branches', BranchController::class)->except(['create', 'edit']);
        Route::post('/branches/{branch}/players', [BranchController::class, 'syncPlayers'])->name('branches.players.sync');
        Route::post('/branches/{branch}/main', [BranchController::class, 'setMain'])->name('branches.main');
        Route::resource('equipment-categories', EquipmentCategoryController::class)->except(['show', 'create', 'edit']);
        Route::resource('storage-locations', StorageLocationController::class)->except(['show', 'create', 'edit']);
        Route::post('/jobs/quick', [MemberJobController::class, 'quickStore'])->name('jobs.quick.store');
        Route::post('/jobs/{job}/merge', [MemberJobController::class, 'merge'])->name('jobs.merge');
        Route::resource('jobs', MemberJobController::class)->except(['show', 'create', 'edit']);
        Route::resource('positions', PositionController::class)->except(['show', 'create', 'edit']);
        Route::resource('player-statuses', PlayerStatusController::class)->except(['show', 'create', 'edit']);
        Route::resource('sporting-statuses', SportingStatusController::class)->except(['show', 'create', 'edit']);
        Route::resource('document-types', DocumentTypeController::class)->except(['show', 'create', 'edit']);
        // Competitions & matches — configuration lists
        Route::resource('opponents', OpponentController::class)->except(['show', 'create', 'edit']);
        Route::resource('venues', VenueController::class)->except(['show', 'create', 'edit']);
        Route::resource('suppliers', SupplierController::class)->except(['show', 'create', 'edit']);
        // Schools and universities the players attend (academic section of the player page).
        Route::get('/institutions/geo', [InstitutionController::class, 'geo'])->name('institutions.geo');
        Route::post('/institutions/quick', [InstitutionController::class, 'quickStore'])->name('institutions.quick.store');
        Route::resource('institutions', InstitutionController::class)->except(['show', 'create', 'edit']);
        Route::get('/coaches/legacy-names', [CoachLegacyNameController::class, 'index'])->name('coaches.legacy-names.index');
        Route::post('/coaches/legacy-names', [CoachLegacyNameController::class, 'store'])->name('coaches.legacy-names.store');
        Route::get('/coaches/presence-sheet', CoachPresenceSheetController::class)->name('coaches.presence-sheet');
        Route::post('/coaches/{coach}/payments', [CoachPaymentController::class, 'store'])->name('coaches.payments.store');
        Route::post('/coaches/{coach}/adjustments', [CoachAdjustmentController::class, 'store'])->name('coaches.adjustments.store');
        Route::get('/coaches/{coach}/statement', [CoachPrintController::class, 'statement'])->name('coaches.statement');
        Route::get('/coaches/{coach}/payments/{payment}/slip', [CoachPrintController::class, 'slip'])->name('coaches.payments.slip');
        Route::delete('/coaches/{coach}/adjustments/{adjustment}', [CoachAdjustmentController::class, 'destroy'])->name('coaches.adjustments.destroy');
        Route::resource('coaches', CoachController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
        // Recurring services (spec 2026-12-25): supplier per-trip services and their trips.
        Route::get('/services/{service}/link-options', ServiceLinkOptionsController::class)->name('services.link-options');
        Route::scopeBindings()->group(function () {
            Route::post('/services/{service}/trips', [ServiceTripController::class, 'store'])->name('services.trips.store');
            Route::put('/services/{service}/trips/{trip}', [ServiceTripController::class, 'update'])->name('services.trips.update');
            Route::delete('/services/{service}/trips/{trip}', [ServiceTripController::class, 'destroy'])->name('services.trips.destroy');
        });
        // Bulk trip entry (services P2): the page with its preview, and the save.
        Route::get('/services/{service}/bulk', [ServiceBulkController::class, 'create'])->name('services.bulk.create');
        Route::post('/services/{service}/bulk', [ServiceBulkController::class, 'store'])->name('services.bulk.store');
        Route::post('/services/{service}/payments', [ServicePaymentController::class, 'store'])->name('services.payments.store');
        Route::get('/services/{service}/statement', [ServicePrintController::class, 'statement'])->name('services.statement');
        Route::resource('services', ServiceController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
        Route::resource('activity-types', ActivityTypeController::class)->except(['show', 'create', 'edit']);
        Route::resource('game-formats', GameFormatController::class)->except(['show', 'create', 'edit']);

        // Finance management — fiscal years (close/reopen), budgets, chart of accounts, accounts
        Route::get('/finance/settings', [FinanceController::class, 'settings'])->name('finance.settings');
        Route::post('/finance/years', [FiscalYearController::class, 'store'])->name('finance.years.store');
        Route::put('/finance/years/{fiscalYear}', [FiscalYearController::class, 'update'])->name('finance.years.update');
        Route::post('/finance/years/{fiscalYear}/close', [FiscalYearController::class, 'close'])->name('finance.years.close');
        Route::post('/finance/years/{fiscalYear}/reopen', [FiscalYearController::class, 'reopen'])->name('finance.years.reopen');
        Route::delete('/finance/years/{fiscalYear}', [FiscalYearController::class, 'destroy'])->name('finance.years.destroy');
        Route::put('/finance/years/{fiscalYear}/budget', [BudgetController::class, 'update'])->name('finance.budget.update');
        Route::post('/finance/categories', [FinanceCategoryController::class, 'store'])->name('finance.categories.store');
        Route::put('/finance/categories/{financeCategory}', [FinanceCategoryController::class, 'update'])->name('finance.categories.update');
        Route::delete('/finance/categories/{financeCategory}', [FinanceCategoryController::class, 'destroy'])->name('finance.categories.destroy');
        Route::post('/finance/accounts', [FinanceAccountController::class, 'store'])->name('finance.accounts.store');
        Route::put('/finance/accounts/{financeAccount}', [FinanceAccountController::class, 'update'])->name('finance.accounts.update');
        Route::delete('/finance/accounts/{financeAccount}', [FinanceAccountController::class, 'destroy'])->name('finance.accounts.destroy');

        // Board of Directors — members, meetings, minutes, action tasks
        Route::get('/board', [BoardController::class, 'index'])->name('board.index');
        Route::get('/board/calendar', [BoardController::class, 'calendar'])->name('board.calendar');
        Route::get('/board/members', [BoardController::class, 'members'])->name('board.members');
        Route::get('/board/members/export', [BoardController::class, 'exportMembers'])->name('board.members.export');
        Route::post('/board/members', [BoardMemberController::class, 'store'])->name('board.members.store');
        Route::post('/board/members/{boardMember}', [BoardMemberController::class, 'update'])->name('board.members.update');
        Route::delete('/board/members/{boardMember}', [BoardMemberController::class, 'destroy'])->name('board.members.destroy');

        // Board terms (mandates)
        Route::post('/board/terms', [BoardTermController::class, 'store'])->name('board.terms.store');
        Route::put('/board/terms/{boardTerm}', [BoardTermController::class, 'update'])->name('board.terms.update');
        Route::post('/board/terms/{boardTerm}/copy-previous', [BoardTermController::class, 'copyPrevious'])->name('board.terms.copy-previous');
        Route::delete('/board/terms/{boardTerm}', [BoardTermController::class, 'destroy'])->name('board.terms.destroy');

        // Board roles (managed lookup)
        Route::resource('board-roles', BoardRoleController::class)->except(['show', 'create', 'edit']);

        // Board committees (managed lookup) and their seats, set from the organigram
        Route::resource('board-committees', BoardCommitteeController::class)->except(['show', 'create', 'edit']);
        Route::post('/board/committees/{committee}/members', [BoardCommitteeMemberController::class, 'store'])->name('board.committees.members.store');
        Route::put('/board/committees/{committee}/members/{boardMember}', [BoardCommitteeMemberController::class, 'update'])->name('board.committees.members.update');
        Route::delete('/board/committees/{committee}/members/{boardMember}', [BoardCommitteeMemberController::class, 'destroy'])->name('board.committees.members.destroy');

        Route::get('/board/meetings', [BoardController::class, 'meetings'])->name('board.meetings');
        Route::get('/board/meetings/{meeting}', [BoardController::class, 'meeting'])->name('board.meetings.show');
        Route::get('/board/meetings/{meeting}/minutes', [ReportController::class, 'boardMinutes'])->name('board.meetings.minutes');
        Route::post('/board/meetings', [BoardMeetingController::class, 'store'])->name('board.meetings.store');
        Route::put('/board/meetings/{meeting}', [BoardMeetingController::class, 'update'])->name('board.meetings.update');
        Route::put('/board/meetings/{meeting}/attendance', [BoardMeetingController::class, 'attendance'])->name('board.meetings.attendance');
        Route::post('/board/meetings/{meeting}/attachment', [BoardMeetingController::class, 'attachment'])->name('board.meetings.attachment');
        // Minutes are private: this (auth + board/view) is the only way to read them.
        Route::get('/board/meetings/{meeting}/attachment', [BoardMeetingController::class, 'showAttachment'])->name('board.meetings.attachment.show');
        Route::delete('/board/meetings/{meeting}/attachment', [BoardMeetingController::class, 'deleteAttachment'])->name('board.meetings.attachment.delete');
        // Cancel keeps the record (who/when/why); delete erases it.
        Route::post('/board/meetings/{meeting}/cancel', [BoardMeetingController::class, 'cancel'])->name('board.meetings.cancel');
        Route::delete('/board/meetings/{meeting}', [BoardMeetingController::class, 'destroy'])->name('board.meetings.destroy');

        // Social activities (P1 of the literary report work).
        Route::resource('activities', ActivityController::class);
        Route::scopeBindings()->group(function () {
            Route::post('/activities/{activity}/photos', [ActivityPhotoController::class, 'store'])->name('activities.photos.store');
            Route::put('/activities/{activity}/photos/{photo}', [ActivityPhotoController::class, 'update'])->name('activities.photos.update');
            Route::delete('/activities/{activity}/photos/{photo}', [ActivityPhotoController::class, 'destroy'])->name('activities.photos.destroy');
            Route::post('/activities/{activity}/files', [ActivityFileController::class, 'store'])->name('activities.files.store');
            Route::get('/activities/{activity}/files/{file}', [ActivityFileController::class, 'show'])->name('activities.files.show');
            Route::delete('/activities/{activity}/files/{file}', [ActivityFileController::class, 'destroy'])->name('activities.files.destroy');
        });

        // Literary report (P2): saved editions, PDF computed live.
        Route::resource('literary-reports', LiteraryReportController::class)->except(['show', 'create']);
        Route::get('/literary-reports/{literaryReport}/pdf', [LiteraryReportController::class, 'pdf'])->name('literary-reports.pdf');

        Route::get('/board/tasks', [BoardController::class, 'tasks'])->name('board.tasks');
        Route::get('/board/tasks/export', [BoardController::class, 'exportTasks'])->name('board.tasks.export');
        Route::post('/board/tasks', [BoardTaskController::class, 'store'])->name('board.tasks.store');
        Route::put('/board/tasks/{boardTask}', [BoardTaskController::class, 'update'])->name('board.tasks.update');
        Route::delete('/board/tasks/{boardTask}', [BoardTaskController::class, 'destroy'])->name('board.tasks.destroy');

        // Player attendance at category trainings (module `attendance`).
        Route::get('/attendance', [AttendanceCalendarController::class, 'index'])->name('attendance.index');
        Route::get('/attendance/stats', [AttendanceStatsController::class, 'index'])->name('attendance.stats');
        Route::get('/attendance/stats/export', [AttendanceStatsController::class, 'export'])->name('attendance.stats.export');
        // Follow-up: players at risk (page + XLSX/CSV); both only read.
        Route::get('/attendance/alerts', [AttendanceAlertsController::class, 'index'])->name('attendance.alerts');
        Route::get('/attendance/alerts/export', [AttendanceAlertsController::class, 'export'])->name('attendance.alerts.export');
        // Follow-up: a category's ranking for a month or a season.
        Route::get('/attendance/ranking', [AttendanceRankingController::class, 'index'])->name('attendance.ranking');
        Route::get('/attendance/certificates', [AttendanceRankingController::class, 'certificates'])->name('attendance.certificates');
        // Follow-up: the club's injuries (current and in the period).
        Route::get('/attendance/injuries', [AttendanceInjuryController::class, 'index'])->name('attendance.injuries');
        // A player's attendance for the profile card: named attendance.* so it needs attendance/view.
        Route::get('/attendance/players/{player}', [AttendancePlayerController::class, 'show'])->name('attendance.players.show');
        Route::get('/attendance/players/{player}/report', [AttendancePlayerController::class, 'report'])->name('attendance.players.report');
        Route::get('/attendance/players/{player}/letter', [AttendancePlayerController::class, 'letter'])->name('attendance.players.letter');
        // Details of an injury spell (spells are built from the marks); all writes need attendance/edit.
        Route::post('/attendance/players/{player}/injury-notes', [AttendanceInjuryController::class, 'store'])->name('attendance.injury-notes.store');
        Route::put('/attendance/injury-notes/{note}', [AttendanceInjuryController::class, 'update'])->name('attendance.injury-notes.update');
        Route::delete('/attendance/injury-notes/{note}', [AttendanceInjuryController::class, 'destroy'])->name('attendance.injury-notes.destroy');
        Route::get('/attendance/grid', [AttendanceGridController::class, 'show'])->name('attendance.grid');
        Route::post('/attendance/grid', [AttendanceGridController::class, 'save'])->name('attendance.grid.save');
        // Paper sheets to print and fill in by hand (A4 PDFs); both only read.
        Route::get('/attendance/sheets/month', [AttendanceSheetController::class, 'month'])->name('attendance.sheets.month');
        Route::get('/attendance/sheets/period', AttendancePeriodSheetController::class)->name('attendance.sheets.period');
        Route::get('/attendance/sheets/sessions/{session}', [AttendanceSheetController::class, 'session'])->name('attendance.sheets.session');
        Route::post('/attendance/sessions', [TrainingSessionController::class, 'store'])->name('attendance.sessions.store');
        Route::get('/attendance/sessions/{session}', [AttendanceController::class, 'show'])->name('attendance.sessions.show');
        Route::put('/attendance/sessions/{session}/marks', [AttendanceController::class, 'saveMarks'])->name('attendance.sessions.marks');
        Route::put('/attendance/sessions/{session}/coaches', [SessionCoachController::class, 'update'])->name('attendance.sessions.coaches');
        Route::post('/attendance/sessions/{session}/cancel', [TrainingSessionController::class, 'cancel'])->name('attendance.sessions.cancel');
        Route::put('/attendance/sessions/{session}', [TrainingSessionController::class, 'update'])->name('attendance.sessions.update');
        Route::post('/attendance/sessions/{session}/reset', [TrainingSessionController::class, 'reset'])->name('attendance.sessions.reset');
        Route::delete('/attendance/sessions/{session}', [TrainingSessionController::class, 'destroy'])->name('attendance.sessions.destroy');
        Route::get('/attendance/settings', [AttendanceSettingsController::class, 'index'])->name('attendance.settings');
        Route::put('/attendance/settings', [AttendanceSettingsController::class, 'update'])->name('attendance.settings.update');
        Route::put('/attendance/settings/letter', [AttendanceSettingsController::class, 'updateLetter'])->name('attendance.settings.letter');
        // The owner's custom codes; every write needs attendance/edit (config/permissions.php).
        Route::post('/attendance/custom-statuses', [AttendanceCustomStatusController::class, 'store'])->name('attendance.custom-statuses.store');
        Route::put('/attendance/custom-statuses/{customStatus}', [AttendanceCustomStatusController::class, 'update'])->name('attendance.custom-statuses.update');
        Route::delete('/attendance/custom-statuses/{customStatus}', [AttendanceCustomStatusController::class, 'destroy'])->name('attendance.custom-statuses.destroy');
        Route::post('/attendance/schedules', [AttendanceSettingsController::class, 'storeSchedule'])->name('attendance.schedules.store');
        Route::put('/attendance/schedules/{schedule}', [AttendanceSettingsController::class, 'updateSchedule'])->name('attendance.schedules.update');
        Route::delete('/attendance/schedules/{schedule}', [AttendanceSettingsController::class, 'destroySchedule'])->name('attendance.schedules.destroy');
        // Training groups inside a category; every write needs attendance/edit (config/permissions.php).
        Route::post('/attendance/groups', [AttendanceGroupController::class, 'store'])->name('attendance.groups.store');
        Route::put('/attendance/groups/{group}', [AttendanceGroupController::class, 'update'])->name('attendance.groups.update');
        Route::delete('/attendance/groups/{group}', [AttendanceGroupController::class, 'destroy'])->name('attendance.groups.destroy');
        Route::put('/attendance/groups/{group}/members', [AttendanceGroupController::class, 'members'])->name('attendance.groups.members.update');
        Route::post('/attendance/closures', [AttendanceSettingsController::class, 'storeClosure'])->name('attendance.closures.store');
        Route::delete('/attendance/closures/{closure}', [AttendanceSettingsController::class, 'destroyClosure'])->name('attendance.closures.destroy');
        Route::post('/attendance/preseason-targets', [AttendanceSettingsController::class, 'storeTarget'])->name('attendance.preseason-targets.store');
        // Competitions & matches. Coaches are limited to their own teams in the controllers (TeamAccess).
        Route::get('/teams', [TeamController::class, 'index'])->name('teams.index');
        Route::post('/teams', [TeamController::class, 'store'])->name('teams.store');
        Route::get('/teams/{team}', [TeamController::class, 'show'])->name('teams.show');
        Route::put('/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
        Route::delete('/teams/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
        Route::put('/teams/{team}/roster', [TeamRosterController::class, 'update'])->name('teams.roster.update');
        Route::post('/teams/{team}/roster/copy', [TeamRosterController::class, 'copy'])->name('teams.roster.copy');
        Route::put('/teams/{team}/coaches', [TeamCoachController::class, 'update'])->name('teams.coaches.update');
        Route::get('/competitions', [CompetitionController::class, 'index'])->name('competitions.index');
        Route::post('/competitions', [CompetitionController::class, 'store'])->name('competitions.store');
        Route::get('/competitions/{competition}', [CompetitionController::class, 'show'])->name('competitions.show');
        Route::put('/competitions/{competition}', [CompetitionController::class, 'update'])->name('competitions.update');
        Route::delete('/competitions/{competition}', [CompetitionController::class, 'destroy'])->name('competitions.destroy');
        Route::put('/competitions/{competition}/squad', [CompetitionSquadController::class, 'update'])->name('competitions.squad.update');
        Route::post('/competitions/{competition}/suspensions', [CompetitionSuspensionController::class, 'store'])->name('competitions.suspensions.store');
        Route::delete('/competitions/{competition}/suspensions/{suspension}', [CompetitionSuspensionController::class, 'destroy'])->name('competitions.suspensions.destroy');

        Route::get('/games', [GameController::class, 'index'])->name('games.index');
        Route::post('/games', [GameController::class, 'store'])->name('games.store');
        Route::get('/games/stats', [GameStatsController::class, 'index'])->name('games.stats');
        Route::get('/games/stats/export', [GameStatsController::class, 'export'])->name('games.stats.export');
        Route::get('/games/players/{player}', [GamePlayerStatsController::class, 'show'])->name('games.players.show');
        Route::get('/games/{game}', [GameController::class, 'show'])->name('games.show');
        Route::put('/games/{game}', [GameController::class, 'update'])->name('games.update');
        Route::delete('/games/{game}', [GameController::class, 'destroy'])->name('games.destroy');
        Route::put('/games/{game}/call-up', [GameCallUpController::class, 'update'])->name('games.call-up.update');
        Route::get('/games/{game}/convocation', [GameCallUpController::class, 'convocation'])->name('games.convocation');
        Route::put('/games/{game}/lineup', [GameLineupController::class, 'update'])->name('games.lineup.update');
        Route::put('/games/{game}/report', [GameReportController::class, 'update'])->name('games.report.update');
        Route::get('/games/{game}/lineup-sheet', [GameSheetController::class, 'lineup'])->name('games.lineup-sheet');
        Route::get('/games/{game}/report-sheet', [GameSheetController::class, 'report'])->name('games.report-sheet');

        // Website configuration
        Route::get('/settings', [WebsiteConfigController::class, 'show'])->name('settings.show');
        Route::put('/settings', [WebsiteConfigController::class, 'update'])->name('settings.update');
        // Lightweight, flash-free endpoint so picking a club color auto-saves instantly.
        Route::put('/settings/theme', [WebsiteConfigController::class, 'updateTheme'])->name('settings.theme');
    });

    // Role & access management — superadmin only (not module-mapped).
    Route::middleware('superadmin')->group(function () {
        Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

        // Old membership IDs to BRANCHCODE-YEAR-NNNNN, after the codes are chosen.
        Route::get('/membership-ids', [MembershipIdController::class, 'index'])->name('membership-ids.index');
        Route::post('/membership-ids/convert', [MembershipIdController::class, 'convert'])->name('membership-ids.convert');
        Route::post('/membership-ids/undo', [MembershipIdController::class, 'undo'])->name('membership-ids.undo');
    });

    // Database backup & restore — desktop app only, superadmin only.
    // Route names are intentionally unmapped in config/permissions.php: the
    // `permission` middleware passes unmapped names through, and `superadmin` gates them.
    Route::middleware(['desktop', 'superadmin'])->group(function () {
        Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
        Route::post('/backups', [BackupController::class, 'store'])->name('backups.store');
        Route::post('/backups/tick', [BackupController::class, 'tick'])->name('backups.tick');
        Route::put('/backups/settings', [BackupController::class, 'updateSettings'])->name('backups.settings');
        Route::post('/backups/folder', [BackupController::class, 'chooseFolder'])->name('backups.folder');
        Route::post('/backups/restore', [BackupController::class, 'restore'])->name('backups.restore');
        Route::post('/backups/reveal', [BackupController::class, 'reveal'])->name('backups.reveal');

        // Dismisses the persistent restore banner (the `lastRestore` page prop). MUST stay
        // above /backups/{name}: that route would otherwise match this URL first and try to
        // delete a backup called "last-restore".
        Route::delete('/backups/last-restore', [BackupController::class, 'dismissLastRestore'])
            ->name('backups.last-restore.dismiss');

        Route::delete('/backups/{name}', [BackupController::class, 'destroy'])->name('backups.destroy');
    });
});

require __DIR__.'/auth.php';
