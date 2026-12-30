<?php

namespace Tests\Feature;

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\DispatchOrderToKitchenWithPrintingAction;
use App\Actions\OpenCashSessionAction;
use App\Actions\RegisterPaymentAction;
use App\Enums\InventoryMovementType;
use App\Enums\PaymentMethod;
use App\Enums\PrinterPurpose;
use App\Enums\ProductType;
use App\Enums\RecipeComponentType;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\OnlineOrderRequest;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\Unit;
use App\Models\User;
use App\Services\ThermalPrintingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OnlineCommercialJourneyTest extends TestCase
{
    public function test_product_allowlist_excludes_promotions_from_catalog_and_checkout(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba exige SQLite en memoria.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $allowed = Product::factory()->for($category)->create(['is_active' => true, 'type' => ProductType::Beverage]);
        $combo = Product::factory()->for($category)->create(['name' => 'Promocion no habilitada', 'is_active' => true, 'type' => ProductType::Combo]);
        $variant = ProductVariant::factory()->for($combo)->create(['is_active' => true]);
        Promotion::factory()->create(['company_id' => $company->id, 'product_variant_id' => $variant->id]);
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.demo_mode' => false,
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => [$allowed->ulid]]]);
        $this->withoutVite()->get(route('storefront.promotions'))->assertOk()->assertDontSee('Promocion no habilitada');
        $this->postJson(route('storefront.checkout.store'), ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Cliente ficticio',
            'customer_phone' => '70000000', 'fulfillment' => 'pickup', 'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 1]]])->assertUnprocessable();
        $this->assertDatabaseCount('online_order_requests', 0);
    }

    public static function journeys(): array
    {
        return [['pickup', '54.00'], ['near', '64.00'], ['paid', '68.00']];
    }

    #[DataProvider('journeys')]
    public function test_request_to_cash_and_kitchen_with_fictitious_data(string $mode, string $total): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba exige SQLite en memoria.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $variant = ProductVariant::factory()->for($product)->create(['price' => '12.00', 'is_active' => true, 'requires_preparation' => false]);
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $unit = Unit::factory()->for($company)->create();
        $stock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'product_variant_id' => $variant->id, 'name' => 'Bebida ficticia', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $stock, InventoryMovementType::AdjustmentIn,
            '10.000', '1.000000', $owner, reason: 'Prueba ficticia');
        $pizza = Product::factory()->for($category)->create(['name' => 'Pizza ficticia', 'type' => ProductType::Pizza, 'is_active' => true]);
        $pizzaVariant = ProductVariant::factory()->for($pizza)->create(['name' => 'Personal', 'size_key' => 'personal', 'price' => '30.00', 'is_active' => true, 'requires_preparation' => true]);
        $ingredient = Ingredient::factory()->for($unit)->create(['company_id' => $company->id]);
        $ingredientStock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'ingredient_id' => $ingredient->id, 'name' => 'Ingrediente ficticio', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $ingredientStock, InventoryMovementType::AdjustmentIn,
            '10.000', '1.000000', $owner, reason: 'Prueba ficticia');
        $recipe = Recipe::factory()->for($pizzaVariant, 'productVariant')->create(['company_id' => $company->id]);
        RecipeItem::factory()->for($recipe)->for($ingredient)->create(['company_id' => $company->id, 'component_type' => RecipeComponentType::Base, 'quantity' => '1.000']);
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => false,
            'storefront.online_dynamic_qr_enabled' => false, 'storefront.online_pos_conversion_enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'ficticia']);
        $routeMetres = $mode === 'near' ? 650 : 2500;
        Http::fake(['*' => Http::response(['features' => [['properties' => ['distance' => $routeMetres]]]], 200)]);
        $payload = ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Cliente ficticio', 'customer_phone' => '70000000',
            'fulfillment' => $mode === 'pickup' ? 'pickup' : 'delivery', 'items' => [
                ['variant_ulid' => $variant->ulid, 'quantity' => 2], ['variant_ulid' => $pizzaVariant->ulid, 'quantity' => 1],
            ]];
        if ($mode !== 'pickup') {
            $latitude = $mode === 'near' ? 0.0 : 0.01;
            $quote = $this->postJson(route('storefront.delivery.coverage'), ['latitude' => $latitude, 'longitude' => 0])->assertOk()->json();
            $payload += ['address' => 'Calle ficticia', 'reference' => 'Puerta', 'latitude' => $latitude, 'longitude' => 0,
                'location_confirmed' => true, 'quote_token' => $quote['token']];
        }
        foreach (['toppings' => ['extra-ficticio'], 'sections' => [['variant' => 'otra-pizza']]] as $field => $value) {
            $unsupported = $payload;
            $unsupported['items'][1][$field] = $value;
            $this->postJson(route('storefront.checkout.store'), $unsupported)->assertUnprocessable();
        }
        $this->assertDatabaseCount('online_order_requests', 0);
        $this->postJson(route('storefront.checkout.store'), $payload)->assertOk()->assertJsonPath('total', $total);
        $this->postJson(route('storefront.checkout.store'), $payload)->assertOk()->assertJsonPath('total', $total);
        $this->assertDatabaseCount('online_order_requests', 1);
        $this->assertDatabaseCount('payments', 0);
        $request = OnlineOrderRequest::query()->sole();
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $this->post(route('online-orders.transition', $request->id), ['status' => 'confirmed'])->assertRedirect();
        $this->post(route('online-orders.transition', $request->id), ['status' => 'confirmed'])->assertRedirect();
        $order = $request->fresh()->posOrder;
        $this->assertNotNull($order);
        $this->assertSame($total, $order->total);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $order->id, 'inventory_item_id' => $stock->id, 'status' => 'reserved']);
        $dispatch = app(DispatchOrderToKitchenWithPrintingAction::class)->execute($order, $owner)->dispatch;
        $this->assertNotNull($dispatch);
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja ficticia', 'is_active' => true]);
        $session = app(OpenCashSessionAction::class)->execute($register, '0.00', $owner);
        app(RegisterPaymentAction::class)->execute($order->fresh(), $session, PaymentMethod::Cash, $total, $owner, 'cash-journey', $total, dispatch: $dispatch);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'method' => 'cash', 'status' => 'completed', 'amount' => $total]);
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $order->id, 'inventory_item_id' => $stock->id, 'status' => 'consumed']);
        $this->assertSame(2, DB::table('inventory_movements')->where('type', 'order_consumption')->count());
        $this->assertSame(1, DB::table('kitchen_dispatches')->where('order_id', $order->id)->count());
        $this->withoutVite()->get(route('kitchen.index'))->assertOk()->assertSee('Pizza ficticia');
        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'purpose' => $purpose,
                'windows_printer_name' => 'Impresora ficticia', 'is_active' => true, 'auto_print' => false, 'copies' => 1, 'paper_width_mm' => 80]);
        }
        $printer = app(ThermalPrintingService::class);
        $command = $printer->kitchen($dispatch->fresh(), $owner, false);
        $ticket = $printer->ticket($order->fresh(), $owner, false);
        $this->assertNotEmpty($command->document_payload);
        $this->assertNotEmpty($ticket->document_payload);
        $this->assertDatabaseCount('print_attempts', 2);
    }
}
