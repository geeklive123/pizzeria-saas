<?php

namespace Tests\Feature;

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\CloseCashSessionAction;
use App\Actions\OpenCashSessionAction;
use App\Enums\CashSessionStatus;
use App\Enums\DynamicQrStatus;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\KitchenDispatchStatus;
use App\Enums\MembershipRole;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PrintAttemptStatus;
use App\Enums\PrinterPurpose;
use App\Enums\ProductType;
use App\Models\BankQrSetting;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Company;
use App\Models\DynamicQrIntent;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\InventoryStock;
use App\Models\KitchenDispatch;
use App\Models\KitchenDispatchItem;
use App\Models\Membership;
use App\Models\OnlineOrderCancellationAudit;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintAgent;
use App\Models\PrintAttempt;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use App\Services\DeliveryQuoteService;
use App\Services\DeliveryRouteService;
use App\Services\PrintAgentQueueService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SimulatedOnlineBank;
use Tests\TestCase;

class OnlineUnpaidCancellationPhaseTwoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('La prueba exige SQLite en memoria.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $this->withoutVite();
    }

    public function withSession(array $data)
    {
        parent::withSession($data);
        app('session')->save();

        return $this;
    }

    public static function fulfillments(): array
    {
        return [
            'delivery' => ['delivery', '105.00'],
            'pickup' => ['pickup', '95.00'],
        ];
    }

    #[DataProvider('fulfillments')]
    public function test_cashier_can_verify_and_cancel_clean_unpaid_online_order_release_stock_close_cash_and_allow_new_customer_purchase(
        string $fulfillment,
        string $expectedTotal,
    ): void {
        $f = $this->fixture($expectedTotal);
        $customerSession = Str::random(40);
        [$onlineRequest, $order, $intent] = $this->emitCustomerOnlineQr($f, $customerSession, $fulfillment);

        // Cash screen lists the blocking online QR (for BOTH delivery and pickup!) with direct link.
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->get(route('cash.index'))
            ->assertOk()
            ->assertSee($onlineRequest->publicCode())
            ->assertSee(route('online-orders.show', $onlineRequest->id));

        // Closing cash session is blocked while QR is active.
        try {
            app(CloseCashSessionAction::class)->execute($f['cashSession']->fresh(), '100.00', $f['cashier']);
            $this->fail('El cierre de caja debía bloquearse mientras exista un QR online activo.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('QR bancarios activos', $e->getMessage());
        }

        // Step 1: Cashier verifies with Banco Económico -> still unpaid (status 0), nothing cancelled yet.
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.verify-bank-qr', $onlineRequest->id))
            ->assertRedirect(route('online-orders.show', $onlineRequest->id))
            ->assertSessionHas('online_order_notice');

        $this->assertSame(DynamicQrStatus::Pending, $intent->refresh()->status);
        $this->assertSame(InventoryReservationStatus::Reserved, InventoryReservation::query()->where('order_id', $order->id)->sole()->status);

        // Validation requires reason >= 10 chars and confirmation checkbox.
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), ['reason' => 'corto'])
            ->assertSessionHasErrors(['reason', 'confirmed']);

        // Step 2: Cashier executes "Verificar con banco y cancelar pedido impago".
        $reason = 'Cliente abandonó el pago QR; liberación para cierre de turno';
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => $reason,
                'confirmed' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('online-orders.show', $onlineRequest->id));

        $this->assertSame(1, $f['bank']->cancellations);

        // Idempotent retry with same reason does not duplicate movements or error.
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => $reason,
                'confirmed' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('online-orders.show', $onlineRequest->id));

        // Verify coherent state across OnlineOrderRequest, Order, OrderItem, DynamicQrIntent, Reservations, and Audit.
        $onlineRequest->refresh();
        $order->refresh();
        $intent->refresh();
        $reservation = InventoryReservation::query()->where('order_id', $order->id)->sole();

        $this->assertSame('cancelled', $onlineRequest->status);
        $this->assertSame($f['cashier']->id, $onlineRequest->resolved_by);
        $this->assertNotNull($onlineRequest->resolved_at);
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame(OrderItemStatus::Cancelled, $order->items()->sole()->status);
        $this->assertSame(DynamicQrStatus::Cancelled, $intent->status);
        $this->assertSame('9', $intent->bank_status);
        $this->assertNull($intent->active_order_id);
        $this->assertNull($intent->active_checkout_guard_id);
        $this->assertNull($intent->issue_code);
        $this->assertSame(InventoryReservationStatus::Released, $reservation->status);
        $this->assertSame('0.000', $reservation->quantity);
        $this->assertSame(0, DB::table('payments')->count());

        // Immutable audit record verified (encrypted in DB and protected by BEFORE UPDATE / DELETE triggers).
        $audit = OnlineOrderCancellationAudit::query()->where('online_order_request_id', $onlineRequest->id)->sole();
        $this->assertSame('cashier', $audit->actor_role);
        $this->assertFalse($audit->had_operational_effects);
        $this->assertSame('9', $audit->bank_status);
        $this->assertSame($reason, Crypt::decryptString($audit->reason));

        foreach (['update', 'delete'] as $mutation) {
            try {
                $row = DB::table('online_order_cancellation_audits')->where('id', $audit->id);
                $mutation === 'update' ? $row->update(['actor_role' => 'owner']) : $row->delete();
                $this->fail('La auditoría de cancelación online debe ser inmutable.');
            } catch (QueryException) {
                $this->assertDatabaseHas('online_order_cancellation_audits', ['id' => $audit->id, 'actor_role' => 'cashier']);
            }
        }

        // Step 3: Cashier can now close their cash session cleanly!
        $closed = app(CloseCashSessionAction::class)->execute($f['cashSession']->fresh(), '100.00', $f['cashier']);
        $this->assertSame(CashSessionStatus::Closed, $closed->status);

        // Step 4: Reopen a new shift and verify the same customer browser identity can make a new purchase cleanly!
        app(OpenCashSessionAction::class)->execute($f['register'], '50.00', $f['cashier']);
        [$secondRequest, , $secondIntent] = $this->emitCustomerOnlineQr($f, $customerSession, $fulfillment);
        $this->assertNotSame($onlineRequest->id, $secondRequest->id);
        $this->assertSame(DynamicQrStatus::Pending, $secondIntent->status);
    }

    public function test_role_boundaries_block_waiter_other_cashier_and_anomalous_dispatched_orders_while_allowing_admin_remediation(): void
    {
        $f = $this->fixture('105.00');
        [$onlineRequest, $order, $intent] = $this->emitCustomerOnlineQr($f, Str::random(40), 'delivery');
        $item = $order->items()->sole();

        $waiter = User::factory()->create();
        Membership::factory()->for($f['company'])->for($waiter)->create(['role' => MembershipRole::Waiter]);

        $otherCashier = User::factory()->create();
        Membership::factory()->for($f['company'])->for($otherCashier)->create(['role' => MembershipRole::Cashier]);
        $secondRegister = CashRegister::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'name' => 'Caja Secundaria',
            'is_active' => true,
        ]);
        app(OpenCashSessionAction::class)->execute($secondRegister, '0.00', $otherCashier);

        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->for($foreignCompany)->create();
        $foreignOwner = User::factory()->create();
        Membership::factory()->for($foreignCompany)->for($foreignOwner)->owner()->create();

        $cancelInput = ['reason' => 'Intento de cancelación sin permisos válidos', 'confirmed' => '1'];

        // 1. Waiter is forbidden.
        $this->actingInBranch($waiter, $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), $cancelInput)
            ->assertForbidden();

        // 2. Cashier who does NOT own the order's CashSession is forbidden.
        $this->actingInBranch($otherCashier, $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), $cancelInput)
            ->assertForbidden();

        // 3. Cross-company Owner gets 404.
        $this->actingInBranch($foreignOwner, $foreignCompany, $foreignBranch)
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), $cancelInput)
            ->assertNotFound();

        // 4. Simulate historical incident WEB-000010 (anomalous premature dispatch + consumed inventory + pending kitchen print).
        $dispatch = KitchenDispatch::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'order_id' => $order->id,
            'sequence_number' => 1,
            'status' => KitchenDispatchStatus::AwaitingPayment,
            'dispatched_at' => now(),
            'dispatched_by' => $f['cashier']->id,
            'released_at' => now(),
            'gross_subtotal' => '95.00',
            'total' => '105.00',
        ]);
        KitchenDispatchItem::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'kitchen_dispatch_id' => $dispatch->id,
            'order_item_id' => $item->id,
            'gross_total' => '95.00',
            'net_total' => '95.00',
        ]);
        $reservation = InventoryReservation::query()->where('order_id', $order->id)->sole();
        app(ApplyInventoryMovementAction::class)->execute(
            $f['company'],
            $f['branch'],
            $f['stockItem'],
            InventoryMovementType::OrderConsumption,
            $reservation->quantity,
            null,
            $f['owner'],
            reason: 'Consumo prematuro histórico simulado',
            referenceType: OrderItem::class,
            referenceId: $item->id,
            metadata: ['inventory_reservation_id' => $reservation->id],
        );
        $reservation->forceFill(['status' => InventoryReservationStatus::Consumed, 'consumed_at' => now()])->save();
        $item->forceFill(['status' => OrderItemStatus::Sent, 'sent_at' => now()])->save();
        $stalePrint = PrintAttempt::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'order_id' => $order->id,
            'kitchen_dispatch_id' => $dispatch->id,
            'purpose' => PrinterPurpose::Kitchen,
            'windows_printer_name' => 'Cocina',
            'copies' => 1,
            'status' => PrintAttemptStatus::Pending,
            'attempted_at' => now(),
            'available_at' => now(),
            'idempotency_key' => 'kitchen_dispatch:'.$dispatch->ulid.':original',
            'document_payload' => base64_encode('stale-web-command'),
        ]);
        $this->assertSame('18.000', $this->currentStock($f['stockItem']));

        // Own Cashier is NOW FORBIDDEN because the order has dispatches, inventory consumption, and kitchen print attempts!
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->get(route('online-orders.show', $onlineRequest->id))
            ->assertOk()
            ->assertSee('reservada a Propietario o Administrador');

        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), $cancelInput)
            ->assertForbidden();

        // Admin IS authorized to remediate without SSH once Banco Económico confirms statusQR = 9,
        // PROVIDED explicit physical preparation verification is submitted!
        $admin = User::factory()->create();
        Membership::factory()->for($f['company'])->for($admin)->create(['role' => MembershipRole::Admin]);

        // Missing physical_preparation confirmation is rejected BEFORE calling Banco Económico!
        $this->actingInBranch($admin, $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Saneamiento administrativo sin indicar preparación física',
                'confirmed' => '1',
            ])
            ->assertSessionHasErrors(['physical_preparation', 'physical_preparation_confirmed']);
        $this->assertSame(0, $f['bank']->cancellations);

        // Confirming physical_preparation = not_prepared reverses consumed movements back to stock!
        $this->actingInBranch($admin, $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Saneamiento administrativo de pedido online impago no preparado físicamente',
                'confirmed' => '1',
                'physical_preparation' => 'not_prepared',
                'physical_preparation_confirmed' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('online-orders.show', $onlineRequest->id));

        // Verify inventory stock restored to 20.000, dispatch cancelled, print invalidated, and cash session unblocked!
        $this->assertSame('20.000', $this->currentStock($f['stockItem']));
        $this->assertSame(KitchenDispatchStatus::Cancelled, $dispatch->refresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(PrintAttemptStatus::Failed, $stalePrint->refresh()->status);
        $this->assertNull($stalePrint->available_at);

        $agent = PrintAgent::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'name' => 'Agente Cocina',
            'token_hash' => hash('sha256', Str::random(64)),
            'is_active' => true,
        ]);
        $this->assertNull(app(PrintAgentQueueService::class)->claim($agent));

        $audit = OnlineOrderCancellationAudit::query()->where('online_order_request_id', $onlineRequest->id)->sole();
        $this->assertSame('admin', $audit->actor_role);
        $this->assertTrue($audit->had_operational_effects);
        $this->assertNull($intent->refresh()->active_order_id);

        $closed = app(CloseCashSessionAction::class)->execute($f['cashSession']->fresh(), '100.00', $f['cashier']);
        $this->assertSame(CashSessionStatus::Closed, $closed->status);
    }

    public function test_cancellation_request_discovers_prior_bank_payment_and_settles_order_instead_of_cancelling(): void
    {
        $f = $this->fixture('105.00');
        [$onlineRequest, $order, $intent] = $this->emitCustomerOnlineQr($f, Str::random(40), 'delivery');

        // Customer paid right before cashier clicked cancel.
        $f['bank']->paidQr = true;
        $f['bank']->paymentAmount = '105.00';

        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Intento de cancelar pedido que el cliente acababa de pagar',
                'confirmed' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('online-orders.show', $onlineRequest->id));

        $this->assertSame(0, $f['bank']->cancellations);
        $this->assertSame('paid', $onlineRequest->refresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
        $this->assertSame(DynamicQrStatus::Paid, $intent->refresh()->status);
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(1, KitchenDispatch::query()->count());
        $this->assertSame(0, OnlineOrderCancellationAudit::query()->count());
    }

    public function test_uncertain_or_unreachable_bank_never_closes_qr_artificially_nor_releases_reservations(): void
    {
        $f = $this->fixture('105.00');
        [$onlineRequest, $order, $intent] = $this->emitCustomerOnlineQr($f, Str::random(40), 'delivery');

        // Case 1: Bank unreachable during status/cancel.
        $f['bank']->cancelFail = true;
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Intento cuando Banco Económico no responde',
                'confirmed' => '1',
            ])
            ->assertSessionHasErrors('cancel_unpaid');

        $this->assertSame(DynamicQrStatus::Pending, $intent->refresh()->status);
        $this->assertNotNull($intent->active_order_id);
        $this->assertSame(InventoryReservationStatus::Reserved, InventoryReservation::query()->where('order_id', $order->id)->sole()->status);
        $this->assertSame(0, OnlineOrderCancellationAudit::query()->count());

        // Case 2: Bank returns 0 on cancelQR but statusQR remains 0 (cancellation_unconfirmed).
        $f['bank']->cancelFail = false;
        $f['bank']->cancelUnconfirmed = true;
        Cache::flush();

        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Intento cuando el banco no confirma estado 9',
                'confirmed' => '1',
            ])
            ->assertSessionHasErrors('cancel_unpaid');

        $intent->refresh();
        $this->assertSame('cancellation_unconfirmed', $intent->issue_code);
        $this->assertNotNull($intent->active_order_id);
        $this->assertSame(InventoryReservationStatus::Reserved, InventoryReservation::query()->where('order_id', $order->id)->sole()->status);
        $this->assertSame(0, OnlineOrderCancellationAudit::query()->count());
    }

    public function test_late_bank_payment_after_confirmed_status_9_cancellation_is_captured_in_reconciliation_without_duplicate_sale(): void
    {
        $f = $this->fixture('105.00');
        [$onlineRequest, $order, $intent] = $this->emitCustomerOnlineQr($f, Str::random(40), 'delivery');

        // 1. Clean cancellation confirmed with statusQR = 9 and cash session closed.
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Cancelación verificada antes del cierre de caja',
                'confirmed' => '1',
            ])
            ->assertSessionHasNoErrors();

        app(CloseCashSessionAction::class)->execute($f['cashSession']->fresh(), '100.00', $f['cashier']);
        $this->assertSame(DynamicQrStatus::Cancelled, $intent->refresh()->status);

        // 2. Bank posts a late payment after statusQR 9 (detected by scheduled baneco:reconcile).
        $f['bank']->bankCancelled = false;
        $f['bank']->paidQr = true;
        $f['bank']->paymentAmount = '105.00';
        DB::table('dynamic_qr_intents')->where('id', $intent->id)->update(['last_checked_at' => now()->subMinutes(20)]);
        Cache::flush();

        $this->artisan('baneco:reconcile', ['--inline' => true])->assertExitCode(0);

        $intent->refresh();
        $this->assertSame(DynamicQrStatus::ReconciliationRequired, $intent->status);
        $this->assertSame('late_payment', $intent->issue_code);
        $this->assertSame('1', $intent->bank_status);
        $this->assertSame('simulated-transaction', $intent->reconciliation_data['transactionId']);
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, InventoryMovement::query()->where('type', InventoryMovementType::OrderConsumption->value)->count());
        $this->assertGreaterThanOrEqual(1, DB::table('bank_qr_observations')->where('dynamic_qr_intent_id', $intent->id)->count());

        // 3. Owner can still record the late-payment reconciliation disposition (refund) without colliding with OnlineOrderCancellationAudit!
        $this->actingInBranch($f['owner'], $f['company'], $f['branch'])
            ->post(route('online-orders.closed-payment-resolution', $onlineRequest->id), [
                'resolution' => 'refund',
                'reason' => 'Pago tardío posterior a cancelación estado 9',
                'evidence' => 'Comprobante de devolución interna #998',
                'confirmed' => '1',
            ])
            ->assertSessionHasNoErrors();

        $this->actingInBranch($f['owner'], $f['company'], $f['branch'])
            ->post(route('online-orders.qr-disposition', $onlineRequest->id), [
                'disposition' => 'refund',
                'amount' => '105.00',
                'action_date' => now()->toDateString(),
                'reason' => 'Pago tardío posterior a cancelación estado 9',
                'evidence' => 'Comprobante de devolución interna #998',
                'confirmed' => '1',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('online_order_cancellation_audits', 1);
        $this->assertDatabaseCount('online_qr_dispositions', 1);
    }

    public function test_physically_prepared_unpaid_order_does_not_return_ingredients_to_inventory_and_records_operational_loss_in_audit(): void
    {
        $f = $this->fixture('105.00');
        [$onlineRequest, $order, $intent] = $this->emitCustomerOnlineQr($f, Str::random(40), 'delivery');
        $item = $order->items()->sole();

        // Simulate anomalous historical incident where kitchen actually prepared & printed the order, consuming 2.000 units (cost 24.000000).
        $dispatch = KitchenDispatch::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'order_id' => $order->id,
            'sequence_number' => 1,
            'status' => KitchenDispatchStatus::Released,
            'dispatched_at' => now(),
            'dispatched_by' => $f['owner']->id,
            'released_at' => now(),
            'gross_subtotal' => '95.00',
            'total' => '105.00',
        ]);
        $reservation = InventoryReservation::query()->where('order_id', $order->id)->sole();
        $consumption = app(ApplyInventoryMovementAction::class)->execute(
            $f['company'],
            $f['branch'],
            $f['stockItem'],
            InventoryMovementType::OrderConsumption,
            $reservation->quantity,
            null,
            $f['owner'],
            reason: 'Consumo real de pizza preparada en cocina',
            referenceType: OrderItem::class,
            referenceId: $item->id,
            metadata: ['inventory_reservation_id' => $reservation->id],
        );
        $reservation->forceFill(['status' => InventoryReservationStatus::Consumed, 'consumed_at' => now()])->save();
        $item->forceFill(['status' => OrderItemStatus::Ready, 'sent_at' => now()])->save();

        PrintAttempt::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'order_id' => $order->id,
            'kitchen_dispatch_id' => $dispatch->id,
            'purpose' => PrinterPurpose::Kitchen,
            'windows_printer_name' => 'Cocina',
            'copies' => 1,
            'status' => PrintAttemptStatus::Printed,
            'attempted_at' => now(),
            'printed_at' => now(),
            'idempotency_key' => 'kitchen_dispatch:'.$dispatch->ulid.':printed',
            'document_payload' => base64_encode('already-printed-paper'),
        ]);

        $this->assertSame('18.000', $this->currentStock($f['stockItem']));

        // Detail screen warns Owner about physical paper ticket and renders physical preparation options.
        $this->actingInBranch($f['owner'], $f['company'], $f['branch'])
            ->get(route('online-orders.show', $onlineRequest->id))
            ->assertOk()
            ->assertSee('Verificación obligatoria de preparación física')
            ->assertSee('Aviso de impresión física');

        // Owner confirms products WERE physically prepared -> must NOT return ingredients to stock!
        $this->actingInBranch($f['owner'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Cliente nunca pagó pero cocina ya había horneado las pizzas; merma operativa',
                'confirmed' => '1',
                'physical_preparation' => 'prepared',
                'physical_preparation_confirmed' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('online-orders.show', $onlineRequest->id));

        // Stock MUST stay at 18.000 (not inflated back to 20.000!), zero reversals, zero payments, cash unblocked.
        $this->assertSame('18.000', $this->currentStock($f['stockItem']));
        $this->assertSame(0, $consumption->fresh()->reversals()->count());
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(KitchenDispatchStatus::Cancelled, $dispatch->refresh()->status);
        $this->assertNull($intent->refresh()->active_order_id);
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, DB::table('cash_movements')->where('type', '!=', 'opening')->count());

        $audit = OnlineOrderCancellationAudit::query()->where('online_order_request_id', $onlineRequest->id)->sole();
        $snapshot = json_decode(Crypt::decryptString($audit->inventory_snapshot), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('retained_prepared_loss', $snapshot['inventory_disposition']);
        $this->assertSame('prepared', $snapshot['physical_preparation']);
        $this->assertSame([], $snapshot['reversed_movements']);
        $this->assertCount(1, $snapshot['retained_consumed_movements']);
        $this->assertSame('24.000000', $snapshot['retained_consumed_total_cost']);
        $this->assertSame(1, $snapshot['already_printed_attempts']);

        $closed = app(CloseCashSessionAction::class)->execute($f['cashSession']->fresh(), '100.00', $f['cashier']);
        $this->assertSame(CashSessionStatus::Closed, $closed->status);
    }

    public function test_post_bank_cancel_interruption_keeps_cash_close_blocked_and_recovers_cleanly_on_retry(): void
    {
        $f = $this->fixture('105.00');
        [$onlineRequest, $order, $intent] = $this->emitCustomerOnlineQr($f, Str::random(40), 'delivery');

        // Simulate process interruption right after Banco Económico confirmed statusQR = 9 and DynamicQrAction committed
        // intent.status = Cancelled, bank_status = '9', active_order_id = null, BEFORE commitCancellationTransaction() ran!
        $f['bank']->bankCancelled = true;
        $intent->update([
            'status' => DynamicQrStatus::Cancelled,
            'bank_status' => '9',
            'active_order_id' => null,
            'issue_code' => null,
            'last_checked_at' => now(),
        ]);

        // Order is still Open and InventoryReservation is still Reserved -> Cash close MUST remain blocked!
        try {
            app(CloseCashSessionAction::class)->execute($f['cashSession']->fresh(), '100.00', $f['cashier']);
            $this->fail('El cierre de caja no debe permitirse si la cancelación local quedó incompleta tras anular el QR en el banco.');
        } catch (DomainException) {
            $this->assertSame(CashSessionStatus::Open, $f['cashSession']->refresh()->status);
        }

        // Cash index MUST still display the incomplete online order so the cashier can finish cancelling it!
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->get(route('cash.index'))
            ->assertOk()
            ->assertSee($onlineRequest->publicCode());

        // Cashier retries cancellation -> queries bank (sees status 9, 0 extra cancelQR calls), releases stock, writes 1 audit, unblocks cash!
        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Recuperación de cancelación interrumpida tras confirmar estado 9 en banco',
                'confirmed' => '1',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $f['bank']->cancellations);
        $this->assertSame('cancelled', $onlineRequest->refresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertNull($intent->refresh()->active_checkout_guard_id);
        $this->assertSame(InventoryReservationStatus::Released, InventoryReservation::query()->where('order_id', $order->id)->sole()->status);
        $this->assertDatabaseCount('online_order_cancellation_audits', 1);

        $closed = app(CloseCashSessionAction::class)->execute($f['cashSession']->fresh(), '100.00', $f['cashier']);
        $this->assertSame(CashSessionStatus::Closed, $closed->status);
    }

    public function test_migration_is_idempotent_on_partial_execution_refuses_rollback_and_enforces_uniqueness_constraints(): void
    {
        $f = $this->fixture('105.00');
        [$onlineRequest, $order, $intent] = $this->emitCustomerOnlineQr($f, Str::random(40), 'delivery');

        $this->actingInBranch($f['cashier'], $f['company'], $f['branch'])
            ->post(route('online-orders.cancel-unpaid', $onlineRequest->id), [
                'reason' => 'Prueba de unicidad e idempotencia de migración',
                'confirmed' => '1',
            ])
            ->assertSessionHasNoErrors();

        $migration = require base_path('database/migrations/2026_12_31_040000_create_online_order_cancellation_audits.php');

        // Re-running up() when the table and triggers already exist must succeed idempotently without losing audit rows.
        $migration->up();
        $this->assertDatabaseCount('online_order_cancellation_audits', 1);

        // down() must refuse to drop immutable audits.
        try {
            $migration->down();
            $this->fail('El rollback no debe eliminar las auditorías de cancelación.');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('online_order_cancellation_audits', 1);
        }

        // Database unique constraints block duplicate rows by online_order_request_id, order_id, or dynamic_qr_intent_id.
        [$secondRequest] = $this->emitCustomerOnlineQr($f, Str::random(40), 'pickup');
        foreach ([
            ['online_order_request_id' => $onlineRequest->id, 'order_id' => null, 'dynamic_qr_intent_id' => null],
            ['online_order_request_id' => $secondRequest->id, 'order_id' => $order->id, 'dynamic_qr_intent_id' => null],
            ['online_order_request_id' => $secondRequest->id, 'order_id' => null, 'dynamic_qr_intent_id' => $intent->id],
        ] as $duplicateColumns) {
            try {
                DB::table('online_order_cancellation_audits')->insert([
                    'ulid' => (string) Str::ulid(),
                    'company_id' => $f['company']->id,
                    'branch_id' => $f['branch']->id,
                    'online_order_request_id' => $duplicateColumns['online_order_request_id'],
                    'order_id' => $duplicateColumns['order_id'],
                    'dynamic_qr_intent_id' => $duplicateColumns['dynamic_qr_intent_id'],
                    'cancelled_by' => $f['cashier']->id,
                    'actor_role' => 'cashier',
                    'had_operational_effects' => false,
                    'reason' => 'encrypted',
                    'bank_evidence' => 'encrypted',
                    'inventory_snapshot' => 'encrypted',
                    'cancelled_at' => now(),
                ]);
                $this->fail('Las restricciones UNIQUE debían rechazar auditorías duplicadas.');
            } catch (QueryException) {
                $this->assertDatabaseCount('online_order_cancellation_audits', 1);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array{OnlineOrderRequest,Order,DynamicQrIntent}
     */
    private function emitCustomerOnlineQr(array $f, string $customerSession, string $fulfillment): array
    {
        $key = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $key,
            'customer_name' => 'Cliente Fase 2',
            'customer_phone' => '70055555',
            'fulfillment' => $fulfillment,
            'items' => [['variant_ulid' => $f['variant']->ulid, 'quantity' => 2]],
        ];

        if ($fulfillment === 'delivery') {
            $quote = app(DeliveryQuoteService::class)->create($f['branch'], -17.3769946, -66.1771762);
            $payload += [
                'address' => 'Av. Libertador 456',
                'reference' => 'Frente al parque',
                'latitude' => -17.3769946,
                'longitude' => -66.1771762,
                'location_confirmed' => true,
                'quote_token' => $quote['token'],
            ];
        }

        $this->withCredentials()->withCookie(config('session.cookie'), $customerSession);
        $this->postJson(route('storefront.preparation.store'), $payload)->assertOk();
        $this->postJson(route('storefront.preparation.qr'), ['idempotency_key' => $key])
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $onlineRequest = OnlineOrderRequest::query()->where('idempotency_key', $key)->sole();
        $order = Order::query()->findOrFail($onlineRequest->pos_order_id);
        $intent = DynamicQrIntent::query()->where('order_id', $order->id)->sole();

        return [$onlineRequest, $order, $intent];
    }

    /** @return array<string, mixed> */
    private function fixture(string $paymentAmount): array
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create(['is_active' => true]);
        $product = Product::factory()->for($category)->create([
            'company_id' => $company->id,
            'type' => ProductType::Beverage,
            'name' => 'Producto Online Fase 2',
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
            'name' => 'Caja Turno 1',
            'is_active' => true,
        ]);
        $cashSession = app(OpenCashSessionAction::class)->execute($register, '100.00', $cashier);

        $unit = Unit::factory()->for($company)->create();
        $stockItem = InventoryItem::query()->create([
            'company_id' => $company->id,
            'unit_id' => $unit->id,
            'product_variant_id' => $variant->id,
            'name' => 'Insumo Fase 2',
            'is_active' => true,
        ]);
        app(ApplyInventoryMovementAction::class)->execute(
            $company,
            $branch,
            $stockItem,
            InventoryMovementType::AdjustmentIn,
            '20.000',
            '12.000000',
            $owner,
            reason: 'Stock inicial Fase 2',
        );

        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'purpose' => $purpose,
                'windows_printer_name' => 'Impresora '.$purpose->value,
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
                return 650.0;
            }
        });

        $bank = new SimulatedOnlineBank;
        $bank->paymentAmount = $paymentAmount;
        $bank->install();

        return compact('company', 'branch', 'variant', 'owner', 'cashier', 'register', 'cashSession', 'stockItem', 'bank');
    }

    private function actingInBranch(User $user, Company $company, Branch $branch): self
    {
        return $this->actingAs($user)->withSession([
            'active_company_id' => $company->id,
            'active_branch_id' => $branch->id,
        ]);
    }

    private function currentStock(InventoryItem $item): string
    {
        return (string) InventoryStock::query()->where('inventory_item_id', $item->id)->value('quantity');
    }
}
