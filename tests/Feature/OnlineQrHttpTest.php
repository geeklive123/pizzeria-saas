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
use App\Services\BankQrObservationRecorder;
use App\Services\CashSessionSummaryService;
use App\Services\DeliveryQuoteService;
use App\Services\OnlineOrderActionContext;
use Carbon\CarbonImmutable;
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

class OnlineQrHttpTest extends TestCase
{
    private string $customerSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customerSession = Str::random(40);
        $this->withCredentials()->withCookie(config('session.cookie'), $this->customerSession);
    }

    public function withSession(array $data)
    {
        parent::withSession($data);
        app('session')->save();

        return $this;
    }

    public function test_status_does_not_disclose_database_errors(): void
    {
        $request = Request::create('/status', 'POST', ['idempotency_key' => (string) Str::uuid()]);
        $request->setLaravelSession(app('session')->driver());
        $company = new Company;
        $company->id = 1;
        $branch = new Branch;
        $branch->id = 1;
        $request->attributes->set('storefrontCompany', $company);
        $request->attributes->set('storefrontBranch', $branch);
        $database = DB::getFacadeRoot();
        DB::shouldReceive('transaction')->once()->andThrow(new QueryException('sqlite', 'hidden SQL', [], new \RuntimeException('sensitive detail')));
        try {
            $response = app(PaymentPreparationController::class)->qrStatus($request);
            $this->assertSame(503, $response->getStatusCode());
            $this->assertStringNotContainsString('sensitive detail', $response->getContent());
            $this->assertStringNotContainsString('hidden SQL', $response->getContent());
        } finally {
            DB::swap($database);
        }
    }

    public static function resolutionTypes(): array
    {
        return [['refund', 'Devolución interna documentada'], ['accounting', 'Regularización contable documentada'], ['invalid_reservation', ''], ['invalidated_paid', ''], ['cancel', ''], ['cancel_expired', ''], ['identity_collision', ''], ['identity_missing', ''], ['qr_mismatch', ''], ['distinct_qr_same_transaction', ''], ['contradiction', ''], ['production_without_observations', ''], ['commercial_modified', ''], ['legacy_classification', ''], ['legacy_unissued', ''], ['legacy_unissued_cancelled', ''], ['uncertain_known_qr', ''], ['unreadable_observation', ''], ['same_qr_different_transaction', ''], ['invalid_observation_identity', '']];
    }

    #[DataProvider('resolutionTypes')]
    public function test_http_delivery_generates_and_reuses_a_simulated_bank_qr(string $resolutionType, string $resolutionLabel): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba requiere SQLite en memoria.');
        }
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        config(['baneco.observations_enabled' => true]);
        config(['baneco.experimental_transaction_identity_guard' => $resolutionType !== 'distinct_qr_same_transaction']);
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
        $bank->authFail = in_array($resolutionType, ['legacy_unissued', 'legacy_unissued_cancelled'], true);
        $bank->invalidImage = $resolutionType === 'uncertain_known_qr';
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
            'quote_token' => app(DeliveryQuoteService::class)->create($branch, -17.3769946, -66.1771762)['token'],
            'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]]];
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        if ($resolutionType === 'uncertain_known_qr') {
            $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'generation_unknown');
            $intent = DynamicQrIntent::query()->sole();
            $this->assertSame('bank-fake-1', $intent->bank_qr_id);
            $this->assertSame(1, $bank->generations);
            foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
                PrinterSetting::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id,
                    'purpose' => $purpose, 'windows_printer_name' => 'Simulada', 'is_active' => true,
                    'auto_print' => true, 'copies' => 1, 'paper_width_mm' => 80]);
            }
            $bank->paidQr = true;
            app(DynamicQrAction::class)->check($intent);
            $this->assertSame('paid', $intent->refresh()->status->value);
            $prints = DB::table('print_attempts')->selectRaw('purpose, COUNT(*) as count')->groupBy('purpose')->pluck('count', 'purpose')->all();
            $this->assertSame(1, (int) ($prints['customer_ticket'] ?? 0));
            $this->assertLessThanOrEqual(1, (int) ($prints['kitchen'] ?? 0));
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check($intent->refresh());
            $this->assertSame(1, $bank->generations);
            $this->assertDatabaseCount('orders', 1);
            $this->assertDatabaseCount('inventory_reservations', 1);
            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseCount('kitchen_dispatches', 1);
            $this->assertSame(1, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
            $this->assertSame($prints, DB::table('print_attempts')->selectRaw('purpose, COUNT(*) as count')->groupBy('purpose')->pluck('count', 'purpose')->all());

            return;
        }
        if (in_array($resolutionType, ['legacy_unissued', 'legacy_unissued_cancelled'], true)) {
            $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'failed');
            $this->assertSame(0, $bank->generations);
            $operation = DB::table('online_qr_operations')->sole();
            $intent = DB::table('dynamic_qr_intents')->sole();
            $this->assertSame('error_confirmed', $intent->generation_phase);
            if ($resolutionType === 'legacy_unissued_cancelled') {
                $this->assertSame('cancelled', app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id), true)->status->value);
            }
            // Reproduce an old row created before checkout identities existed.
            DB::table('online_order_requests')->where('id', $operation->online_order_request_id)->update(['checkout_guard_id' => null]);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['active_checkout_guard_id' => null]);
            $input['idempotency_key'] = (string) Str::uuid();
            $nextSession = Str::random(40);
            $this->withCookie(config('session.cookie'), $nextSession)->postJson(route('storefront.preparation.store'), $input)->assertUnprocessable();
            $url = route('online-orders.legacy-unissued-resolution', $operation->online_order_request_id);
            $data = ['evidence' => 'Fallo de autenticación antes de enviar generación', 'confirmed' => '1'];
            $ordinary = User::factory()->create();
            Membership::factory()->for($company)->for($ordinary)->create(['role' => 'cashier']);
            $this->actingAs($ordinary)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id])->post($url, $data)->assertForbidden();
            $otherBranch = Branch::factory()->for($company)->create();
            $this->actingAs($cashier)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $otherBranch->id])->post($url, $data)->assertNotFound();
            $otherCompany = Company::factory()->create();
            $foreignBranch = Branch::factory()->for($otherCompany)->create();
            $foreignOwner = User::factory()->create();
            Membership::factory()->for($otherCompany)->for($foreignOwner)->owner()->create();
            $this->actingAs($foreignOwner)->withSession(['active_company_id' => $otherCompany->id, 'active_branch_id' => $foreignBranch->id])->post($url, $data)->assertNotFound();
            $this->actingAs($cashier)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['generation_phase' => 'generation_unknown']);
            $this->post($url, $data)->assertSessionHasErrors('evidence');
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['generation_phase' => 'error_confirmed']);
            $this->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
            $this->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
            $this->get(route('online-orders.show', $operation->online_order_request_id))->assertOk()->assertSee('Fallo de autenticación antes de enviar generación');
            $this->post($url, ['evidence' => 'Documento diferente para la revisión', 'confirmed' => '1'])->assertSessionHasErrors('evidence');
            $this->assertDatabaseCount('online_unissued_resolutions', 1);
            foreach (['update', 'delete'] as $action) {
                try {
                    $row = DB::table('online_unissued_resolutions')->where('dynamic_qr_intent_id', $intent->id);
                    $action === 'update' ? $row->update(['evidence' => 'alterada']) : $row->delete();
                    $this->fail('La resolución debe ser inmutable.');
                } catch (QueryException) {
                    $this->assertDatabaseCount('online_unissued_resolutions', 1);
                }
            }
            $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));
            $this->assertDatabaseCount('payments', 0);
            app(ApplyInventoryMovementAction::class)->execute($company, $branch, $inventory, InventoryMovementType::AdjustmentIn,
                '2.000', '1.000000', $cashier, reason: 'Stock para nuevo pedido legítimo');
            $this->withCookie(config('session.cookie'), $nextSession)->postJson(route('storefront.preparation.store'), $input)->assertOk();
            $this->assertDatabaseCount('online_order_requests', 2);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['generation_phase' => 'generation_unknown']);
            $input['idempotency_key'] = (string) Str::uuid();
            $this->withCookie(config('session.cookie'), Str::random(40))->postJson(route('storefront.preparation.store'), $input)->assertUnprocessable();

            return;
        }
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
        if ($resolutionType === 'same_qr_different_transaction') {
            DB::transaction(function () use ($intent): void {
                $locked = DynamicQrIntent::query()->lockForUpdate()->findOrFail($intent->id);
                app(BankQrObservationRecorder::class)->record($locked, '0', [
                    'qrId' => $locked->bank_qr_id, 'transactionId' => 'previous-ambiguous-transaction',
                ]);
            });
            $bank->paidQr = true;
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $this->assertSame('bank_transaction_identity_collision', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('issue_code'));
            $this->assertSame('reconciliation_required', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('status'));
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('kitchen_dispatches', 0);
            $this->assertDatabaseCount('print_attempts', 0);
            $this->assertSame(0, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
            $this->assertSame(2, DB::table('bank_qr_observations')->where('dynamic_qr_intent_id', $intent->id)->count());

            return;
        }
        if ($resolutionType === 'legacy_classification') {
            DB::table('online_order_requests')->where('id', $operation->online_order_request_id)->update(['checkout_guard_id' => null]);
            $this->actingAs($cashier)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id])
                ->post(route('online-orders.legacy-classification', $operation->online_order_request_id), [
                    'classification' => 'investigate', 'evidence' => 'Pago bancario aun incierto',
                ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($intent->active_checkout_guard_id, DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('active_checkout_guard_id'));
            $this->assertSame('pending', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('status'));
            $this->assertNull(DB::table('online_order_requests')->where('id', $operation->online_order_request_id)->value('checkout_guard_id'));
            $this->assertDatabaseCount('payments', 0);
            $this->assertSame(1, DB::table('inventory_reservations')->count());
            $this->assertDatabaseCount('online_legacy_classifications', 1);

            return;
        }
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['expires_at' => now()->subMinute()]);
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertExactJson(['status' => 'review']);
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'review')->assertJsonPath('qr_image', null);
        $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['expires_at' => $intent->expires_at]);
        // The same public endpoint works outside testing, but only reads the
        // persisted status and never contacts the bank on the caller's behalf.
        $previousEnvironment = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $callsBefore = Http::recorded()->count();
            $statusUrl = route('storefront.preparation.qr.status');
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertStatus(419);
            $this->withoutMiddleware(PreventRequestForgery::class);
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertOk()
                ->assertJsonPath('status', 'pending')->assertJsonPath('amount', '34.00')
                ->assertJsonPath('subtotal', '24.00')->assertJsonPath('delivery_amount', '10.00')
                ->assertJsonPath('fulfillment', 'delivery')->assertJsonPath('customer_name', 'Cliente')
                ->assertJsonPath('customer_phone', '70000000')->assertJsonPath('delivery_address', 'Calle')
                ->assertJsonPath('delivery_reference', $input['reference'])
                ->assertJsonPath('items.0.quantity', 2)->assertJsonPath('items.0.unit_price', '12.00')
                ->assertJsonPath('expires_at', CarbonImmutable::parse($intent->expires_at, 'UTC')->toIso8601String())
                ->assertJsonPath('qr_image', $intent->qr_image)->assertHeader('Cache-Control', 'no-store, private');
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('qr_image', $intent->qr_image);
            $this->postJson($statusUrl, ['idempotency_key' => (string) Str::uuid()])->assertNotFound();
            $this->postJson($statusUrl, ['idempotency_key' => 'not-a-uuid'])->assertUnprocessable();
            $this->postJson($statusUrl.'?idempotency_key='.$key, [])->assertUnprocessable();
            $this->postJson($statusUrl, ['idempotency_key' => $key, 'bank_qr_id' => 'arbitrary'])->assertUnprocessable();
            $foreignBranch = Branch::factory()->for($company)->create();
            config()->set('storefront.default.branch_id', $foreignBranch->id);
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertNotFound();
            config()->set('storefront.default.branch_id', $branch->id);
            $foreignCompany = Company::factory()->create();
            $foreignCompanyBranch = Branch::factory()->for($foreignCompany)->create();
            config()->set('storefront.default', ['company_id' => $foreignCompany->id, 'branch_id' => $foreignCompanyBranch->id]);
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertNotFound();
            config()->set('storefront.default', ['company_id' => $company->id, 'branch_id' => $branch->id]);
            DB::table('online_qr_operations')->where('id', $operation->id)->update(['pos_order_id' => null]);
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertNotFound();
            DB::table('online_qr_operations')->where('id', $operation->id)->update(['pos_order_id' => $operation->pos_order_id]);
            $unrelatedOrder = Order::factory()->for($branch)->create(['company_id' => $company->id, 'created_by' => $cashier->id]);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['order_id' => $unrelatedOrder->id]);
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertNotFound();
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['order_id' => $operation->pos_order_id]);
            $unrelatedOrder->delete();
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['status' => 'paid']);
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertOk()->assertExactJson(['status' => 'review']);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['status' => $intent->status]);
            $this->assertSame($callsBefore, Http::recorded()->count());
        } finally {
            $this->app['env'] = $previousEnvironment;
        }
        Cache::flush();
        // Stopping new emissions must not hide an existing pending intent.
        config(['storefront.online_dynamic_qr_enabled' => false, 'storefront.delivery_payment_preparation_enabled' => false]);
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertNotFound();
        $this->postJson(route('storefront.preparation.order'), ['idempotency_key' => $key])->assertNotFound();
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(1, $bank->generations);
        if ($resolutionType === 'accounting') {
            config(['storefront.online_dynamic_qr_enabled' => true, 'storefront.delivery_payment_preparation_enabled' => true]);
            // Each route must consume only its own IP counter, even when the
            // other endpoints have reached their individual limits.
            Cache::flush();
            for ($i = 0; $i < 60; $i++) {
                $this->getJson(route('storefront.preparation.availability'))->assertOk();
            }
            $this->getJson(route('storefront.preparation.availability'))->assertStatus(429)->assertHeader('Retry-After');
            for ($i = 0; $i < 30; $i++) {
                $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk();
            }
            $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertStatus(429)->assertHeader('Retry-After');
            for ($i = 0; $i < 10; $i++) {
                $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk();
            }
            $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertStatus(429)->assertHeader('Retry-After');
            $this->assertSame(1, $bank->generations);
            config(['storefront.online_dynamic_qr_enabled' => false, 'storefront.delivery_payment_preparation_enabled' => false]);
            Cache::flush();
            $messages = [];
            app('events')->listen(MessageLogged::class, function ($event) use (&$messages): void {
                $messages[] = [$event->message, $event->context];
            });
            $statusUrl = route('storefront.preparation.qr.status');
            $this->assertStringNotContainsString($key, $statusUrl);
            for ($attempt = 0; $attempt < 30; $attempt++) {
                $response = $this->postJson($statusUrl, ['idempotency_key' => $key])->assertOk();
                $response->assertHeader('Cache-Control', 'no-store, private');
                $this->assertStringNotContainsString($key, $response->getContent());
            }
            $this->postJson($statusUrl, ['idempotency_key' => $key])->assertStatus(429);
            $this->assertStringNotContainsString($key, json_encode($messages, JSON_THROW_ON_ERROR));
            Cache::flush();
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            $this->artisan('baneco:reconcile', ['--inline' => true])->assertExitCode(0);
            $this->assertNotNull(DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('last_checked_at'));
            $this->assertTrue(collect(app(Schedule::class)->events())
                ->contains(fn ($event) => str_contains((string) $event->command, 'baneco:reconcile')));
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            config(['baneco.webhook_enabled' => true]);
            $this->postJson(route('baneco.webhook'), ['payment' => ['qrId' => 'bank-fake-1']])->assertOk()->assertExactJson(['responseCode' => 0, 'message' => '']);
            $this->assertNotNull(DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('last_checked_at'));
            config(['baneco.webhook_enabled' => false]);
            Cache::flush();
        }
        $bank->statusFail = true;
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
        app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame('bank_unreachable', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('issue_code'));
        $bank->statusFail = false;
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
        app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertNull(DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('issue_code'));
        config(['storefront.online_dynamic_qr_enabled' => true, 'storefront.delivery_payment_preparation_enabled' => true]);
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
        Cache::flush();
        // A terminal-looking QR must not allow the ordinary POS cancellation
        // to bypass the online administrative disposition.
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['status' => 'cancelled', 'active_order_id' => null, 'bank_status' => '9']);
        try {
            app(CancelOrderAction::class)->execute(Order::findOrFail($operation->pos_order_id), $cashier, 'Cancelación de prueba');
            $this->fail('La cancelación POS no debe disponer de una reserva QR online.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('disposición administrativa', $exception->getMessage());
        }
        $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['status' => $intent->status, 'active_order_id' => $intent->active_order_id, 'bank_status' => $intent->bank_status]);
        $this->assertSame(0, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
        if (in_array($resolutionType, ['cancel', 'cancel_expired'], true)) {
            $requestId = DB::table('online_order_requests')->where('idempotency_key', $key)->value('id');
            $url = route('online-orders.qr-disposition', $requestId);
            $inputDisposition = ['disposition' => 'cancel', 'amount' => '34.00', 'action_date' => now()->toDateString(),
                'reason' => 'Cancelación revisada', 'evidence' => 'Confirmación bancaria caso 123', 'confirmed' => '1'];
            $otherUser = User::factory()->create();
            Membership::factory()->for($company)->for($otherUser)->create(['role' => 'cashier']);
            $this->actingAs($otherUser)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
            $this->post($url, $inputDisposition)->assertForbidden();
            $this->actingAs($cashier);
            $otherBranch = Branch::factory()->for($company)->create();
            $this->withSession(['active_branch_id' => $otherBranch->id])->post($url, $inputDisposition)->assertNotFound();
            $this->withSession(['active_branch_id' => $branch->id]);
            $otherCompany = Company::factory()->create();
            $foreignBranch = Branch::factory()->for($otherCompany)->create();
            $foreignOwner = User::factory()->create();
            Membership::factory()->for($otherCompany)->for($foreignOwner)->owner()->create();
            $this->actingAs($foreignOwner)->withSession(['active_company_id' => $otherCompany->id, 'active_branch_id' => $foreignBranch->id]);
            $this->post($url, $inputDisposition)->assertNotFound();
            $this->actingAs($cashier)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
            $this->post($url, $inputDisposition)->assertSessionHasErrors('disposition');
            $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));
            if ($resolutionType === 'cancel_expired') {
                DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['status' => 'reconciliation_required', 'issue_code' => 'expiry_unconfirmed', 'expires_at' => now()->subMinute()]);
            }
            $bank->bankCancelled = true;
            Cache::flush();
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk();
            $this->assertSame('9', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('bank_status'));
            $bankLock = Cache::lock('baneco:intent:'.$intent->id, 120);
            $this->assertTrue($bankLock->get());
            $this->post($url, $inputDisposition)->assertSessionHasErrors('disposition');
            $bankLock->release();
            $this->post($url, array_merge($inputDisposition, ['evidence' => '']))->assertSessionHasErrors('evidence');
            $this->get(route('online-orders.show', $requestId))->assertOk()->assertDontSee('Cancelar y liberar reservas')
                ->assertSee('confirmación bancaria de no pagabilidad definitiva');
            $admin = User::factory()->create();
            Membership::factory()->for($company)->for($admin)->create(['role' => 'admin']);
            $this->actingAs($admin);
            $this->post($url, $inputDisposition)->assertSessionHasErrors('disposition');
            $this->post($url, $inputDisposition)->assertSessionHasErrors('disposition');
            $this->assertDatabaseCount('online_qr_dispositions', 0);
            $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));
            $this->assertNotSame('cancelled', DB::table('orders')->where('id', $operation->pos_order_id)->value('status'));
            $this->assertDatabaseCount('payments', 0);
            $this->assertSame(0, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
            if ($resolutionType === 'cancel') {
                // A later bank confirmation after status 9 is evidence for reconciliation,
                // never authority to release the reservation or create a POS payment.
                $bank->bankCancelled = false;
                $bank->paidQr = true;
                config(['storefront.online_dynamic_qr_enabled' => false, 'storefront.delivery_payment_preparation_enabled' => false]);
                DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
                app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
                $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])
                    ->assertOk()->assertJsonPath('status', 'review');
                $this->assertSame('late_payment', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('issue_code'));
                $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));
                $this->assertDatabaseCount('payments', 0);
            }

            return;
        }
        $otherBranch = Branch::factory()->for($company)->create();
        config()->set('storefront.default.branch_id', $otherBranch->id);
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertNotFound();
        config()->set('storefront.default.branch_id', $branch->id);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $inventory, InventoryMovementType::AdjustmentIn,
            '2.000', '1.000000', $cashier, reason: 'Prueba de respuesta incierta');
        $bank->timeout = true;
        // These independent bank intents represent different customers, not
        // revisions of the original checkout.
        $this->withCookie(config('session.cookie'), Str::random(40));
        $input['idempotency_key'] = (string) Str::uuid();
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $input['idempotency_key']])
            ->assertOk()->assertJsonPath('status', 'generation_unknown');
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $input['idempotency_key']])
            ->assertOk()->assertJsonPath('status', 'generation_unknown');
        $this->assertSame(2, $bank->generations);
        config(['storefront.online_dynamic_qr_enabled' => false, 'storefront.delivery_payment_preparation_enabled' => false]);
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $input['idempotency_key']])
            ->assertOk()->assertJsonPath('status', 'review');
        $this->assertSame(2, $bank->generations);
        config(['storefront.online_dynamic_qr_enabled' => true, 'storefront.delivery_payment_preparation_enabled' => true]);
        $this->assertDatabaseCount('dynamic_qr_intents', 2);
        $this->assertDatabaseCount('payments', 0);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $inventory, InventoryMovementType::AdjustmentIn,
            '2.000', '1.000000', $cashier, reason: 'Prueba de fallo previo');
        Cache::flush();
        $bank->authFail = true;
        $this->withCookie(config('session.cookie'), Str::random(40));
        $input['idempotency_key'] = (string) Str::uuid();
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $input['idempotency_key']])
            ->assertOk()->assertJsonPath('status', 'failed');
        $this->assertSame(2, $bank->generations);
        $this->assertDatabaseCount('payments', 0);
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $inventory, InventoryMovementType::AdjustmentIn,
            '2.000', '1.000000', $cashier, reason: 'Prueba de cierre');
        $lateSession = Str::random(40);
        $this->withCookie(config('session.cookie'), $lateSession);
        $input['idempotency_key'] = (string) Str::uuid();
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id,
                'purpose' => $purpose, 'windows_printer_name' => 'Simulated printer', 'is_active' => true,
                'auto_print' => true, 'copies' => 1, 'paper_width_mm' => 80]);
        }
        DB::table('online_order_requests')->where('idempotency_key', $key)->update(['preparation_expires_at' => now()->subMinute()]);
        $bank->authFail = false;
        $this->withCookie(config('session.cookie'), $this->customerSession);
        $bank->paidQr = true;
        if ($resolutionType === 'commercial_modified') {
            $beforeOrders = DB::table('orders')->count();
            $beforeDispatches = DB::table('kitchen_dispatches')->count();
            DB::table('online_order_request_items')->where('online_order_request_id', $operation->online_order_request_id)->update(['product_name' => 'Alterado']);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $this->assertSame('reconciliation_required', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('status'));
            $this->assertSame('payment_context_rejected', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('issue_code'));
            $this->assertDatabaseCount('payments', 0);
            $this->assertSame($beforeOrders, DB::table('orders')->count());
            $this->assertSame($beforeDispatches, DB::table('kitchen_dispatches')->count());
            $this->assertSame(0, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
            $this->assertDatabaseCount('print_attempts', 0);

            return;
        }
        if ($resolutionType === 'invalidated_paid') {
            $this->postJson(route('storefront.preparation.cancel'), ['idempotency_key' => $key])->assertStatus(409);
            $this->assertSame('preparation_invalidated', DB::table('online_order_requests')->where('idempotency_key', $key)->value('status'));
            $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'review');
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $late = DynamicQrIntent::query()->findOrFail($intent->id);
            $this->assertSame('reconciliation_required', $late->status->value);
            $this->assertSame('payment_context_rejected', $late->issue_code);
            $this->assertSame('simulated-transaction', $late->reconciliation_data['transactionId']);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('print_attempts', 0);
            $this->assertSame(0, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
            $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $this->assertDatabaseCount('payments', 0);
            $this->assertSame(0, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());

            return;
        }
        if ($resolutionType === 'production_without_observations') {
            config(['baneco.observations_enabled' => false]);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            $originalEnvironment = app()->environment();
            try {
                app()->instance('env', 'production');
                app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            } finally {
                app()->instance('env', $originalEnvironment);
            }
            $this->assertSame('bank_observation_disabled', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('issue_code'));
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('print_attempts', 0);
            $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));

            return;
        }
        if (in_array($resolutionType, ['distinct_qr_same_transaction', 'unreadable_observation', 'invalid_observation_identity'], true)) {
            $other = DB::table('dynamic_qr_intents')->where('id', '<>', $intent->id)->first();
            $this->assertNotNull($other);
            $otherQr = $other->bank_qr_id ?? 'bank-simulated-independent';
            $this->assertNotSame($intent->bank_qr_id, $otherQr);
            DB::table('dynamic_qr_intents')->where('id', $other->id)->update([
                'bank_qr_id' => $otherQr,
                'reconciliation_data' => json_encode(['qrId' => $otherQr, 'transactionId' => 'different-original'], JSON_THROW_ON_ERROR),
            ]);
            if (in_array($resolutionType, ['unreadable_observation', 'invalid_observation_identity'], true)) {
                DB::table('bank_qr_observations')->insert(['dynamic_qr_intent_id' => $other->id,
                    'kind' => 'observation', 'evidence' => $resolutionType === 'unreadable_observation' ? 'corrupta'
                        : Crypt::encryptString(json_encode(['payment' => ['transactionId' => 123]], JSON_THROW_ON_ERROR)), 'observed_at' => now()]);
            } else {
                DB::transaction(function () use ($other): void {
                    $otherIntent = DynamicQrIntent::query()->lockForUpdate()->findOrFail($other->id);
                    app(BankQrObservationRecorder::class)->record($otherIntent, '1', [
                        'qrId' => $otherIntent->bank_qr_id, 'transactionId' => 'simulated-transaction',
                    ]);
                });
            }
        }
        if (in_array($resolutionType, ['identity_collision', 'identity_missing', 'qr_mismatch', 'distinct_qr_same_transaction', 'unreadable_observation', 'invalid_observation_identity'], true)) {
            if ($resolutionType === 'identity_collision') {
                $otherId = DB::table('dynamic_qr_intents')->where('id', '<>', $intent->id)->value('id');
                DB::table('dynamic_qr_intents')->where('id', $otherId)->update([
                    'reconciliation_data' => json_encode(['transactionId' => 'simulated-transaction'], JSON_THROW_ON_ERROR),
                ]);
            } elseif ($resolutionType === 'identity_missing') {
                $bank->transactionId = null;
            } elseif ($resolutionType === 'qr_mismatch') {
                $bank->paidBankId = 'bank-other-qr';
            }
            config(['storefront.online_dynamic_qr_enabled' => false, 'storefront.delivery_payment_preparation_enabled' => false]);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'review');
            $expectedIssue = match ($resolutionType) {
                'identity_collision' => 'bank_transaction_identity_collision',
                'distinct_qr_same_transaction' => 'bank_transaction_identity_collision',
                'unreadable_observation' => 'bank_observation_unreadable',
                'invalid_observation_identity' => 'bank_observation_unreadable',
                'identity_missing' => 'bank_transaction_identity_missing',
                'qr_mismatch' => 'bank_payment_mismatch',
            };
            $this->assertSame($expectedIssue, DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('issue_code'));
            $this->assertSame($bank->transactionId, DynamicQrIntent::query()->findOrFail($intent->id)->reconciliation_data['transactionId']);
            $this->assertDatabaseCount('payments', 0);
            $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->value('status'));
            if ($resolutionType === 'identity_collision') {
                $bank->transactionId = 'simulated-transaction-changed';
                DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
                app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
                $observations = DB::table('bank_qr_observations')->where('dynamic_qr_intent_id', $intent->id)
                    ->where('kind', 'observation')->orderBy('id')->get();
                $decoded = $observations->map(fn ($row) => json_decode(Crypt::decryptString($row->evidence), true, flags: JSON_THROW_ON_ERROR));
                $paidObservations = $decoded->filter(fn ($entry) => $entry['status'] === '1')->values();
                $this->assertCount(2, $paidObservations);
                $this->assertSame('simulated-transaction', $paidObservations[0]['payment']['transactionId']);
                $this->assertSame('simulated-transaction-changed', $paidObservations[1]['payment']['transactionId']);
                $this->assertStringNotContainsString('simulated-transaction', $observations[0]->evidence);
                foreach (['update', 'delete'] as $operationType) {
                    try {
                        $query = DB::table('bank_qr_observations')->where('id', $observations[0]->id);
                        $operationType === 'update' ? $query->update(['kind' => 'changed']) : $query->delete();
                        $this->fail('Las observaciones bancarias no deben poder modificarse ni borrarse.');
                    } catch (QueryException) {
                        $this->assertDatabaseHas('bank_qr_observations', ['id' => $observations[0]->id]);
                    }
                }
                $this->assertDatabaseCount('payments', 0);
            }

            return;
        }
        Cache::flush();
        if ($resolutionType === 'invalid_reservation') {
            $forged = DynamicQrIntent::query()->findOrFail($intent->id);
            $forged->bank_status = '1';
            $forged->reconciliation_data = ['qrId' => $forged->bank_qr_id, 'currency' => 'BOB', 'amount' => '34.00'];
            try {
                DB::transaction(fn () => OnlineOrderActionContext::fromConfirmedIntent($forged,
                    Order::query()->findOrFail($operation->pos_order_id), $cash->fresh(), User::query()->findOrFail($operation->system_user_id)));
                $this->fail('Una confirmación solo en memoria no debe autorizar el contexto online.');
            } catch (\DomainException) {
                $this->assertNotSame('1', DB::table('dynamic_qr_intents')->where('id', $intent->id)->value('bank_status'));
            }
            DB::transaction(function () use ($forged, $operation, $cash): void {
                $forged->save();
                $order = Order::query()->findOrFail($operation->pos_order_id);
                $actor = User::query()->findOrFail($operation->system_user_id);
                $context = OnlineOrderActionContext::fromConfirmedIntent($forged, $order, $cash->fresh(), $actor);
                $context->assertConfirmedPayment($order, $cash, $actor, $forged);
                $forged->update(['status' => 'reconciliation_required']);
                try {
                    OnlineOrderActionContext::fromConfirmedIntent($forged, $order, $cash, $actor);
                    $this->fail('Una incidencia abierta no debe autorizar consumo ni pago automático.');
                } catch (\DomainException) {
                    $this->assertSame('reconciliation_required', $forged->fresh()->status->value);
                }
                try {
                    $context->assertConfirmedOrder($order, $actor);
                    $this->fail('Un contexto previo no debe autorizar consumo después de abrirse una incidencia.');
                } catch (\DomainException) {
                    $this->assertTrue(true);
                } finally {
                    $forged->update(['status' => 'pending']);
                }
                DB::table('cash_sessions')->where('id', $cash->id)->update(['status' => 'closed']);
                try {
                    OnlineOrderActionContext::fromConfirmedIntent($forged, $order, $cash, $actor);
                    $this->fail('Una caja cerrada no debe aceptarse mediante un modelo desactualizado.');
                } catch (\DomainException) {
                    $this->assertSame('closed', DB::table('cash_sessions')->where('id', $cash->id)->value('status'));
                } finally {
                    DB::table('cash_sessions')->where('id', $cash->id)->update(['status' => 'open']);
                }
                $otherIntent = clone $forged;
                $otherIntent->id += 1000;
                $otherOrder = clone $order;
                $otherOrder->id += 1000;
                $otherCompany = clone $order;
                $otherCompany->company_id += 1000;
                $otherBranch = clone $order;
                $otherBranch->branch_id += 1000;
                $otherCash = clone $cash;
                $otherCash->id += 1000;
                foreach ([
                    fn () => $context->assertConfirmedPayment($order, $cash, $actor, $otherIntent),
                    fn () => $context->assertConfirmedPayment($otherOrder, $cash, $actor, $forged),
                    fn () => $context->assertConfirmedPayment($otherCompany, $cash, $actor, $forged),
                    fn () => $context->assertConfirmedPayment($otherBranch, $cash, $actor, $forged),
                    fn () => $context->assertConfirmedPayment($order, $otherCash, $actor, $forged),
                    fn () => $context->assertConfirmedPayment($order, $cash, $cash->openedBy, $forged),
                ] as $attempt) {
                    try {
                        $attempt();
                        $this->fail('El contexto confirmado no debe autorizar otro pago, orden, ámbito, caja o actor.');
                    } catch (\DomainException) {
                        $this->assertTrue(true);
                    }
                }
                $forged->forceFill(['bank_status' => null, 'reconciliation_data' => null])->save();
            });
            DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->update(['quantity' => '1.000']);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])
                ->assertOk()->assertJsonPath('status', 'review');
            $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])
                ->assertOk()->assertJsonPath('status', 'review');
            $failedIntent = DB::table('dynamic_qr_intents')->where('id', $operation->dynamic_qr_intent_id)->first();
            $this->assertSame('payment_context_rejected', $failedIntent->issue_code);
            $this->assertSame('simulated-transaction', json_decode($failedIntent->reconciliation_data, true, flags: JSON_THROW_ON_ERROR)['transactionId']);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('print_attempts', 0);
            $this->assertSame(0, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
            $reservation = DB::table('inventory_reservations')->where('order_id', $operation->pos_order_id)->sole();
            $this->assertSame('reserved', $reservation->status);
            $this->assertEquals('1.000', $reservation->quantity);

            return;
        }
        // A payment already in flight can settle after emission has been stopped.
        config(['storefront.online_dynamic_qr_enabled' => false, 'storefront.delivery_payment_preparation_enabled' => false]);
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
        if ($resolutionType === 'contradiction') {
            $originalEnvironment = app()->environment();
            try {
                app()->instance('env', 'production');
                app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            } finally {
                app()->instance('env', $originalEnvironment);
            }
        } elseif ($resolutionType === 'accounting') {
            $this->artisan('baneco:reconcile', ['--inline' => true])->assertExitCode(0);
        } else {
            config(['baneco.webhook_enabled' => true]);
            $this->postJson(route('baneco.webhook'), ['payment' => ['qrId' => 'bank-fake-1']])->assertOk();
            config(['baneco.webhook_enabled' => false]);
        }
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'paid')
            ->assertJsonPath('items.0.quantity', 2)->assertJsonPath('items.0.subtotal', '24.00');
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $key])->assertOk()->assertJsonPath('status', 'paid');
        config(['storefront.online_dynamic_qr_enabled' => true, 'storefront.delivery_payment_preparation_enabled' => true]);
        $this->assertSame('paid', DB::table('online_order_requests')->where('idempotency_key', $key)->value('status'));
        $this->postJson(route('storefront.preparation.cancel'), ['idempotency_key' => $key])->assertStatus(409);
        $this->assertSame('paid', DB::table('online_order_requests')->where('idempotency_key', $key)->value('status'));
        $this->assertSame('paid', DB::table('orders')->where('id', $operation->pos_order_id)->value('status'));
        $this->assertDatabaseCount('payments', 1);
        $confirmedIntent = DynamicQrIntent::query()->findOrFail($intent->id);
        $this->assertSame($confirmedIntent->bank_qr_id, $confirmedIntent->reconciliation_data['qrId']);
        $this->assertSame($bank->transactionId, $confirmedIntent->reconciliation_data['transactionId']);
        $this->assertSame($intent->commercial_reference, $generation['transactionId']);
        $this->assertNotSame($intent->commercial_reference, $confirmedIntent->reconciliation_data['transactionId']);
        $this->assertEquals($operation->pos_order_id, DB::table('payments')->where('id', $confirmedIntent->payment_id)->value('order_id'));
        $this->assertSame('34.00', app(CashSessionSummaryService::class)->calculate($cash->fresh())['qr_payments']);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(1, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertSame(2, DB::table('print_attempts')->count());
        if ($resolutionType === 'contradiction') {
            $bank->transactionId = 'contradictory-transaction';
            $this->actingAs($cashier)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
            $this->post(route('bank-qr-history.status', $intent->ulid), ['kind' => 'sale'])->assertRedirect();
            $this->assertSame('contradictory_bank_response', $confirmedIntent->fresh()->issue_code);
            foreach (range(1, 2) as $attempt) {
                DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
                app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            }
            $bank->transactionId = 'simulated-transaction';
            $bank->bankCancelled = true;
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $bank->bankCancelled = false;
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
            app(DynamicQrAction::class)->check(DynamicQrIntent::query()->findOrFail($intent->id));
            $confirmedIntent->refresh();
            $this->assertSame('paid', $confirmedIntent->status->value);
            $this->assertSame('contradictory_bank_response', $confirmedIntent->issue_code);
            $this->assertSame('simulated-transaction', $confirmedIntent->reconciliation_data['transactionId']);
            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseCount('cash_movements', 0);
            $this->assertSame(1, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
            $this->assertDatabaseCount('print_attempts', 2);
            $this->actingAs($cashier)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
            $this->get(route('bank-qr-history.index', ['category' => 'review']))
                ->assertOk()->assertSee($intent->commercial_reference)->assertSee('contradictory_bank_response');
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['issue_code' => null]);
            $bank->conflictingStatus = true;
            $this->post(route('bank-qr-history.status', $intent->ulid), ['kind' => 'sale'])->assertSessionHasErrors('bank');
            $this->assertSame('conflicting_bank_status', $confirmedIntent->fresh()->issue_code);
            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseCount('print_attempts', 2);
            DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['issue_code' => null]);
            $bank->conflictingStatus = false;
            config(['baneco.observations_enabled' => false]);
            $this->post(route('bank-qr-history.status', $intent->ulid), ['kind' => 'sale'])->assertRedirect();
            $this->assertSame('bank_observation_disabled', $confirmedIntent->fresh()->issue_code);

            return;
        }
        if ($resolutionType === 'distinct_qr_same_transaction') {
            return;
        }
        $bank->timeout = false;
        $lateKey = $input['idempotency_key'];
        $this->withCookie(config('session.cookie'), $lateSession);
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $lateKey])->assertOk()->assertJsonPath('status', 'pending');
        $bank->paidBankId = 'bank-fake-3';
        app(ApplyInventoryMovementAction::class)->execute($company, $branch, $inventory, InventoryMovementType::AdjustmentIn,
            '2.000', '1.000000', $cashier, reason: 'Preparación para caja cerrada');
        $input['idempotency_key'] = (string) Str::uuid();
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->postJson(route('storefront.preparation.store'), $input)->assertOk();
        $cash->update(['active_cash_register_id' => null, 'status' => 'closed', 'closed_at' => now()]);
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $input['idempotency_key']])->assertUnprocessable();
        app(DynamicQrAction::class)->check(DynamicQrIntent::query()->where('bank_qr_id', $bank->paidBankId)->firstOrFail());
        $this->withCookie(config('session.cookie'), $lateSession);
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $lateKey])->assertOk()->assertJsonPath('status', 'review');
        $this->assertSame('cash_session_closed', DB::table('dynamic_qr_intents')->where('bank_qr_id', $bank->paidBankId)->value('issue_code'));
        $lateEvidence = json_decode(DB::table('dynamic_qr_intents')->where('bank_qr_id', $bank->paidBankId)->value('reconciliation_data'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('simulated-transaction', $lateEvidence['transactionId']);
        $this->assertSame(3, $bank->generations);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(1, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertDatabaseCount('print_attempts', 2);
        $this->actingAs($cashier)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $paidRequestId = DB::table('online_order_requests')->where('idempotency_key', $key)->value('id');
        $this->get(route('online-orders.index', ['status' => 'paid']))->assertOk()->assertSee('PAGADO')->assertSee('Cliente');
        $this->get(route('online-orders.show', $paidRequestId))->assertOk()->assertSee('PAGADO')->assertSee('bank-fake-1')
            ->assertSee('Reimprimir comanda')->assertSee('Reimprimir ticket')
            ->assertSee('Pago registrado. No hay una incidencia bancaria pendiente.');
        $lateRequestId = DB::table('online_order_requests')->where('idempotency_key', $lateKey)->value('id');
        $url = route('online-orders.closed-payment-resolution', $lateRequestId);
        $resolution = ['resolution' => $resolutionType, 'reason' => 'Acción tras revisión', 'evidence' => 'Comprobante interno 123', 'confirmed' => '1'];
        $ordinaryUser = User::factory()->create();
        Membership::factory()->for($company)->for($ordinaryUser)->create(['role' => 'cashier']);
        $this->actingAs($ordinaryUser)->post($url, $resolution)->assertForbidden();
        $this->actingAs($cashier);
        $this->get(route('online-orders.show', $lateRequestId))->assertOk()->assertSee('Registrar resolución');
        $this->post($url, ['resolution' => 'refund'])->assertSessionHasErrors(['reason', 'evidence', 'confirmed']);
        DB::table('cash_sessions')->where('id', $cash->id)->update(['status' => 'open']);
        $this->post($url, $resolution)->assertSessionHasErrors('resolution');
        DB::table('cash_sessions')->where('id', $cash->id)->update(['status' => 'closed']);
        $intentQuery = DB::table('dynamic_qr_intents')->where('bank_qr_id', $bank->paidBankId);
        $intentQuery->update(['reconciliation_data' => json_encode(array_merge($lateEvidence, ['amount' => '1.00']))]);
        $this->post($url, $resolution)->assertSessionHasErrors('resolution');
        $intentQuery->update(['reconciliation_data' => json_encode($lateEvidence)]);
        $this->post($url, $resolution)->assertRedirect(route('online-orders.show', $lateRequestId));
        $this->assertDatabaseCount('online_qr_resolutions', 1);
        $this->post($url, $resolution)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($url, array_merge($resolution, ['evidence' => 'Otro comprobante 456']))->assertSessionHasErrors('resolution');
        $resolutionId = DB::table('online_qr_resolutions')->value('id');
        foreach (['update', 'delete'] as $attempt) {
            try {
                $row = DB::table('online_qr_resolutions')->where('id', $resolutionId);
                $attempt === 'update' ? $row->update(['resolution' => 'alterado']) : $row->delete();
                $this->fail('La resolución financiera debe ser inmutable.');
            } catch (QueryException) {
                $this->assertDatabaseHas('online_qr_resolutions', ['id' => $resolutionId, 'resolution' => $resolutionType]);
            }
        }
        $disposition = ['disposition' => $resolutionType, 'amount' => '34.00', 'action_date' => now()->toDateString(),
            'reason' => 'Resolución documentada', 'evidence' => 'Comprobante interno 123', 'confirmed' => '1'];
        $this->post(route('online-orders.qr-disposition', $lateRequestId), $disposition)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('online-orders.qr-disposition', $lateRequestId), $disposition)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('online_qr_dispositions', 1);
        $dispositionId = DB::table('online_qr_dispositions')->value('id');
        foreach (['update', 'delete'] as $attempt) {
            try {
                $row = DB::table('online_qr_dispositions')->where('id', $dispositionId);
                $attempt === 'update' ? $row->update(['order_result' => 'alterado']) : $row->delete();
                $this->fail('La auditoría no debe poder modificarse ni eliminarse.');
            } catch (QueryException) {
                $this->assertDatabaseHas('online_qr_dispositions', ['id' => $dispositionId, 'order_result' => 'retained']);
            }
        }
        $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', DB::table('online_qr_operations')->where('online_order_request_id', $lateRequestId)->value('pos_order_id'))->value('status'));
        $this->get(route('online-orders.show', $lateRequestId))->assertOk()->assertSee('Comprobante interno 123')->assertSee($resolutionLabel);
        $deliveryUrl = route('online-orders.qr-delivery', $lateRequestId);
        $delivery = ['action_date' => now()->toDateString(), 'reason' => 'Entrega física verificada',
            'evidence' => 'Acta de entrega simulada 123', 'confirmed' => '1'];
        $this->actingAs($ordinaryUser)->post($deliveryUrl, $delivery)->assertForbidden();
        $this->actingAs($cashier)->post($deliveryUrl, ['action_date' => now()->toDateString()])->assertSessionHasErrors(['reason', 'evidence', 'confirmed']);
        $lateOrderId = DB::table('online_qr_operations')->where('online_order_request_id', $lateRequestId)->value('pos_order_id');
        $this->assertSame('reserved', DB::table('inventory_reservations')->where('order_id', $lateOrderId)->value('status'));
        $lateReservation = DB::table('inventory_reservations')->where('order_id', $lateOrderId)->sole();
        DB::table('inventory_reservations')->where('id', $lateReservation->id)->update(['quantity' => '1.000']);
        $this->post($deliveryUrl, $delivery)->assertSessionHasErrors('items');
        $this->assertDatabaseCount('online_qr_inventory_outcomes', 0);
        $this->assertSame(1, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->count());
        DB::table('inventory_reservations')->where('id', $lateReservation->id)->update(['quantity' => $lateReservation->quantity]);
        $this->post($deliveryUrl, $delivery)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($deliveryUrl, $delivery)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($deliveryUrl, array_merge($delivery, ['reason' => 'Otra entrega distinta']))->assertSessionHasErrors('inventory_outcome');
        $this->assertDatabaseCount('online_qr_inventory_outcomes', 1);
        $outcomeId = DB::table('online_qr_inventory_outcomes')->value('id');
        foreach (['update', 'delete'] as $attempt) {
            try {
                $row = DB::table('online_qr_inventory_outcomes')->where('id', $outcomeId);
                $attempt === 'update' ? $row->update(['outcome' => 'alterado']) : $row->delete();
                $this->fail('El resultado de inventario debe ser inmutable.');
            } catch (QueryException) {
                $this->assertDatabaseHas('online_qr_inventory_outcomes', ['id' => $outcomeId, 'outcome' => 'delivered']);
            }
        }
        $this->assertSame('consumed', DB::table('inventory_reservations')->where('order_id', $lateOrderId)->value('status'));
        $lateItemId = DB::table('order_items')->where('order_id', $lateOrderId)->value('id');
        $this->assertSame(1, DB::table('inventory_movements')->where('type', InventoryMovementType::OrderConsumption->value)->where('reference_id', $lateItemId)->count());
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame('closed', DB::table('cash_sessions')->where('id', $cash->id)->value('status'));
        $this->assertSame($cash->id, DB::table('dynamic_qr_intents')->where('bank_qr_id', $bank->paidBankId)->value('cash_session_id'));
        $this->get(route('online-orders.show', $lateRequestId))->assertOk()->assertSee('Entrega documentada por');
        $this->post($url, $resolution)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('cash_session_closed', DB::table('dynamic_qr_intents')->where('bank_qr_id', $bank->paidBankId)->value('issue_code'));
    }
}
