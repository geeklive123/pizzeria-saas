<?php

namespace Tests\Feature;

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\DispatchOrderToKitchenWithPrintingAction;
use App\Actions\OpenCashSessionAction;
use App\Actions\RegisterPaymentAction;
use App\Enums\InventoryMovementType;
use App\Enums\ModifierOptionType;
use App\Enums\PaymentMethod;
use App\Enums\PrinterPurpose;
use App\Enums\ProductModifierPurpose;
use App\Enums\ProductType;
use App\Enums\RecipeComponentType;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\ModifierOption;
use App\Models\OnlineOrderRequest;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductModifier;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionSelectionGroup;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\Unit;
use App\Models\User;
use App\Services\ThermalPrintingService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\IsolatedSqliteCommits;
use Tests\TestCase;

class OnlineConfiguredOrderTest extends TestCase
{
    use IsolatedSqliteCommits;

    public static function fulfillmentModes(): array
    {
        return [['pickup', '55.00', false], ['pickup', '70.00', true], ['near', '80.00', true], ['paid', '84.00', true]];
    }

    #[DataProvider('fulfillmentModes')]
    public function test_configured_pizza_persists_and_converts_with_pos_composition(string $mode, string $total, bool $twoFlavors): void
    {
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $unit = Unit::factory()->for($company)->create();
        $ingredient = Ingredient::factory()->for($company)->for($unit)->create();
        $stock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'ingredient_id' => $ingredient->id, 'name' => 'Ingrediente ficticio', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $stock, InventoryMovementType::AdjustmentIn,
            '10.000', '1.000000', $owner, reason: 'Prueba ficticia');
        $variants = [];
        foreach (['40.00', '55.00'] as $price) {
            $product = Product::factory()->for($category)->create(['type' => ProductType::Pizza, 'is_active' => true]);
            $variant = ProductVariant::factory()->for($product)->create(['name' => 'Familiar', 'price' => $price, 'is_active' => true]);
            $recipe = Recipe::factory()->for($variant, 'productVariant')->create(['company_id' => $company->id]);
            RecipeItem::factory()->for($recipe)->for($ingredient)->create(['company_id' => $company->id,
                'component_type' => RecipeComponentType::Base, 'quantity' => '1.000']);
            $variants[] = $variant;
        }
        $modifier = ProductModifier::query()->create(['company_id' => $company->id, 'purpose' => ProductModifierPurpose::OrderModifier, 'name' => 'Extras', 'is_active' => true]);
        $extra = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $modifier->id,
            'name' => 'Extra ficticio', 'type' => ModifierOptionType::Add, 'price_delta' => '5.00', 'inventory_item_id' => $stock->id,
            'ingredient_id' => $ingredient->id, 'quantity' => '1.000', 'unit_id' => $unit->id, 'is_active' => true]);
        $drink = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $drinkVariant = ProductVariant::factory()->for($drink)->create(['price' => '10.00', 'is_active' => true, 'requires_preparation' => false]);
        $drinkStock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'product_variant_id' => $drinkVariant->id, 'name' => 'Bebida ficticia', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $drinkStock, InventoryMovementType::AdjustmentIn,
            '10.000', '1.000000', $owner, reason: 'Prueba ficticia');
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.online_pos_conversion_enabled' => true,
            'storefront.online_configured_pizza_enabled' => true, 'storefront.delivery_payment_preparation_enabled' => false,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'ficticia']);
        $sections = [['variant' => $variants[0]->ulid]];
        if ($twoFlavors) {
            $sections[] = ['variant' => $variants[1]->ulid];
        }
        $selection = ['pizzas' => [['sections' => $sections, 'modifiers' => [['option' => $extra->ulid]]]]];
        $payload = ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Cliente', 'customer_phone' => '70000000',
            'fulfillment' => $mode === 'pickup' ? 'pickup' : 'delivery', 'items' => [
                ['variant_ulid' => $variants[0]->ulid, 'quantity' => 1, 'configuration' => $selection, 'expected_unit_price' => $twoFlavors ? '60.00' : '45.00'],
                ['variant_ulid' => $drinkVariant->ulid, 'quantity' => 1],
            ]];
        if ($mode !== 'pickup') {
            $routeMetres = $mode === 'near' ? 650 : 2500;
            Http::fake(['api.geoapify.com/*' => Http::response(['features' => [['properties' => ['distance' => $routeMetres]]]])]);
            $latitude = $mode === 'near' ? 0.0 : 0.01;
            $quote = $this->postJson(route('storefront.delivery.coverage'), ['latitude' => $latitude, 'longitude' => 0])->assertOk()->json();
            $payload += ['address' => 'Calle ficticia', 'reference' => 'Puerta', 'latitude' => $latitude, 'longitude' => 0,
                'location_confirmed' => true, 'quote_token' => $quote['token']];
        }
        $stale = $payload;
        $stale['items'][0]['expected_unit_price'] = '0.01';
        $this->postJson(route('storefront.checkout.store'), $stale)->assertUnprocessable();
        $this->assertDatabaseCount('online_order_requests', 0);
        if ($mode !== 'pickup') {
            config(['storefront.delivery_payment_preparation_enabled' => true]);
            $this->postJson(route('storefront.preparation.store'), $payload)->assertUnprocessable();
            $this->assertDatabaseCount('online_order_requests', 0);
            config(['storefront.delivery_payment_preparation_enabled' => false]);
        }
        $this->postJson(route('storefront.checkout.store'), $payload)->assertOk()->assertJsonPath('total', $total);
        $request = OnlineOrderRequest::query()->sole();
        $this->assertSame($selection, $request->items()->where('product_variant_id', $variants[0]->id)->sole()->configuration['selection']);
        $this->assertDatabaseCount('online_commercial_versions', 1);
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $line = $request->items()->where('product_variant_id', $variants[0]->id)->sole();
        $saved = $line->configuration;
        $line->update(['configuration' => null]);
        $this->post(route('online-orders.transition', $request->id), ['status' => 'confirmed'])->assertRedirect()->assertSessionHasErrors('preparation');
        $this->assertDatabaseCount('orders', 0);
        $line->update(['configuration' => $saved]);
        $changedVariant = $twoFlavors ? $variants[1] : $variants[0];
        $originalPrice = $changedVariant->price;
        $changedVariant->update(['price' => '60.00']);
        $this->post(route('online-orders.transition', $request->id), ['status' => 'confirmed'])->assertRedirect()
            ->assertSessionHas('online_order_notice');
        $this->assertDatabaseCount('orders', 0);
        $changedVariant->update(['price' => $originalPrice]);
        $this->post(route('online-orders.transition', $request->id), ['status' => 'confirmed'])->assertRedirect()->assertSessionHasNoErrors();
        $order = $request->fresh()->posOrder;
        $this->assertNotNull($order);
        $this->assertSame($total, $order->total);
        $item = $order->items()->where('requires_preparation', true)->sole();
        $this->assertCount($twoFlavors ? 2 : 1, $item->sections);
        $this->assertSame($twoFlavors ? '1/2' : '1/1', $item->configuration_snapshot['sections'][0]['fraction']);
        $this->assertSame($extra->id, $item->modifiers()->sole()->modifier_option_id);
        $this->assertDatabaseHas('inventory_reservations', ['order_item_id' => $item->id, 'inventory_item_id' => $stock->id, 'status' => 'reserved']);
        $dispatch = app(DispatchOrderToKitchenWithPrintingAction::class)->execute($order, $owner)->dispatch;
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja ficticia', 'is_active' => true]);
        $session = app(OpenCashSessionAction::class)->execute($register, '0.00', $owner);
        app(RegisterPaymentAction::class)->execute($order->fresh(), $session, PaymentMethod::Cash, $total, $owner, 'pizza-ficticia', $total, dispatch: $dispatch);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'status' => 'completed', 'amount' => $total]);
        $this->assertDatabaseHas('inventory_reservations', ['order_item_id' => $item->id, 'inventory_item_id' => $stock->id, 'status' => 'consumed']);
    }

    public function test_two_medium_pizza_promotion_and_extra_are_converted_without_losing_configuration(): void
    {
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $unit = Unit::factory()->for($company)->create();
        $ingredient = Ingredient::factory()->for($company)->for($unit)->create();
        $stock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'ingredient_id' => $ingredient->id, 'name' => 'Ingrediente ficticio', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $stock, InventoryMovementType::AdjustmentIn,
            '20.000', '1.000000', $owner, reason: 'Prueba ficticia');
        $variants = [];
        foreach (['40.00', '55.00'] as $price) {
            $product = Product::factory()->for($category)->create(['type' => ProductType::Pizza, 'is_active' => true]);
            $variant = ProductVariant::factory()->for($product)->create(['name' => 'Mediana', 'price' => $price, 'is_active' => true]);
            $recipe = Recipe::factory()->for($variant, 'productVariant')->create(['company_id' => $company->id]);
            RecipeItem::factory()->for($recipe)->for($ingredient)->create(['company_id' => $company->id,
                'component_type' => RecipeComponentType::Base, 'quantity' => '1.000']);
            $variants[] = $variant;
        }
        $modifier = ProductModifier::query()->create(['company_id' => $company->id, 'purpose' => ProductModifierPurpose::OrderModifier, 'name' => 'Extras', 'is_active' => true]);
        $extra = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $modifier->id,
            'name' => 'Extra ficticio', 'type' => ModifierOptionType::Add, 'price_delta' => '5.00', 'inventory_item_id' => $stock->id,
            'ingredient_id' => $ingredient->id, 'quantity' => '1.000', 'unit_id' => $unit->id, 'is_active' => true]);
        $combo = Product::factory()->for($category)->create(['name' => 'PROMO 3', 'type' => ProductType::Combo, 'is_active' => true]);
        $comboVariant = ProductVariant::factory()->for($combo)->create(['price' => '99.00', 'is_active' => true]);
        $promotion = Promotion::factory()->create(['company_id' => $company->id, 'product_variant_id' => $comboVariant->id, 'is_active' => true]);
        $group = PromotionSelectionGroup::query()->create(['company_id' => $company->id, 'promotion_id' => $promotion->id,
            'category_id' => $category->id, 'size_key' => 'mediana', 'quantity' => 2, 'allow_repeated_flavors' => true,
            'allow_fusions' => true, 'allow_extras' => true, 'allow_removals' => false]);
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.online_pos_conversion_enabled' => true,
            'storefront.online_configured_pizza_enabled' => true, 'storefront.delivery_payment_preparation_enabled' => false]);
        $selection = ['pizzas' => [
            ['group' => $group->ulid, 'sections' => [['variant' => $variants[0]->ulid]], 'modifiers' => [['option' => $extra->ulid]]],
            ['group' => $group->ulid, 'sections' => [['variant' => $variants[1]->ulid]]],
        ]];
        $plain = $selection;
        unset($plain['pizzas'][0]['modifiers']);
        $payload = ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Cliente', 'customer_phone' => '70000000',
            'fulfillment' => 'pickup', 'items' => [
                ['variant_ulid' => $comboVariant->ulid, 'quantity' => 1, 'configuration' => $selection, 'expected_unit_price' => '104.00'],
                ['variant_ulid' => $comboVariant->ulid, 'quantity' => 1, 'configuration' => $plain, 'expected_unit_price' => '99.00'],
            ]];
        $this->postJson(route('storefront.checkout.store'), $payload)->assertOk()->assertJsonPath('total', '203.00');
        $this->postJson(route('storefront.checkout.store'), $payload)->assertOk()->assertJsonPath('total', '203.00');
        $request = OnlineOrderRequest::query()->sole();
        $this->assertSame($selection, $request->items()->orderBy('id')->firstOrFail()->configuration['selection']);
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $this->post(route('online-orders.transition', $request->id), ['status' => 'confirmed'])->assertRedirect();
        $order = $request->fresh()->posOrder;
        $this->assertNotNull($order);
        $this->assertSame('203.00', $order->total);
        $this->assertSame(2, $order->items()->count());
        $item = $order->items()->orderBy('id')->firstOrFail();
        $this->assertCount(2, $item->configuration_snapshot['pizzas']);
        $this->assertSame('5.00', $item->configuration_snapshot['pricing']['extras']);
        $this->assertDatabaseHas('inventory_reservations', ['order_item_id' => $item->id, 'inventory_item_id' => $stock->id, 'status' => 'reserved', 'quantity' => 3]);
        $dispatch = app(DispatchOrderToKitchenWithPrintingAction::class)->execute($order, $owner)->dispatch;
        $this->assertNotNull($dispatch);
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja ficticia', 'is_active' => true]);
        $session = app(OpenCashSessionAction::class)->execute($register, '0.00', $owner);
        app(RegisterPaymentAction::class)->execute($order->fresh(), $session, PaymentMethod::Cash, '203.00', $owner, 'promo-ficticia', '203.00', dispatch: $dispatch);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'amount' => 203, 'status' => 'completed']);
        $this->assertDatabaseHas('inventory_reservations', ['order_item_id' => $item->id, 'inventory_item_id' => $stock->id, 'status' => 'consumed']);
        $this->withoutVite()->get(route('kitchen.index'))->assertOk()->assertSee('PROMO 3');
        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'purpose' => $purpose,
                'windows_printer_name' => 'Impresora ficticia', 'is_active' => true, 'auto_print' => false, 'copies' => 1, 'paper_width_mm' => 80]);
        }
        $printer = app(ThermalPrintingService::class);
        $this->assertNotEmpty($printer->kitchen($dispatch->fresh(), $owner, false)->document_payload);
        $this->assertNotEmpty($printer->ticket($order->fresh(), $owner, false)->document_payload);
    }
}
