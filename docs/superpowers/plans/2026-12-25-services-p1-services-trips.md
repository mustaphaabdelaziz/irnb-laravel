# Services P1: Services and Trips — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a «الخدمات» (Services) module: a service is a supplier + name + default price per trip, and each service gets trips recorded by hand. A trip can optionally be linked to a training session, a match or an activity, and carries branch / category / group tags.

**Architecture:**
- Two tables (`services`, `service_trips`) and two models.
- Permissions and module registration:
  - a new `services` permission module, gated by the route-name permission middleware;
  - a grant migration for the system roles;
  - a sidebar entry in the Finance group.
- Two controllers follow the coach-module patterns: `ServiceController` (list + page) and `ServiceTripController` (trip CRUD).
- `App\Services\Services\ServiceLinks` builds the link options for a date and describes the links of saved trips (label, cancelled, removed).
- Money (prices, totals, expense category) is sent and saved only with Finance → view (`App\Support\Money::canSee`).

**Tech Stack:** Laravel 13, PHPUnit 11 (`#[Test]`), Inertia + Vue 3.4 `<script setup>` (`defineModel`), vue-i18n flat dotted keys, `node --test` for JS units.

Spec: `docs/superpowers/specs/2026-12-25-recurring-services-design.md`, package **P1** (decisions D2–D5, D7, D8). Packages P2 (bulk entry) and P3 (money: ledger, payments, statement, help article) come later, each with its own plan.

## Global Constraints

- Menu and module name: «الخدمات» / « Services » / "Services" (owner confirmed).
- Trips are recorded by hand. A link is **information only**: it is never created automatically and never changes a session, match or activity.
- Link types are exactly `training_session`, `game` and `activity`, stored as these strings in `service_trips.linked_type`. `linked_id` is a plain unsigned bigint with no FK.
- The same service cannot log the same linked item twice (unique `service_id, linked_type, linked_id`). Unlinked trips (NULLs) are not limited by it.
- A trip's `price` is frozen when it is saved. It is prefilled from `services.default_price` and editable per trip.
- Dates are stored as `string(10)` `Y-m-d`, as in the coach tables.
- **Money gate:**
  - Without Finance → view, the server never sends `default_price`, `price`, totals or `finance_category_id`, and never saves them.
  - A trip added by such a user gets the service's default price.
  - Editing a trip's price needs Finance → view.
- A trip whose linked session or match was later cancelled (or postponed), or whose linked item no longer exists, keeps its row. It is shown with a warning badge and nothing is removed automatically.
- A service with trips cannot be deleted, only deactivated (`flash.service_in_use`).
- Name FKs explicitly in migrations, because MySQL FK names are unique per database.
- Never delete `transactions` rows. P1 writes no transactions at all.
- vue-i18n flat dotted keys; use `t()` directly, never `te()`. A key segment after a message must not be a String method name, so never use keys like `svc.link` or `svc.search`. Every key goes into ar, fr and en.
- Every `flash.*` key a controller uses must exist in all three catalogs (`tests/Feature/FlashTranslationTest.php`).
- Stage files explicitly (`git add <path>`), never `git add -A` or `.`.
- Work in a worktree `D:\irnb-services-p1` on branch `feat/services-p1`, with `vendor` and `node_modules` copied (no junctions).
  - Then run `composer dump-autoload` (composer.bat ships with the WinGet PHP 8.3) and `npm run build` once.
  - Run `php artisan config:clear` before tests, because tests refuse a cached config.
- PHP tests: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit <path>`. Never run two test runs in parallel.
- Factories exist only for `User` and `Role`. Create every other model with `Model::create([...])`. A role-limited user is made with `User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $perms])->id])`. Admin is `User::factory()->admin()->create()`.

## File map

| File | Responsibility |
|------|----------------|
| `database/migrations/2026_12_25_100000_create_services_tables.php` | `services` + `service_trips` |
| `database/migrations/2026_12_25_100001_grant_service_permissions.php` | Gives system roles the `services` rights |
| `app/Models/Service.php`, `app/Models/ServiceTrip.php` | Models |
| `app/Models/Supplier.php` | `services()` relation, `isInUse()` counts services |
| `config/permissions.php`, `app/Models/Role.php` | Register the `services` module + the link-options override |
| `config/activity.php` | Route-mapped activity log for services and trips |
| `app/Support/ServiceLookups.php` | Lookup lists (suppliers, expense categories, branches, categories, groups) |
| `app/Http/Controllers/ServiceController.php` | List, page, create, update, delete |
| `app/Services/Services/ServiceLinks.php` | Link options for a date; link descriptions for saved trips |
| `app/Http/Controllers/ServiceLinkOptionsController.php` | JSON endpoint for the trip form's link picker |
| `app/Http/Controllers/ServiceTripController.php` | Trip create, update, delete |
| `routes/web.php` | Routes |
| `resources/js/lib/serviceTags.js` | Tag ids → readable text (unit-tested) |
| `resources/js/Pages/Services/Index.vue` | Services list + service form |
| `resources/js/Pages/Services/Show.vue` | Service page + trips list |
| `resources/js/Pages/Services/Partials/TagFields.vue` | Branch → category → group cascade (shared) |
| `resources/js/Pages/Services/Partials/TripModal.vue` | Trip form with link picker |
| `resources/js/Composables/useNavigation.js`, `resources/js/Components/Icon.vue` | Sidebar entry + `bus` icon |
| `resources/js/i18n/{ar,fr,en}.json` | Strings |
| `tests/Feature/Services/*.php`, `tests/js/serviceTags.test.mjs` | Tests |

---

### Task 1: Schema, models and the `services` permission module

**Files:**
- Create: `database/migrations/2026_12_25_100000_create_services_tables.php`
- Create: `database/migrations/2026_12_25_100001_grant_service_permissions.php`
- Create: `app/Models/Service.php`, `app/Models/ServiceTrip.php`
- Modify: `app/Models/Supplier.php` (relations + `isInUse()` at line 46-49)
- Modify: `config/permissions.php` (`'modules'` after `'suppliers' => 'suppliers',`; `'overrides'` after `'coaches.payments.slip' => ['finance', 'view'],`)
- Modify: `app/Models/Role.php:23-54` (`MODULE_GROUPS['finance']` and `MODULES`)
- Modify: `resources/js/i18n/{ar,fr,en}.json` (key `services`)
- Test: `tests/Feature/Services/ServiceSchemaTest.php`

**Interfaces:**
- Produces:
  - `App\Models\Service`: fillable `supplier_id, name, default_price, finance_category_id, branch_id, category_id, group_id, is_active, notes`. Relations `supplier()`, `financeCategory()`, `branch()`, `category()`, `group()` (TrainingGroup), `trips()` (hasMany ServiceTrip). Method `isInUse(): bool`.
  - `App\Models\ServiceTrip`: const `LINK_TYPES = ['training_session', 'game', 'activity']`. Fillable `service_id, date, price, linked_type, linked_id, branch_id, category_id, group_id, note, created_by`. Relations `service()`, `branch()`, `category()`, `group()`, `createdBy()`.
  - Permission module key `services`. The route name `services.link-options` maps to `['services', 'view']`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Services/ServiceSchemaTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Support\PermissionMap;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ServiceSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function service(): Service
    {
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);

        return Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500]);
    }

    #[Test]
    public function a_service_has_trips_with_frozen_prices(): void
    {
        $service = $this->service();
        $trip = $service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);

        $this->assertTrue($service->is_active);
        $this->assertSame('1500.00', $service->default_price);
        $this->assertSame('1500.00', $trip->price);
        $this->assertSame('Transport Amine', $service->supplier->name);
        $this->assertTrue($service->isInUse());
        $this->assertTrue($service->supplier->isInUse());
        $this->assertSame(['training_session', 'game', 'activity'], ServiceTrip::LINK_TYPES);
    }

    #[Test]
    public function the_same_linked_item_cannot_be_logged_twice_but_unlinked_trips_can(): void
    {
        $service = $this->service();
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => 7]);

        $this->expectException(QueryException::class);
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => 7]);
    }

    #[Test]
    public function a_supplier_with_a_service_cannot_be_deleted(): void
    {
        $service = $this->service();

        $this->expectException(QueryException::class);
        $service->supplier->delete();
    }

    #[Test]
    public function services_is_a_finance_permission_module(): void
    {
        $this->assertContains('services', Role::MODULES);
        $this->assertContains('services', Role::MODULE_GROUPS['finance']);
        $this->assertSame(['services', 'view'], PermissionMap::resolve('services.index'));
        $this->assertSame(['services', 'view'], PermissionMap::resolve('services.show'));
        $this->assertSame(['services', 'view'], PermissionMap::resolve('services.link-options'));
        $this->assertSame(['services', 'add'], PermissionMap::resolve('services.trips.store'));
        $this->assertSame(['services', 'edit'], PermissionMap::resolve('services.trips.update'));
        $this->assertSame(['services', 'delete'], PermissionMap::resolve('services.trips.destroy'));
    }

    #[Test]
    public function the_grant_migration_gives_system_roles_the_services_rights_once(): void
    {
        $system = Role::factory()->create(['is_system' => true, 'permissions' => ['players' => ['view']]]);
        $custom = Role::factory()->create(['is_system' => false, 'permissions' => ['players' => ['view']]]);
        $limited = Role::factory()->create(['is_system' => true, 'permissions' => ['services' => ['view']]]);

        (require database_path('migrations/2026_12_25_100001_grant_service_permissions.php'))->up();

        $this->assertSame(['view', 'add', 'edit', 'delete'], $system->fresh()->permissions['services']);
        $this->assertArrayNotHasKey('services', $custom->fresh()->permissions);
        // Already set: left as the club chose.
        $this->assertSame(['view'], $limited->fresh()->permissions['services']);
    }
}
```

Before running, check that `PermissionMap::resolve()` returns `[module, action]` as a list: `grep -n "public static function resolve" -A20 app/Support/PermissionMap.php`. If it returns another shape (for example `['module' => …, 'action' => …]`), change these assertions to match. Don't change `PermissionMap`. Also check that `Role` casts `permissions` to an array (`grep -n "permissions" app/Models/Role.php | head`).

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceSchemaTest.php`
Expected: FAIL / errors, because class `App\Models\Service` is not found.

- [ ] **Step 3: Create the tables migration**

`database/migrations/2026_12_25_100000_create_services_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring services (spec 2026-12-25, P1): a supplier's per-trip service,
 * and the trips recorded by hand. A trip's link to a session, match or
 * activity is information only (no FK: the item may be deleted later).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id');
            $table->string('name', 150);
            $table->decimal('default_price', 12, 2)->default(0);
            $table->unsignedBigInteger('finance_category_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('group_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('supplier_id', 'services_supplier_fk')->references('id')->on('suppliers')->restrictOnDelete();
            $table->foreign('finance_category_id', 'services_fincat_fk')->references('id')->on('finance_categories')->nullOnDelete();
            $table->foreign('branch_id', 'services_branch_fk')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('category_id', 'services_category_fk')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('group_id', 'services_group_fk')->references('id')->on('training_groups')->nullOnDelete();
        });

        Schema::create('service_trips', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_id');
            $table->string('date', 10);
            $table->decimal('price', 12, 2);
            $table->string('linked_type', 20)->nullable();
            $table->unsignedBigInteger('linked_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('group_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['service_id', 'linked_type', 'linked_id'], 'service_trips_link_unique');
            $table->index(['service_id', 'date'], 'service_trips_service_date_index');
            $table->index(['linked_type', 'linked_id'], 'service_trips_link_index');
            $table->foreign('service_id', 'service_trips_service_fk')->references('id')->on('services')->restrictOnDelete();
            $table->foreign('branch_id', 'service_trips_branch_fk')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('category_id', 'service_trips_category_fk')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('group_id', 'service_trips_group_fk')->references('id')->on('training_groups')->nullOnDelete();
            $table->foreign('created_by', 'service_trips_created_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_trips');
        Schema::dropIfExists('services');
    }
};
```

- [ ] **Step 4: Create the grant migration**

`database/migrations/2026_12_25_100001_grant_service_permissions.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The new Services right (spec 2026-12-25): system roles get it in full, as
 * for coaches. Idempotent — the desktop build never seeds. A role that
 * already says something about services keeps it.
 */
