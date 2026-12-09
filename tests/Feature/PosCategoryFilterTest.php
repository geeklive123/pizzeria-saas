<?php

namespace Tests\Feature;

use App\Actions\RegisterOpeningStockAction;
use App\Actions\SaveToppingAction;
use App\Enums\MembershipRole;
use App\Enums\ProductType;
use App\Enums\UnitType;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Unit;
use App\Models\User;
use App\Services\OrderPosCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosCategoryFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_buttons_preserve_distinct_filters_and_put_extras_last(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $order = Order::factory()->for($branch)->create(['company_id' => $company->id, 'created_by' => $owner->id]);
        $pizzaCategory = Category::factory()->for($company)->create(['name' => 'Pizzas']);
        $promoCategory = Category::factory()->for($company)->create(['name' => 'Promociones']);
        $extraCategory = Category::factory()->for($company)->create(['name' => 'Extras']);
        $pizza = Product::factory()->for($company)->for($pizzaCategory)->create(['name' => 'Pizza', 'type' => ProductType::Pizza]);
        ProductVariant::factory()->for($company)->for($pizza)->create(['size_key' => 'personal']);
        $extraProduct = Product::factory()->for($company)->for($extraCategory)->create(['name' => 'Producto extra', 'type' => ProductType::Other]);
        ProductVariant::factory()->for($company)->for($extraProduct)->create();
        $promoProduct = Product::factory()->for($company)->for($promoCategory)->create(['name' => 'Oferta', 'type' => ProductType::Combo]);
        $variant = ProductVariant::factory()->for($company)->for($promoProduct)->create();
        $promotion = Promotion::factory()->for($variant, 'productVariant')->create(['company_id' => $company->id]);
        $promotion->selectionGroups()->create(['company_id' => $company->id, 'category_id' => $pizzaCategory->id, 'size_key' => 'personal', 'quantity' => 1]);
        app(SaveToppingAction::class)->execute($company, ['name' => 'Queso', 'price_delta' => '5.00', 'is_active' => true, 'sort_order' => 0, 'size_rules' => []]);
        $session = $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);

        $response = $session->get(route('orders.show', $order->ulid))->assertOk();
        $html = $response->getContent();
        $this->assertStringNotContainsString('data-pos-category="category:'.$promoCategory->id.'"', $html);
        $this->assertStringContainsString('data-pos-category="special:promotions"', $html);
        $this->assertStringContainsString('Pizzas (categoría)', $html);
        $this->assertStringContainsString('Extras (categoría)', $html);
        preg_match_all('/data-pos-category="([^"]+)"/', $html, $matches);
        $this->assertSame('all', $matches[1][0]);
        $this->assertSame('special:extras', end($matches[1]));
        $this->assertLessThan(array_search('special:extras', $matches[1]), array_search('special:promotions', $matches[1]));
        $this->assertLessThan(array_search('special:extras', $matches[1]), array_search('category:'.$extraCategory->id, $matches[1]));

        $ordinary = Product::factory()->for($company)->for($promoCategory)->create(['name' => 'Artículo de categoría', 'type' => ProductType::Other]);
        ProductVariant::factory()->for($company)->for($ordinary)->create();
        $session->get(route('orders.show', $order->ulid))->assertOk()
            ->assertSee('data-pos-category="category:'.$promoCategory->id.'"', false)
            ->assertSee('Promociones (categoría)')
            ->assertSee('data-pos-category="special:promotions"', false);
    }

    public function test_catalog_exposes_real_types_categories_and_scoped_sale_controls(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $otherBranch = Branch::factory()->for($company)->create();
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $order = Order::factory()->for($branch)->create(['company_id' => $company->id, 'created_by' => $owner->id]);
        $pizzaCategory = Category::factory()->for($company)->create(['name' => 'Artesanales']);
        $drinkCategory = Category::factory()->for($company)->create(['name' => 'Frías']);
        $otherCategory = Category::factory()->for($company)->create(['name' => 'Otros']);
        $pizza = Product::factory()->for($company)->for($pizzaCategory)->create(['name' => 'Especial uno', 'type' => ProductType::Pizza]);
        $drink = Product::factory()->for($company)->for($drinkCategory)->create(['name' => 'Especial dos', 'type' => ProductType::Beverage]);
        $other = Product::factory()->for($company)->for($otherCategory)->create(['name' => 'Especial tres', 'type' => ProductType::Other]);
        $pizzaVariant = ProductVariant::factory()->for($company)->for($pizza)->create(['size_key' => 'personal', 'requires_preparation' => true]);
        $drinkVariant = ProductVariant::factory()->for($company)->for($drink)->create(['requires_preparation' => false]);
        $otherVariant = ProductVariant::factory()->for($company)->for($other)->create(['requires_preparation' => false]);
        $unit = Unit::factory()->for($company)->create(['name' => 'Unidades', 'symbol' => 'u', 'type' => UnitType::Unit]);
        $stockItem = InventoryItem::factory()->for($company)->for($unit)->create(['ingredient_id' => null, 'product_variant_id' => $otherVariant->id]);
        app(RegisterOpeningStockAction::class)->execute($company, $otherBranch, $stockItem, '5', $unit, '1', $owner);
        $foreign = Product::factory()->create(['name' => 'Producto ajeno', 'type' => ProductType::Pizza]);
        ProductVariant::factory()->for($foreign)->create();
        $inactive = Product::factory()->for($company)->create(['name' => 'Producto inactivo', 'is_active' => false]);
        ProductVariant::factory()->for($inactive)->create();

        $session = $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $catalog = app(OrderPosCatalogService::class);
        $this->assertSame('0.000', $catalog->forOrderScreen($company, $branch)['products']->firstWhere('id', $other->id)->variants->first()->sellable_availability->availableQuantity);
        $this->assertSame('5.000', $catalog->forOrderScreen($company, $otherBranch)['products']->firstWhere('id', $other->id)->variants->first()->sellable_availability->availableQuantity);
        $session->get(route('orders.show', $order->ulid))->assertOk()
            ->assertSee('data-pos-category="type:pizza"', false)->assertSee('data-pos-category="type:beverage"', false)
            ->assertSee('data-category="category:'.$pizzaCategory->id.'" data-product-kind="pizza"', false)
            ->assertSee('data-category="category:'.$drinkCategory->id.'" data-product-kind="beverage"', false)
            ->assertSee('data-category="category:'.$otherCategory->id.'" data-product-kind="other"', false)
            ->assertSee('data-pos-empty', false)->assertSee('AGOTADO')->assertSee('Elegir pizza')
            ->assertDontSee('Producto ajeno')->assertDontSee('Producto inactivo');
        $session->post(route('orders.items.store', $order->ulid), ['sections' => [['variant' => $pizzaVariant->ulid]], 'quantity' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $session->post(route('orders.items.store', $order->ulid), ['variant' => $drinkVariant->ulid, 'quantity' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $order->items()->count());
        $session->withSession(['active_company_id' => $company->id, 'active_branch_id' => $otherBranch->id])->get(route('orders.show', $order->ulid))->assertNotFound();
        $kitchen = User::factory()->create();
        Membership::factory()->for($company)->for($kitchen)->create(['role' => MembershipRole::Kitchen]);
        $this->actingAs($kitchen)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id])->get(route('orders.show', $order->ulid))->assertForbidden();
    }
}
