<?php

namespace Tests\Feature;

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\CancelOrderAction;
use App\Actions\DynamicQrAction;
use App\Enums\InventoryMovementType;
use App\Enums\PrinterPurpose;
use App\Enums\ProductType;
use App\Http\Controllers\Storefront\PaymentPreparationController;
use App\Models\BankQrSetting;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Company;
use App\Models\DynamicQrIntent;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\Order;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use App\Services\CashSessionSummaryService;
use App\Services\OnlineOrderActionContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SimulatedOnlineBank;
use Tests\TestCase;

class RecoverableCheckoutFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
    }

    public static function paymentRecoveryModes(): array
    {
        return [['revoked'], ['lost_session']];
    }

    #[DataProvider('paymentRecoveryModes')]
    public function test_recovery_preserves_online_order_and_simulated_qr(string $mode): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba requiere SQLite en memoria.');
        }
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        config(['baneco.observations_enabled' => true]);
        config(['baneco.experimental_transaction_identity_guard' => false]);
        $this->withoutVite();
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $variant = ProductVariant::factory()->for($product)->create(['price' => '12.00', 'requires_preparation' => false]);
        $cashier = User::factory()->create();
        Membership::factory()->for($company)->for($cashier)->owner()->create();
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Prueba', 'is_active' => true]);
        $cash = CashSession::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id,
            'active_cash_register_id' => $register->id, 'opened_by' => $cashier->id, 'opening_amount' => '0.00', 'status' => 'open', 'opened_at' => now()]);
        $unit = Unit::factory()->for($company)->create();
        $inventory = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'product_variant_id' => $variant->id, 'name' => 'Stock de prueba', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $inventory, InventoryMovementType::AdjustmentIn,
            '2.000', '1.000000', $cashier, reason: 'Prueba HTTP');
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => true,
            'storefront.online_dynamic_qr_enabled' => true, 'baneco.enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => -17.3769946, 'longitude' => -66.1771762, 'free_radius_m' => 800]]]);
        BankQrSetting::query()->create(['company_id' => $company->id, 'active_scope' => $company->id.':company',
            'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake']]);
        $bank = new SimulatedOnlineBank;
        $bank->paymentAmount = '34.00';
        $bank->install();
        app()->instance(\App\Services\DeliveryRouteService::class, new class extends \App\Services\DeliveryRouteService
        {
            public function distanceMetres(string $originLat, string $originLon, string $lat, string $lon): float
            {
                return 650.0;
            }
        });
        $key = (string) Str::uuid();
        $input = ['idempotency_key' => $key, 'customer_name' => 'Cliente', 'customer_phone' => '70000000', 'fulfillment' => 'delivery',
            'address' => 'Calle', 'reference' => 'Portón', 'latitude' => -17.3769946, 'longitude' => -66.1771762, 'location_confirmed' => true,
            'quote_token' => app(\App\Services\DeliveryQuoteService::class)->create($branch, -17.3769946, -66.1771762)['token'],
            'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]]];
        $prepared = $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending')
            ->assertJsonPath('amount', '34.00')->assertJsonPath('qr_image', 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending');
        $operation = DB::table('online_qr_operations')->sole();
        $intent = DB::table('dynamic_qr_intents')->sole();
        $this->assertEquals($intent->id, $operation->dynamic_qr_intent_id);
        $this->assertEquals($cash->id, $intent->cash_session_id);
        $this->assertEquals($operation->pos_order_id, $intent->order_id);
        $this->assertSame('bank-fake-1', $intent->bank_qr_id);
        $generation = Http::recorded(fn ($request) => str_contains($request->url(), '/generateQR'))->sole()[0];
        $this->assertSame(true, $generation['singleUse']);
        $this->assertSame(false, $generation['modifyAmount']);
        $this->assertSame($intent->commercial_reference, $generation['transactionId']);
        $this->assertNotSame($bank->transactionId, $generation['transactionId']);
        $this->assertStringContainsString('"amount":34.00', $generation->body());
        $this->assertSame(1, $bank->generations);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('print_attempts', 0);
        $credential = $prepared->getCookie('online_checkout_capability')->getValue();
        $messages = [];
        app('events')->listen(MessageLogged::class, function ($event) use (&$messages): void {
            $messages[] = [$event->message, $event->context];
        });
        $requestId = DB::table('online_order_requests')->where('idempotency_key', $key)->value('id');
        $guardId = DB::table('online_order_requests')->where('id', $requestId)->value('checkout_guard_id');
        $movementCount = DB::table('inventory_movements')->count();
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->postJson(route('storefront.checkout.identity.recover'))->assertNotFound();
        if ($mode === 'lost_session') {
            $bank->paidQr = true;
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $this->assertDatabaseCount('orders', 1);
            $this->assertDatabaseCount('inventory_reservations', 1);
            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseCount('kitchen_dispatches', 1);
            $this->assertSame(1, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
            $this->assertSame('paid', DynamicQrIntent::query()->findOrFail($intent->id)->status->value);
            return;
        }
        $this->withCookie('online_checkout_capability', $credential);
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()->assertJsonPath('found', true)
            ->assertJsonPath('idempotency_key', $key)->assertJsonPath('bank_review', true);
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertExactJson(['status' => 'pending']);
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame($requestId, DB::table('online_order_requests')->where('idempotency_key', $key)->value('id'));
        $this->assertSame($guardId, DB::table('online_order_requests')->where('id', $requestId)->value('checkout_guard_id'));
        $this->assertSame($operation->pos_order_id, DB::table('online_qr_operations')->where('id', $operation->id)->value('pos_order_id'));
        $this->assertSame($intent->id, DB::table('online_qr_operations')->where('id', $operation->id)->value('dynamic_qr_intent_id'));
        $this->assertSame('bank-fake-1', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('bank_qr_id'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('dynamic_qr_intents', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('kitchen_dispatches', 0);
        $this->assertDatabaseCount('print_attempts', 0);
        $this->assertSame($movementCount, DB::table('inventory_movements')->count());
        $this->assertSame(1, $bank->generations);
        $this->assertStringNotContainsString($credential, json_encode($messages));
        DB::table('online_order_requests')->where('id', $requestId)->update(['checkout_guard_id' => null]);
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertNotFound();
        $this->postJson(route('storefront.preparation.resolve'), ['idempotency_key' => $key])->assertNotFound();
        $this->postJson(route('storefront.preparation.cancel'), ['idempotency_key' => $key])->assertNotFound();
        DB::table('online_order_requests')->where('id', $requestId)->update(['checkout_guard_id' => $guardId]);
        Cache::flush();
        config(['storefront.delivery_payment_preparation_enabled' => false, 'storefront.online_dynamic_qr_enabled' => false]);
        $this->get(route('storefront.checkout'))->assertOk()->assertSee('data-identity-recovery-available="true"', false);
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()->assertJsonPath('bank_review', true);
        $this->postJson(route('storefront.checkout.identity.revoke'))->assertOk()->assertJsonPath('revoked', true);
        $this->postJson(route('storefront.checkout.identity.recover'))->assertNotFound();
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('dynamic_qr_intents', 1);
        $this->assertDatabaseCount('payments', 0);
        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id,
                'purpose' => $purpose, 'windows_printer_name' => 'Impresora simulada', 'is_active' => true,
                'auto_print' => true, 'copies' => 1, 'paper_width_mm' => 80]);
        }
        $bank->paidQr = true;
        app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('kitchen_dispatches', 1);
        $this->assertSame('paid', DynamicQrIntent::query()->findOrFail($intent->id)->status->value);
        $prints = DB::table('print_attempts')->selectRaw('purpose, COUNT(*) as count')->groupBy('purpose')->pluck('count', 'purpose')->all();
        $this->assertSame(1, (int) ($prints['customer_ticket'] ?? 0));
        $this->assertLessThanOrEqual(1, (int) ($prints['kitchen'] ?? 0));
        foreach ([1, 2] as $retry) {
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
        }
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('kitchen_dispatches', 1);
        $this->assertSame(1, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertSame($prints, DB::table('print_attempts')->selectRaw('purpose, COUNT(*) as count')->groupBy('purpose')->pluck('count', 'purpose')->all());
    }
    public function test_recovery_preserves_prepared_request_without_creating_effects(): void
    {
        DB::purge('sqlite');
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba requiere SQLite en memoria.');
        }
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        config(['baneco.observations_enabled' => true]);
        config(['baneco.experimental_transaction_identity_guard' => false]);
        $this->withoutVite();
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $variant = ProductVariant::factory()->for($product)->create(['price' => '12.00', 'requires_preparation' => false]);
        $cashier = User::factory()->create();
        Membership::factory()->for($company)->for($cashier)->owner()->create();
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Prueba', 'is_active' => true]);
        $cash = CashSession::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id,
            'active_cash_register_id' => $register->id, 'opened_by' => $cashier->id, 'opening_amount' => '0.00', 'status' => 'open', 'opened_at' => now()]);
        $unit = Unit::factory()->for($company)->create();
        $inventory = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id,
            'product_variant_id' => $variant->id, 'name' => 'Stock de prueba', 'is_active' => true]);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $inventory, InventoryMovementType::AdjustmentIn,
            '2.000', '1.000000', $cashier, reason: 'Prueba HTTP');
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => true,
            'storefront.online_dynamic_qr_enabled' => true, 'baneco.enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => -17.3769946, 'longitude' => -66.1771762, 'free_radius_m' => 800]]]);
        BankQrSetting::query()->create(['company_id' => $company->id, 'active_scope' => $company->id.':company',
            'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake']]);
        $bank = new SimulatedOnlineBank;
        $bank->paymentAmount = '34.00';
        $bank->install();
        app()->instance(\App\Services\DeliveryRouteService::class, new class extends \App\Services\DeliveryRouteService
        {
            public function distanceMetres(string $originLat, string $originLon, string $lat, string $lon): float
            {
                return 650.0;
            }
        });
        $key = (string) Str::uuid();
        $input = ['idempotency_key' => $key, 'customer_name' => 'Cliente', 'customer_phone' => '70000000', 'fulfillment' => 'delivery',
            'address' => 'Calle', 'reference' => 'Portón', 'latitude' => -17.3769946, 'longitude' => -66.1771762, 'location_confirmed' => true,
            'quote_token' => app(\App\Services\DeliveryQuoteService::class)->create($branch, -17.3769946, -66.1771762)['token'],
            'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]]];
        $prepared = $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $credential = $prepared->getCookie('online_checkout_capability')->getValue();
        $requestId = DB::table('online_order_requests')->where('idempotency_key', $key)->value('id');
        $guardId = DB::table('online_order_requests')->where('id', $requestId)->value('checkout_guard_id');
        $movementCount = DB::table('inventory_movements')->count();
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->withCookie('online_checkout_capability', $credential);
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()->assertJsonPath('found', true)
            ->assertJsonPath('idempotency_key', $key)->assertJsonPath('bank_review', false);
        $this->postJson(route('storefront.preparation.resolve'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('ready', true);
        $this->postJson(route('storefront.preparation.resolve'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('ready', true);
        $this->assertSame($requestId, DB::table('online_order_requests')->where('idempotency_key', $key)->value('id'));
        $this->assertSame($guardId, DB::table('online_order_requests')->where('id', $requestId)->value('checkout_guard_id'));
        $this->assertDatabaseCount('online_order_requests', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('dynamic_qr_intents', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('kitchen_dispatches', 0);
        $this->assertDatabaseCount('print_attempts', 0);
        $this->assertSame($movementCount, DB::table('inventory_movements')->count());
        $this->assertSame(0, $bank->generations);
        DB::table('online_checkout_guards')->where('id', $guardId)->update(['capability_revoked_at' => now()]);
        try {
            app(\App\Services\OnlinePaymentPreparationService::class)->assertUsable($company, $branch, \App\Models\OnlineOrderRequest::query()->findOrFail($requestId));
            $this->fail('Una preparación no debe autorizar una emisión después de la revocación.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('revocada', $exception->getMessage());
        }
        $this->assertSame('payment_preparation', DB::table('online_order_requests')->where('id', $requestId)->value('status'));
        $this->assertDatabaseCount('dynamic_qr_intents', 0);
        DB::table('online_checkout_guards')->where('id', $guardId)->update(['capability_revoked_at' => null]);
        DB::table('online_order_requests')->where('id', $requestId)->update(['checkout_guard_id' => null]);
        $this->postJson(route('storefront.preparation.resolve'), ['idempotency_key' => $key])->assertNotFound();
        $this->assertNull(DB::table('online_order_requests')->where('id', $requestId)->value('checkout_guard_id'));
    }
}