return new class extends Migration
{
    private const GRANT = ['services' => ['view', 'add', 'edit', 'delete']];

    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        foreach (DB::table('roles')->where('is_system', true)->get(['id', 'permissions']) as $role) {
            $permissions = json_decode((string) $role->permissions, true) ?: [];
            foreach (self::GRANT as $module => $actions) {
                $permissions[$module] ??= $actions;
            }
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions)]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        foreach (DB::table('roles')->get(['id', 'permissions']) as $role) {
            $permissions = json_decode((string) $role->permissions, true) ?: [];
            unset($permissions['services']);
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions)]);
        }
    }
};
```

- [ ] **Step 5: Create the models**

`app/Models/Service.php`:

```php
<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supplier's per-trip service (spec 2026-12-25), e.g. "Bus natation".
 * default_price and finance_category_id are money: Finance → view only.
 */
class Service extends Model
{
    use SerializesClubDates;

    protected $fillable = [
        'supplier_id', 'name', 'default_price', 'finance_category_id',
        'branch_id', 'category_id', 'group_id', 'is_active', 'notes',
    ];

    protected $attributes = ['default_price' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'default_price' => 'decimal:2',
            'is_active' => 'boolean',
            'supplier_id' => 'integer',
            'finance_category_id' => 'integer',
            'branch_id' => 'integer',
            'category_id' => 'integer',
            'group_id' => 'integer',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function financeCategory(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TrainingGroup::class, 'group_id');
    }

    public function trips(): HasMany
    {
        return $this->hasMany(ServiceTrip::class);
    }

    /** Trips point at it: deleting would lose what is owed — deactivate instead. */
    public function isInUse(): bool
    {
        return $this->trips()->exists();
    }
}
```

`app/Models/ServiceTrip.php`:

```php
<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One trip of a service, recorded by hand. price is frozen when saved.
 * linked_type / linked_id point, for information only, at the session,
 * match or activity the trip served (spec 2026-12-25, D2).
 */
class ServiceTrip extends Model
{
    use SerializesClubDates;

    public const LINK_TYPES = ['training_session', 'game', 'activity'];

    protected $fillable = [
        'service_id', 'date', 'price', 'linked_type', 'linked_id',
        'branch_id', 'category_id', 'group_id', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'service_id' => 'integer',
            'linked_id' => 'integer',
            'branch_id' => 'integer',
            'category_id' => 'integer',
            'group_id' => 'integer',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TrainingGroup::class, 'group_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
```

- [ ] **Step 6: Supplier relation and in-use check**

In `app/Models/Supplier.php`, add the import if missing (`use Illuminate\Database\Eloquent\Relations\HasMany;`) and add this relation before `isInUse()`:

```php
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }
```

Then replace the body of `isInUse()`:

```php
        return $this->transactions()->exists() || $this->paymentOrders()->exists() || $this->purchaseOrders()->exists();
```

with:

```php
        return $this->transactions()->exists() || $this->paymentOrders()->exists() || $this->purchaseOrders()->exists()
            || $this->services()->exists();
```

- [ ] **Step 7: Register the permission module**

In `config/permissions.php`, under `'modules'`, right after `'suppliers' => 'suppliers',`, add:

```php
        'services' => 'services',
```

Under `'overrides'`, right after `'coaches.payments.slip' => ['finance', 'view'],`, add:

```php
        // The trip form's link picker only reads (spec 2026-12-25).
        'services.link-options' => ['services', 'view'],
```

In `app/Models/Role.php`:
- In `MODULE_GROUPS`, change the finance line to `'finance' => ['transactions', 'payment_orders', 'purchase_orders', 'services', 'finance', 'reports'],`
- In `MODULES`, change the line `'transactions', 'payment_orders', 'purchase_orders', 'finance', 'reports',` to `'transactions', 'payment_orders', 'purchase_orders', 'services', 'finance', 'reports',`.

- [ ] **Step 8: Module label key**

The roles grid labels each module with `t(moduleKey)`. Add the flat key `"services"` to the three catalogs, next to `"coaches"` (keep the same position in all three):
- ar: `"services": "الخدمات",`
- fr: `"services": "Services",`
- en: `"services": "Services",`

- [ ] **Step 9: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceSchemaTest.php`
Expected: PASS (5 tests).

Then run the existing permission and role tests, which may list modules:

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "Permission|Role" tests/Feature`
Expected: PASS.

If a test fails because it pins the exact module list or count, update that list in the test to include `services` in the finance group. That is an expected consequence of a new module. Any other failure, report it.

Then run: `npm run i18n:check`
Expected: exit 0.

- [ ] **Step 10: Commit**

```bash
git add database/migrations/2026_12_25_100000_create_services_tables.php database/migrations/2026_12_25_100001_grant_service_permissions.php app/Models/Service.php app/Models/ServiceTrip.php app/Models/Supplier.php config/permissions.php app/Models/Role.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Services/ServiceSchemaTest.php
# plus any permission test file you had to update in Step 9
git commit -m "feat(services): services and trips tables, models and the services right

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Services list page (create, edit, delete, money gate)

**Files:**
- Create: `app/Support/ServiceLookups.php`
- Create: `app/Http/Controllers/ServiceController.php` (index/store/update/destroy; `show` comes in Task 4)
- Create: `resources/js/lib/serviceTags.js`, `tests/js/serviceTags.test.mjs`
- Create: `resources/js/Pages/Services/Partials/TagFields.vue`
- Create: `resources/js/Pages/Services/Index.vue`
- Modify: `routes/web.php` (import + routes after the coaches block, ~line 513)
- Modify: `resources/js/Composables/useNavigation.js:41-49` (Finance group)
- Modify: `resources/js/Components/Icon.vue` (add `bus`)
- Modify: `config/activity.php` (`$settingLists`)
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Services/ServiceCrudTest.php`

**Interfaces:**
- Consumes: `Service`, `ServiceTrip`, the `services` module (Task 1); `App\Support\Money::canSee(?User): bool`; `App\Support\FiscalPeriod::currentKey(): int`, `::start(int): CarbonImmutable`, `::end(int): CarbonImmutable`; `TrainingGroup::options(?int $categoryId = null): Collection` of `{id, branch_id, category_id, name}`; `categoriesForBranch()` (`resources/js/lib/categoryPicker.js`) and `groupsFor()` (`resources/js/lib/groupPicker.js`).
- Produces:
  - `App\Support\ServiceLookups::tags(): array` → `['branches' => [{id,name}], 'categories' => [{id,name,branch_id,is_active}], 'groups' => [{id,branch_id,category_id,name}]]`.
  - `ServiceLookups::suppliers(?int $keepId = null): array` → `[{value,label,description}]`.
  - `ServiceLookups::expenseCategories(?int $keepId = null): array` → `[{id,name}]`.
  - `ServiceController::serviceProps(Service $service, bool $money): array`, a public static method reused by Task 4.
  - `resources/js/lib/serviceTags.js` exports `tagText(item, lookups, separator = ' · '): string`.
  - `TagFields.vue` with `defineModel` models `branchId`, `categoryId`, `groupId` and props `branches`, `categories`, `groups`.
  - Routes `services.index`, `services.store`, `services.update`, `services.destroy` (`services.show` is registered now and implemented in Task 4).
  - i18n keys `svc.*`, listed in Step 9.

- [ ] **Step 1: Write the failing feature test**

`tests/Feature/Services/ServiceCrudTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Models\FinanceCategory;
use App\Models\Role;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ServiceCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Season 2026/2027 is the current one.
        Carbon::setTestNow('2026-12-25 10:00:00');
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    private function supplier(): Supplier
    {
        return Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
    }

    private function transport(): FinanceCategory
    {
        return FinanceCategory::create(['type' => 'expense', 'name' => 'Transport', 'is_active' => true]);
    }

    #[Test]
    public function the_list_needs_the_services_right(): void
    {
        $this->actingAs($this->userWith(['players' => ['view']]))->get(route('services.index'))->assertForbidden();
        $this->actingAs($this->userWith(['services' => ['view']]))->get(route('services.index'))->assertOk();
    }

    #[Test]
    public function the_list_shows_season_trips_and_hides_money_without_finance(): void
    {
        $service = Service::create(['supplier_id' => $this->supplier()->id, 'name' => 'Bus natation', 'default_price' => 1500]);
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);
        $service->trips()->create(['date' => '2026-12-23', 'price' => 1800]);
        // Last season: not counted.
        $service->trips()->create(['date' => '2026-05-10', 'price' => 1000]);

        $this->actingAs($this->userWith(['services' => ['view']]))->get(route('services.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Services/Index')
                ->where('services.0.name', 'Bus natation')
                ->where('services.0.supplier_name', 'Transport Amine')
                ->where('services.0.season_trips', 2)
                ->where('services.0.in_use', true)
                ->missing('services.0.default_price')
                ->missing('services.0.season_total')
                ->missing('services.0.finance_category_id')
                ->where('canSeeMoney', false)
                ->where('expenseCategories', []));

        $this->actingAs($this->userWith(['services' => ['view'], 'finance' => ['view']]))->get(route('services.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('services.0.default_price', '1500.00')
                ->where('services.0.season_total', '3300.00')
                ->where('canSeeMoney', true));
    }

