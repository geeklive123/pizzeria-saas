<?php

namespace Tests\Feature;

use App\Actions\RegisterOpeningStockAction;
use App\Enums\InventoryStockStatus;
use App\Enums\MembershipRole;
use App\Enums\ProductType;
use App\Enums\UnitType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\InventoryReservation;
use App\Models\Membership;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryListingTest extends TestCase
{
    use RefreshDatabase;

    public function test_listing_filters_and_summary_are_scoped_to_active_company_and_branch(): void
    {
        [$company, $branch, $owner, $unit] = $this->context();
        $otherBranch = Branch::factory()->for($company)->create();
        $flour = $this->ingredient($company, $unit, 'Harina');
        $empty = $this->ingredient($company, $unit, 'Agua');
        $direct = $this->direct($company, $unit, 'Bebida');
        $this->opening($company, $branch, $flour, $owner, $unit, '10', '2');
        $this->opening($company, $otherBranch, $empty, $owner, $unit, '50', '9');
        $foreign = Company::factory()->create();
        $foreignUnit = Unit::factory()->for($foreign)->create(['type' => UnitType::Unit]);
        $this->ingredient($foreign, $foreignUnit, 'Artículo ajeno');
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $this->get(route('inventory.index'))->assertOk()->assertSee('Harina')->assertSee('Agua')->assertSee('Bebida')->assertDontSee('Artículo ajeno')
            ->assertSee('10 u')->assertSee('Bs 20,00')->assertSee(route('inventory.show', $flour->ulid), false)
            ->assertDontSee('Stock mínimo')->assertViewHas('summary', fn ($summary) => (int) $summary->total === 3 && (int) $summary->ingredients === 2 && (int) $summary->direct_sales === 1);
        $this->get(route('inventory.index', ['filter' => 'ingredients']))->assertOk()->assertSee('Harina')->assertSee('Agua')->assertDontSee('Bebida');
        $this->get(route('inventory.index', ['filter' => 'direct']))->assertOk()->assertSee('Bebida')->assertDontSee('Harina');
        $this->get(route('inventory.index', ['filter' => 'out']))->assertOk()->assertSee('Agua')->assertSee('Bebida')->assertDontSee('Harina');
        $this->assertNotSame($empty->id, $direct->id);
    }

    public function test_search_filter_and_pagination_apply_before_paginating_and_preserve_query(): void
    {
        [$company, $branch, $owner, $unit] = $this->context();
        for ($index = 1; $index <= 23; $index++) {
            $this->ingredient($company, $unit, sprintf('Harina %02d', $index));
        }
        $this->ingredient($company, $unit, 'Tomate');
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $params = ['search' => 'Harina', 'filter' => 'ingredients', 'sort' => 'name_asc', 'per_page' => 10];
        $first = $this->get(route('inventory.index', $params))->assertOk()->assertSee('Harina 01')->assertDontSee('Harina 11')->assertDontSee('Tomate');
        $first->assertViewHas('items', fn ($items) => $items->total() === 23 && $items->perPage() === 10 && str_contains($items->nextPageUrl(), 'filter=ingredients') && str_contains($items->nextPageUrl(), 'search=Harina'));
        $this->get(route('inventory.index', $params + ['page' => 2]))->assertOk()->assertSee('Harina 11')->assertDontSee('Harina 01');
        $this->get(route('inventory.index', ['search' => 'Harina 23']))->assertOk()->assertSee('Harina 23')->assertDontSee('Harina 01');
        $this->get(route('inventory.index', ['per_page' => 20]))->assertOk()->assertViewHas('items', fn ($items) => $items->perPage() === 20 && $items->count() === 20);
        $this->get(route('inventory.index', ['per_page' => 50]))->assertOk()->assertViewHas('items', fn ($items) => $items->perPage() === 50 && $items->count() === 24);
        $this->get(route('inventory.index', ['page' => 99]))->assertOk()->assertSee('Sin artículos en esta página')->assertSee('24 resultados');
    }

    public function test_sorting_by_available_quantity_groups_units_and_names_sort_both_ways(): void
    {
        [$company, $branch, $owner, $unit] = $this->context();
        $gram = Unit::factory()->for($company)->create(['name' => 'Gramos', 'symbol' => 'g', 'type' => UnitType::Weight]);
        $a = $this->ingredient($company, $gram, 'Albahaca');
        $b = $this->ingredient($company, $gram, 'Zanahoria');
        $c = $this->ingredient($company, $unit, 'Botella');
        $this->opening($company, $branch, $a, $owner, $gram, '5', '1');
        $this->opening($company, $branch, $b, $owner, $gram, '50', '1');
        $this->opening($company, $branch, $c, $owner, $unit, '100', '1');
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $this->get(route('inventory.index', ['sort' => 'name_asc']))->assertOk()->assertViewHas('items', fn ($items) => $items->pluck('name')->all() === ['Albahaca', 'Botella', 'Zanahoria']);
        $this->get(route('inventory.index', ['sort' => 'name_desc']))->assertOk()->assertViewHas('items', fn ($items) => $items->pluck('name')->all() === ['Zanahoria', 'Botella', 'Albahaca']);
        $this->get(route('inventory.index', ['sort' => 'quantity_desc']))->assertOk()->assertViewHas('items', fn ($items) => $items->pluck('name')->all() === ['Zanahoria', 'Albahaca', 'Botella']);
        $this->get(route('inventory.index', ['sort' => 'quantity_asc']))->assertOk()->assertViewHas('items', fn ($items) => $items->pluck('name')->all() === ['Albahaca', 'Zanahoria', 'Botella']);
    }

    public function test_live_search_uses_the_scoped_query_and_escapes_product_names(): void
    {
        [$company, $branch, $owner, $unit] = $this->context();
        $this->ingredient($company, $unit, 'Agua');
        $this->ingredient($company, $unit, 'Harina');
        $this->ingredient($company, $unit, '<script>alert(1)</script>');
        $foreign = Company::factory()->create();
        $foreignUnit = Unit::factory()->for($foreign)->create(['type' => UnitType::Unit]);
        $this->ingredient($foreign, $foreignUnit, 'Agua ajena');
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->get(route('inventory.index', ['search' => 'a', 'filter' => 'ingredients', 'sort' => 'name_desc']), $headers)
            ->assertOk()->assertSee('Agua')->assertSee('Harina')->assertDontSee('Agua ajena');
        $this->get(route('inventory.index', ['search' => 'Agu']), $headers)->assertOk()->assertSee('Agua')->assertDontSee('Harina');
        $this->get(route('inventory.index', ['search' => 'no existe']), $headers)->assertOk()->assertSee('No se encontraron productos.');
        $this->get(route('inventory.index', ['search' => '']), $headers)->assertOk()->assertSee('Agua')->assertSee('Harina')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_inventory_list_requires_view_permission(): void
    {
        [$company, $branch] = $this->context();
        $waiter = User::factory()->create();
        Membership::factory()->for($company)->for($waiter)->create(['role' => MembershipRole::Waiter]);
        $this->actingAs($waiter)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id])->get(route('inventory.index'))->assertForbidden();
    }

    public function test_expired_and_reserved_stock_keep_the_existing_status_and_available_rules(): void
    {
        [$company, $branch, $owner, $unit] = $this->context();
        $expired = $this->ingredient($company, $unit, 'Lote vencido');
        $reserved = $this->ingredient($company, $unit, 'Lote reservado');
        $available = $this->ingredient($company, $unit, 'Lote disponible');
        $expiresToday = $this->ingredient($company, $unit, 'Lote vence hoy');
        config(['inventory.timezone' => 'America/La_Paz']);
        app(RegisterOpeningStockAction::class)->execute($company, $branch, $expired, '5', $unit, '1', $owner, expiresAt: now(config('inventory.timezone'))->subDays(2));
        app(RegisterOpeningStockAction::class)->execute($company, $branch, $expiresToday, '4', $unit, '1', $owner, expiresAt: CarbonImmutable::parse(now('America/La_Paz')->toDateString(), 'UTC'));
        $this->opening($company, $branch, $reserved, $owner, $unit, '5', '1');
        $this->opening($company, $branch, $available, $owner, $unit, '3', '1');
        $order = Order::factory()->for($branch)->create(['company_id' => $company->id]);
        $orderItem = OrderItem::factory()->for($order)->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        InventoryReservation::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'order_id' => $order->id,
            'order_item_id' => $orderItem->id, 'inventory_item_id' => $reserved->id, 'quantity' => '5']);
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $this->get(route('inventory.index', ['filter' => 'out']))->assertOk()->assertSee('Lote vencido')->assertSee('Lote vence hoy')->assertDontSee('Lote reservado')
            ->assertViewHas('items', fn ($items) => $items->first()->available_quantity === '0.000');
        $this->get(route('inventory.index', ['search' => 'Lote reservado']))->assertOk()
            ->assertViewHas('items', fn ($items) => $items->first()->available_quantity === '0.000' && $items->first()->stock_status === InventoryStockStatus::Normal);
        $this->get(route('inventory.index', ['sort' => 'quantity_desc']))->assertOk()
            ->assertViewHas('items', fn ($items) => $items->first()->id === $available->id);
    }

    private function context(): array
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $unit = Unit::factory()->for($company)->create(['name' => 'Unidades', 'symbol' => 'u', 'type' => UnitType::Unit]);

        return [$company, $branch, $owner, $unit];
    }

    private function ingredient(Company $company, Unit $unit, string $name): InventoryItem
    {
        $ingredient = Ingredient::factory()->for($company)->for($unit)->create(['name' => $name]);

        return InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'ingredient_id' => $ingredient->id, 'name' => $name, 'is_active' => true]);
    }

    private function direct(Company $company, Unit $unit, string $name): InventoryItem
    {
        $product = Product::factory()->for($company)->create(['name' => $name, 'type' => ProductType::Beverage]);
        $variant = ProductVariant::factory()->for($product)->create();

        return InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'product_variant_id' => $variant->id, 'name' => $name, 'is_active' => true]);
    }

    private function opening(Company $company, Branch $branch, InventoryItem $item, User $owner, Unit $unit, string $quantity, string $cost): void
    {
        app(RegisterOpeningStockAction::class)->execute($company, $branch, $item, $quantity, $unit, $cost, $owner);
    }
}
