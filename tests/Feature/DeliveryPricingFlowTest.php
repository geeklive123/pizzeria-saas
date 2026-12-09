<?php

namespace Tests\Feature;

use App\Enums\ProductType;
use App\Enums\InventoryMovementType;
use App\Actions\ApplyInventoryMovementAction;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Company;
use App\Models\Membership;
use App\Models\OnlineOrderRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\InventoryItem;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeliveryPricingFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_quote_is_persisted_and_converted_once_without_payment(): void
    {
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $variant = ProductVariant::factory()->for($product)->create(['price' => '12.00', 'is_active' => true, 'requires_preparation' => false]);
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $unit = Unit::factory()->for($company)->create();
        $stockItem = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'product_variant_id' => $variant->id, 'name' => 'Bebida de prueba', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $stockItem, InventoryMovementType::AdjustmentIn,
            '10.000', '1.000000', $owner, reason: 'Stock de prueba');
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => false,
            'storefront.online_pos_conversion_enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'test-key']);
        Http::fake(['*' => Http::response(['features' => [['properties' => ['distance' => 2500]]]], 200)]);
        $quote = $this->postJson(route('storefront.delivery.coverage'), ['latitude' => 0.01, 'longitude' => 0])->assertOk()->assertJsonPath('amount', '12.00')->json();
        $payload = ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Cliente', 'customer_phone' => '70000000',
            'fulfillment' => 'delivery', 'address' => 'Calle', 'reference' => 'Puerta', 'latitude' => 0.01, 'longitude' => 0,
            'location_confirmed' => true, 'quote_token' => $quote['token'], 'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]]];
        $this->postJson(route('storefront.checkout.store'), array_diff_key($payload, ['quote_token' => true]))->assertUnprocessable();
        $this->postJson(route('storefront.checkout.store'), array_replace($payload, ['latitude' => 0.02]))->assertUnprocessable();
        $this->assertDatabaseCount('online_order_requests', 0);
        config(['storefront.delivery_payment_preparation_enabled' => true]);
        $this->postJson(route('storefront.preparation.store'), $payload)->assertUnprocessable();
        config(['storefront.delivery_payment_preparation_enabled' => false]);
        $this->postJson(route('storefront.checkout.store'), $payload + ['delivery_amount' => '0.01'])->assertOk()->assertJsonPath('total', '36.00');
        $this->postJson(route('storefront.checkout.store'), $payload)->assertOk();
        unset($this->defaultCookies[config('session.cookie')]);
        $request = OnlineOrderRequest::query()->sole();
        $this->assertSame('12.00', $request->delivery_amount);
        $this->assertEquals(2500, $request->delivery_route_distance_m);
        $this->assertSame('24.00', $request->subtotal);
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $this->get(route('online-orders.show', $request->id))->assertOk()->assertSee('12.00')->assertSee('Confirmar pedido');
        $this->post(route('online-orders.transition', $request->id), ['status' => 'confirmed'])->assertRedirect();
        $request->refresh();
        $this->assertNotNull($request->pos_order_id);
        $this->assertSame('36.00', $request->posOrder->total);
        $this->assertDatabaseCount('order_delivery_charges', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseHas('inventory_reservations', ['order_id' => $request->pos_order_id, 'inventory_item_id' => $stockItem->id, 'quantity' => 2, 'status' => 'reserved']);
        $this->assertDatabaseHas('order_delivery_charges', ['order_id' => $request->pos_order_id, 'amount' => 12, 'enabled' => true]);
        $this->post(route('online-orders.transition', $request->id), ['status' => 'confirmed'])->assertRedirect();
        $this->assertDatabaseCount('order_delivery_charges', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseCount('payments', 0);
        $pickup = array_replace($payload, ['idempotency_key' => (string) Str::uuid(), 'fulfillment' => 'pickup']);
        $this->postJson(route('storefront.checkout.store'), $pickup)->assertOk()->assertJsonPath('total', '24.00')->assertJsonPath('delivery_amount', '0.00');
        $this->travel(11)->minutes();
        $this->postJson(route('storefront.checkout.store'), array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
    }
}
