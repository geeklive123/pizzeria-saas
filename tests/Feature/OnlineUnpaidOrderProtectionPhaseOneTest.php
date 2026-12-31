<?php

namespace Tests\Feature;

use App\Actions\AddOrderItemAction;
use App\Actions\ApplyInventoryMovementAction;
use App\Actions\CancelKitchenDispatchAction;
use App\Actions\CancelOrderAction;
use App\Actions\ConfirmOnlineQrDeliveryAction;
use App\Actions\ConsumeInventoryReservationAction;
use App\Actions\CreateTakeawayOrderAction;
use App\Actions\DispatchOrderToKitchenAction;
use App\Actions\DispatchOrderToKitchenWithPrintingAction;
use App\Actions\DynamicQrAction;
use App\Actions\OpenCashSessionAction;
use App\Actions\OpenTableOrderAction;
use App\Actions\PrintOrderTicketAction;
use App\Actions\RegisterMixedPaymentAction;
use App\Actions\RegisterPaymentAction;
use App\Actions\ResolveOnlineQrDispositionAction;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\KitchenDispatchStatus;
use App\Enums\MembershipRole;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PrintAttemptStatus;
use App\Enums\PrinterPurpose;
use App\Enums\ProductType;
use App\Enums\TableChargeMode;
use App\Models\BankQrSetting;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Company;
use App\Models\DynamicQrIntent;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\KitchenDispatch;
use App\Models\Membership;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\PrintAgent;
use App\Models\PrintAttempt;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RestaurantTable;
use App\Models\Unit;
use App\Models\User;
use App\Services\AuditedOnlineDeliveryContext;
use App\Services\DeliveryQuoteService;
use App\Services\DeliveryRouteService;
use App\Services\PrintAgentQueueService;
use App\Services\ThermalPrintingService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SimulatedOnlineBank;
use Tests\TestCase;