    #[Test]
    public function a_service_is_created_with_money_only_when_allowed(): void
    {
        $supplier = $this->supplier();
        $category = $this->transport();
        $payload = ['supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500, 'finance_category_id' => $category->id];

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.store'), $payload)
            ->assertSessionHas('success', 'flash.service_created');
        $plain = Service::firstWhere('name', 'Bus natation');
        $this->assertSame('0.00', $plain->default_price);
        $this->assertNull($plain->finance_category_id);

        $this->actingAs($this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]))
            ->post(route('services.store'), ['name' => 'Bus foot'] + $payload);
        $priced = Service::firstWhere('name', 'Bus foot');
        $this->assertSame('1500.00', $priced->default_price);
        $this->assertSame($category->id, $priced->finance_category_id);
    }

    #[Test]
    public function editing_without_finance_keeps_the_price(): void
    {
        $service = Service::create(['supplier_id' => $this->supplier()->id, 'name' => 'Bus natation', 'default_price' => 1500]);

        $this->actingAs($this->userWith(['services' => ['view', 'edit']]))
            ->put(route('services.update', $service), ['supplier_id' => $service->supplier_id, 'name' => 'Bus piscine', 'default_price' => 1, 'is_active' => false])
            ->assertSessionHas('success', 'flash.service_updated');

        $service->refresh();
        $this->assertSame('Bus piscine', $service->name);
        $this->assertSame('1500.00', $service->default_price);
        $this->assertFalse($service->is_active);
    }

    #[Test]
    public function validation_refuses_a_missing_supplier_and_an_income_category(): void
    {
        $income = FinanceCategory::create(['type' => 'income', 'name' => 'Dons', 'is_active' => true]);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('services.store'), ['name' => 'Bus', 'supplier_id' => 999, 'default_price' => 10, 'finance_category_id' => $income->id])
            ->assertSessionHasErrors(['supplier_id', 'finance_category_id']);
        $this->assertSame(0, Service::count());
    }

    #[Test]
    public function a_service_with_trips_is_not_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $used = Service::create(['supplier_id' => $this->supplier()->id, 'name' => 'Bus natation']);
        $used->trips()->create(['date' => '2026-12-22', 'price' => 0]);
        $unused = Service::create(['supplier_id' => $used->supplier_id, 'name' => 'Bus foot']);

        $this->actingAs($admin)->delete(route('services.destroy', $used))->assertSessionHas('error', 'flash.service_in_use');
        $this->assertModelExists($used);

        $this->actingAs($admin)->delete(route('services.destroy', $unused))
            ->assertRedirect(route('services.index'))->assertSessionHas('success', 'flash.service_deleted');
        $this->assertModelMissing($unused);
    }
}
```

`FinanceCategory` may need more required columns. Check them with `grep -n "fillable" -A6 app/Models/FinanceCategory.php` and `CoachMoneyFixtures::salCategory()` in `tests/Support`. If the create fails on a NOT NULL column, add the column with a sensible value. Don't change the behaviour under test.

- [ ] **Step 2: Run it to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceCrudTest.php`
Expected: FAIL / errors with `Route [services.index] not defined`.

- [ ] **Step 3: Lookups helper**

`app/Support/ServiceLookups.php`:

```php
<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Category;
use App\Models\FinanceCategory;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use Illuminate\Database\Eloquent\Builder;

/** Lists the Services screens offer (spec 2026-12-25). */
final class ServiceLookups
{
    /** Branch → category → group, as the attendance pickers get them. */
    public static function tags(): array
    {
        return [
            'branches' => Branch::query()->orderBy('id')->get()
                ->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->localized_name])->values()->all(),
            'categories' => Category::query()->orderBy('name')->get()
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->localized_name, 'branch_id' => $c->branch_id, 'is_active' => (bool) ($c->is_active ?? true)])
                ->values()->all(),
            'groups' => TrainingGroup::options()->all(),
        ];
    }

    /** Active suppliers, plus the one a service already names. */
    public static function suppliers(?int $keepId = null): array
    {
        return Supplier::query()
            ->where(fn (Builder $q) => $q->where('is_active', true)->when($keepId, fn (Builder $q, int $id) => $q->orWhere('id', $id)))
            ->orderBy('name')->get(['id', 'name', 'activity'])
            ->map(fn (Supplier $s) => ['value' => $s->id, 'label' => $s->name, 'description' => (string) $s->activity])
            ->values()->all();
    }

    /** Active expense categories, plus the one a service already names. Money: callers check Finance → view. */
    public static function expenseCategories(?int $keepId = null): array
    {
        return FinanceCategory::query()->where('type', 'expense')
            ->where(fn (Builder $q) => $q->where('is_active', true)->when($keepId, fn (Builder $q, int $id) => $q->orWhere('id', $id)))
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (FinanceCategory $c) => ['id' => $c->id, 'name' => $c->localized_name ?? $c->name])
            ->values()->all();
    }
}
```

Check that `Category` has an `is_active` column and that `FinanceCategory` has `sort_order` and `localized_name` (`grep -n "is_active\|localized_name\|sort_order" app/Models/Category.php app/Models/FinanceCategory.php`). If `Category` has no `is_active`, send `true`. Keep the key, because `categoriesForBranch` reads it.

- [ ] **Step 4: The controller (index, store, update, destroy)**

`app/Http/Controllers/ServiceController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\ServiceTrip;
use App\Support\FiscalPeriod;
use App\Support\Money;
use App\Support\ServiceLookups;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recurring services (spec 2026-12-25, P1). default_price, the expense
 * category and every total are money: sent and saved only with Finance → view.
 */
class ServiceController extends Controller
{
    public function index(Request $request): Response
    {
        $money = Money::canSee($request->user());
        $season = FiscalPeriod::currentKey();
        $stats = ServiceTrip::query()
            ->whereBetween('date', [FiscalPeriod::start($season)->toDateString(), FiscalPeriod::end($season)->toDateString()])
            ->groupBy('service_id')
            ->selectRaw('service_id, count(*) as trips, sum(price) as total')
            ->get()->keyBy('service_id');
        $inUse = ServiceTrip::query()->distinct()->pluck('service_id')->map(fn ($id) => (int) $id)->flip();

        return Inertia::render('Services/Index', [
            'services' => Service::query()->with('supplier:id,name')->orderBy('name')->get()
                ->map(fn (Service $service) => [
                    ...self::serviceProps($service, $money),
                    'in_use' => isset($inUse[$service->id]),
                    'season_trips' => (int) ($stats[$service->id]->trips ?? 0),
                    ...($money ? ['season_total' => self::amount($stats[$service->id]->total ?? 0)] : []),
                ])->values(),
            'suppliers' => ServiceLookups::suppliers(),
            'expenseCategories' => $money ? ServiceLookups::expenseCategories() : [],
            ...ServiceLookups::tags(),
            'canSeeMoney' => $money,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Service::create($this->validated($request, null));

        return back()->with('success', 'flash.service_created');
    }

    public function update(Request $request, Service $service): RedirectResponse
    {
        $service->update($this->validated($request, $service));

        return back()->with('success', 'flash.service_updated');
    }

    public function destroy(Service $service): RedirectResponse
    {
        if ($service->isInUse()) {
            return back()->with('error', 'flash.service_in_use');
        }

        $service->delete();

        return to_route('services.index')->with('success', 'flash.service_deleted');
    }

    /** What every screen shows of a service; money only when allowed. */
    public static function serviceProps(Service $service, bool $money): array
    {
        return [
            'id' => $service->id,
            'name' => $service->name,
            'supplier_id' => $service->supplier_id,
            'supplier_name' => $service->supplier?->name,
            'branch_id' => $service->branch_id,
            'category_id' => $service->category_id,
            'group_id' => $service->group_id,
            'is_active' => $service->is_active,
            'notes' => $service->notes,
            ...($money ? [
                'default_price' => $service->default_price,
                'finance_category_id' => $service->finance_category_id,
            ] : []),
        ];
    }

    /** Amounts leave the server as 2-decimal strings. */
    public static function amount(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function validated(Request $request, ?Service $service): array
    {
        $rules = [
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')],
            'name' => ['required', 'string', 'max:150'],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'group_id' => ['nullable', 'integer', Rule::exists('training_groups', 'id')],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];

        if (Money::canSee($request->user())) {
            $rules['default_price'] = ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'];
            $rules['finance_category_id'] = ['nullable', 'integer', Rule::exists('finance_categories', 'id')->where('type', 'expense')];
        }

        $data = $request->validate($rules);
        $data['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : ($service?->is_active ?? true);

        return $data;
    }
}
```

- [ ] **Step 5: Routes**

In `routes/web.php`, add `use App\Http\Controllers\ServiceController;` in the sorted import list (after `use App\Http\Controllers\RoleController;` or wherever it falls alphabetically). Right after the coaches resource line (`Route::resource('coaches', CoachController::class)->only([...]);`), add:

```php
            // Recurring services (spec 2026-12-25): supplier per-trip services and their trips.
            Route::resource('services', ServiceController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
```

Match the indentation of the coaches lines. `show` is implemented in Task 4. Until then, add this temporary method to `ServiceController` so the route resolves:

```php
    public function show(Service $service): RedirectResponse
    {
        return to_route('services.index');
    }
```

Task 4 replaces it.

- [ ] **Step 6: Activity log**

In `config/activity.php`, in `$settingLists`, after `'suppliers' => 'suppliers',`, add:

```php
    'services' => 'services',
```

Add the i18n key `activity.kind.services` next to `activity.kind.suppliers` in the three catalogs: ar `"الخدمات"`, fr `"Services"`, en `"Services"`.

- [ ] **Step 7: JS tag helper (TDD)**

Write the failing test `tests/js/serviceTags.test.mjs`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { tagText } from '../../resources/js/lib/serviceTags.js';

const lookups = {
    branches: [{ id: 1, name: 'Natation' }],
    categories: [{ id: 5, name: 'U12' }],
    groups: [{ id: 9, name: 'Groupe A' }],
};

test('names the tags in branch, category, group order', () => {
    assert.equal(tagText({ branch_id: 1, category_id: 5, group_id: 9 }, lookups), 'Natation · U12 · Groupe A');
});

test('skips empty and unknown tags', () => {
    assert.equal(tagText({ branch_id: null, category_id: 5, group_id: 404 }, lookups), 'U12');
    assert.equal(tagText({}, lookups), '');
});

test('takes another separator', () => {
    assert.equal(tagText({ branch_id: 1, category_id: 5 }, lookups, ' / '), 'Natation / U12');
});
```

Run: `node --test tests/js/serviceTags.test.mjs`
Expected: FAIL (module not found).

Create `resources/js/lib/serviceTags.js`:

```js
/**
 * A service's or a trip's tags as text: "Natation · U12 · Groupe A".
 * Unknown or empty ids are skipped.
 */
export function tagText(item, lookups, separator = ' · ') {
    const name = (list, id) => (id == null ? null : (list ?? []).find((entry) => Number(entry.id) === Number(id))?.name ?? null);

    return [
        name(lookups.branches, item?.branch_id),
        name(lookups.categories, item?.category_id),
        name(lookups.groups, item?.group_id),
    ].filter(Boolean).join(separator);
}
```

Run: `node --test tests/js/serviceTags.test.mjs`
Expected: PASS (3 tests).

- [ ] **Step 8: Shared tag fields, sidebar entry, icon**

`resources/js/Pages/Services/Partials/TagFields.vue`:

```vue
<script setup>
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { categoriesForBranch } from '@/lib/categoryPicker';
import { groupsFor } from '@/lib/groupPicker';

// Branch → category → group, all optional (spec 2026-12-25, D8).
const branchId = defineModel('branchId', { default: null });
const categoryId = defineModel('categoryId', { default: null });
const groupId = defineModel('groupId', { default: null });

const props = defineProps({
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
});

const { t } = useI18n();
const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';

const categoryOptions = computed(() => categoriesForBranch(props.categories, branchId.value, [categoryId.value]));
const groupOptions = computed(() => groupsFor(props.groups, branchId.value, categoryId.value));

// A narrower tag that no longer fits the wider one is cleared, never guessed.
watch(branchId, () => {
    if (categoryId.value != null && !categoryOptions.value.some((c) => Number(c.id) === Number(categoryId.value))) categoryId.value = null;
});
watch([branchId, categoryId], () => {
    if (groupId.value != null && !groupOptions.value.some((g) => Number(g.id) === Number(groupId.value))) groupId.value = null;
});
</script>

<template>
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <label v-if="branches.length > 1" class="block text-sm">
            <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.branch') }}</span>
            <select v-model="branchId" :class="input">
                <option :value="null">{{ t('svc.no_tag') }}</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
            </select>
        </label>
        <label class="block text-sm">
            <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.category') }}</span>
            <select v-model="categoryId" :class="input">
                <option :value="null">{{ t('svc.no_tag') }}</option>
                <option v-for="c in categoryOptions" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
        </label>
        <label v-if="groupOptions.length" class="block text-sm">
            <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.group') }}</span>
            <select v-model="groupId" :class="input">
                <option :value="null">{{ t('svc.no_tag') }}</option>
                <option v-for="g in groupOptions" :key="g.id" :value="g.id">{{ g.name }}</option>
            </select>
        </label>
    </div>
