<?php

namespace Tests\Feature;

use App\Actions\AddOrderItemAction;
use App\Actions\ApplyInventoryMovementAction;
use App\Actions\ConvertOnlineOrderRequestAction;
use App\Actions\CreateTakeawayOrderAction;
use App\Actions\DynamicQrAction;
use App\Actions\UpdateOrderDeliveryChargeAction;
use App\Enums\DynamicQrGenerationPhase;
use App\Enums\DynamicQrStatus;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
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
use App\Models\OnlineOrderRequest;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use App\Services\DeliveryCoverageService;
use App\Services\DeliveryQuoteService;
use App\Services\DeliveryRouteService;
use App\Services\OnlineCommercialVersion;
use App\Services\OnlineSystemIdentityService;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SimulatedOnlineBank;
use Tests\TestCase;

class DeliveryQuoteServiceTest extends TestCase
{
    public static function prices(): array
    {
        $brackets = [
            [1000, '10.00'],
            [2000, '12.00'],
            [3000, '14.00'],
            [4000, '16.00'],
            [5000, '18.00'],
            [6000, '20.00'],
            [7000, '22.00'],
            [8200, '24.00'],
            [9100, '27.00'],
            [10300, '30.00'],
            [11000, '33.00'],
            [12000, '35.00'],
            [13000, '38.00'],
            [14000, '40.00'],
            [15000, '43.00'],
            [16000, '45.00'],
            [17000, '48.00'],
            [18000, '50.00'],
        ];

        $cases = [
            '0m' => [0.0, '10.00'],
            '0.001m' => [0.001, '10.00'],
            '100m' => [100.0, '10.00'],
            '500m' => [500.0, '10.00'],
            '799m' => [799.0, '10.00'],
            '800m' => [800.0, '10.00'],
            '801m' => [801.0, '10.00'],
        ];

        foreach ($brackets as $index => [$limit, $price]) {
            $nextPrice = $brackets[$index + 1][1] ?? null;
            $cases[($limit - 1).'m'] = [(float) ($limit - 1), $price];
            $cases[($limit - 0.001).'m'] = [$limit - 0.001, $price];
            $cases[$limit.'m'] = [(float) $limit, $price];
            $cases[($limit + 0.001).'m'] = [$limit + 0.001, $nextPrice];
            $cases[($limit + 1).'m'] = [(float) ($limit + 1), $nextPrice];
        }

        return $cases;
    }

    #[DataProvider('prices')]
    public function test_route_price_boundaries(float $metres, ?string $expected): void
    {
        $this->assertSame($expected, DeliveryQuoteService::priceForRoute($metres));
    }

