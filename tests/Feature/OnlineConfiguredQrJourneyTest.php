<?php

namespace Tests\Feature;

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\DynamicQrAction;
use App\Enums\InventoryMovementType;
use App\Enums\ModifierOptionType;
use App\Enums\PrinterPurpose;
use App\Enums\ProductModifierPurpose;
use App\Enums\ProductType;
use App\Enums\RecipeComponentType;
use App\Models\BankQrSetting;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Company;
use App\Models\DynamicQrIntent;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\ModifierOption;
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
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SimulatedOnlineBank;
use Tests\TestCase;

class OnlineConfiguredQrJourneyTest extends TestCase
{
    public static function scenarios(): array
    {
        return [['one', 'near', '50.00'], ['two_extra', 'paid', '74.00'], ['promo', 'near', '109.00'], ['promo_extra_drink', 'paid', '128.00'], ['tamper', 'near', '50.00'], ['promo_double', 'near', '213.00'], ['two_double_extra', 'near', '75.00'], ['recover', 'near', '50.00'], ['remove', 'near', '50.00'], ['topping', 'near', '55.00'], ['three', 'near', '75.00'], ['four', 'near', '80.00'], ['promo_fusion', 'near', '114.00'], ['two_extra', 'pickup', '60.00'], ['four', 'pickup', '70.00'], ['promo_extra_drink', 'pickup', '114.00'], ['tamper', 'pickup', '40.00'], ['one', 'pickup_gate', '40.00']];
    }