</template>
```

In `resources/js/Components/Icon.vue`, add a `bus` entry to the `icons` object (after `clipboard`):

```js
    bus: '<rect x="4" y="3.5" width="16" height="14" rx="2.5"/><path d="M4 10.5h16M8.5 17.5v2.5M15.5 17.5v2.5"/><circle cx="8" cy="14" r="1"/><circle cx="16" cy="14" r="1"/>',
```

In `resources/js/Composables/useNavigation.js`, in the Finance group items, after the `purchase_orders` item, add:

```js
            { label: t('services'), href: '/services', icon: 'bus', prefix: '/services', module: 'services' },
```

Run: `npm run test:js` (includes `tests/js/navigation.test.mjs` and `tests/js/navI18n.test.mjs`).
Expected: all pass.

- [ ] **Step 9: i18n keys**

Add these flat keys to `ar.json`, `fr.json` and `en.json`. Keep them as one block in the same position in each file, after the `coach.*` keys:

| key | ar | fr | en |
|---|---|---|---|
| `svc.add` | إضافة خدمة | Ajouter un service | Add service |
| `svc.edit` | تعديل الخدمة | Modifier le service | Edit service |
| `svc.name` | اسم الخدمة | Nom du service | Service name |
| `svc.name_placeholder` | مثال: حافلة السباحة | Ex. : Bus natation | e.g. Swimming bus |
| `svc.supplier` | المورد | Fournisseur | Supplier |
| `svc.supplier_placeholder` | اختر المورد | Choisir le fournisseur | Choose the supplier |
| `svc.default_price` | السعر الافتراضي للرحلة | Prix par défaut du trajet | Default price per trip |
| `svc.finance_category` | فئة المصروف | Catégorie de dépense | Expense category |
| `svc.no_category` | بدون فئة | Sans catégorie | No category |
| `svc.default_tags` | الوسوم الافتراضية | Étiquettes par défaut | Default tags |
| `svc.tags_hint` | تُملأ بها كل رحلة جديدة، ويمكنك تغييرها. | Préremplies sur chaque nouveau trajet, modifiables. | Filled in on each new trip; you can change them. |
| `svc.branch` | الفرع | Branche | Branch |
| `svc.category` | الفئة | Catégorie | Category |
| `svc.group` | الفوج | Groupe | Group |
| `svc.no_tag` | — بدون — | — Aucun — | — None — |
| `svc.active` | نشطة | Actif | Active |
| `svc.inactive` | غير نشطة | Inactif | Inactive |
| `svc.show_inactive` | إظهار غير النشطة | Afficher les inactifs | Show inactive |
| `svc.notes` | ملاحظات | Notes | Notes |
| `svc.empty` | لا توجد خدمات بعد. | Aucun service pour l'instant. | No services yet. |
| `svc.season_trips` | رحلات الموسم | Trajets de la saison | Trips this season |
| `svc.season_total` | تكلفة الموسم | Coût de la saison | Season cost |
| `svc.find_placeholder` | ابحث عن خدمة أو مورد | Chercher un service ou un fournisseur | Find a service or supplier |
| `svc.all_suppliers` | كل الموردين | Tous les fournisseurs | All suppliers |
| `svc.delete_confirm` | حذف هذه الخدمة؟ | Supprimer ce service ? | Delete this service? |
| `flash.service_created` | تمت إضافة الخدمة. | Service ajouté. | Service added. |
| `flash.service_updated` | تم حفظ الخدمة. | Service enregistré. | Service saved. |
| `flash.service_deleted` | تم حذف الخدمة. | Service supprimé. | Service deleted. |
| `flash.service_in_use` | لهذه الخدمة رحلات مسجّلة: أوقف نشاطها بدل حذفها. | Ce service a des trajets : désactivez-le plutôt. | This service has trips: deactivate it instead. |

Put the four `flash.service_*` keys next to the other `flash.*` keys rather than in the `svc.*` block.

- [ ] **Step 10: The list page**

`resources/js/Pages/Services/Index.vue`:

```vue
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import Modal from '@/Components/Modal.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import TagFields from './Partials/TagFields.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan.js';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { matchesWords, searchWords } from '@/lib/nameKey';
import { tagText } from '@/lib/serviceTags';

const props = defineProps({
    services: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
    expenseCategories: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    canSeeMoney: Boolean,
});

const { t } = useI18n();
const { can } = useCan();
const { formatMoney } = useFormatMoney();
const isPhone = useIsPhone();
const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const lookups = computed(() => ({ branches: props.branches, categories: props.categories, groups: props.groups }));

const query = ref('');
const supplierFilter = ref('');
const showInactive = ref(false);
const shown = computed(() => {
    const words = searchWords(query.value);
    return props.services.filter((s) => (showInactive.value || s.is_active)
        && (supplierFilter.value === '' || Number(s.supplier_id) === Number(supplierFilter.value))
        && matchesWords(words, s.name, s.supplier_name));
});

const blank = () => ({
    supplier_id: '', name: '', default_price: '', finance_category_id: null,
    branch_id: null, category_id: null, group_id: null, notes: '', is_active: true,
});
const editing = ref(null); // null = closed, 0 = new, id = existing
const deleteId = ref(null);
const form = useForm(blank());

function open(service = null) {
    form.clearErrors();
    if (service) {
        form.defaults({ ...blank(), ...service, default_price: service.default_price ?? '', notes: service.notes ?? '' });
        form.reset();
        editing.value = service.id;
    } else {
        form.defaults(blank());
        form.reset();
        editing.value = 0;
    }
}

function save() {
    const options = { preserveScroll: true, onSuccess: () => { editing.value = null; } };
    // Money fields leave the browser only for Finance → view; the server ignores them otherwise.
    form.transform((data) => {
        const { default_price, finance_category_id, ...rest } = data;
        return props.canSeeMoney ? data : rest;
    });
    if (editing.value) form.put(route('services.update', editing.value), options);
    else form.post(route('services.store'), options);
}

function destroy() {
    router.delete(route('services.destroy', deleteId.value), { preserveScroll: true, onFinish: () => { deleteId.value = null; } });
}
</script>

<template>
    <Head :title="t('services')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('services') }}</h1>
                <PrimaryButton v-if="can('services', 'add')" data-help="svc-add" @click="open()">{{ t('svc.add') }}</PrimaryButton>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <TextInput v-model="query" type="search" :placeholder="t('svc.find_placeholder')" class="w-full sm:w-72" data-help="svc-find" />
                <select v-model="supplierFilter" :class="[input, 'mt-0 w-full sm:w-56']" :aria-label="t('svc.supplier')">
                    <option value="">{{ t('svc.all_suppliers') }}</option>
                    <option v-for="s in suppliers" :key="s.value" :value="s.value">{{ s.label }}</option>
                </select>
                <label class="inline-flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                    <input v-model="showInactive" type="checkbox" class="rounded border-slate-300 dark:border-slate-700 dark:bg-slate-900" />
                    {{ t('svc.show_inactive') }}
                </label>
            </div>

            <p v-if="!shown.length" class="rounded-2xl bg-white p-6 text-center text-sm text-slate-500 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:text-slate-400 dark:ring-slate-800">{{ t('svc.empty') }}</p>

            <PhoneCardList v-else-if="isPhone" :items="shown" :href="(s) => route('services.show', s.id)">
                <template #title="{ item }">{{ item.name }}</template>
                <template #meta="{ item }">
                    <span>{{ item.supplier_name }}</span>
                    <span v-if="tagText(item, lookups)">{{ tagText(item, lookups) }}</span>
                    <span v-if="!item.is_active">{{ t('svc.inactive') }}</span>
                </template>
                <template #aside="{ item }">{{ canSeeMoney ? formatMoney(item.season_total) : item.season_trips }}</template>
            </PhoneCardList>

            <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 text-start text-xs font-semibold uppercase text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ t('svc.name') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.supplier') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.default_tags') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.default_price') }}</th>
                            <th class="px-4 py-3 text-end">{{ t('svc.season_trips') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.season_total') }}</th>
                            <th class="px-4 py-3"><span class="sr-only">{{ t('actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="s in shown" :key="s.id" :class="{ 'opacity-60': !s.is_active }">
                            <td class="px-4 py-3 font-medium">
                                <Link :href="route('services.show', s.id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ s.name }}</Link>
                                <span v-if="!s.is_active" class="ms-2 text-xs text-slate-500">{{ t('svc.inactive') }}</span>
                            </td>
                            <td class="px-4 py-3">{{ s.supplier_name }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ tagText(s, lookups) }}</td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ formatMoney(s.default_price) }}</td>
                            <td class="px-4 py-3 text-end tabular-nums">{{ s.season_trips }}</td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ formatMoney(s.season_total) }}</td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-1">
                                    <IconButton v-if="can('services', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="open(s)" />
                                    <IconButton v-if="can('services', 'delete') && !s.in_use" icon="trash" :label="t('delete')" plain size="sm" variant="danger" @click="deleteId = s.id" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Modal :show="editing !== null" max-width="2xl" @close="editing = null">
            <form class="space-y-4 p-6" @submit.prevent="save">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ editing ? t('svc.edit') : t('svc.add') }}</h2>

                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.supplier') }}</span>
                    <SearchableSelect v-model="form.supplier_id" :options="suppliers" :placeholder="t('svc.supplier_placeholder')" class="mt-1" />
                    <InputError :message="form.errors.supplier_id" class="mt-1" />
                </label>

                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.name') }}</span>
                    <TextInput v-model="form.name" class="mt-1 block w-full" :placeholder="t('svc.name_placeholder')" maxlength="150" />
                    <InputError :message="form.errors.name" class="mt-1" />
                </label>

                <div v-if="canSeeMoney" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label class="block text-sm">
                        <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.default_price') }}</span>
                        <TextInput v-model="form.default_price" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                        <InputError :message="form.errors.default_price" class="mt-1" />
                    </label>
                    <label class="block text-sm">
                        <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.finance_category') }}</span>
                        <select v-model="form.finance_category_id" :class="input">
                            <option :value="null">{{ t('svc.no_category') }}</option>
                            <option v-for="c in expenseCategories" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                        <InputError :message="form.errors.finance_category_id" class="mt-1" />
                    </label>
                </div>

                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ t('svc.default_tags') }}</legend>
                    <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('svc.tags_hint') }}</p>
                    <TagFields v-model:branch-id="form.branch_id" v-model:category-id="form.category_id" v-model:group-id="form.group_id"
                        :branches="branches" :categories="categories" :groups="groups" />
                </fieldset>

                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.notes') }}</span>
                    <textarea v-model="form.notes" rows="2" :class="input" maxlength="2000"></textarea>
                </label>

                <label v-if="editing" class="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                    <input v-model="form.is_active" type="checkbox" class="rounded border-slate-300 dark:border-slate-700 dark:bg-slate-900" />
                    {{ t('svc.active') }}
                </label>

                <div class="flex justify-end gap-2">
                    <SecondaryButton type="button" @click="editing = null">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal :show="!!deleteId" :message="t('svc.delete_confirm')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