    public function test_invalid_route_distances_are_rejected(): void
    {
        foreach ([-0.001, -100.0, NAN, INF, -INF] as $invalid) {
            try {
                DeliveryQuoteService::priceForRoute($invalid);
                $this->fail('Una distancia negativa o no finita debe rechazarse.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('distancia de ruta no es válida', $e->getMessage());
            }
        }

        try {
            DeliveryQuoteService::priceForRoute(0.0, 'delivery-2026-1');
            $this->fail('El tarifario histórico pagado delivery-2026-1 no admitía distancia de ruta 0.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('distancia de ruta no es válida', $e->getMessage());
        }
    }

    public function test_near_distances_0_to_1001_metres_and_short_radial_with_long_street_route_always_use_geoapify_route_distance(): void
    {
        $branch = new Branch;
        $branch->forceFill(['id' => 1, 'company_id' => 1]);
        // Even if legacy configuration retains free_radius_m = 800, free delivery is completely disabled.
        config([
            'storefront.delivery.branches.1:1' => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800],
            'storefront.delivery.routing.provider' => 'geoapify',
            'storefront.delivery.routing.api_key' => 'test-key',
        ]);

        $coverageService = app(DeliveryCoverageService::class);
        $quoteService = app(DeliveryQuoteService::class);
        $this->assertSame(0, $coverageService->origin($branch)['free_radius_m']);

        $cases = [
            // [radial_m, geoapify_route_m, expected_price]
            [0, 0.0, '10.00'],
            [100, 100.0, '10.00'],
            [500, 500.0, '10.00'],
            [799, 799.0, '10.00'],
            [800, 800.0, '10.00'],
            [801, 801.0, '10.00'],
            [999, 999.0, '10.00'],
            [1000, 1000.0, '10.00'],
            [1001, 1001.0, '12.00'],
            // Destinations inside the former 800m free radius whose real street route exceeds 1 km:
            [350, 1350.0, '12.00'],
            [650, 2400.0, '14.00'],
        ];

        $queuedRoutes = array_column($cases, 1);
        Http::fake(function () use (&$queuedRoutes) {
            $distance = array_shift($queuedRoutes);

            return Http::response(['features' => [['properties' => ['distance' => $distance]]]], 200);
        });

        foreach ($cases as [$radialMetres, $routeMetres, $expectedAmount]) {
            $lat = rad2deg($radialMetres / 6371000);
            $this->assertSame('outside', $coverageService->calculate($branch, $lat, 0)['coverage']);

            $quote = $quoteService->create($branch, $lat, 0);
            $this->assertSame('paid', $quote['coverage'], "Radial {$radialMetres}m / ruta {$routeMetres}m debe ser pagado");
            $this->assertSame($expectedAmount, $quote['amount'], "Radial {$radialMetres}m / ruta {$routeMetres}m debe cobrar Bs {$expectedAmount}");
            $this->assertSame($routeMetres, $quote['route_distance_m']);
            $this->assertSame('geoapify', $quote['provider']);
            $this->assertSame('delivery-2026-2', $quote['tariff_version']);
            $this->assertSame($expectedAmount, $quoteService->validate($branch, $lat, 0, $quote['token'])['amount']);
        }

        Http::assertSentCount(count($cases));
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.geoapify.com/v1/routing?')
            && $request['mode'] === 'drive'
            && $request['type'] === 'short'
            && $request['apiKey'] === 'test-key');

        // A forged 'free' quote token signed with APP_KEY under delivery-2026-2 is rejected
        $forgedFreeToken = Crypt::encryptString(json_encode([
            'company_id' => 1,
            'branch_id' => 1,
            'latitude' => number_format(0, 7, '.', ''),
            'longitude' => number_format(0, 7, '.', ''),
            'origin_latitude' => number_format(0, 7, '.', ''),
            'origin_longitude' => number_format(0, 7, '.', ''),
            'distance_m' => 0.0,
            'route_distance_m' => null,
            'coverage' => 'free',
            'amount' => '0.00',
            'provider' => 'haversine',
            'tariff_version' => 'delivery-2026-2',
            'expires_at' => now()->addMinutes(10)->timestamp,
        ], JSON_THROW_ON_ERROR));

        try {
            $quoteService->validate($branch, 0, 0, $forgedFreeToken);
            $this->fail('Ningún token con coverage=free debe aceptarse en delivery-2026-2.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('cotización venció', $e->getMessage());
        }

        // Old delivery-2026-1 signed token is rejected
        $legacyToken = Crypt::encryptString(json_encode([
            'company_id' => 1,
            'branch_id' => 1,
            'latitude' => number_format(0.01, 7, '.', ''),
            'longitude' => number_format(0, 7, '.', ''),
            'origin_latitude' => number_format(0, 7, '.', ''),
            'origin_longitude' => number_format(0, 7, '.', ''),
            'distance_m' => 1111.949,
            'route_distance_m' => 2500.0,
            'coverage' => 'paid',
            'amount' => '12.00',
            'provider' => 'geoapify',
            'tariff_version' => 'delivery-2026-1',
            'expires_at' => now()->addMinutes(10)->timestamp,
        ], JSON_THROW_ON_ERROR));

        try {
            $quoteService->validate($branch, 0.01, 0, $legacyToken);
            $this->fail('Una cotización firmada con delivery-2026-1 debe invalidarse.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('cotización venció', $e->getMessage());
        }
    }

    public function test_geoapify_failures_and_timeouts_even_within_former_800m_radius_never_offer_free_shipping_or_confirmable_quote(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba requiere SQLite en memoria.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);

        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        ProductVariant::factory()->for($product)->create(['price' => '12.00', 'is_active' => true]);

        config([
            'storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 0]],
            'storefront.delivery.routing.provider' => 'geoapify',
            'storefront.delivery.routing.api_key' => 'test-key',
        ]);

        $attempt = 0;
        Http::fake(function () use (&$attempt) {
            return match (++$attempt) {
                1 => Http::response([], 429),
                2 => Http::response(['error' => 'upstream failure'], 500),
                3 => Http::response(['features' => []], 200),
                4 => Http::response(['features' => [['properties' => ['distance' => -5]]]], 200),
                default => throw new ConnectionException('Geoapify routing timeout'),
            };
        });

        $quoteService = app(DeliveryQuoteService::class);
        foreach ([0.0, rad2deg(100 / 6371000), rad2deg(500 / 6371000), rad2deg(799 / 6371000), 0.0] as $lat) {
            try {
                $quoteService->create($branch, $lat, 0);
                $this->fail('Un fallo o timeout de Geoapify nunca debe devolver envío gratis ni cotización válida.');
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }

        // Public coverage endpoint also fails closed (HTTP 422) without token or free coverage
        $response = $this->postJson(route('storefront.delivery.coverage'), ['latitude' => 0, 'longitude' => 0]);
        $response->assertUnprocessable()
            ->assertJsonPath('message', 'No se pudo calcular la cobertura.')
            ->assertJsonMissing(['coverage' => 'free'])
            ->assertJsonMissingPath('token');
    }

    public function test_route_coverage_at_18000_metres_is_paid_and_18001_requires_consultation_without_token(): void
    {
        $branch = new Branch;
        $branch->forceFill(['id' => 1, 'company_id' => 1]);
        config([
            'storefront.delivery.branches.1:1' => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 0],
            'storefront.delivery.routing.provider' => 'geoapify',
            'storefront.delivery.routing.api_key' => 'test-key',
        ]);

        $distances = [18000.0, 18000.0004, 18001.0];
        Http::fake(function () use (&$distances) {
            $next = array_shift($distances);

            return Http::response(['features' => [['properties' => ['distance' => $next]]]], 200);
        });

        $service = app(DeliveryQuoteService::class);

        $at18km = $service->create($branch, 0.02, 0);
        $this->assertSame('paid', $at18km['coverage']);
        $this->assertSame('50.00', $at18km['amount']);
        $this->assertSame(18000.0, $at18km['route_distance_m']);
        $this->assertSame('50.00', $service->validate($branch, 0.02, 0, $at18km['token'])['amount']);

        // 18000.0004m rounds up at millimetre precision to 18000.001m -> consult
        $overMillimetre = $service->create($branch, 0.02, 0);
        $this->assertSame('consult', $overMillimetre['coverage']);
        $this->assertNull($overMillimetre['amount']);
        $this->assertSame(18000.001, $overMillimetre['route_distance_m']);
        $this->assertArrayNotHasKey('token', $overMillimetre);

        // 18001m -> consult
        $at18001m = $service->create($branch, 0.02, 0);
        $this->assertSame('consult', $at18001m['coverage']);
        $this->assertNull($at18001m['amount']);
        $this->assertSame(18001.0, $at18001m['route_distance_m']);
        $this->assertArrayNotHasKey('token', $at18001m);
    }

    public function test_store_pickup_remains_free_of_shipping_and_checkout_view_exposes_no_free_delivery_announcements(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba requiere SQLite en memoria.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $this->withoutVite();
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));

        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $variant = ProductVariant::factory()->for($product)->create(['price' => '15.00', 'is_active' => true, 'requires_preparation' => false]);
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja recojo', 'is_active' => true]);
        CashSession::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'cash_register_id' => $register->id,
            'active_cash_register_id' => $register->id,
            'opened_by' => $owner->id,
            'opening_amount' => '0.00',
            'status' => 'open',
            'opened_at' => now(),
        ]);

        config([
            'storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false,
            'storefront.delivery_payment_preparation_enabled' => true,
            'storefront.online_dynamic_qr_enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => -17.3769946, 'longitude' => -66.1771762, 'free_radius_m' => 0]],
        ]);

        Http::preventStrayRequests();

        $this->get(route('storefront.checkout'))
            ->assertOk()
            ->assertDontSee('Gratis hasta')
            ->assertDontSee('Delivery gratuito')
            ->assertDontSee('data-radius=')
            ->assertSee('tarifa mínima Bs 10.00');

        $pickupKey = (string) Str::uuid();
        $this->postJson(route('storefront.preparation.store'), [
            'idempotency_key' => $pickupKey,
            'customer_name' => 'Cliente Recojo',
            'customer_phone' => '70000000',
            'fulfillment' => 'pickup',
            'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]],
        ])->assertOk()
            ->assertJsonPath('ready', true)
            ->assertJsonPath('subtotal', '30.00')
            ->assertJsonPath('total', '30.00');

        $pickupPreparation = OnlineOrderRequest::query()->where('idempotency_key', $pickupKey)->sole();
        $this->assertSame('pickup', $pickupPreparation->fulfillment);
        $this->assertNull($pickupPreparation->delivery_amount);
        Http::assertNothingSent();
    }

    public function test_historical_free_and_paid_qrs_and_reconciliations_remain_valid_while_unissued_old_quotes_are_invalidated(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba requiere SQLite en memoria.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $customerSession = Str::random(40);
        $this->withCredentials()->withCookie(config('session.cookie'), $customerSession);

        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create();
        $product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
        $variant = ProductVariant::factory()->for($product)->create(['price' => '12.00', 'is_active' => true, 'requires_preparation' => false]);
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();

        $register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Caja delivery', 'is_active' => true]);
        $cash = CashSession::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'cash_register_id' => $register->id,
            'active_cash_register_id' => $register->id,
            'opened_by' => $owner->id,
            'opening_amount' => '0.00',
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $unit = Unit::factory()->for($company)->create();
        $stockItem = InventoryItem::query()->create([
            'company_id' => $company->id,
            'unit_id' => $unit->id,
            'product_variant_id' => $variant->id,
            'name' => 'Bebida delivery',
            'is_active' => true,
        ]);
        app(ApplyInventoryMovementAction::class)->execute(
            $company, $branch, $stockItem, InventoryMovementType::AdjustmentIn,
            '30.000', '1.000000', $owner, reason: 'Stock inicial'
        );

        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'purpose' => $purpose,
                'windows_printer_name' => 'Impresora test',
                'is_active' => true,
                'auto_print' => true,
                'copies' => 1,
                'paper_width_mm' => 80,
            ]);
        }

        app()->instance(DeliveryRouteService::class, new class extends DeliveryRouteService
        {
            public function distanceMetres(string $originLat, string $originLon, string $lat, string $lon): float
            {
                return (float) $lat === 0.0 ? 650.0 : 2500.0;
            }
        });

        $bankSetting = BankQrSetting::query()->create([
            'company_id' => $company->id,
            'active_scope' => $company->id.':company',
            'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake'],
        ]);

        config([
            'storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
            'storefront.demo_mode' => false,
            'storefront.delivery_payment_preparation_enabled' => true,
            'storefront.online_dynamic_qr_enabled' => true,
            'storefront.online_pos_conversion_enabled' => true,
            'baneco.enabled' => true,
            'baneco.observations_enabled' => true,
            'storefront.delivery.branches' => [$company->id.':'.$branch->id => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]],
            'storefront.delivery.routing.provider' => 'geoapify',
            'storefront.delivery.routing.api_key' => 'test-key',
        ]);

        $bank = new SimulatedOnlineBank;
        $bank->install();

        // 1. Both old free tokens and old delivery-2026-1 paid tokens are rejected by preparation & checkout endpoints
        $oldFreeToken = Crypt::encryptString(json_encode([
            'company_id' => (int) $company->id,
            'branch_id' => (int) $branch->id,
            'latitude' => '0.0000000',
            'longitude' => '0.0000000',
            'origin_latitude' => '0.0000000',
            'origin_longitude' => '0.0000000',
            'distance_m' => 0.0,
            'route_distance_m' => null,
            'coverage' => 'free',
            'amount' => '0.00',
            'provider' => 'haversine',
            'tariff_version' => 'delivery-2026-1',
            'expires_at' => now()->addMinutes(10)->timestamp,
        ], JSON_THROW_ON_ERROR));

        $oldPaidToken = Crypt::encryptString(json_encode([
            'company_id' => (int) $company->id,
            'branch_id' => (int) $branch->id,
            'latitude' => '0.0100000',
            'longitude' => '0.0000000',
            'origin_latitude' => '0.0000000',
            'origin_longitude' => '0.0000000',
            'distance_m' => 1111.949,
            'route_distance_m' => 2500.0,
            'coverage' => 'paid',
            'amount' => '12.00',
            'provider' => 'geoapify',
            'tariff_version' => 'delivery-2026-1',
            'expires_at' => now()->addMinutes(10)->timestamp,
        ], JSON_THROW_ON_ERROR));

        foreach ([[0.0, $oldFreeToken], [0.01, $oldPaidToken]] as [$lat, $token]) {
            $payload = [
                'idempotency_key' => (string) Str::uuid(),
                'customer_name' => 'Cliente Tarifario',
                'customer_phone' => '70000000',
                'fulfillment' => 'delivery',
                'address' => 'Av. América 123',
                'reference' => 'Portón café',
                'latitude' => $lat,
                'longitude' => 0,
                'location_confirmed' => true,
                'quote_token' => $token,
                'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]],
            ];
            $this->postJson(route('storefront.preparation.store'), $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('location_confirmed');
            config(['storefront.delivery_payment_preparation_enabled' => false]);
            $this->postJson(route('storefront.checkout.store'), $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('location_confirmed');
            config(['storefront.delivery_payment_preparation_enabled' => true]);
        }
        $this->assertDatabaseCount('online_order_requests', 0);

        // Establish browser checkout guard identity via recoverIdentity
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()->assertJsonPath('found', false);
        $guardId = (int) DB::table('online_checkout_guards')->where('company_id', $company->id)->where('branch_id', $branch->id)->sole()->id;
        app('session')->put('online_checkout_guard.'.$company->id.'.'.$branch->id, $guardId);
        app('session')->save();

        // 2. Unconfirmed manual requests (both legacy free and legacy paid) cannot convert to POS
        foreach ([
            ['coverage' => 'free', 'quote_status' => 'not_required', 'route_m' => null, 'amount' => '0.00', 'total' => '24.00', 'provider' => 'haversine'],
            ['coverage' => 'paid', 'quote_status' => 'quoted', 'route_m' => '2500.000', 'amount' => '12.00', 'total' => '36.00', 'provider' => 'geoapify'],
        ] as $legacySpec) {
            $legacyPending = OnlineOrderRequest::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'idempotency_key' => (string) Str::uuid(),
                'request_hash' => hash('sha256', 'legacy-pending-'.$legacySpec['coverage']),
                'customer_name' => 'Cliente Legacy Manual',
                'customer_phone' => '70000000',
                'fulfillment' => 'delivery',
                'status' => 'pending_confirmation',
                'subtotal' => '24.00',
                'total' => $legacySpec['total'],
                'delivery_address' => 'Av. América 123',
                'delivery_reference' => 'Portón café',
                'delivery_latitude' => '0.0000000',
                'delivery_longitude' => '0.0000000',
                'delivery_distance_m' => '0.000',
                'delivery_origin_latitude' => '0.0000000',
                'delivery_origin_longitude' => '0.0000000',
                'delivery_radius_m' => 800,
                'delivery_coverage' => $legacySpec['coverage'],
                'delivery_quote_status' => $legacySpec['quote_status'],
                'delivery_route_distance_m' => $legacySpec['route_m'],
                'delivery_amount' => $legacySpec['amount'],
                'delivery_quote_provider' => $legacySpec['provider'],
                'delivery_tariff_version' => 'delivery-2026-1',
                'delivery_quote_expires_at' => now()->addMinutes(10),
            ]);
            $legacyPending->items()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'product_variant_id' => $variant->id,
                'product_name' => $product->name,
                'variant_name' => $variant->name,
                'quantity' => 2,
                'was_promotion' => false,
                'unit_price' => '12.00',
                'subtotal' => '24.00',
            ]);
            try {
                app(ConvertOnlineOrderRequestAction::class)->execute($legacyPending, $owner);
                $this->fail('Una solicitud sin confirmar antigua no debe convertirse al POS.');
            } catch (DomainException) {
                $this->assertNull($legacyPending->fresh()->pos_order_id);
            }
        }

        // 3. Unissued preparations (both legacy free and legacy paid) are invalidated before QR emission
        foreach ([
            ['coverage' => 'free', 'quote_status' => 'not_required', 'route_m' => null, 'amount' => '0.00', 'total' => '24.00', 'provider' => 'haversine'],
            ['coverage' => 'paid', 'quote_status' => 'quoted', 'route_m' => '2500.000', 'amount' => '12.00', 'total' => '36.00', 'provider' => 'geoapify'],
        ] as $unissuedSpec) {
            $unissuedKey = (string) Str::uuid();
            $unissued = OnlineOrderRequest::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'checkout_guard_id' => $guardId,
                'preparation_cash_session_id' => $cash->id,
                'preparation_expires_at' => now()->addMinutes(15),
                'idempotency_key' => $unissuedKey,
                'request_hash' => hash('sha256', 'legacy-unissued-'.$unissuedSpec['coverage']),
                'customer_name' => 'Cliente Tarifario',
                'customer_phone' => '70000000',
                'fulfillment' => 'delivery',
                'status' => 'payment_preparation',
                'subtotal' => '24.00',
                'total' => $unissuedSpec['total'],
                'delivery_address' => 'Av. América 123',
                'delivery_reference' => 'Portón café',
                'delivery_latitude' => '0.0000000',
                'delivery_longitude' => '0.0000000',
                'delivery_distance_m' => '150.000',
                'delivery_origin_latitude' => '0.0000000',
                'delivery_origin_longitude' => '0.0000000',
                'delivery_radius_m' => 800,
                'delivery_coverage' => $unissuedSpec['coverage'],
                'delivery_quote_status' => $unissuedSpec['quote_status'],
                'delivery_route_distance_m' => $unissuedSpec['route_m'],
                'delivery_amount' => $unissuedSpec['amount'],
                'delivery_quote_provider' => $unissuedSpec['provider'],
                'delivery_tariff_version' => 'delivery-2026-1',
                'delivery_quote_expires_at' => now()->addMinutes(10),
            ]);
            $unissued->items()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'product_variant_id' => $variant->id,
                'product_name' => $product->name,
                'variant_name' => $variant->name,
                'quantity' => 2,
                'was_promotion' => false,
                'unit_price' => '12.00',
                'subtotal' => '24.00',
            ]);
            app(OnlineCommercialVersion::class)->capture($unissued->fresh());

            $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $unissuedKey])->assertUnprocessable();
            $this->assertSame('preparation_invalidated', $unissued->fresh()->status);
            $this->assertSame(0, $bank->generations);
        }

        // 4. Historical QR previously emitted WITH FREE DELIVERY (Bs 0.00 delivery, Bs 24.00 total) is recovered and confirmed!
        $systemActor = app(OnlineSystemIdentityService::class)->forBranch($company, $branch);
        $freeIssuedKey = (string) Str::uuid();
        $freeIssuedReq = OnlineOrderRequest::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'checkout_guard_id' => $guardId,
            'preparation_cash_session_id' => $cash->id,
            'preparation_expires_at' => now()->addMinutes(15),
            'idempotency_key' => $freeIssuedKey,
            'request_hash' => hash('sha256', 'historical-free-issued-qr'),
            'customer_name' => 'Cliente Histórico Gratis',
            'customer_phone' => '70000000',
            'fulfillment' => 'delivery',
            'status' => 'payment_preparation',
            'subtotal' => '24.00',
            'total' => '24.00',
            'delivery_address' => 'Calle Cercana 10',
            'delivery_reference' => 'Puerta roja',
            'delivery_latitude' => number_format(rad2deg(300 / 6371000), 7, '.', ''),
            'delivery_longitude' => '0.0000000',
            'delivery_distance_m' => '300.000',
            'delivery_origin_latitude' => '0.0000000',
            'delivery_origin_longitude' => '0.0000000',
            'delivery_radius_m' => 800,
            'delivery_coverage' => 'free',
            'delivery_quote_status' => 'not_required',
            'delivery_route_distance_m' => null,
            'delivery_amount' => '0.00',
            'delivery_quote_provider' => 'haversine',
            'delivery_tariff_version' => 'delivery-2026-1',
            'delivery_quote_expires_at' => now()->addMinutes(10),
        ]);
        $freeIssuedLine = $freeIssuedReq->items()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_variant_id' => $variant->id,
            'product_name' => $product->name,
            'variant_name' => $variant->name,
            'quantity' => 2,
            'was_promotion' => false,
            'unit_price' => '12.00',
            'subtotal' => '24.00',
        ]);
        app(OnlineCommercialVersion::class)->capture($freeIssuedReq->fresh());

        $freeIssuedOrder = app(CreateTakeawayOrderAction::class)->execute($company, $branch, $owner, [
            'customer_name' => 'Cliente Histórico Gratis',
            'customer_phone' => '70000000',
            'notes' => 'Delivery. Dirección: Calle Cercana 10.',
        ]);
        $freeIssuedOrderItem = app(AddOrderItemAction::class)->execute($freeIssuedOrder, $variant, 2, $owner);
        $freeIssuedOrder->update(['created_by' => $systemActor->id]);
        $freeIssuedOrderItem->update([
            'created_by' => $systemActor->id,
            'configuration_snapshot' => [
                'online_request' => [
                    'request_id' => $freeIssuedReq->id,
                    'item_id' => $freeIssuedLine->id,
                    'product_name' => $freeIssuedLine->product_name,
                    'variant_name' => $freeIssuedLine->variant_name,
                    'unit_price' => '12.00',
                    'converted_by' => $systemActor->id,
                ],
            ],
        ]);
        $freeOpId = DB::table('online_qr_operations')->insertGetId([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'online_order_request_id' => $freeIssuedReq->id,
            'pos_order_id' => $freeIssuedOrder->id,
            'cash_session_id' => $cash->id,
            'original_cashier_id' => $owner->id,
            'system_user_id' => $systemActor->id,
            'status' => 'pending_emission',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $freeIntent = DynamicQrIntent::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'order_id' => $freeIssuedOrder->id,
            'active_order_id' => $freeIssuedOrder->id,
            'active_checkout_guard_id' => $guardId,
            'cash_session_id' => $cash->id,
            'user_id' => $systemActor->id,
            'bank_qr_setting_id' => $bankSetting->id,
            'amount' => '24.00',
            'currency' => 'BOB',
            'commercial_reference' => '2612291200001001',
            'idempotency_key' => 'online:'.$freeOpId,
            'bank_qr_id' => 'bank-free-historical-1',
            'qr_image' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=',
            'status' => DynamicQrStatus::Pending,
            'generation_phase' => DynamicQrGenerationPhase::Generated->value,
            'expires_at' => now()->addHours(6),
        ]);
        DB::table('online_qr_operations')->where('id', $freeOpId)->update(['dynamic_qr_intent_id' => $freeIntent->id]);
        $freeIssuedReq->update(['pos_order_id' => $freeIssuedOrder->id]);

        $this->travel(11)->minutes();

        $this->postJson(route('storefront.checkout.identity.recover'))
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('idempotency_key', $freeIssuedKey)
            ->assertJsonPath('bank_review', true);
        $this->postJson(route('storefront.preparation.resolve'), ['idempotency_key' => $freeIssuedKey])
            ->assertOk()
            ->assertJsonPath('ready', true)
            ->assertJsonPath('total', '24.00');
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $freeIssuedKey])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('amount', '24.00');
        $this->assertSame(0, $bank->generations);
        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $freeIssuedKey])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('amount', '24.00')
            ->assertJsonPath('delivery_amount', '0.00');

        // Confirm payment of historical free-delivery QR
        $bank->paidQr = true;
        $bank->paidBankId = 'bank-free-historical-1';
        $bank->transactionId = 'tx-free-historical-1';
        $bank->paymentAmount = '24.00';
        app(DynamicQrAction::class)->check($freeIntent->fresh());

        $this->assertSame('paid', $freeIntent->fresh()->status->value);
        $this->assertSame('paid', $freeIssuedReq->fresh()->status);
        $this->assertSame(OrderStatus::Paid, $freeIssuedOrder->fresh()->status);
        $this->assertSame('24.00', $freeIssuedOrder->fresh()->total);
        $this->assertDatabaseHas('payments', ['order_id' => $freeIssuedOrder->id, 'amount' => '24.00', 'status' => 'completed']);
        $this->assertDatabaseMissing('order_delivery_charges', ['order_id' => $freeIssuedOrder->id]);

        $this->postJson(route('storefront.preparation.qr.status'), ['idempotency_key' => $freeIssuedKey])
            ->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('amount', '24.00')
            ->assertJsonPath('fulfillment', 'delivery');

        // 5. Historical free-delivery QR pending reconciliation (closed cash session) remains reconcilable without errors
        $closedCash = CashSession::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'cash_register_id' => $register->id,
            'active_cash_register_id' => null,
            'opened_by' => $owner->id,
            'opening_amount' => '0.00',
            'status' => 'closed',
            'opened_at' => now()->subHours(5),
            'closed_at' => now()->subHour(),
        ]);
        $reconcileGuardId = DB::table('online_checkout_guards')->insertGetId([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'session_digest' => hash('sha256', 'other-customer-session'),
            'public_id' => (string) Str::uuid(),
            'capability_hash' => hash('sha256', 'other-customer-reconciliation-guard'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reconcileReq = OnlineOrderRequest::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'checkout_guard_id' => $reconcileGuardId,
            'preparation_cash_session_id' => $closedCash->id,
            'preparation_expires_at' => now()->subHour(),
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'historical-free-reconciliation'),
            'customer_name' => 'Cliente Conciliación Gratis',
            'customer_phone' => '70000001',
            'fulfillment' => 'delivery',
            'status' => 'payment_preparation',
            'subtotal' => '24.00',
            'total' => '24.00',
            'delivery_address' => 'Calle Conciliación 50',
            'delivery_reference' => 'Portón blanco',
            'delivery_latitude' => '0.0000000',
            'delivery_longitude' => '0.0000000',
            'delivery_distance_m' => '0.000',
            'delivery_origin_latitude' => '0.0000000',
            'delivery_origin_longitude' => '0.0000000',
            'delivery_radius_m' => 800,
            'delivery_coverage' => 'free',
            'delivery_quote_status' => 'not_required',
            'delivery_route_distance_m' => null,
            'delivery_amount' => '0.00',
            'delivery_quote_provider' => 'haversine',
            'delivery_tariff_version' => 'delivery-2026-1',
            'delivery_quote_expires_at' => now()->subHours(2),
        ]);
        $reconcileLine = $reconcileReq->items()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_variant_id' => $variant->id,
            'product_name' => $product->name,
            'variant_name' => $variant->name,
            'quantity' => 2,
            'was_promotion' => false,
            'unit_price' => '12.00',
            'subtotal' => '24.00',
        ]);
        app(OnlineCommercialVersion::class)->capture($reconcileReq->fresh());
        $reconcileOrder = app(CreateTakeawayOrderAction::class)->execute($company, $branch, $owner, [
            'customer_name' => 'Cliente Conciliación Gratis',
            'customer_phone' => '70000001',
        ]);
        $reconcileOrderItem = app(AddOrderItemAction::class)->execute($reconcileOrder, $variant, 2, $owner);
        $reconcileOrder->update(['created_by' => $systemActor->id]);
        $reconcileOrderItem->update([
            'created_by' => $systemActor->id,
            'configuration_snapshot' => [
                'online_request' => [
                    'request_id' => $reconcileReq->id,
                    'item_id' => $reconcileLine->id,
                    'product_name' => $reconcileLine->product_name,
                    'variant_name' => $reconcileLine->variant_name,
                    'unit_price' => '12.00',
                    'converted_by' => $systemActor->id,
                ],
            ],
        ]);
        $reconcileOpId = DB::table('online_qr_operations')->insertGetId([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'online_order_request_id' => $reconcileReq->id,
            'pos_order_id' => $reconcileOrder->id,
            'cash_session_id' => $closedCash->id,
            'original_cashier_id' => $owner->id,
            'system_user_id' => $systemActor->id,
            'status' => 'pending_emission',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reconcileIntent = DynamicQrIntent::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'order_id' => $reconcileOrder->id,
            'active_order_id' => $reconcileOrder->id,
            'active_checkout_guard_id' => $reconcileGuardId,
            'cash_session_id' => $closedCash->id,
            'user_id' => $systemActor->id,
            'bank_qr_setting_id' => $bankSetting->id,
            'amount' => '24.00',
            'currency' => 'BOB',
            'commercial_reference' => '2612291200001002',
            'idempotency_key' => 'online:'.$reconcileOpId,
            'bank_qr_id' => 'bank-free-reconcile-1',
            'qr_image' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=',
            'status' => DynamicQrStatus::Pending,
            'generation_phase' => DynamicQrGenerationPhase::Generated->value,
            'expires_at' => now()->addHours(2),
        ]);
        DB::table('online_qr_operations')->where('id', $reconcileOpId)->update(['dynamic_qr_intent_id' => $reconcileIntent->id]);
        $reconcileReq->update(['pos_order_id' => $reconcileOrder->id]);

        $bank->paidBankId = 'bank-free-reconcile-1';
        $bank->transactionId = 'tx-free-reconcile-1';
        $bank->paymentAmount = '24.00';
        app(DynamicQrAction::class)->check($reconcileIntent->fresh());
        $this->assertSame('reconciliation_required', $reconcileIntent->fresh()->status->value);
        $this->assertSame('cash_session_closed', $reconcileIntent->fresh()->issue_code);

        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $this->post(route('online-orders.closed-payment-resolution', $reconcileReq->id), [
            'resolution' => 'accounting',
            'reason' => 'Regularización contable de pedido histórico gratis',
            'evidence' => 'Extracto bancario verificado #001',
            'confirmed' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('online-orders.qr-disposition', $reconcileReq->id), [
            'disposition' => 'accounting',
            'amount' => '24.00',
            'action_date' => now()->toDateString(),
            'reason' => 'Disposición contable pedido histórico gratis',
            'evidence' => 'Extracto bancario verificado #001',
            'confirmed' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('online-orders.qr-delivery', $reconcileReq->id), [
            'action_date' => now()->toDateString(),
            'reason' => 'Entrega física completada al cliente',
            'evidence' => 'Conformidad de entrega #001',
            'confirmed' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('consumed', DB::table('inventory_reservations')->where('order_id', $reconcileOrder->id)->value('status'));

        // 6. Consecutive new delivery order from the same customer at (0, 0) now charges minimum Bs 10.00 (total Bs 34.00)
        auth()->logout();
        $this->withCredentials()->withCookie(config('session.cookie'), $customerSession);
        app('session')->put('online_checkout_guard.'.$company->id.'.'.$branch->id, $guardId);
        app('session')->save();

        $freshNearQuote = $this->postJson(route('storefront.delivery.coverage'), ['latitude' => 0, 'longitude' => 0])
            ->assertOk()
            ->assertJsonPath('coverage', 'paid')
            ->assertJsonPath('amount', '10.00')
            ->assertJsonPath('tariff_version', 'delivery-2026-2')
            ->json();

        $consecutiveKey = (string) Str::uuid();
        $this->postJson(route('storefront.preparation.store'), [
            'idempotency_key' => $consecutiveKey,
            'customer_name' => 'Cliente Histórico Gratis',
            'customer_phone' => '70000000',
            'fulfillment' => 'delivery',
            'address' => 'Calle Cercana 10',
            'reference' => 'Puerta roja',
            'latitude' => 0,
            'longitude' => 0,
            'location_confirmed' => true,
            'quote_token' => $freshNearQuote['token'],
            'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('total', '34.00');

        // Historical paid order remains untouched at Bs 24.00
        $this->assertSame('24.00', $freeIssuedOrder->fresh()->total);
        $this->assertSame(OrderStatus::Paid, $freeIssuedOrder->fresh()->status);
    }
}
