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

    #[Test]
    public function tags_persist_and_can_be_cleared(): void
    {
        $branch = Branch::create(['name' => 'Natation', 'code' => 'NA']);
        $category = Category::create(['name' => 'U12']);
        $group = TrainingGroup::create(['branch_id' => $branch->id, 'category_id' => $category->id, 'name' => 'G1']);
        $admin = User::factory()->admin()->create();
        $supplier = $this->supplier();

        $this->actingAs($admin)->post(route('services.store'), [
            'supplier_id' => $supplier->id, 'name' => 'Bus', 'default_price' => 10,
            'branch_id' => $branch->id, 'category_id' => $category->id, 'group_id' => $group->id,
        ]);
        $service = Service::firstWhere('name', 'Bus');
        $this->assertSame([$branch->id, $category->id, $group->id], [$service->branch_id, $service->category_id, $service->group_id]);

        $this->actingAs($admin)->put(route('services.update', $service), [
            'supplier_id' => $supplier->id, 'name' => 'Bus', 'default_price' => 10,
            'branch_id' => null, 'category_id' => null, 'group_id' => null,
        ]);
        $service->refresh();
        $this->assertNull($service->branch_id);
        $this->assertNull($service->category_id);
        $this->assertNull($service->group_id);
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