```

Check that the generic keys `actions`, `edit`, `delete`, `cancel` and `save` exist in the catalogs (`grep -n '"actions":\|"edit":\|"delete":\|"cancel":\|"save":' resources/js/i18n/en.json`). Use whatever the Coaches pages use if a name differs. Check `useFormatMoney`'s import path against `resources/js/Pages/Coaches/Show.vue`.

- [ ] **Step 11: Run the tests and the build**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Feature/FlashTranslationTest.php`
Expected: PASS.

Run: `npm run i18n:check && npm run test:js && npm run build`
Expected: all succeed.

- [ ] **Step 12: Commit**

```bash
git add app/Support/ServiceLookups.php app/Http/Controllers/ServiceController.php routes/web.php config/activity.php resources/js/lib/serviceTags.js tests/js/serviceTags.test.mjs resources/js/Pages/Services/Index.vue resources/js/Pages/Services/Partials/TagFields.vue resources/js/Composables/useNavigation.js resources/js/Components/Icon.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Services/ServiceCrudTest.php
git commit -m "feat(services): services list with supplier, default price and tags, behind the money gate

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Link options and link descriptions (`ServiceLinks`)

**Files:**
- Create: `app/Services/Services/ServiceLinks.php`
- Create: `app/Http/Controllers/ServiceLinkOptionsController.php`
- Modify: `routes/web.php` (one route, before the services resource line)
- Test: `tests/Feature/Services/ServiceLinksTest.php`

**Interfaces:**
- Consumes: `TrainingSession` (`date` string Y-m-d, `start_time`, `state` cast to `App\Enums\SessionState` {Planned, Held, Cancelled}, `branch_id`, `category_id`, `group_id`, relations `branch()`, `category()`, `group()`); `Game` (`date`, `kickoff_time`, `status` cast to `App\Enums\GameStatus` {Scheduled, Played, Postponed, Cancelled}, relations `team()` → `Team` (`branch_id`, `name`, `categories()`), `opponent()` → `Opponent` (`name`)); `Activity` (`title`, `starts_on`, `ends_on`, `branch_id`); `ServiceTrip` (Task 1).
- Produces:
  - `App\Services\Services\ServiceLinks::TABLES` = `['training_session' => 'training_sessions', 'game' => 'games', 'activity' => 'activities']`.
  - `ServiceLinks::options(string $date): array`, a list of `['type' => string, 'id' => int, 'label' => string, 'cancelled' => bool, 'branch_id' => ?int, 'category_id' => ?int, 'group_id' => ?int]`.
  - `ServiceLinks::describe(Collection $trips): array`, keyed by trip id → `['label' => ?string, 'state' => null|'ok'|'cancelled'|'removed']` (`null` state = unlinked trip).
  - Route `services.link-options` (GET `/services/{service}/link-options?date=Y-m-d`) → JSON `{ "options": [...] }`.

- [ ] **Step 1: Write the failing test**

Check the relation names first: `grep -n "function team\|function opponent" app/Models/Game.php` and `grep -n "function branch\|function category\|function group" app/Models/TrainingSession.php`. If a name differs, use the real one in the code below and in your report.

`tests/Feature/Services/ServiceLinksTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Enums\GameSide;
use App\Enums\GameStatus;
use App\Enums\SessionState;
use App\Models\Activity;
use App\Models\Branch;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use App\Models\User;
use App\Services\Services\ServiceLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class ServiceLinksTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private function session(array $extra = []): \App\Models\TrainingSession
    {
        // One shared «U12»: category names may be unique.
        return \App\Models\TrainingSession::create($extra + [
            'category_id' => \App\Models\Category::firstOrCreate(['name' => 'U12'])->id, 'date' => '2026-12-22',
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => \App\Enums\SessionKind::Regular,
            'state' => SessionState::Held,
        ]);
    }

    #[Test]
    public function options_list_the_days_sessions_matches_and_activities_with_their_tags(): void
    {
        $swim = Branch::create(['name' => 'Natation']);
        $category = \App\Models\Category::firstOrCreate(['name' => 'U12']);
        $category->update(['branch_id' => $swim->id]);
        $group = TrainingGroup::create(['branch_id' => $swim->id, 'category_id' => $category->id, 'name' => 'Groupe A']);
        $session = $this->session(['branch_id' => $swim->id, 'category_id' => $category->id, 'group_id' => $group->id]);
        $this->session(['date' => '2026-12-23']);

        $team = $this->team($category);
        $game = $this->game($team, ['date' => '2026-12-22', 'side' => GameSide::Away, 'status' => GameStatus::Cancelled]);
        $activity = Activity::create(['title' => 'Sortie plage', 'starts_on' => '2026-12-21', 'ends_on' => '2026-12-23', 'branch_id' => $swim->id]);

        $options = collect(app(ServiceLinks::class)->options('2026-12-22'))->keyBy(fn ($o) => $o['type'].':'.$o['id']);

        $this->assertCount(3, $options);
        $s = $options['training_session:'.$session->id];
        $this->assertStringContainsString('U12', $s['label']);
        $this->assertStringContainsString('Groupe A', $s['label']);
        $this->assertStringContainsString('18:00', $s['label']);
        $this->assertSame([$swim->id, $category->id, $group->id, false], [$s['branch_id'], $s['category_id'], $s['group_id'], $s['cancelled']]);

        $g = $options['game:'.$game->id];
        $this->assertTrue($g['cancelled']);
        $this->assertSame($team->branch_id, $g['branch_id']);
        $this->assertSame($category->id, $g['category_id']);
        $this->assertNull($g['group_id']);
        $this->assertStringContainsString($team->name, $g['label']);

        $a = $options['activity:'.$activity->id];
        $this->assertSame('Sortie plage', $a['label']);
        $this->assertSame($swim->id, $a['branch_id']);
    }

    #[Test]
    public function describe_flags_cancelled_and_removed_links(): void
    {
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $service = Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus']);
        $held = $this->session();
        $cancelled = $this->session(['date' => '2026-12-23', 'state' => SessionState::Cancelled]);
        $gone = $this->session(['date' => '2026-12-24']);

        $plain = $service->trips()->create(['date' => '2026-12-20', 'price' => 0]);
        $ok = $service->trips()->create(['date' => '2026-12-22', 'price' => 0, 'linked_type' => 'training_session', 'linked_id' => $held->id]);
        $off = $service->trips()->create(['date' => '2026-12-23', 'price' => 0, 'linked_type' => 'training_session', 'linked_id' => $cancelled->id]);
        $lost = $service->trips()->create(['date' => '2026-12-24', 'price' => 0, 'linked_type' => 'training_session', 'linked_id' => $gone->id]);
        $gone->delete();

        $described = app(ServiceLinks::class)->describe(ServiceTrip::all());

        $this->assertSame(['label' => null, 'state' => null], $described[$plain->id]);
        $this->assertSame('ok', $described[$ok->id]['state']);
        $this->assertStringContainsString('U12', $described[$ok->id]['label']);
        $this->assertSame('cancelled', $described[$off->id]['state']);
        $this->assertSame(['label' => null, 'state' => 'removed'], $described[$lost->id]);
    }

    #[Test]
    public function the_endpoint_needs_services_view_and_a_valid_date(): void
    {
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $service = Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus']);
        $this->session();
        $viewer = User::factory()->create(['role_id' => Role::factory()->create(['permissions' => ['services' => ['view']]])->id]);
        $stranger = User::factory()->create(['role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id]);

        $this->actingAs($stranger)->getJson(route('services.link-options', [$service, 'date' => '2026-12-22']))->assertForbidden();
        $this->actingAs($viewer)->getJson(route('services.link-options', [$service, 'date' => '22/12/2026']))->assertUnprocessable();
        $this->actingAs($viewer)->getJson(route('services.link-options', [$service, 'date' => '2026-12-22']))
            ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.type', 'training_session');
    }
}
```

The fixtures come from `tests/Support/CompetitionFixtures.php` (`category()`, `team()`, `game()`); read their signatures first. If `Activity::create` needs more NOT NULL columns (for example `activity_type_id`), check `app/Models/Activity.php` and its migration, and add the minimum valid values.

- [ ] **Step 2: Run it to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceLinksTest.php`
Expected: FAIL because class `App\Services\Services\ServiceLinks` is not found.

- [ ] **Step 3: Implement `ServiceLinks`**

`app/Services/Services/ServiceLinks.php`:

```php
<?php

namespace App\Services\Services;

use App\Enums\GameStatus;
use App\Enums\SessionState;
use App\Models\Activity;
use App\Models\Game;
use App\Models\ServiceTrip;
use App\Models\TrainingSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a trip can point at, for information only (spec 2026-12-25, D2):
 * the day's training sessions, matches and activities, with the tags the
 * trip form fills in from them; and, for saved trips, whether the linked
 * item was cancelled or no longer exists.
 */
final class ServiceLinks
{
    public const TABLES = ['training_session' => 'training_sessions', 'game' => 'games', 'activity' => 'activities'];

    /** @return list<array{type: string, id: int, label: string, cancelled: bool, branch_id: ?int, category_id: ?int, group_id: ?int}> */
    public function options(string $date): array
    {
        return [
            ...$this->sessions(fn (Builder $q) => $q->where('date', $date))->all(),
            ...$this->games(fn (Builder $q) => $q->whereDate('date', $date))->all(),
            ...$this->activities(fn (Builder $q) => $q->whereDate('starts_on', '<=', $date)
                ->where(fn (Builder $w) => $w->whereDate('ends_on', '>=', $date)
                    ->orWhere(fn (Builder $n) => $n->whereNull('ends_on')->whereDate('starts_on', $date))))->all(),
        ];
    }

    /**
     * @param  Collection<int, ServiceTrip>  $trips
     * @return array<int, array{label: ?string, state: ?string}> keyed by trip id
     */
    public function describe(Collection $trips): array
    {
        $found = [];
        foreach (array_keys(self::TABLES) as $type) {
            $ids = $trips->where('linked_type', $type)->pluck('linked_id')->filter()->unique()->values()->all();
            if ($ids === []) {
                continue;
            }
            $scope = fn (Builder $q) => $q->whereIn('id', $ids);
            $items = match ($type) {
                'training_session' => $this->sessions($scope),
                'game' => $this->games($scope),
                'activity' => $this->activities($scope),
            };
            $found[$type] = $items->keyBy('id')->all();
        }

        $described = [];
        foreach ($trips as $trip) {
            if ($trip->linked_type === null) {
                $described[$trip->id] = ['label' => null, 'state' => null];

                continue;
            }
            $item = $found[$trip->linked_type][$trip->linked_id] ?? null;
            $described[$trip->id] = $item === null
                ? ['label' => null, 'state' => 'removed']
                : ['label' => $item['label'], 'state' => $item['cancelled'] ? 'cancelled' : 'ok'];
        }

        return $described;
    }

    private function sessions(callable $scope): Collection
    {
        return TrainingSession::query()->tap($scope)->with(['branch', 'category', 'group'])
            ->orderBy('date')->orderBy('start_time')->orderBy('id')->get()
            ->toBase()->map(fn (TrainingSession $s) => [
                'type' => 'training_session',
                'id' => $s->id,
                'label' => implode(' · ', array_filter([
                    $s->branch?->localized_name, $s->category?->localized_name, $s->group?->name,
                    $s->start_time ? substr((string) $s->start_time, 0, 5) : null,
                ])),
                'cancelled' => $s->state === SessionState::Cancelled,
                'branch_id' => $s->branch_id,
                'category_id' => $s->category_id,
                'group_id' => $s->group_id,
            ]);
    }

    private function games(callable $scope): Collection
    {
        return Game::query()->tap($scope)->with(['team.categories', 'opponent'])
            ->orderBy('date')->orderBy('kickoff_time')->orderBy('id')->get()
            ->toBase()->map(function (Game $g) {
                $categories = $g->team?->categories ?? collect();
                $label = trim(($g->team?->name ?? '').' – '.($g->opponent?->name ?? ''), ' –');

                return [
                    'type' => 'game',
                    'id' => $g->id,
                    'label' => $g->kickoff_time ? $label.' · '.substr((string) $g->kickoff_time, 0, 5) : $label,
                    'cancelled' => in_array($g->status, [GameStatus::Cancelled, GameStatus::Postponed], true),
                    'branch_id' => $g->team?->branch_id,
                    // A team with several categories leaves the category for the user to choose.
                    'category_id' => $categories->count() === 1 ? $categories->first()->id : null,
                    'group_id' => null,
                ];
            });
    }

    private function activities(callable $scope): Collection
    {
        return Activity::query()->tap($scope)->orderBy('starts_on')->orderBy('title')->get()
            ->toBase()->map(fn (Activity $a) => [
                'type' => 'activity',
                'id' => $a->id,
                'label' => (string) $a->title,
                'cancelled' => false,
                'branch_id' => $a->branch_id,
                'category_id' => null,
                'group_id' => null,
            ]);
    }
}
```

`->toBase()` keeps `keyBy('id')` on a plain collection, which matters because of the Eloquent-collection key lesson in the coach ledger. `Builder::tap($callback)` passes the builder to the closure and returns it.

- [ ] **Step 4: The endpoint and its route**

`app/Http/Controllers/ServiceLinkOptionsController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Services\Services\ServiceLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The trip form's link picker: what happened on a given day (spec 2026-12-25, D2). */
class ServiceLinkOptionsController extends Controller
{
    public function __invoke(Request $request, Service $service, ServiceLinks $links): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['options' => $links->options($data['date'])]);
    }
}
```

In `routes/web.php`, add `use App\Http\Controllers\ServiceLinkOptionsController;` in the sorted imports, and put this line **before** the `Route::resource('services', ...)` line:

```php
            Route::get('/services/{service}/link-options', ServiceLinkOptionsController::class)->name('services.link-options');
```

- [ ] **Step 5: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Services/ServiceLinks.php app/Http/Controllers/ServiceLinkOptionsController.php routes/web.php tests/Feature/Services/ServiceLinksTest.php
git commit -m "feat(services): link options for a day and link states for saved trips

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Service page and trips (add, edit, delete, filters, warnings)

**Files:**
- Modify: `app/Http/Controllers/ServiceController.php` (replace the temporary `show`)
- Create: `app/Http/Controllers/ServiceTripController.php`
- Modify: `routes/web.php` (trip routes, before the services resource line)
- Create: `resources/js/Pages/Services/Show.vue`, `resources/js/Pages/Services/Partials/TripModal.vue`
- Modify: `config/activity.php` (`$settingLists`), `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Services/ServiceTripTest.php`

**Interfaces:**
- Consumes: `ServiceController::serviceProps(Service, bool): array` and `ServiceController::amount(mixed): string` (Task 2); `ServiceLookups::tags()` (Task 2); `ServiceLinks::describe()` and `ServiceLinks::TABLES` (Task 3); route `services.link-options` (Task 3); `TagFields.vue` and `tagText()` (Task 2); `App\Support\ListFilter::get(Request, string, string|array): array`, `ListFilter::echo(Request, array $specs, array $single = []): array` and `ListFilter::IDS`.
- Produces: routes `services.show`, `services.trips.store`, `services.trips.update`, `services.trips.destroy`; i18n keys in Step 6.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Services/ServiceTripTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Category;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ServiceTripTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-12-25 10:00:00');
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $this->service = Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500]);
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    private function session(string $date, SessionState $state = SessionState::Held): TrainingSession
    {
        return TrainingSession::create([
            'category_id' => Category::create(['name' => 'U12 '.$date])->id, 'date' => $date,
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => SessionKind::Regular, 'state' => $state,
        ]);
    }

    #[Test]
    public function the_page_lists_the_seasons_trips_with_link_states_and_hides_money_without_finance(): void
    {
        $cancelled = $this->session('2026-12-23', SessionState::Cancelled);
        $this->service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);
        $this->service->trips()->create(['date' => '2026-12-23', 'price' => 1800, 'linked_type' => 'training_session', 'linked_id' => $cancelled->id]);
        $this->service->trips()->create(['date' => '2026-05-01', 'price' => 999]);

        $this->actingAs($this->userWith(['services' => ['view']]))->get(route('services.show', $this->service))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Show')
                ->where('service.name', 'Bus natation')
                ->missing('service.default_price')
                ->has('trips', 2)
                ->where('trips.0.date', '2026-12-23')
                ->where('trips.0.link_state', 'cancelled')
                ->missing('trips.0.price')
                ->where('totals.count', 2)
                ->missing('totals.sum')
                ->where('canSeeMoney', false));

        $this->actingAs($this->userWith(['services' => ['view'], 'finance' => ['view']]))->get(route('services.show', $this->service))
            ->assertInertia(fn (Assert $page) => $page
                ->where('trips.0.price', '1800.00')
                ->where('totals.sum', '3300.00'));
    }

    #[Test]
    public function the_range_and_link_type_filters_narrow_the_trips(): void
    {
        $session = $this->session('2026-12-22');
        $this->service->trips()->create(['date' => '2026-12-22', 'price' => 1, 'linked_type' => 'training_session', 'linked_id' => $session->id]);
        $this->service->trips()->create(['date' => '2026-12-10', 'price' => 1]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('services.show', [$this->service, 'link_type' => ['none']]))
            ->assertInertia(fn (Assert $page) => $page->has('trips', 1)->where('trips.0.date', '2026-12-10')->where('filters.link_type', ['none']));
        $this->actingAs($admin)->get(route('services.show', [$this->service, 'from' => '2026-12-15', 'to' => '2026-12-31']))
            ->assertInertia(fn (Assert $page) => $page->has('trips', 1)->where('trips.0.date', '2026-12-22')->where('range.from', '2026-12-15'));
    }

    #[Test]
    public function a_trip_without_finance_gets_the_default_price_and_keeps_it_on_edit(): void
    {
        $user = $this->userWith(['services' => ['view', 'add', 'edit']]);

        $this->actingAs($user)->post(route('services.trips.store', $this->service), ['date' => '2026-12-22', 'price' => 5, 'note' => 'Aller-retour'])
            ->assertSessionHas('success', 'flash.service_trip_created');
        $trip = ServiceTrip::sole();
        $this->assertSame('1500.00', $trip->price);
        $this->assertSame($user->id, $trip->created_by);

        $this->actingAs($user)->put(route('services.trips.update', [$this->service, $trip]), ['date' => '2026-12-23', 'price' => 5])
            ->assertSessionHas('success', 'flash.service_trip_updated');
        $this->assertSame(['2026-12-23', '1500.00'], [$trip->fresh()->date, $trip->fresh()->price]);
    }

    #[Test]
    public function a_finance_user_sets_the_price_per_trip(): void
    {
        $this->actingAs($this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]))
            ->post(route('services.trips.store', $this->service), ['date' => '2026-12-22', 'price' => 2750.5]);

        $this->assertSame('2750.50', ServiceTrip::sole()->price);
    }

    #[Test]
    public function a_link_must_exist_and_cannot_be_logged_twice_for_the_service(): void
    {
        $admin = User::factory()->admin()->create();
        $session = $this->session('2026-12-22');
        $payload = ['date' => '2026-12-22', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => $session->id];

        $this->actingAs($admin)->post(route('services.trips.store', $this->service), ['linked_id' => 999_999] + $payload)
            ->assertSessionHasErrors('linked_id');
        $this->actingAs($admin)->post(route('services.trips.store', $this->service), ['linked_type' => 'nonsense'] + $payload)
            ->assertSessionHasErrors('linked_type');
        $this->actingAs($admin)->post(route('services.trips.store', $this->service), $payload)->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('services.trips.store', $this->service), $payload)->assertSessionHasErrors('linked_id');

        // Editing the trip itself keeps its own link.
        $trip = ServiceTrip::sole();
        $this->actingAs($admin)->put(route('services.trips.update', [$this->service, $trip]), ['note' => 'ok'] + $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, ServiceTrip::count());
    }

    #[Test]
    public function trip_rights_follow_the_services_module_and_trips_stay_inside_their_service(): void
    {
        $other = Service::create(['supplier_id' => $this->service->supplier_id, 'name' => 'Bus foot']);
        $trip = $this->service->trips()->create(['date' => '2026-12-22', 'price' => 1]);

        $this->actingAs($this->userWith(['services' => ['view']]))
            ->post(route('services.trips.store', $this->service), ['date' => '2026-12-22'])->assertForbidden();
        $this->actingAs($this->userWith(['services' => ['view', 'edit']]))
            ->delete(route('services.trips.destroy', [$this->service, $trip]))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('services.trips.destroy', [$other, $trip]))->assertNotFound();

        $this->actingAs($this->userWith(['services' => ['view', 'delete']]))
            ->delete(route('services.trips.destroy', [$this->service, $trip]))->assertSessionHas('success', 'flash.service_trip_deleted');
        $this->assertModelMissing($trip);
    }
}
```

If `Category::create(['name' => …])` needs more columns, copy what `AttendanceFixtures::category()` does.

- [ ] **Step 2: Run it to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceTripTest.php`
Expected: FAIL, because the temporary `show` redirects and the `services.trips.store` route is not defined.

