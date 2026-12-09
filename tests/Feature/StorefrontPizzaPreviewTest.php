<?php

namespace Tests\Feature;

use App\Enums\ModifierOptionType;
use App\Enums\ProductModifierPurpose;
use App\Enums\ProductType;
use App\Enums\RecipeComponentType;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\ProductModifier;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionSelectionGroup;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\Unit;
use App\Services\OnlinePizzaConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontPizzaPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_uses_pos_composition_rules_and_does_not_create_orders(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $first = Product::factory()->for($category)->create(['type' => ProductType::Pizza, 'is_active' => true]);
        $second = Product::factory()->for($category)->create(['type' => ProductType::Pizza, 'is_active' => true]);
        $a = ProductVariant::factory()->for($first)->create(['name' => 'Familiar', 'price' => '40.00', 'size_key' => 'familiar', 'is_active' => true]);
        $b = ProductVariant::factory()->for($second)->create(['name' => 'Familiar', 'price' => '55.00', 'size_key' => 'familiar', 'is_active' => true]);
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.online_configured_pizza_enabled' => true]);
        $this->getJson(route('storefront.pizza.options'))->assertOk()->assertJsonCount(2, 'variants');
        $this->withoutVite()->get(route('storefront.menu'))->assertOk()->assertSee('data-configurable="pizza"', false)
            ->assertSee('data-online-pizza-dialog', false);
        $pizza = ['sections' => [['variant' => $a->ulid], ['variant' => $b->ulid]]];
        $this->postJson(route('storefront.pizza.preview'), ['pizzas' => [$pizza]])->assertOk()
            ->assertExactJson(['unit_price' => '55.00', 'checkout_supported' => false]);
        $calculated = app(OnlinePizzaConfiguration::class)->calculate($company, $a, ['pizzas' => [$pizza]]);
        $this->assertSame('55.00', $calculated['unit_price']);
        $this->assertSame('1/2', $calculated['commercial']['snapshot']['sections'][0]['fraction']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('online_order_requests', 0);
        $b->update(['name' => 'Personal']);
        $this->postJson(route('storefront.pizza.preview'), ['pizzas' => [$pizza]])->assertUnprocessable();
        $b->update(['name' => 'Familiar']);
        $pizza['sections'][1]['variant'] = $a->ulid;
        $this->postJson(route('storefront.pizza.preview'), ['pizzas' => [$pizza]])->assertUnprocessable();
        $pizza['sections'][1]['variant'] = $b->ulid;
        config(['storefront.visibility.product_ulids' => [$first->ulid]]);
        $this->postJson(route('storefront.pizza.preview'), ['pizzas' => [$pizza]])->assertUnprocessable();
        $foreignCompany = Company::factory()->create();
        $foreign = Product::factory()->for($foreignCompany)->create(['type' => ProductType::Pizza, 'is_active' => true]);
        $foreignVariant = ProductVariant::factory()->for($foreign)->create(['name' => 'Familiar', 'is_active' => true]);
        $pizza['sections'][1]['variant'] = $foreignVariant->ulid;
        $this->postJson(route('storefront.pizza.preview'), ['pizzas' => [$pizza]])->assertUnprocessable();
    }

    public function test_two_pizza_promotion_preview_prices_extras_using_pos_rules(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $unit = Unit::factory()->for($company)->create();
        $ingredient = Ingredient::factory()->for($company)->for($unit)->create();
        $stock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'ingredient_id' => $ingredient->id, 'name' => 'Ingrediente ficticio', 'is_active' => true]);
        $variants = [];
        foreach (['40.00', '55.00'] as $price) {
            $product = Product::factory()->for($category)->create(['type' => ProductType::Pizza, 'is_active' => true]);
            $variant = ProductVariant::factory()->for($product)->create(['name' => 'Familiar', 'price' => $price, 'is_active' => true]);
            $recipe = Recipe::factory()->for($variant, 'productVariant')->create(['company_id' => $company->id]);
            RecipeItem::factory()->for($recipe)->for($ingredient)->create(['company_id' => $company->id, 'component_type' => RecipeComponentType::Base, 'quantity' => '1.000']);
            $variants[] = $variant;
        }
        $modifier = ProductModifier::query()->create(['company_id' => $company->id, 'purpose' => ProductModifierPurpose::OrderModifier, 'name' => 'Extras', 'is_active' => true]);
        $extra = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $modifier->id,
            'name' => 'Extra ficticio', 'type' => ModifierOptionType::Add, 'price_delta' => '5.00', 'inventory_item_id' => $stock->id,
            'ingredient_id' => $ingredient->id, 'quantity' => '1.000', 'unit_id' => $unit->id, 'is_active' => true]);
        $combo = Product::factory()->for($category)->create(['type' => ProductType::Combo, 'is_active' => true]);
        $comboVariant = ProductVariant::factory()->for($combo)->create(['price' => '129.00', 'is_active' => true]);
        $promotion = Promotion::factory()->create(['company_id' => $company->id, 'product_variant_id' => $comboVariant->id, 'is_active' => true]);
        $group = PromotionSelectionGroup::query()->create(['company_id' => $company->id, 'promotion_id' => $promotion->id,
            'category_id' => $category->id, 'size_key' => 'familiar', 'quantity' => 2, 'allow_repeated_flavors' => true,
            'allow_fusions' => true, 'allow_extras' => true, 'allow_removals' => false]);
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.online_configured_pizza_enabled' => true]);
        $this->getJson(route('storefront.pizza.options'))->assertOk()->assertJsonPath('promotions.0.variant', $comboVariant->ulid)
            ->assertJsonPath('promotions.0.groups.0.ulid', $group->ulid);
        $payload = ['promotion_variant' => $comboVariant->ulid, 'pizzas' => [
            ['group' => $group->ulid, 'sections' => [['variant' => $variants[0]->ulid]], 'modifiers' => [['option' => $extra->ulid]]],
            ['group' => $group->ulid, 'sections' => [['variant' => $variants[1]->ulid]]],
        ]];
        $this->postJson(route('storefront.pizza.preview'), $payload)->assertOk()->assertExactJson(['unit_price' => '134.00', 'checkout_supported' => false]);
        $calculated = app(OnlinePizzaConfiguration::class)->calculate($company, $comboVariant, ['pizzas' => $payload['pizzas']]);
        $this->assertSame('134.00', $calculated['unit_price']);
        $this->assertCount(2, $calculated['commercial']['pizzas']);
        $this->assertSame('5.00', $calculated['commercial']['extras_total']);
        $payload['pizzas'][0]['modifiers'] = array_fill(0, 4, ['option' => $extra->ulid]);
        $this->postJson(route('storefront.pizza.preview'), $payload)->assertOk()->assertJsonPath('checkout_supported', false);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        array_pop($payload['pizzas']);
        $this->postJson(route('storefront.pizza.preview'), $payload)->assertUnprocessable();
    }
}
