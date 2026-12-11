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

class PizzaToppingQrAcceptanceTest extends TestCase
{
    public static function scenarios(): array
    {
        return [['personal_tocino', 'pickup', '46.00'], ['promo_plain', 'pickup', '99.00'], ['promo_accept_one', 'pickup', '109.00'], ['promo_accept_both', 'pickup', '121.00'], ['promo_accept_legacy', 'pickup', '109.00']];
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
        $tocino = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $toppingGroup->id, 'name' => 'Tocino', 'type' => ModifierOptionType::Add, 'price_delta' => '0.00', 'inventory_item_id' => $stock->id, 'quantity' => '1.000', 'unit_id' => $unit->id, 'is_active' => true]);
        $mozzarella = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $toppingGroup->id, 'name' => 'Queso azul', 'type' => ModifierOptionType::Add, 'price_delta' => '0.00', 'inventory_item_id' => $stock->id, 'quantity' => '1.000', 'unit_id' => $unit->id, 'is_active' => true]);
        $tocino->sizeRules()->create(['company_id' => $company->id, 'size_key' => 'personal', 'price_delta' => '8.00']);
        $tocino->sizeRules()->create(['company_id' => $company->id, 'size_key' => 'mediana', 'price_delta' => '10.00']);
        if ($scenario === 'personal_tocino') $variants[0]->update(['name' => 'Personal', 'size_key' => 'personal', 'price' => '38.00']);
        $mozzarella->sizeRules()->create(['company_id' => $company->id, 'size_key' => 'mediana', 'price_delta' => '12.00']);
        $combo = Product::factory()->for($category)->create(['name' => 'PROMO 3', 'type' => ProductType::Combo, 'is_active' => true]);
        $comboVariant = ProductVariant::factory()->for($combo)->create(['price' => '99.00', 'is_active' => true]);
        $promotion = Promotion::factory()->create(['company_id' => $company->id, 'product_variant_id' => $comboVariant->id, 'is_active' => true]);
        $group = PromotionSelectionGroup::query()->create(['company_id' => $company->id, 'promotion_id' => $promotion->id, 'category_id' => $category->id,
            'size_key' => 'mediana', 'quantity' => 2, 'allow_repeated_flavors' => true, 'allow_fusions' => false, 'allow_extras' => true, 'allow_removals' => true]);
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
        Http::fake(['https://api.geoapify.com/*' => Http::response(['features' => [['properties' => ['distance' => 2500]]]])]);
        $pickup = str_starts_with($zone, 'pickup');
        $latitude = $zone === 'free' ? 0.0 : 0.01;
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
        if ($scenario !== 'promo_plain') $selection['pizzas'][0]['toppings'] = [$tocino->ulid];
        if ($scenario === 'promo_accept_both') $selection['pizzas'][1]['toppings'] = [$mozzarella->ulid];
        $price = match ($scenario) {
            'personal_tocino' => '46.00', 'one', 'tamper', 'recover', 'remove' => '40.00', 'topping' => '45.00', 'two_extra' => '60.00', 'two_double_extra', 'three' => '65.00', 'four' => '70.00', 'promo' => '99.00', 'promo_plain' => '99.00', 'promo_accept_one', 'promo_accept_legacy' => '109.00', 'promo_accept_both' => '121.00', default => '104.00'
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
        if ($scenario === 'promo_accept_one') {
            $unlinked = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $toppingGroup->id,
                'name' => 'Extra sin inventario', 'type' => ModifierOptionType::Add, 'price_delta' => '5.00', 'is_active' => true]);
            $unlinkedSelection = ['pizzas' => [['sections' => [['variant' => $variants[0]->ulid]], 'toppings' => [$unlinked->ulid]]]];
            $this->postJson(route('storefront.pizza.preview'), $unlinkedSelection)->assertUnprocessable();
            $combined = ['pizzas' => [['sections' => [['variant' => $variants[0]->ulid], ['variant' => $variants[1]->ulid]],
                'toppings' => [$tocino->ulid]]]];
            $this->postJson(route('storefront.pizza.preview'), $combined)->assertOk()->assertJsonPath('unit_price', '65.00');
            $this->postJson(route('storefront.preparation.store'), [
                'idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Cliente ficticio', 'customer_phone' => '70000000',
                'fulfillment' => 'pickup', 'items' => [['variant_ulid' => $variants[0]->ulid, 'quantity' => 1,
                    'configuration' => $unlinkedSelection, 'expected_unit_price' => '45.00']],
            ])->assertUnprocessable();
            $pos = app(\App\Services\PizzaCompositionService::class)->compose($company, $unlinkedSelection['pizzas'][0]['sections'], [], \App\Enums\OrderType::Takeaway, [$unlinked->ulid]);
            $this->assertSame('45.00', $pos['unit_price']);
            $unpriced = ModifierOption::query()->create(['company_id' => $company->id, 'product_modifier_id' => $toppingGroup->id,
                'name' => 'Extra sin tarifa', 'type' => ModifierOptionType::Add, 'price_delta' => '0.00',
                'inventory_item_id' => $stock->id, 'unit_id' => $unit->id, 'quantity' => '1.000', 'is_active' => true]);
            $options = $this->getJson(route('storefront.pizza.options'))->assertOk()->json('options');
            $this->assertNotContains($unpriced->ulid, array_column($options, 'ulid'));
            $this->assertNotContains($unlinked->ulid, array_column($options, 'ulid'));
            $this->assertContains($tocino->ulid, array_column($options, 'ulid'));
            if (getenv('BACKEND007_CAPTURE') === '1') {
                $directory = base_path('tmp/backend007-visual');
                if (! is_dir($directory)) mkdir($directory, 0777, true);
                file_put_contents($directory.'/menu.html', $this->get(route('storefront.menu'))->assertOk()->getContent());
                file_put_contents($directory.'/options.json', $this->getJson(route('storefront.pizza.options'))->assertOk()->getContent());
            }
            $unlinked->update(['inventory_item_id' => $stock->id, 'unit_id' => $unit->id, 'quantity' => '1.000']);
            $options = $this->getJson(route('storefront.pizza.options'))->assertOk()->json('options');
            $this->assertContains($unlinked->ulid, array_column($options, 'ulid'));
            $this->postJson(route('storefront.pizza.preview'), [
                'promotion_variant' => $comboVariant->ulid, 'pizzas' => $selection['pizzas'], 'quantity' => 20,
                'cart' => [['variant_ulid' => $comboVariant->ulid, 'quantity' => 20, 'configuration' => $selection]],
            ])->assertUnprocessable();
            $this->postJson(route('storefront.pizza.preview'), [
                'promotion_variant' => $comboVariant->ulid, 'pizzas' => $selection['pizzas'], 'quantity' => 1,
                'cart' => [['variant_ulid' => $comboVariant->ulid, 'quantity' => 1, 'configuration' => $selection]],
            ])->assertOk()->assertJsonPath('unit_price', '109.00');
            $configuration = app(\App\Services\OnlinePizzaConfiguration::class)->calculate($company, $comboVariant, $selection);
            try {
                app(\App\Services\OnlineToppingAvailability::class)->assertOrderStock($company, $branch, [
                    ['variant' => $comboVariant, 'quantity' => 100, 'configuration' => $configuration],
                ]);
                $this->fail('The full order must not exceed available stock.');
            } catch (\DomainException $exception) {
                $this->assertStringContainsString('stock', $exception->getMessage());
            }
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
        if ($scenario === 'promo_accept_one') {
            // 32 promotions and two other pizzas need 98 units, but 3 of 100 are reserved.
            try {
                app(\App\Services\OnlineToppingAvailability::class)->assertOrderStock($company, $branch, [
                    ['variant' => $comboVariant, 'quantity' => 32, 'configuration' => $configuration],
                    ['variant' => $variants[0], 'quantity' => 2, 'configuration' => null],
                ]);
                $this->fail('Requirements from all lines must be combined.');
            } catch (\DomainException $exception) {
                $this->assertStringContainsString('stock', $exception->getMessage());
            }
            // 33 orders need 99 units; the already-issued order reserves 3 of the 100.
            try {
                app(\App\Services\OnlineToppingAvailability::class)->assertOrderStock($company, $branch, [
                    ['variant' => $comboVariant, 'quantity' => 33, 'configuration' => $configuration],
                ]);
                $this->fail('Existing reservations must reduce available stock.');
            } catch (\DomainException $exception) {
                $this->assertStringContainsString('stock', $exception->getMessage());
            }
        }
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
        if ($scenario === 'promo_accept_legacy') {
            $tocino->update(['is_pizza_extra' => false]);
            $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('amount', '109.00');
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