- [ ] **Step 3: Replace `ServiceController::show`**

Add these imports to `ServiceController.php`: `use App\Services\Services\ServiceLinks;`, `use App\Support\ListFilter;`, `use Illuminate\Database\Eloquent\Builder;`. Then replace the temporary `show` with:

```php
    /** Link-type filter values: the three types, plus "none" for unlinked trips. */
    private const LINK_FILTER = [...ServiceTrip::LINK_TYPES, 'none'];

    public function show(Request $request, Service $service, ServiceLinks $links): Response
    {
        $money = Money::canSee($request->user());
        $season = FiscalPeriod::currentKey();
        $range = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $range['from'] ?? FiscalPeriod::start($season)->toDateString();
        $to = $range['to'] ?? FiscalPeriod::end($season)->toDateString();
        $specs = ['link_type' => self::LINK_FILTER, 'branch_id' => ListFilter::IDS, 'category_id' => ListFilter::IDS, 'group_id' => ListFilter::IDS];
        $types = ListFilter::get($request, 'link_type', $specs['link_type']);

        $trips = $service->trips()
            ->whereBetween('date', [$from, $to])
            ->when($types !== [], fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereIn('linked_type', array_values(array_diff($types, ['none'])))
                ->when(in_array('none', $types, true), fn (Builder $n) => $n->orWhereNull('linked_type'))))
            ->tap(function (Builder $q) use ($request, $specs) {
                foreach (['branch_id', 'category_id', 'group_id'] as $tag) {
                    $ids = ListFilter::get($request, $tag, $specs[$tag]);
                    if ($ids !== []) {
                        $q->whereIn($tag, $ids);
                    }
                }
            })
            ->orderByDesc('date')->orderByDesc('id')->get();
        $described = $links->describe($trips);

        $service->load('supplier:id,name');

        return Inertia::render('Services/Show', [
            'service' => self::serviceProps($service, $money),
            'trips' => $trips->map(fn (ServiceTrip $trip) => [
                'id' => $trip->id,
                'date' => $trip->date,
                'linked_type' => $trip->linked_type,
                'linked_id' => $trip->linked_id,
                'link_label' => $described[$trip->id]['label'],
                'link_state' => $described[$trip->id]['state'],
                'branch_id' => $trip->branch_id,
                'category_id' => $trip->category_id,
                'group_id' => $trip->group_id,
                'note' => $trip->note,
                ...($money ? ['price' => $trip->price] : []),
            ])->values(),
            'totals' => ['count' => $trips->count(), ...($money ? ['sum' => self::amount($trips->sum('price'))] : [])],
            'range' => ['from' => $from, 'to' => $to],
            'filters' => ListFilter::echo($request, $specs),
            ...ServiceLookups::tags(),
            'canSeeMoney' => $money,
        ]);
    }
```

