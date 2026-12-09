<?php

namespace Tests\Feature;

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\DynamicQrAction;
use App\Enums\InventoryMovementType;
use App\Enums\PrinterPurpose;
use App\Enums\ProductType;
use App\Models\BankQrSetting;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Company;
use App\Models\DynamicQrIntent;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SimulatedOnlineBank;
use Tests\TestCase;

class OnlineCommercialQrJourneyTest extends TestCase
{
    public static function deliveries(): array
    {
        return [['free', '24.00'], ['paid', '36.00']];
    }

    #[DataProvider('deliveries')]
    public function test_simulated_bank_payment_completes_delivery_once(string $coverage, string $total): void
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
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja ficticia', 'is_active' => true]);
        CashSession::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id,
            'active_cash_register_id' => $register->id, 'opened_by' => $owner->id, 'opening_amount' => '0.00', 'status' => 'open', 'opened_at' => now()]);
        $unit = Unit::factory()->for($company)->create();
        $stock = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'product_variant_id' => $variant->id, 'name' => 'Bebida ficticia', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $stock, InventoryMovementType::AdjustmentIn,
            '10.000', '1.000000', $owner, reason: 'Prueba ficticia');
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => true,
            'storefront.online_dynamic_qr_enabled' => true, 'baneco.enabled' => true, 'baneco.observations_enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'ficticia']);
        Http::fake(['https://api.geoapify.com/*' => Http::response(['features' => [['properties' => ['distance' => 2500]]]], 200)]);
        $latitude = $coverage === 'free' ? 0.0 : 0.01;
        $quote = $this->postJson(route('storefront.delivery.coverage'), ['latitude' => $latitude, 'longitude' => 0])->assertOk()->json();
        BankQrSetting::query()->create(['company_id' => $company->id, 'active_scope' => $company->id.':company',
            'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake']]);
        $bank = new SimulatedOnlineBank;
        $bank->paymentAmount = $total;
        $bank->install();
        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'purpose' => $purpose,
                'windows_printer_name' => 'Impresora ficticia', 'is_active' => true, 'auto_print' => true, 'copies' => 1, 'paper_width_mm' => 80]);
        }
        $key = (string) Str::uuid();
        $payload = ['idempotency_key' => $key, 'customer_name' => 'Cliente ficticio', 'customer_phone' => '70000000',
            'fulfillment' => 'delivery', 'address' => 'Calle ficticia', 'reference' => 'Puerta', 'latitude' => $latitude,
            'longitude' => 0, 'location_confirmed' => true, 'quote_token' => $quote['token'],
            'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]]];
        $this->postJson(route('storefront.preparation.store'), $payload)->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('amount', $total);
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(1, $bank->generations);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 0);
        $bank->paidQr = true;
        $intent = DynamicQrIntent::query()->sole();
        app(DynamicQrAction::class)->check($intent);
        $this->assertSame('paid', $intent->refresh()->status->value);
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertExactJson([
            'status' => 'paid', 'code' => 'WEB-000001', 'order_number' => '#000001', 'amount' => $total, 'fulfillment' => 'delivery',
            'items' => [['product_name' => $product->name, 'variant_name' => $variant->name, 'quantity' => 2, 'subtotal' => '24.00']],
        ]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['method' => 'qr', 'amount' => $total, 'status' => 'completed']);
        $this->assertDatabaseCount('kitchen_dispatches', 1);
        $this->assertSame(1, DB::table('inventory_movements')->where('type', 'order_consumption')->count());
        $this->assertDatabaseHas('print_attempts', ['purpose' => 'customer_ticket']);
        $this->assertDatabaseHas('print_attempts', ['purpose' => 'kitchen']);
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
        app(DynamicQrAction::class)->check($intent->fresh());
        $this->assertSame(1, $bank->generations);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('kitchen_dispatches', 1);
    }
}
