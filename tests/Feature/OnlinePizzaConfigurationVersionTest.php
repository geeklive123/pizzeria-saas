<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Company;
use App\Models\OnlineOrderRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\OnlineCommercialVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OnlinePizzaConfigurationVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_commercial_version_detects_configuration_changes(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create();
        $variant = ProductVariant::factory()->for($product)->create();
        $request = OnlineOrderRequest::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
            'customer_name' => 'Cliente ficticio', 'customer_phone' => '70000000', 'fulfillment' => 'pickup',
            'status' => 'pending_confirmation', 'subtotal' => '40.00', 'total' => '40.00']);
        $item = $request->items()->create(['company_id' => $company->id, 'branch_id' => $branch->id,
            'product_variant_id' => $variant->id, 'product_name' => 'Pizza', 'variant_name' => 'Mediana',
            'quantity' => 1, 'was_promotion' => false, 'unit_price' => '40.00', 'subtotal' => '40.00',
            'configuration' => ['sections' => [['variant' => 'sabor-a']], 'toppings' => ['extra-a']]]);
        $versions = app(OnlineCommercialVersion::class);
        $versions->capture($request);
        $versions->assertUnchanged($request);
        $item->update(['configuration' => ['sections' => [['variant' => 'sabor-b']], 'toppings' => ['extra-a']]]);
        $this->expectException(ValidationException::class);
        $versions->assertUnchanged($request);
    }
}