- [ ] **Step 4: The trip controller and routes**

`app/Http/Controllers/ServiceTripController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\ServiceTrip;
use App\Services\Services\ServiceLinks;
use App\Support\Money;
use App\Support\UiLang;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * A service's trips, recorded by hand (spec 2026-12-25, P1). The price is
 * money: without Finance → view a new trip takes the service's default
 * price and an edit never changes it.
 */
class ServiceTripController extends Controller
{
    public function store(Request $request, Service $service): RedirectResponse
    {
        $data = $this->validated($request, $service, null);
        $data['price'] ??= $service->default_price;
        $service->trips()->create($data + ['created_by' => $request->user()->id]);

        return back()->with('success', 'flash.service_trip_created');
    }

    public function update(Request $request, Service $service, ServiceTrip $trip): RedirectResponse
    {
        $trip->update($this->validated($request, $service, $trip));

        return back()->with('success', 'flash.service_trip_updated');
    }

    public function destroy(Service $service, ServiceTrip $trip): RedirectResponse
    {
        $trip->delete();

        return back()->with('success', 'flash.service_trip_deleted');
    }

    private function validated(Request $request, Service $service, ?ServiceTrip $trip): array
    {
        $type = $request->input('linked_type');
        $rules = [
            'date' => ['required', 'date_format:Y-m-d'],
            'linked_type' => ['nullable', 'required_with:linked_id', Rule::in(ServiceTrip::LINK_TYPES)],
            'linked_id' => [
                'nullable', 'required_with:linked_type', 'integer',
                function (string $attribute, mixed $value, Closure $fail) use ($type) {
                    $table = ServiceLinks::TABLES[$type] ?? null;
                    if ($table !== null && ! DB::table($table)->where('id', $value)->exists()) {
                        $fail(UiLang::get('svc.link_missing'));
                    }
                },
                Rule::unique('service_trips', 'linked_id')
                    ->where(fn ($q) => $q->where('service_id', $service->id)->where('linked_type', $type))
                    ->ignore($trip?->id),
            ],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'group_id' => ['nullable', 'integer', Rule::exists('training_groups', 'id')],
            'note' => ['nullable', 'string', 'max:500'],
        ];
        if (Money::canSee($request->user())) {
            $rules['price'] = ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'];
        }

        $data = $request->validate($rules, ['linked_id.unique' => UiLang::get('svc.link_taken')]);
        $data['linked_type'] ??= null;
        $data['linked_id'] = $data['linked_type'] === null ? null : ($data['linked_id'] ?? null);

        return $data;
    }
}
```

Check `UiLang::get()`'s signature (`grep -n "public static function get" app/Support/UiLang.php`) and pass a fallback as the second argument if one is required.

In `routes/web.php`, add `use App\Http\Controllers\ServiceTripController;` and, **before** the `Route::resource('services', ...)` line and after the link-options line, add:

```php
            Route::scopeBindings()->group(function () {
                Route::post('/services/{service}/trips', [ServiceTripController::class, 'store'])->name('services.trips.store');
                Route::put('/services/{service}/trips/{trip}', [ServiceTripController::class, 'update'])->name('services.trips.update');
                Route::delete('/services/{service}/trips/{trip}', [ServiceTripController::class, 'destroy'])->name('services.trips.destroy');
            });
```

Scoped bindings resolve `{trip}` through `$service->trips()`, so a trip of another service gives 404.

In `config/activity.php` `$settingLists`, after `'services' => 'services',`, add `'services.trips' => 'service_trips',`. Add the i18n key `activity.kind.service_trips`: ar `"رحلات الخدمات"`, fr `"Trajets des services"`, en `"Service trips"`.

- [ ] **Step 5: Run the server tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Feature/FlashTranslationTest.php`
Expected: everything PASSES except `FlashTranslationTest`, which fails until the `flash.service_trip_*` keys exist (Step 6).

- [ ] **Step 6: i18n keys**

Add to the three catalogs (the `svc.*` keys inside the Task 2 block, the `flash.*` keys with the others):

| key | ar | fr | en |
|---|---|---|---|
| `svc.trips` | الرحلات | Trajets | Trips |
| `svc.add_trip` | إضافة رحلة | Ajouter un trajet | Add trip |
| `svc.edit_trip` | تعديل الرحلة | Modifier le trajet | Edit trip |
| `svc.trip_date` | التاريخ | Date | Date |
| `svc.price` | السعر | Prix | Price |
| `svc.linked_to` | مرتبطة بـ | Lié à | Linked to |
| `svc.link_type.none` | بدون ربط | Sans lien | Not linked |
| `svc.link_type.training_session` | حصة تدريبية | Séance | Training session |
| `svc.link_type.game` | مباراة | Match | Match |
| `svc.link_type.activity` | نشاط | Activité | Activity |
| `svc.link_kind` | نوع الربط | Type de lien | Link type |
| `svc.link_pick` | اختر من هذا اليوم | Choisir ce jour-là | Pick from that day |
| `svc.link_none_found` | لا شيء من هذا النوع في هذا اليوم. | Rien de ce type ce jour-là. | Nothing of that type on that day. |
| `svc.link_loading` | جارٍ التحميل… | Chargement… | Loading… |
| `svc.link_cancelled` | أُلغي | Annulé | Cancelled |
| `svc.link_removed` | لم يعد موجودًا | N'existe plus | No longer exists |
| `svc.link_taken` | هذه الرحلة مسجّلة من قبل لهذه الخدمة. | Ce trajet est déjà enregistré pour ce service. | This trip is already logged for this service. |
| `svc.link_missing` | العنصر المرتبط غير موجود. | L'élément lié n'existe pas. | The linked item does not exist. |
| `svc.trip_note` | ملاحظة | Note | Note |
| `svc.no_trips` | لا توجد رحلات في هذه الفترة. | Aucun trajet sur cette période. | No trips in this period. |
| `svc.trip_count` | عدد الرحلات | Nombre de trajets | Trips |
| `svc.trip_total` | مجموع التكلفة | Coût total | Total cost |
| `svc.delete_trip_confirm` | حذف هذه الرحلة؟ | Supprimer ce trajet ? | Delete this trip? |
| `svc.from` | من | Du | From |
| `svc.to` | إلى | Au | To |
| `svc.all_link_types` | كل أنواع الربط | Tous les liens | All link types |
| `svc.all_categories` | كل الفئات | Toutes les catégories | All categories |
| `svc.all_branches` | كل الفروع | Toutes les branches | All branches |
| `svc.back` | كل الخدمات | Tous les services | All services |
| `flash.service_trip_created` | تمت إضافة الرحلة. | Trajet ajouté. | Trip added. |
| `flash.service_trip_updated` | تم حفظ الرحلة. | Trajet enregistré. | Trip saved. |
| `flash.service_trip_deleted` | تم حذف الرحلة. | Trajet supprimé. | Trip deleted. |

`svc.link_type` is never a message itself, only a prefix, so its children are safe.

- [ ] **Step 7: The trip modal**

`resources/js/Pages/Services/Partials/TripModal.vue`:

```vue
<script setup>
import Modal from '@/Components/Modal.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TagFields from './TagFields.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { localToday } from '@/lib/localDate';

const props = defineProps({
    show: Boolean,
    service: { type: Object, required: true },
    // null = a new trip; otherwise the trip row from the page.
    trip: { type: Object, default: null },
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    canSeeMoney: Boolean,
});
const emit = defineEmits(['close']);

const { t } = useI18n();
const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const TYPES = ['training_session', 'game', 'activity'];

const form = useForm({ date: '', linked_type: '', linked_id: null, branch_id: null, category_id: null, group_id: null, note: '', price: '' });
const options = ref([]);
const loading = ref(false);
// While the form is being filled for an opened trip, its own link must not be cleared.
let filling = false;

function fill() {
    filling = true;
    nextTick(() => { filling = false; });
    const trip = props.trip;
    const data = trip
        ? { date: trip.date, linked_type: trip.linked_type ?? '', linked_id: trip.linked_id ?? null, branch_id: trip.branch_id, category_id: trip.category_id, group_id: trip.group_id, note: trip.note ?? '', price: trip.price ?? '' }
        : { date: localToday(), linked_type: '', linked_id: null, branch_id: props.service.branch_id, category_id: props.service.category_id, group_id: props.service.group_id, note: '', price: props.service.default_price ?? '' };
    form.defaults(data);
    form.reset();
    form.clearErrors();
}

watch(() => props.show, (open) => { if (open) { fill(); load(); } });

// The day's sessions, matches and activities, fetched again when the day changes.
let request = 0;
async function load() {
    options.value = [];
    if (!form.linked_type || !form.date) return;
    const mine = ++request;
    loading.value = true;
    try {
        const response = await window.axios.get(route('services.link-options', props.service.id), { params: { date: form.date } });
        if (mine === request) options.value = response.data.options ?? [];
    } finally {
        if (mine === request) loading.value = false;
    }
}
watch(() => [form.date, form.linked_type], (now, before) => {
    // A new day or a new type: the old pick may not exist there.
    if (!filling && before && (now[0] !== before[0] || now[1] !== before[1])) form.linked_id = null;
    load();
});

const typed = computed(() => options.value.filter((o) => o.type === form.linked_type));

// Picking an item fills the tags from it (spec D8); the user can still change them.
watch(() => form.linked_id, (id) => {
    const item = typed.value.find((o) => Number(o.id) === Number(id));
    if (!item) return;
    form.branch_id = item.branch_id ?? null;
    form.category_id = item.category_id ?? null;
    form.group_id = item.group_id ?? null;
});

function save() {
    const options = { preserveScroll: true, onSuccess: () => emit('close') };
    form.transform((data) => {
        const { price, ...rest } = data;
        const payload = { ...(props.canSeeMoney ? data : rest), linked_type: data.linked_type || null };
        if (!payload.linked_type) payload.linked_id = null;
        return payload;
    });
    if (props.trip) form.put(route('services.trips.update', [props.service.id, props.trip.id]), options);
    else form.post(route('services.trips.store', props.service.id), options);
}
</script>

