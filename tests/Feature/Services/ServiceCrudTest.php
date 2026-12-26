<?php

namespace Tests\Feature\Services;

use App\Models\Branch;
use App\Models\Category;
use App\Models\FinanceCategory;
use App\Models\Role;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
    public function a_service_is_created_only_by_someone_who_sees_money(): void
    {
        $supplier = $this->supplier();
        $category = $this->transport();
        $payload = ['supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500, 'finance_category_id' => $category->id];

        // Without Finance → view no service is ever born at price 0.
        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.store'), $payload)->assertForbidden();
        $this->assertSame(0, Service::count());

        $this->actingAs($this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]))
            ->post(route('services.store'), ['name' => 'Bus foot'] + $payload);
        $priced = Service::firstWhere('name', 'Bus foot');
        $this->assertSame('1500.00', $priced->default_price);
        $this->assertSame($category->id, $priced->finance_category_id);
    }

    #[Test]
    public function the_index_keeps_an_inactive_expense_category_a_service_uses(): void
    {
        $category = FinanceCategory::create(['type' => 'expense', 'name' => 'Ancien', 'is_active' => false]);
        Service::create(['supplier_id' => $this->supplier()->id, 'name' => 'Bus', 'default_price' => 1, 'finance_category_id' => $category->id]);

        $this->actingAs($this->userWith(['services' => ['view'], 'finance' => ['view']]))->get(route('services.index'))
            ->assertInertia(fn (Assert $page) => $page->where('expenseCategories', fn ($list) => collect($list)->contains('id', $category->id)));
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

    /** @return array{0: Branch, 1: Branch, 2: Category, 3: Category, 4: TrainingGroup, 5: TrainingGroup} */
    private function tagSet(): array
    {
        $swim = Branch::create(['name' => 'Natation', 'code' => 'NA']);
        $foot = Branch::create(['name' => 'Football', 'code' => 'FO']);
        $juniors = Category::create(['name' => 'Juniors', 'branch_id' => $swim->id]);
        $seniors = Category::create(['name' => 'Seniors', 'branch_id' => $swim->id]);
        $g1 = TrainingGroup::create(['branch_id' => $swim->id, 'category_id' => $juniors->id, 'name' => 'Groupe 1']);
        $g2 = TrainingGroup::create(['branch_id' => $swim->id, 'category_id' => $juniors->id, 'name' => 'Groupe 2']);

        return [$swim, $foot, $juniors, $seniors, $g1, $g2];
    }

    private function tagIds(Service $service): array
    {
        $ids = fn ($relation, string $column) => $relation->pluck($column)->map(fn ($id) => (int) $id)->sort()->values()->all();

        return [
            $ids($service->branches(), 'branches.id'),
            $ids($service->categories(), 'categories.id'),
            $ids($service->groups(), 'training_groups.id'),
        ];
    }

    #[Test]
    public function a_service_lists_several_branches_categories_and_groups(): void
    {
        [$swim, $foot, $juniors, $seniors, $g1, $g2] = $this->tagSet();
        $admin = User::factory()->admin()->create();
        $supplier = $this->supplier();

        $this->actingAs($admin)->post(route('services.store'), [
            'supplier_id' => $supplier->id, 'name' => 'Bus', 'default_price' => 10,
            'branch_ids' => [$foot->id, $swim->id], 'category_ids' => [$juniors->id, $seniors->id], 'group_ids' => [$g1->id, $g2->id],
        ])->assertSessionHasNoErrors();
        $service = Service::firstWhere('name', 'Bus');
        $this->assertSame([[$swim->id, $foot->id], [$juniors->id, $seniors->id], [$g1->id, $g2->id]], $this->tagIds($service));

        // Re-synced: one removed; a list left out of the request stays as it was.
        $this->actingAs($admin)->put(route('services.update', $service), [
            'supplier_id' => $supplier->id, 'name' => 'Bus', 'default_price' => 10,
            'branch_ids' => [$swim->id], 'category_ids' => [$seniors->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame([[$swim->id], [$seniors->id], [$g1->id, $g2->id]], $this->tagIds($service));

        // One added back.
        $this->actingAs($admin)->put(route('services.update', $service), [
            'supplier_id' => $supplier->id, 'name' => 'Bus', 'default_price' => 10,
            'branch_ids' => [$swim->id, $foot->id], 'category_ids' => [$seniors->id], 'group_ids' => [$g2->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame([[$swim->id, $foot->id], [$seniors->id], [$g2->id]], $this->tagIds($service));

        // Empty lists (or null) clear them.
        $this->actingAs($admin)->put(route('services.update', $service), [
            'supplier_id' => $supplier->id, 'name' => 'Bus', 'default_price' => 10,
            'branch_ids' => [], 'category_ids' => null, 'group_ids' => [],
        ])->assertSessionHasNoErrors();
        $this->assertSame([[], [], []], $this->tagIds($service));
    }

    #[Test]
    public function the_tag_lists_are_validated_without_a_server_error(): void
    {
        [$swim] = $this->tagSet();
        $admin = User::factory()->admin()->create();
        $payload = ['supplier_id' => $this->supplier()->id, 'name' => 'Bus', 'default_price' => 10];

        $this->actingAs($admin)->post(route('services.store'), $payload + [
            'branch_ids' => [$swim->id, 999_999], 'category_ids' => 'abc', 'group_ids' => [999_999],
        ])->assertRedirect()->assertSessionHasErrors(['branch_ids.1', 'category_ids', 'group_ids.0']);
        $this->actingAs($admin)->post(route('services.store'), $payload + ['branch_ids' => [$swim->id, $swim->id]])
            ->assertRedirect()->assertSessionHasErrors(['branch_ids.0']);
        $this->assertSame(0, Service::count());
    }

    #[Test]
    public function the_list_and_the_page_carry_the_tag_lists(): void
    {
        [$swim, $foot, $juniors, , $g1] = $this->tagSet();
        $service = Service::create(['supplier_id' => $this->supplier()->id, 'name' => 'Bus', 'default_price' => 10]);
        $service->branches()->sync([$foot->id, $swim->id]);
        $service->categories()->sync([$juniors->id]);
        $service->groups()->sync([$g1->id]);
        $user = $this->userWith(['services' => ['view']]);

        $this->actingAs($user)->get(route('services.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('services.0.branch_ids', [$swim->id, $foot->id])
                ->where('services.0.category_ids', [$juniors->id])
                ->where('services.0.group_ids', [$g1->id])
                ->missing('services.0.branch_id'));
        $this->actingAs($user)->get(route('services.show', $service))
            ->assertInertia(fn (Assert $page) => $page
                ->where('service.branch_ids', [$swim->id, $foot->id])
                ->where('service.category_ids', [$juniors->id])
                ->where('service.group_ids', [$g1->id]));
    }

    #[Test]
    public function the_list_query_count_does_not_grow_with_the_services(): void
    {
        [$swim, $foot, $juniors, $seniors, $g1, $g2] = $this->tagSet();
        $user = $this->userWith(['services' => ['view'], 'finance' => ['view']]);
        $add = function (string $name) use ($swim, $foot, $juniors, $seniors, $g1, $g2) {
            $supplier = Supplier::create(['name' => "Transport {$name}", 'is_active' => true]);
            $service = Service::create(['supplier_id' => $supplier->id, 'name' => $name, 'default_price' => 10]);
            $service->branches()->sync([$swim->id, $foot->id]);
            $service->categories()->sync([$juniors->id, $seniors->id]);
            $service->groups()->sync([$g1->id, $g2->id]);
            $service->trips()->create(['date' => '2026-12-22', 'price' => 10]);
        };
        $count = function () use ($user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->get(route('services.index'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $add('Bus 1');
        $count(); // The first request also loads the role and the club settings.
        $one = $count();
        $add('Bus 2');
        $add('Bus 3');
        $this->assertSame($one, $count());
    }

    #[Test]
    public function the_index_keeps_inactive_suppliers_only_when_a_service_uses_them(): void
    {
        $used = Supplier::create(['name' => 'Ancien transport', 'is_active' => false]);
        $unused = Supplier::create(['name' => 'Autre ancien', 'is_active' => false]);
        Service::create(['supplier_id' => $used->id, 'name' => 'Bus']);

        $this->actingAs($this->userWith(['services' => ['view']]))->get(route('services.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('suppliers', fn ($list) => collect($list)->pluck('value')->contains($used->id)
                    && ! collect($list)->pluck('value')->contains($unused->id)));
    }

    #[Test]
    public function validation_names_the_field_in_arabic_not_by_its_raw_key(): void
    {
        \Illuminate\Support\Facades\App::setLocale('ar');
        $user = $this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]);

        $response = $this->actingAs($user)->postJson(route("services.store"), ["supplier_id" => $this->supplier()->id, "name" => "Bus", "default_price" => ""])->assertStatus(422);
        $message = (string) $response->json("errors.default_price.0");
        $this->assertNotEmpty($message);
        $this->assertStringNotContainsString('default price', $message);
        $this->assertStringContainsString('السعر الافتراضي للرحلة', $message);
    }
}
