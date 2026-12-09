<?php

namespace Tests\Feature;

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\DynamicQrAction;
use App\Actions\RegisterPaymentAction;
use App\Enums\InventoryMovementType;
use App\Enums\ProductType;
use App\Enums\PaymentMethod;
use App\Models\BankQrSetting;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Company;
use App\Models\DynamicQrIntent;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\SimulatedOnlineBank;
use Tests\TestCase;

class OnlineCheckoutGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
    }

    public function test_verified_payment_releases_only_its_commercial_slot_and_preserves_history(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba requiere SQLite en memoria.');
        }
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $variant = ProductVariant::factory()->for($product)->create(['price' => '12.00', 'requires_preparation' => false]);
        $cashier = User::factory()->create();
        Membership::factory()->for($company)->for($cashier)->owner()->create();
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja ficticia', 'is_active' => true]);
        CashSession::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id,
            'active_cash_register_id' => $register->id, 'opened_by' => $cashier->id, 'opening_amount' => '0.00', 'status' => 'open', 'opened_at' => now()]);
        $unit = Unit::factory()->for($company)->create();
        $item = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'product_variant_id' => $variant->id, 'name' => 'Stock', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $item, InventoryMovementType::AdjustmentIn, '10.000', '1.000000', $cashier, reason: 'Prueba');
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => true,
            'storefront.online_dynamic_qr_enabled' => true, 'baneco.enabled' => true, 'baneco.observations_enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'simulated']);
        app()->instance(\App\Services\DeliveryRouteService::class, new class extends \App\Services\DeliveryRouteService {
            public function distanceMetres(string $originLat, string $originLon, string $lat, string $lon): float { return 2500; }
        });
        $quote = app(\App\Services\DeliveryQuoteService::class)->create($branch, 0.01, 0);
        BankQrSetting::query()->create(['company_id' => $company->id, 'active_scope' => $company->id.':company',
            'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake']]);
        $bank = new SimulatedOnlineBank;
        $bank->install();
        $input = ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Cliente', 'customer_phone' => '70000000',
            'fulfillment' => 'delivery', 'address' => 'Calle', 'reference' => 'Puerta', 'latitude' => 0.01, 'longitude' => 0,
            'location_confirmed' => true, 'quote_token' => $quote['token'], 'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]]];
        $first = $input['idempotency_key'];
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()
            ->assertJsonPath('found', true)->assertJsonPath('idempotency_key', $first)->assertJsonPath('bank_review', false);
        $this->postJson(route('storefront.preparation.order'), ['idempotency_key' => $first])->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $first])->assertOk()->assertJsonPath('status', 'pending');
        $guardId = DB::table('online_order_requests')->where('idempotency_key', $first)->value('checkout_guard_id');
        $this->withSession(['online_checkout_guard.'.$company->id.'.'.$branch->id => $guardId]);
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()
            ->assertJsonPath('idempotency_key', $first)->assertJsonPath('bank_review', true);
        $second = (string) Str::uuid();
        $input['idempotency_key'] = $second;
        $this->postJson(route('storefront.preparation.store'), $input)->assertUnprocessable();
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $first])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame('payment_preparation', DB::table('online_order_requests')->where('idempotency_key', $first)->value('status'));
        $bank->paidQr = true;
        $bank->paymentAmount = '36.00';
        app(DynamicQrAction::class)->check(DynamicQrIntent::query()->sole());
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $first])->assertOk()->assertJsonPath('status', 'paid');
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()
            ->assertJsonPath('idempotency_key', $first)->assertJsonPath('bank_review', true);
        // A paid label alone is insufficient if the recorded payment is inconsistent.
        DB::table('payments')->update(['amount' => '1.00']);
        $this->postJson(route('storefront.preparation.store'), $input)->assertUnprocessable();
        $this->assertNotNull(DynamicQrIntent::query()->sole()->active_checkout_guard_id);
        DB::table('payments')->update(['amount' => '36.00']);
        $expiry = DynamicQrIntent::query()->sole()->getRawOriginal('expires_at');
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $this->assertSame($expiry, DynamicQrIntent::query()->sole()->getRawOriginal('expires_at'));
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $this->assertNull(DynamicQrIntent::query()->sole()->active_checkout_guard_id);
        $this->postJson(route('storefront.preparation.order'), ['idempotency_key' => $second])->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $second])->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $first])->assertOk()->assertJsonPath('status', 'paid');
        $bank->paidBankId = 'bank-fake-2';
        $bank->transactionId = 'simulated-transaction-2';
        app(DynamicQrAction::class)->check(DynamicQrIntent::query()->orderByDesc('id')->firstOrFail());
        app(DynamicQrAction::class)->check(DynamicQrIntent::query()->orderByDesc('id')->firstOrFail());
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $second])->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame(2, $bank->generations);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('dynamic_qr_intents', 2);
        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(2, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertLessThanOrEqual(2, DB::table('print_attempts')->count());
    }

    public function test_paid_delivery_qr_is_held_across_versions(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba requiere SQLite en memoria.');
        }
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $variant = ProductVariant::factory()->for($product)->create(['price' => '12.00', 'requires_preparation' => false]);
        $cashier = User::factory()->create();
        Membership::factory()->for($company)->for($cashier)->owner()->create();
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja ficticia', 'is_active' => true]);
        CashSession::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id,
            'active_cash_register_id' => $register->id, 'opened_by' => $cashier->id, 'opening_amount' => '0.00', 'status' => 'open', 'opened_at' => now()]);
        $unit = Unit::factory()->for($company)->create();
        $item = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'product_variant_id' => $variant->id, 'name' => 'Stock', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $item, InventoryMovementType::AdjustmentIn, '10.000', '1.000000', $cashier, reason: 'Prueba');
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => true,
            'storefront.online_dynamic_qr_enabled' => true, 'baneco.enabled' => true, 'baneco.observations_enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'simulated']);
        app()->instance(\App\Services\DeliveryRouteService::class, new class extends \App\Services\DeliveryRouteService {
            public function distanceMetres(string $originLat, string $originLon, string $lat, string $lon): float { return 2500; }
        });
        $quote = app(\App\Services\DeliveryQuoteService::class)->create($branch, 0.01, 0);
        BankQrSetting::query()->create(['company_id' => $company->id, 'active_scope' => $company->id.':company',
            'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake']]);
        $bank = new SimulatedOnlineBank;
        $bank->install();
        $input = ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Cliente', 'customer_phone' => '70000000',
            'fulfillment' => 'delivery', 'address' => 'Calle', 'reference' => 'Puerta', 'latitude' => 0.01, 'longitude' => 0,
            'location_confirmed' => true, 'quote_token' => $quote['token'], 'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]]];
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $oldKey = $input['idempotency_key'];
        $this->postJson(route('storefront.preparation.order'), ['idempotency_key' => $oldKey])->assertOk();
        try {
            app(DynamicQrAction::class)->generate(\App\Models\Order::query()->sole(), CashSession::query()->sole(), $cashier, 'cashier-attempt');
            $this->fail('El cobro POS no debe eludir el contexto del checkout online.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('checkout', $exception->getMessage());
        }
        $input['idempotency_key'] = (string) Str::uuid();
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $this->postJson(route('storefront.preparation.order'), ['idempotency_key' => $input['idempotency_key']])->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $oldKey])->assertUnprocessable();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $input['idempotency_key']])->assertOk()->assertJsonPath('amount', '36.00')->assertJsonPath('status', 'pending');
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $input['idempotency_key']])->assertOk();
        $this->assertSame(1, $bank->generations);
        $generation = Http::recorded(fn ($request) => str_contains($request->url(), '/generateQR'))->sole()[0];
        $this->assertStringContainsString('"amount":36.00', $generation->body());
        $this->assertEquals('36.00', DB::table('orders')->orderByDesc('id')->value('total'));
        $this->assertDatabaseCount('order_delivery_charges', 2);
        $this->assertDatabaseCount('inventory_reservations', 2);
        try {
            app(RegisterPaymentAction::class)->execute(\App\Models\Order::query()->orderBy('id')->firstOrFail(), CashSession::query()->sole(),
                PaymentMethod::Cash, '1.00', $cashier, 'other-order-cash', '1.00');
            $this->fail('El POS anterior no debe cobrar mientras existe otro QR del checkout.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('checkout', $exception->getMessage());
        }
        $issuedKey = $input['idempotency_key'];
        $input['idempotency_key'] = (string) Str::uuid();
        $input['reference'] = 'Otro punto';
        $this->postJson(route('storefront.preparation.store'), $input)->assertUnprocessable();
        $this->assertSame('payment_preparation', DB::table('online_order_requests')->where('idempotency_key', $issuedKey)->value('status'));
        // Simulate a separately invalidated snapshot for the reconciliation regression below.
        DB::table('online_order_requests')->where('idempotency_key', $issuedKey)->update(['status' => 'preparation_invalidated']);
        $this->assertDatabaseCount('dynamic_qr_intents', 1);
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('payments', 0);
        $bank->paidQr = true;
        $bank->paymentAmount = '36.00';
        app(DynamicQrAction::class)->check(DynamicQrIntent::query()->sole());
        $intent = DynamicQrIntent::query()->sole();
        $this->assertSame('reconciliation_required', $intent->status->value);
        $this->assertSame('simulated-transaction', $intent->reconciliation_data['transactionId']);
        $this->assertDatabaseCount('payments', 0);
        Cache::flush();
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $issuedKey])->assertNotFound();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $issuedKey])->assertNotFound();
        $this->postJson(route('storefront.preparation.cancel'), ['idempotency_key' => $issuedKey])->assertNotFound();
        $input['idempotency_key'] = (string) Str::uuid();
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $bank->onGenerate = fn () => DB::table('online_order_requests')->where('idempotency_key', $input['idempotency_key'])
            ->update(['status' => 'preparation_invalidated']);
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $input['idempotency_key']])
            ->assertOk()->assertJsonPath('status', 'review')->assertJsonPath('qr_image', null);
        $this->assertSame(2, $bank->generations);
        $intents = DynamicQrIntent::query()->orderBy('id')->get();
        try {
            DB::table('dynamic_qr_intents')->where('id', $intents[1]->id)
                ->update(['active_checkout_guard_id' => $intents[0]->active_checkout_guard_id]);
            $this->fail('La base debe rechazar dos intenciones activas del mismo checkout.');
        } catch (QueryException) {
            $this->assertNotEquals($intents[0]->active_checkout_guard_id, $intents[1]->active_checkout_guard_id);
        }
        DB::table('online_order_requests')->where('idempotency_key', $issuedKey)->update(['checkout_guard_id' => null]);
        $this->withCookie(config('session.cookie'), Str::random(40));
        $input['idempotency_key'] = (string) Str::uuid();
        $this->postJson(route('storefront.preparation.store'), $input)->assertUnprocessable();
        $this->assertDatabaseCount('dynamic_qr_intents', 2);
    }
}