<template>
    <Modal :show="show" max-width="2xl" @close="emit('close')">
        <form class="space-y-4 p-6" @submit.prevent="save">
            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ trip ? t('svc.edit_trip') : t('svc.add_trip') }}</h2>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.trip_date') }}</span>
                    <input v-model="form.date" type="date" :class="input" required />
                    <InputError :message="form.errors.date" class="mt-1" />
                </label>
                <label v-if="canSeeMoney" class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.price') }}</span>
                    <TextInput v-model="form.price" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                    <InputError :message="form.errors.price" class="mt-1" />
                </label>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.link_kind') }}</span>
                    <select v-model="form.linked_type" :class="input">
                        <option value="">{{ t('svc.link_type.none') }}</option>
                        <option v-for="type in TYPES" :key="type" :value="type">{{ t(`svc.link_type.${type}`) }}</option>
                    </select>
                    <InputError :message="form.errors.linked_type" class="mt-1" />
                </label>
                <label v-if="form.linked_type" class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.link_pick') }}</span>
                    <p v-if="loading" class="mt-2 text-sm text-slate-500">{{ t('svc.link_loading') }}</p>
                    <p v-else-if="!typed.length" class="mt-2 text-sm text-slate-500">{{ t('svc.link_none_found') }}</p>
                    <select v-else v-model="form.linked_id" :class="input">
                        <option :value="null">—</option>
                        <option v-for="o in typed" :key="o.id" :value="o.id">{{ o.label }}{{ o.cancelled ? ` (${t('svc.link_cancelled')})` : '' }}</option>
                    </select>
                    <InputError :message="form.errors.linked_id" class="mt-1" />
                </label>
            </div>

            <TagFields v-model:branch-id="form.branch_id" v-model:category-id="form.category_id" v-model:group-id="form.group_id"
                :branches="branches" :categories="categories" :groups="groups" />

            <label class="block text-sm">
                <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.trip_note') }}</span>
                <TextInput v-model="form.note" class="mt-1 block w-full" maxlength="500" />
                <InputError :message="form.errors.note" class="mt-1" />
            </label>

            <div class="flex justify-end gap-2">
                <SecondaryButton type="button" @click="emit('close')">{{ t('cancel') }}</SecondaryButton>
                <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
```

Check `localToday`'s import path against the Coaches Index page (`import { localToday } from '@/lib/localDate';`).

- [ ] **Step 8: The service page**

`resources/js/Pages/Services/Show.vue`:

```vue
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import TripModal from './Partials/TripModal.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan.js';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useFormatDate } from '@/Composables/useFormatDate';
import { asList } from '@/Composables/useListFilters';
import { tagText } from '@/lib/serviceTags';

const props = defineProps({
    service: { type: Object, required: true },
    trips: { type: Array, default: () => [] },
    totals: { type: Object, default: () => ({ count: 0 }) },
    range: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    canSeeMoney: Boolean,
});

const { t } = useI18n();
const { can } = useCan();
const { formatMoney } = useFormatMoney();
const { formatDate } = useFormatDate();
const isPhone = useIsPhone();
const card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
const field = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const lookups = computed(() => ({ branches: props.branches, categories: props.categories, groups: props.groups }));

// Filters live in the URL; every change reloads the trips.
const filters = reactive({
    from: props.range.from,
    to: props.range.to,
    link_type: asList(props.filters?.link_type),
    category_id: asList(props.filters?.category_id),
    branch_id: asList(props.filters?.branch_id),
});
watch(filters, () => {
    router.get(route('services.show', props.service.id), { ...filters }, {
        preserveState: true, preserveScroll: true, replace: true, only: ['trips', 'totals', 'range', 'filters'],
    });
}, { deep: true });

const linkTypeOptions = computed(() => ['training_session', 'game', 'activity', 'none'].map((value) => ({ value, label: t(`svc.link_type.${value}`) })));
const categoryOptions = computed(() => props.categories.map((c) => ({ value: c.id, label: c.name })));
const branchOptions = computed(() => props.branches.map((b) => ({ value: b.id, label: b.name })));

const tripOpen = ref(false);
const editingTrip = ref(null);
const deleteTripId = ref(null);
function openTrip(trip = null) {
    editingTrip.value = trip;
    tripOpen.value = true;
}
function destroyTrip() {
    router.delete(route('services.trips.destroy', [props.service.id, deleteTripId.value]), {
        preserveScroll: true, onFinish: () => { deleteTripId.value = null; },
    });
}

const stateBadge = {
    cancelled: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    removed: 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
};
const linkText = (trip) => (trip.linked_type ? (trip.link_label ?? t(`svc.link_type.${trip.linked_type}`)) : '');
</script>

<template>
    <Head :title="service.name" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <Link :href="route('services.index')" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ t('svc.back') }}</Link>
                    <h1 class="truncate text-xl font-bold text-slate-900 dark:text-slate-100">{{ service.name }}</h1>
                </div>
                <PrimaryButton v-if="can('services', 'add')" data-help="svc-add-trip" @click="openTrip()">{{ t('svc.add_trip') }}</PrimaryButton>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <section :class="card" class="flex flex-wrap gap-x-8 gap-y-2 text-sm">
                <div><span class="text-slate-500 dark:text-slate-400">{{ t('svc.supplier') }}:</span> <span class="font-medium">{{ service.supplier_name }}</span></div>
                <div v-if="canSeeMoney"><span class="text-slate-500 dark:text-slate-400">{{ t('svc.default_price') }}:</span> <span class="font-medium tabular-nums">{{ formatMoney(service.default_price) }}</span></div>
                <div v-if="tagText(service, lookups)"><span class="text-slate-500 dark:text-slate-400">{{ t('svc.default_tags') }}:</span> <span class="font-medium">{{ tagText(service, lookups) }}</span></div>
                <div v-if="!service.is_active" class="font-medium text-slate-500">{{ t('svc.inactive') }}</div>
            </section>

            <div class="flex flex-wrap items-center gap-3">
                <label class="flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                    <span>{{ t('svc.from') }}</span>
                    <input v-model="filters.from" type="date" :max="filters.to || undefined" :class="field" />
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                    <span>{{ t('svc.to') }}</span>
                    <input v-model="filters.to" type="date" :min="filters.from || undefined" :class="field" />
                </label>
                <MultiSelectFilter v-model="filters.link_type" :options="linkTypeOptions" :label="t('svc.link_kind')" :placeholder="t('svc.all_link_types')" class="min-w-0 flex-1 sm:w-52 sm:flex-none" />
                <MultiSelectFilter v-if="branches.length > 1" v-model="filters.branch_id" :options="branchOptions" :label="t('svc.branch')" :placeholder="t('svc.all_branches')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                <MultiSelectFilter v-model="filters.category_id" :options="categoryOptions" :label="t('svc.category')" :placeholder="t('svc.all_categories')" class="min-w-0 flex-1 sm:w-52 sm:flex-none" />
            </div>

            <div class="flex flex-wrap gap-3 text-sm">
                <span class="rounded-full bg-slate-100 px-3 py-1 dark:bg-slate-800">{{ t('svc.trip_count') }}: <b class="tabular-nums">{{ totals.count }}</b></span>
                <span v-if="canSeeMoney" class="rounded-full bg-slate-100 px-3 py-1 dark:bg-slate-800">{{ t('svc.trip_total') }}: <b class="tabular-nums">{{ formatMoney(totals.sum) }}</b></span>
            </div>

            <p v-if="!trips.length" :class="card" class="text-center text-sm text-slate-500 dark:text-slate-400">{{ t('svc.no_trips') }}</p>

            <PhoneCardList v-else-if="isPhone" :items="trips">
                <template #title="{ item }">{{ formatDate(item.date) }}</template>
                <template #meta="{ item }">
                    <span v-if="linkText(item)">{{ linkText(item) }}</span>
                    <span v-if="item.link_state && stateBadge[item.link_state]" :class="stateBadge[item.link_state]" class="rounded-full px-2 py-0.5 text-xs font-semibold">{{ t(`svc.link_${item.link_state}`) }}</span>
                    <span v-if="tagText(item, lookups)">{{ tagText(item, lookups) }}</span>
                </template>
                <template #below="{ item }">{{ item.note }}</template>
                <template v-if="canSeeMoney" #aside="{ item }">{{ formatMoney(item.price) }}</template>
                <template #actions="{ item }">
                    <IconButton v-if="can('services', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="openTrip(item)" />
                    <IconButton v-if="can('services', 'delete')" icon="trash" :label="t('delete')" plain size="sm" variant="danger" @click="deleteTripId = item.id" />
                </template>
            </PhoneCardList>

            <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 text-xs font-semibold uppercase text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ t('svc.trip_date') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.linked_to') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.default_tags') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.trip_note') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.price') }}</th>
                            <th class="px-4 py-3"><span class="sr-only">{{ t('actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="trip in trips" :key="trip.id">
                            <td class="whitespace-nowrap px-4 py-3">{{ formatDate(trip.date) }}</td>
                            <td class="px-4 py-3">
                                <span>{{ linkText(trip) }}</span>
                                <span v-if="trip.link_state && stateBadge[trip.link_state]" :class="stateBadge[trip.link_state]" class="ms-2 rounded-full px-2 py-0.5 text-xs font-semibold">{{ t(`svc.link_${trip.link_state}`) }}</span>
                            </td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ tagText(trip, lookups) }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ trip.note }}</td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ formatMoney(trip.price) }}</td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-1">
                                    <IconButton v-if="can('services', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="openTrip(trip)" />
                                    <IconButton v-if="can('services', 'delete')" icon="trash" :label="t('delete')" plain size="sm" variant="danger" @click="deleteTripId = trip.id" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <TripModal :show="tripOpen" :service="service" :trip="editingTrip" :branches="branches" :categories="categories" :groups="groups"
            :can-see-money="canSeeMoney" @close="tripOpen = false" />
        <ConfirmModal :show="!!deleteTripId" :message="t('svc.delete_trip_confirm')" @confirm="destroyTrip" @cancel="deleteTripId = null" />
    </AuthenticatedLayout>
</template>
```

`t(\`svc.link_${state}\`)` resolves to `svc.link_cancelled` or `svc.link_removed`. Both keys come from Step 6. Check the `useFormatDate` import path against `resources/js/Pages/Transactions/Index.vue`.

- [ ] **Step 9: Run everything for the task**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Feature/FlashTranslationTest.php`
Expected: PASS.

Run: `npm run i18n:check && npm run test:js && npm run build`
Expected: all succeed, with no Vue compile warnings for the new pages.

- [ ] **Step 10: Commit**

```bash
git add app/Http/Controllers/ServiceController.php app/Http/Controllers/ServiceTripController.php routes/web.php config/activity.php resources/js/Pages/Services/Show.vue resources/js/Pages/Services/Partials/TripModal.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Services/ServiceTripTest.php
git commit -m "feat(services): service page with trips, link picker, filters and link warnings

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Verification (controller-run)

**Files:** none, unless a check fails.

- [ ] **Step 1: Full suite**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green.

- [ ] **Step 2: MariaDB**

Run the migration round trip (`migrate`, `migrate:rollback --step=2`, `migrate`) and `tests/Feature/Services` against the private MariaDB 10.4, the way the coach-fees run did (env-based connection). Expected: no FK-name clash (errno 121) and every test green.

- [ ] **Step 3: Browser QA**

Serve the worktree on a free port against a migrated copy of a DB, and check:
1. The sidebar shows «الخدمات» under Finance for an admin, and is hidden for a user without the right.
2. Create a service with a supplier, price, category and tags, then edit it and deactivate it.
3. On the service page, add a trip linked to a held session of that day. The tags fill in, and the price is the default and editable.
4. Add an unlinked trip, then a trip for a cancelled session, which shows the amber badge.
5. The range, link-type and category filters work.
6. A user with `services` view+add but no Finance sees no price anywhere, and a trip they add gets the default price.
7. Phone widths 390 and 320 show cards and no sideways overflow.
8. Dark mode is readable.
9. The French and English labels show.

- [ ] **Step 4: Report**

Report to the owner. Deploy needs `php artisan migrate`, `php artisan config:cache` (new permission module) and `npm run build`. Merge and push only when the owner says so.