class OnlineUnpaidOrderProtectionPhaseOneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba exige SQLite en memoria.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $this->withoutVite();
        config()->set('thermal-printing.agent.require_https', false);
        config()->set('thermal-printing.agent.retry_delay_seconds', 1);
    }

    public function test_unpaid_online_qr_order_cannot_be_dispatched_consumed_paid_in_cash_or_printed_from_pos(): void
    {
        $f = $this->onlineFixture();
        $customerSession = Str::random(40);
        $key = (string) Str::uuid();
        $quote = app(DeliveryQuoteService::class)->create($f['branch'], -17.3769946, -66.1771762);

        $payload = [
            'idempotency_key' => $key,
            'customer_name' => 'Cliente Incidente WEB-000010',
            'customer_phone' => '70012345',
            'fulfillment' => 'delivery',
            'address' => 'Av. América 123',
            'reference' => 'Portón negro',
            'latitude' => -17.3769946,
            'longitude' => -66.1771762,
            'location_confirmed' => true,
            'quote_token' => $quote['token'],
            'items' => [['variant_ulid' => $f['variant']->ulid, 'quantity' => 2]],
        ];

        $this->withCredentials()->withCookie(config('session.cookie'), $customerSession);
        $this->postJson(route('storefront.preparation.store'), $payload)->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('amount', '105.00');

        $onlineRequest = OnlineOrderRequest::query()->where('idempotency_key', $key)->sole();
        $order = Order::query()->findOrFail($onlineRequest->pos_order_id);
        $intent = DynamicQrIntent::query()->where('order_id', $order->id)->sole();
        $item = $order->items()->sole();

        // 1. Excluded from POS open orders list and "Abrir orden POS" hidden while unpaid.
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->get(route('orders.index'))
            ->assertOk()
            ->assertDontSee('Cliente Incidente WEB-000010');

        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->get(route('online-orders.show', $onlineRequest->id))
            ->assertOk()
            ->assertDontSee('Abrir orden POS');

        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->get(route('orders.show', $order->ulid))
            ->assertOk()
            ->assertSee('Pedido de tienda online pendiente de pago QR')
            ->assertDontSee('Cobrar y enviar');

        // 2. HTTP POST /orders/{order}/dispatch rejected for Cashier and Owner (with or without discount).
        foreach ([$f['cashier'], $f['owner']] as $actor) {
            $this->actingInBranch($actor, $f['company'], $f['branch'])
                ->post(route('orders.dispatch', $order->ulid), [])
                ->assertSessionHasErrors('order');

            $this->actingInBranch($actor, $f['company'], $f['branch'])
                ->post(route('orders.dispatch', $order->ulid), ['discount_percentage' => '10'])
                ->assertSessionHasErrors('order');
        }

        // 3. Direct Action invocations also fail closed inside transactions.
        $this->assertThrowsDomain(fn () => app(DispatchOrderToKitchenWithPrintingAction::class)->execute($order->fresh(), $f['cashier']));
        $this->assertThrowsDomain(fn () => app(DispatchOrderToKitchenAction::class)->execute($order->fresh(), $f['owner'], null, true));
        $this->assertThrowsDomain(fn () => app(ConsumeInventoryReservationAction::class)->execute($item->fresh(), $f['owner']));
        $this->assertThrowsDomain(fn () => app(RegisterPaymentAction::class)->execute(
            $order->fresh(),
            $f['cashSession'],
            PaymentMethod::Cash,
            '105.00',
            $f['cashier'],
            'pos-cash-bypass',
            '105.00',
        ));
        $this->assertThrowsDomain(fn () => app(RegisterMixedPaymentAction::class)->execute(
            $order->fresh(),
            $f['cashSession'],
            '50.00',
            $f['cashier'],
            'pos-mixed-bypass',
            '50.00',
        ));
        $this->assertThrowsDomain(fn () => app(PrintOrderTicketAction::class)->execute($order->fresh(), $f['cashier']));
        $this->assertThrowsDomain(fn () => app(ThermalPrintingService::class)->kitchenOrder($order->fresh(), $f['owner']));
        $this->assertThrowsDomain(fn () => app(ThermalPrintingService::class)->ticket($order->fresh(), $f['owner'], false));

        // 4. POS Dynamic QR cancellation endpoint blocked so it cannot orphan reservations.
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->postJson(route('orders.dynamic-qr.cancel', [$order->ulid, $intent->ulid]))
            ->assertStatus(422);

        // 5. Verify zero side effects occurred.
        $order->refresh();
        $item->refresh();
        $intent->refresh();
        $this->assertNull($order->operational_number);
        $this->assertSame(OrderStatus::Open, $order->status);
        $this->assertSame(OrderItemStatus::Draft, $item->status);
        $this->assertSame(0, KitchenDispatch::query()->count());
        $this->assertSame(0, InventoryMovement::query()->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertSame(InventoryReservationStatus::Reserved, InventoryReservation::query()->where('order_id', $order->id)->sole()->status);
        $this->assertSame(0, PrintAttempt::query()->count());
        $this->assertSame('pending', $intent->status->value);
        $this->assertSame($order->id, $intent->active_order_id);

        $this->actingInBranch($f['owner'], $f['company'], $f['branch'])
            ->get(route('kitchen.index'))
            ->assertOk()
            ->assertDontSee('Cliente Incidente WEB-000010');

        // 6. Once bank confirms payment (statusQR = 1), official settlement dispatches, consumes, and prints once.
        $f['bank']->paidQr = true;
        $f['bank']->paymentAmount = '105.00';
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
        app(DynamicQrAction::class)->check($intent->fresh());

        $order->refresh();
        $onlineRequest->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame('paid', $onlineRequest->status);
        $this->assertNotNull($order->operational_number);
        $this->assertSame(1, KitchenDispatch::query()->count());
        $this->assertSame(1, InventoryMovement::query()->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertSame(InventoryReservationStatus::Consumed, InventoryReservation::query()->where('order_id', $order->id)->sole()->status);
        $this->assertDatabaseHas('print_attempts', ['order_id' => $order->id, 'purpose' => PrinterPurpose::Kitchen->value]);
        $this->assertDatabaseHas('print_attempts', ['order_id' => $order->id, 'purpose' => PrinterPurpose::CustomerTicket->value]);

        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->get(route('online-orders.show', $onlineRequest->id))
            ->assertOk()
            ->assertSee('Abrir orden POS');
    }

    public function test_traditional_pos_takeaway_and_dine_in_preserve_consumption_before_payment_and_printing(): void
    {
        $f = $this->onlineFixture();

        // Walk-in POS Takeaway order: consumes and prints immediately on dispatch before payment.
        $takeaway = app(CreateTakeawayOrderAction::class)->execute($f['company'], $f['branch'], $f['cashier'], [
            'customer_name' => 'Cliente Mostrador POS',
        ]);
        app(AddOrderItemAction::class)->execute($takeaway, $f['variant'], 1, $f['cashier']);

        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Cliente Mostrador POS');

        $result = app(DispatchOrderToKitchenWithPrintingAction::class)->execute($takeaway, $f['cashier']);
        $this->assertNotNull($result->dispatch);
        $this->assertSame(KitchenDispatchStatus::AwaitingPayment, $result->dispatch->status);
        $this->assertNotNull($result->dispatch->released_at);
        $this->assertSame(1, InventoryMovement::query()->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertSame(1, $result->dispatch->printAttempts()->where('purpose', PrinterPurpose::Kitchen->value)->count());

        // Dine-in order: dispatches and queues kitchen print without prior payment.
        $table = RestaurantTable::factory()->for($f['branch'])->create([
            'company_id' => $f['company']->id,
            'name' => 'Mesa 5',
        ]);
        $dineIn = app(OpenTableOrderAction::class)->execute(
            $f['company'],
            $f['branch'],
            $table,
            $f['cashier'],
            'Mesa 5',
            TableChargeMode::AtEnd,
        );
        app(AddOrderItemAction::class)->execute($dineIn, $f['variant'], 1, $f['cashier']);
        $dineInResult = app(DispatchOrderToKitchenWithPrintingAction::class)->execute($dineIn, $f['cashier']);
        $this->assertSame(KitchenDispatchStatus::Released, $dineInResult->dispatch->status);
        $this->assertSame(2, InventoryMovement::query()->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertSame(1, $dineInResult->dispatch->printAttempts()->where('purpose', PrinterPurpose::Kitchen->value)->count());
    }

    public function test_print_queue_blocks_and_invalidates_obsolete_jobs_from_cancelled_dispatches_cancelled_orders_and_unpaid_online_orders(): void
    {
        $f = $this->onlineFixture();
        $agent = PrintAgent::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'name' => 'Agente Cocina',
            'token_hash' => hash('sha256', Str::random(64)),
            'is_active' => true,
        ]);
        $queue = app(PrintAgentQueueService::class);

        // A. Dine-in dispatch cancelled before claim -> must NOT be claimed by agent.
        $table = RestaurantTable::factory()->for($f['branch'])->create(['company_id' => $f['company']->id, 'name' => 'Mesa Cancelada']);
        $dineIn = app(OpenTableOrderAction::class)->execute(
            $f['company'],
            $f['branch'],
            $table,
            $f['owner'],
            null,
            TableChargeMode::AtEnd,
        );
        app(AddOrderItemAction::class)->execute($dineIn, $f['variant'], 1, $f['owner']);
        $dineInDispatch = app(DispatchOrderToKitchenWithPrintingAction::class)->execute($dineIn, $f['owner'])->dispatch;
        app(CancelKitchenDispatchAction::class)->execute($dineInDispatch, $f['owner'], 'Cliente canceló tanda');

        $this->assertNull($queue->claim($agent));

        // B. Order-level pending print attempts invalidated on CancelOrderAction.
        $walkIn = app(CreateTakeawayOrderAction::class)->execute($f['company'], $f['branch'], $f['owner'], ['customer_name' => 'Anulado']);
        app(AddOrderItemAction::class)->execute($walkIn, $f['variant'], 1, $f['owner']);
        $orderLevelAttempt = PrintAttempt::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'order_id' => $walkIn->id,
            'purpose' => PrinterPurpose::CustomerTicket,
            'windows_printer_name' => 'Caja',
            'copies' => 1,
            'status' => PrintAttemptStatus::Pending,
            'attempted_at' => now(),
            'available_at' => now(),
            'idempotency_key' => 'test:order-cancelled:'.Str::ulid(),
            'document_payload' => base64_encode('obsolete-ticket'),
        ]);
        app(CancelOrderAction::class)->execute($walkIn, $f['owner'], 'Cliente se retiró');
        $orderLevelAttempt->refresh();
        $this->assertSame(PrintAttemptStatus::Failed, $orderLevelAttempt->status);
        $this->assertNull($orderLevelAttempt->available_at);
        $this->assertNull($queue->claim($agent));

        // C. Claimed job that fails after dispatch cancellation is NOT re-queued for retry.
        $tableTwo = RestaurantTable::factory()->for($f['branch'])->create(['company_id' => $f['company']->id, 'name' => 'Mesa En Vuelo']);
        $inFlightOrder = app(OpenTableOrderAction::class)->execute(
            $f['company'],
            $f['branch'],
            $tableTwo,
            $f['owner'],
            null,
            TableChargeMode::AtEnd,
        );
        app(AddOrderItemAction::class)->execute($inFlightOrder, $f['variant'], 1, $f['owner']);
        $inFlightDispatch = app(DispatchOrderToKitchenWithPrintingAction::class)->execute($inFlightOrder, $f['owner'])->dispatch;
        $claimed = $queue->claim($agent);
        $this->assertNotNull($claimed);

        app(CancelKitchenDispatchAction::class)->execute($inFlightDispatch, $f['owner'], 'Anulada mientras imprimía');
        $afterFail = $queue->failed($agent, $claimed['job']->ulid, $claimed['claim_token'], 'Sin papel');
        $this->assertSame(PrintAttemptStatus::Failed, $afterFail->status);
        $this->assertNull($afterFail->available_at);
        $this->travel(5)->seconds();
        $this->assertNull($queue->claim($agent));

        // D. Rogue print attempt attached to an unpaid online QR order is never claimed.
        $customerSession = Str::random(40);
        $key = (string) Str::uuid();
        $quote = app(DeliveryQuoteService::class)->create($f['branch'], -17.3769946, -66.1771762);
        $this->withCredentials()->withCookie(config('session.cookie'), $customerSession);
        $this->postJson(route('storefront.preparation.store'), [
            'idempotency_key' => $key,
            'customer_name' => 'Online Sin Pago',
            'customer_phone' => '70099999',
            'fulfillment' => 'delivery',
            'address' => 'Calle 1',
            'reference' => 'Casa',
            'latitude' => -17.3769946,
            'longitude' => -66.1771762,
            'location_confirmed' => true,
            'quote_token' => $quote['token'],
            'items' => [['variant_ulid' => $f['variant']->ulid, 'quantity' => 1]],
        ])->assertOk();
        $this->postJson(route('storefront.preparation.order'), ['idempotency_key' => $key])->assertOk();
        $onlinePosOrder = Order::query()->where('customer_name', 'Online Sin Pago')->sole();

        PrintAttempt::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'order_id' => $onlinePosOrder->id,
            'purpose' => PrinterPurpose::Kitchen,
            'windows_printer_name' => 'Cocina',
            'copies' => 1,
            'status' => PrintAttemptStatus::Pending,
            'attempted_at' => now(),
            'available_at' => now(),
            'idempotency_key' => 'test:rogue-online:'.Str::ulid(),
            'document_payload' => base64_encode('rogue-online-kitchen'),
        ]);

        $this->assertNull($queue->claim($agent));
    }

    public function test_audited_online_delivery_context_cannot_be_forged_and_requires_verified_reconciliation_disposition_inside_transaction(): void
    {
        $reflection = new \ReflectionClass(AuditedOnlineDeliveryContext::class);
        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->getConstructor()?->isPrivate() ?? false);

        $f = $this->onlineFixture();
        $customerSession = Str::random(40);
        $key = (string) Str::uuid();
        $quote = app(DeliveryQuoteService::class)->create($f['branch'], -17.3769946, -66.1771762);

        $this->withCredentials()->withCookie(config('session.cookie'), $customerSession);
        $this->postJson(route('storefront.preparation.store'), [
            'idempotency_key' => $key,
            'customer_name' => 'Cliente Disposición Auditada',
            'customer_phone' => '70088877',
            'fulfillment' => 'delivery',
            'address' => 'Calle Auditada 45',
            'reference' => 'Esquina',
            'latitude' => -17.3769946,
            'longitude' => -66.1771762,
            'location_confirmed' => true,
            'quote_token' => $quote['token'],
            'items' => [['variant_ulid' => $f['variant']->ulid, 'quantity' => 2]],
        ])->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])->assertOk();

        $onlineRequest = OnlineOrderRequest::query()->where('idempotency_key', $key)->sole();
        $order = Order::query()->findOrFail($onlineRequest->pos_order_id);
        $intent = DynamicQrIntent::query()->where('order_id', $order->id)->sole();
        $item = $order->items()->sole();

        // 1. Cannot construct outside an active DB transaction.
        $this->assertThrowsDomain(fn () => AuditedOnlineDeliveryContext::fromVerifiedDisposition(
            $onlineRequest,
            $order,
            $intent,
            $f['owner'],
        ));

        // 2. Cannot construct inside a DB transaction while QR is still unpaid / without reconciliation disposition.
        $this->assertThrowsDomain(fn () => DB::transaction(fn () => AuditedOnlineDeliveryContext::fromVerifiedDisposition(
            $onlineRequest,
            $order,
            $intent,
            $f['owner'],
        )));

        // 3. Move to real late/closed-cash reconciliation_required (statusQR = 1 on closed cash session).
        $f['cashSession']->update(['status' => 'closed', 'active_cash_register_id' => null, 'closed_at' => now()]);
        $f['bank']->paidQr = true;
        $f['bank']->paymentAmount = '105.00';
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => null]);
        app(DynamicQrAction::class)->check($intent->fresh());
        $intent->refresh();
        $this->assertSame('reconciliation_required', $intent->status->value);
        $this->assertSame('cash_session_closed', $intent->issue_code);

        // Still rejected before an Owner/Admin disposition exists!
        $this->assertThrowsDomain(fn () => DB::transaction(fn () => AuditedOnlineDeliveryContext::fromVerifiedDisposition(
            $onlineRequest->fresh(),
            $order->fresh(),
            $intent->fresh(),
            $f['owner'],
        )));

        // 4. Register official Owner accounting disposition, then verify Cashier still cannot forge AuditedOnlineDeliveryContext.
        app(ResolveOnlineQrDispositionAction::class)->execute($onlineRequest->fresh(), $f['owner'], [
            'disposition' => 'accounting',
            'amount' => '105.00',
            'action_date' => now()->toDateString(),
            'reason' => 'Regularización contable de pago tardío verificada',
            'evidence' => 'Extracto Banco Económico #TX-105',
            'confirmed' => '1',
        ]);

        $this->assertThrowsDomain(fn () => DB::transaction(fn () => AuditedOnlineDeliveryContext::fromVerifiedDisposition(
            $onlineRequest->fresh(),
            $order->fresh(),
            $intent->fresh(),
            $f['cashier'],
        )));

        // 5. Token bound to this order cannot be replayed against another online order.
        $secondKey = (string) Str::uuid();
        $secondCash = app(OpenCashSessionAction::class)->execute(
            CashRegister::query()->where('company_id', $f['company']->id)->firstOrFail(),
            '50.00',
            $f['cashier'],
        );
        $this->assertNotNull($secondCash);
        $secondQuote = app(DeliveryQuoteService::class)->create($f['branch'], -17.3769946, -66.1771762);
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        $this->postJson(route('storefront.preparation.store'), [
            'idempotency_key' => $secondKey,
            'customer_name' => 'Segundo Pedido Impago',
            'customer_phone' => '70066655',
            'fulfillment' => 'delivery',
            'address' => 'Calle 2',
            'reference' => 'Puerta azul',
            'latitude' => -17.3769946,
            'longitude' => -66.1771762,
            'location_confirmed' => true,
            'quote_token' => $secondQuote['token'],
            'items' => [['variant_ulid' => $f['variant']->ulid, 'quantity' => 1]],
        ])->assertOk();
        $this->postJson(route('storefront.preparation.order'), ['idempotency_key' => $secondKey])->assertOk();
        $otherOrder = Order::query()->where('customer_name', 'Segundo Pedido Impago')->sole();
        $otherItem = $otherOrder->items()->sole();

        $this->assertThrowsDomain(function () use ($onlineRequest, $order, $intent, $f, $otherItem): void {
            DB::transaction(function () use ($onlineRequest, $order, $intent, $f, $otherItem): void {
                $ctx = AuditedOnlineDeliveryContext::fromVerifiedDisposition(
                    $onlineRequest->fresh(),
                    $order->fresh(),
                    $intent->fresh(),
                    $f['owner'],
                );
                app(ConsumeInventoryReservationAction::class)->execute($otherItem, $f['owner'], auditedDelivery: $ctx);
            });
        });

        // 6. Official ConfirmOnlineQrDeliveryAction succeeds once for the verified order and cannot be replayed for a different outcome.
        app(ConfirmOnlineQrDeliveryAction::class)->execute($onlineRequest->fresh(), $f['owner'], [
            'action_date' => now()->toDateString(),
            'reason' => 'Pedido entregado al cliente tras verificar abono bancario',
            'evidence' => 'Comprobante de entrega firmado #ENT-01',
            'confirmed' => '1',
        ]);

        $this->assertSame(InventoryReservationStatus::Consumed, InventoryReservation::query()->where('order_id', $order->id)->sole()->status);
        $this->assertSame(InventoryReservationStatus::Reserved, InventoryReservation::query()->where('order_id', $otherOrder->id)->sole()->status);
        $this->assertSame(0, DB::table('payments')->where('order_id', $order->id)->count());
        $this->assertNotNull($item->fresh());
    }

    /** @return array<string, mixed> */
    private function onlineFixture(): array
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create(['is_active' => true]);
        $product = Product::factory()->for($category)->create([
            'company_id' => $company->id,
            'type' => ProductType::Beverage,
            'name' => 'Producto Preparado Especial',
            'is_active' => true,
        ]);
        $variant = ProductVariant::factory()->for($product)->create([
            'company_id' => $company->id,
            'name' => 'Mediana',
            'price' => '47.50',
            'is_active' => true,
            'requires_preparation' => true,
        ]);

        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();

        $cashier = User::factory()->create();
        Membership::factory()->for($company)->for($cashier)->create(['role' => MembershipRole::Cashier]);

        $register = CashRegister::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'name' => 'Caja Principal',
            'is_active' => true,
        ]);
        $cashSession = app(OpenCashSessionAction::class)->execute($register, '100.00', $cashier);

        $unit = Unit::factory()->for($company)->create();
        $stockItem = InventoryItem::query()->create([
            'company_id' => $company->id,
            'unit_id' => $unit->id,
            'product_variant_id' => $variant->id,
            'name' => 'Base Pizza Mediana',
            'is_active' => true,
        ]);
        app(ApplyInventoryMovementAction::class)->execute(
            $company,
            $branch,
            $stockItem,
            InventoryMovementType::AdjustmentIn,
            '20.000',
            '15.000000',
            $owner,
            reason: 'Stock inicial Fase 1',
        );

        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'purpose' => $purpose,
                'windows_printer_name' => 'Epson '.$purpose->value,
                'is_active' => true,
                'auto_print' => true,
                'copies' => 1,
                'paper_width_mm' => 80,
            ]);
        }

        BankQrSetting::query()->create([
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
            'storefront.online_real_bank_enabled' => true,
            'baneco.enabled' => true,
            'baneco.observations_enabled' => true,
            'storefront.delivery.branches' => [
                $company->id.':'.$branch->id => ['latitude' => -17.3769946, 'longitude' => -66.1771762, 'free_radius_m' => 0],
            ],
            'storefront.delivery.routing.provider' => 'geoapify',
            'storefront.delivery.routing.api_key' => 'test-key',
        ]);

        app()->instance(DeliveryRouteService::class, new class extends DeliveryRouteService
        {
            public function distanceMetres(string $originLat, string $originLon, string $lat, string $lon): float
            {
                return 650.0; // Bs 10.00 tariff -> 2 * 47.50 + 10.00 = Bs 105.00
            }
        });

        $bank = new SimulatedOnlineBank;
        $bank->paymentAmount = '105.00';
        $bank->install();

        return compact('company', 'branch', 'variant', 'owner', 'cashier', 'cashSession', 'stockItem', 'bank');
    }

    private function actingInBranch(User $user, Company $company, Branch $branch): self
    {
        return $this->actingAs($user)->withSession([
            'active_company_id' => $company->id,
            'active_branch_id' => $branch->id,
        ]);
    }

    private function assertThrowsDomain(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Se esperaba una DomainException pero la operación fue permitida.');
        } catch (DomainException) {
            $this->assertTrue(true);
        }
    }
}