    #[DataProvider('scenarios')]
    public function test_configured_qr_delivery_is_paid_and_fulfilled_once(string $scenario, string $zone, string $total): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Solo SQLite en memoria.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja ficticia', 'is_active' => true]);
        CashSession::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id,
            'active_cash_register_id' => $register->id, 'opened_by' => $owner->id, 'opening_amount' => '0.00', 'status' => 'open', 'opened_at' => now()]);
        $unit = Unit::factory()->for($company)->create();
        $ingredient = Ingredient::factory()->for($company)->for($unit)->create();
        $stock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'ingredient_id' => $ingredient->id, 'name' => 'Ingrediente ficticio', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $stock, InventoryMovementType::AdjustmentIn, '100.000', '1.000000', $owner, reason: 'Prueba ficticia');
        $variants = [];
        foreach (['40.00', '55.00', '65.00', '70.00'] as $i => $price) {
            $product = Product::factory()->for($category)->create(['name' => 'Pizza '.$i, 'type' => ProductType::Pizza, 'is_active' => true]);
            $variant = ProductVariant::factory()->for($product)->create(['name' => 'Mediana', 'price' => $price, 'is_active' => true]);
            $recipe = Recipe::factory()->for($variant, 'productVariant')->create(['company_id' => $company->id]);
            RecipeItem::factory()->for($recipe)->for($ingredient)->create(['company_id' => $company->id, 'component_type' => RecipeComponentType::Base, 'quantity' => '1.000']);
            $variants[] = $variant;
        }
        $modifier = ProductModifier::query()->create(['company_id' => $company->id, 'purpose' => ProductModifierPurpose::OrderModifier, 'name' => 'Extras', 'is_active' => true]);
        $extra = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $modifier->id, 'name' => 'Extra ficticio', 'type' => ModifierOptionType::Add,
            'price_delta' => '5.00', 'inventory_item_id' => $stock->id, 'ingredient_id' => $ingredient->id, 'quantity' => '1.000', 'unit_id' => $unit->id, 'is_active' => true]);
        $remove = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $modifier->id, 'name' => 'Sin ingrediente', 'type' => ModifierOptionType::Remove,
            'price_delta' => '0.00', 'inventory_item_id' => $stock->id, 'ingredient_id' => $ingredient->id, 'unit_id' => $unit->id, 'is_active' => true]);
        $toppingGroup = ProductModifier::query()->create(['company_id' => $company->id, 'purpose' => ProductModifierPurpose::ToppingCatalog, 'name' => 'Toppings', 'is_active' => true]);
        $topping = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $toppingGroup->id, 'name' => 'Topping ficticio', 'type' => ModifierOptionType::Add,
            'price_delta' => '5.00', 'inventory_item_id' => $stock->id, 'ingredient_id' => $ingredient->id, 'quantity' => '1.000', 'unit_id' => $unit->id, 'is_active' => true]);
        $combo = Product::factory()->for($category)->create(['name' => 'PROMO 3', 'type' => ProductType::Combo, 'is_active' => true]);
        $comboVariant = ProductVariant::factory()->for($combo)->create(['price' => '99.00', 'is_active' => true]);
        $promotion = Promotion::factory()->create(['company_id' => $company->id, 'product_variant_id' => $comboVariant->id, 'is_active' => true]);
        $group = PromotionSelectionGroup::query()->create(['company_id' => $company->id, 'promotion_id' => $promotion->id, 'category_id' => $category->id,
            'size_key' => 'mediana', 'quantity' => 2, 'allow_repeated_flavors' => true, 'allow_fusions' => true, 'allow_extras' => true, 'allow_removals' => false]);
        $drink = Product::factory()->for($category)->create(['name' => 'Bebida ficticia', 'type' => ProductType::Beverage, 'is_active' => true]);
        $drinkVariant = ProductVariant::factory()->for($drink)->create(['price' => '10.00', 'is_active' => true, 'requires_preparation' => false]);
        $drinkStock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'product_variant_id' => $drinkVariant->id, 'name' => 'Bebida ficticia', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $drinkStock, InventoryMovementType::AdjustmentIn, '10.000', '1.000000', $owner, reason: 'Prueba ficticia');
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.online_configured_pizza_enabled' => true,
            'storefront.delivery_payment_preparation_enabled' => true, 'storefront.online_dynamic_qr_enabled' => true,
            'baneco.enabled' => true, 'baneco.observations_enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'ficticia']);
        $routeMetres = $zone === 'near' ? 650 : 2500;
        Http::fake(['https://api.geoapify.com/*' => Http::response(['features' => [['properties' => ['distance' => $routeMetres]]]])]);
        $pickup = str_starts_with($zone, 'pickup');
        $latitude = $zone === 'near' ? 0.0 : 0.01;
        $quote = $pickup ? null : $this->postJson(route('storefront.delivery.coverage'), ['latitude' => $latitude, 'longitude' => 0])->assertOk()->json();
        BankQrSetting::query()->create(['company_id' => $company->id, 'active_scope' => $company->id.':company',
            'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake']]);
        $bank = new SimulatedOnlineBank;
        $bank->paymentAmount = $total;
        $bank->install();
        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'purpose' => $purpose,
                'windows_printer_name' => 'Impresora ficticia', 'is_active' => true, 'auto_print' => true, 'copies' => 1, 'paper_width_mm' => 80]);
        }
        $isPromo = str_starts_with($scenario, 'promo');
        $pizza = ['sections' => [['variant' => $variants[0]->ulid]]];
        if (in_array($scenario, ['two_extra', 'two_double_extra', 'three', 'four', 'promo_fusion'], true)) {
            $pizza['sections'][] = ['variant' => $variants[1]->ulid];
        }
        if (in_array($scenario, ['three', 'four', 'promo_fusion'], true)) {
            $pizza['sections'][] = ['variant' => $variants[2]->ulid];
        }
        if (in_array($scenario, ['four', 'promo_fusion'], true)) {
            $pizza['sections'][] = ['variant' => $variants[3]->ulid];
        }
        if (in_array($scenario, ['two_extra', 'promo_extra_drink', 'promo_double', 'promo_fusion'], true)) {
            $pizza['modifiers'] = [['option' => $extra->ulid]];
        }
        if ($scenario === 'two_double_extra') {
            $pizza['modifiers'] = [['option' => $extra->ulid], ['option' => $extra->ulid]];
        }
        if ($scenario === 'remove') {
            $pizza['modifiers'] = [['option' => $remove->ulid]];
        }
        if ($scenario === 'topping') {
            $pizza['toppings'] = [$topping->ulid];
        }
        if ($isPromo) {
            $pizza['group'] = $group->ulid;
        }
        $selection = ['pizzas' => [$pizza]];
        if ($isPromo) {
            $selection['pizzas'][] = ['group' => $group->ulid, 'sections' => [['variant' => $variants[1]->ulid]]];
        }
        $price = match ($scenario) {
            'one', 'tamper', 'recover', 'remove' => '40.00', 'topping' => '45.00', 'two_extra' => '60.00', 'two_double_extra', 'three' => '65.00', 'four' => '70.00', 'promo' => '99.00', default => '104.00'
        };
        $items = [['variant_ulid' => $isPromo ? $comboVariant->ulid : $variants[0]->ulid, 'quantity' => 1, 'configuration' => $selection, 'expected_unit_price' => $price]];
        if ($scenario === 'promo_double') {
            $plain = $selection;
            unset($plain['pizzas'][0]['modifiers']);
            $items[] = ['variant_ulid' => $comboVariant->ulid, 'quantity' => 1, 'configuration' => $plain, 'expected_unit_price' => '99.00'];
        }
        if ($scenario === 'promo_extra_drink') {
            $items[] = ['variant_ulid' => $drinkVariant->ulid, 'quantity' => 1];
        }
        $key = (string) Str::uuid();
        $payload = ['idempotency_key' => $key, 'customer_name' => 'Cliente ficticio', 'customer_phone' => '70000000', 'fulfillment' => $pickup ? 'pickup' : 'delivery', 'items' => $items];
        if (! $pickup) {
            $payload += ['address' => 'Calle ficticia', 'reference' => 'Puerta', 'latitude' => $latitude, 'longitude' => 0,
                'location_confirmed' => true, 'quote_token' => $quote['token']];
        }
        $this->postJson(route('storefront.pizza.preview'), ['pizzas' => $selection['pizzas']] + ($isPromo ? ['promotion_variant' => $comboVariant->ulid] : []))
            ->assertOk()->assertJsonPath('unit_price', $price)->assertJsonPath('checkout_supported', true);
        if ($scenario === 'promo_extra_drink') {
            $unsupported = $selection['pizzas'];
            $unsupported[0]['modifiers'] = array_fill(0, 4, ['option' => $extra->ulid]);
            $this->postJson(route('storefront.pizza.preview'), ['promotion_variant' => $comboVariant->ulid, 'pizzas' => $unsupported])
                ->assertOk()->assertJsonPath('checkout_supported', false);
        }
        $prepared = $this->postJson(route('storefront.preparation.store'), $payload)->assertOk()->assertJsonPath('total', $total);
        if ($zone === 'pickup_gate') {
            $previousEnvironment = $this->app['env'];
            $this->app['env'] = 'production';
            $this->withoutMiddleware(PreventRequestForgery::class);
            try {
                $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertUnprocessable();
                $this->assertSame(0, $bank->generations);
                config(['storefront.online_real_bank_enabled' => true]);
                config(['baneco.observations_enabled' => false]);
                $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertUnprocessable();
                $this->assertSame(0, $bank->generations);
                config(['baneco.observations_enabled' => true]);
                $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('amount', $total);
            } finally {
                $this->app['env'] = $previousEnvironment;
                config(['storefront.online_real_bank_enabled' => false]);
            }
        } else {
            $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('amount', $total);
        }
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(1, $bank->generations);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 0);
        if ($scenario === 'recover') {
            $credential = $prepared->getCookie('online_checkout_capability')->getValue();
            $this->withCookie(config('session.cookie'), Str::random(40))->withCookie('online_checkout_capability', $credential);
            $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()->assertJsonPath('idempotency_key', $key)->assertJsonPath('bank_review', true);
            $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending');
            $this->assertSame(1, $bank->generations);
        }
        if ($scenario === 'tamper') {
            DB::table('order_item_sections')->update(['product_variant_id' => $variants[1]->id]);
        }
        $bank->paidQr = true;
        $intent = DynamicQrIntent::query()->sole();
        if ($pickup) {
            $this->artisan('baneco:reconcile', ['--inline' => true])->assertExitCode(0);
        } else {
            app(DynamicQrAction::class)->check($intent);
        }
        if ($scenario === 'tamper') {
            $this->assertSame('reconciliation_required', $intent->refresh()->status->value);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('kitchen_dispatches', 0);

            return;
        }
        $this->assertSame('paid', $intent->refresh()->status->value);
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()
            ->assertJsonPath('status', 'paid')->assertJsonPath('amount', $total)->assertJsonPath('fulfillment', $pickup ? 'pickup' : 'delivery')
            ->assertJsonPath('code', 'WEB-000001');
        if ($pickup) {
            $this->assertDatabaseHas('online_order_requests', ['fulfillment' => 'pickup', 'delivery_latitude' => null, 'delivery_quote_status' => null]);
        }
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['method' => 'qr', 'amount' => $total, 'status' => 'completed']);
        $this->assertDatabaseCount('kitchen_dispatches', 1);
        $this->assertDatabaseHas('print_attempts', ['purpose' => 'customer_ticket']);
        $this->assertDatabaseHas('print_attempts', ['purpose' => 'kitchen']);
        $kitchen = base64_decode(DB::table('print_attempts')->where('purpose', 'kitchen')->value('document_payload'), true);
        $this->assertIsString($kitchen);
        $this->assertStringContainsString('PIZZA 0', $kitchen);
        if (in_array($scenario, ['two_extra', 'two_double_extra', 'three', 'four', 'promo', 'promo_extra_drink', 'promo_double', 'promo_fusion'], true)) {
            $this->assertStringContainsString('PIZZA 1', $kitchen);
        }
        if (in_array($scenario, ['two_extra', 'two_double_extra', 'promo_extra_drink', 'promo_double', 'promo_fusion'], true)) {
            $this->assertStringContainsString('EXTRA FICTICIO', $kitchen);
        }
        if (in_array($scenario, ['three', 'four', 'promo_fusion'], true)) {
            $this->assertStringContainsString('PIZZA 2', $kitchen);
        }
        if (in_array($scenario, ['four', 'promo_fusion'], true)) {
            $this->assertStringContainsString('PIZZA 3', $kitchen);
        }
        if ($scenario === 'two_double_extra') {
            $this->assertSame(2, DB::table('order_item_modifiers')->where('modifier_option_id', $extra->id)->count());
            $this->assertDatabaseHas('inventory_reservations', ['inventory_item_id' => $stock->id, 'status' => 'consumed', 'quantity' => 3]);
        }
        $counts = [DB::table('inventory_reservations')->count(), DB::table('inventory_movements')->where('type', 'order_consumption')->count(), DB::table('print_attempts')->count()];
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
        app(DynamicQrAction::class)->check($intent->fresh());
        $this->assertSame($counts, [DB::table('inventory_reservations')->count(), DB::table('inventory_movements')->where('type', 'order_consumption')->count(), DB::table('print_attempts')->count()]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('kitchen_dispatches', 1);
    }
}
