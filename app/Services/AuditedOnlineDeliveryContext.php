<?php

namespace App\Services;

use App\Enums\DynamicQrStatus;
use App\Enums\MembershipRole;
use App\Models\DynamicQrIntent;
use App\Models\Membership;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\User;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Capability token verified against locked database state for an Owner/Admin
 * documenting physical delivery after an audited online QR payment disposition.
 */
final class AuditedOnlineDeliveryContext
{
    private function __construct(
        private readonly int $requestId,
        private readonly int $orderId,
        private readonly int $intentId,
        private readonly int $dispositionId,
        private readonly int $companyId,
        private readonly int $branchId,
        private readonly int $actorId,
    ) {}

    public static function fromVerifiedDisposition(
        OnlineOrderRequest $request,
        Order $order,
        DynamicQrIntent $intent,
        User $actor,
    ): self {
        if (DB::transactionLevel() < 1) {
            throw new DomainException('El contexto de entrega administrativa requiere una transacción activa.');
        }

        if (! Schema::hasTable('online_qr_operations')
            || ! Schema::hasTable('online_qr_dispositions')
            || ! Schema::hasTable('online_qr_inventory_outcomes')) {
            throw new DomainException('Las tablas de disposición administrativa online no están disponibles.');
        }

        $lockedOrder = Order::query()
            ->whereKey($order->id)
            ->where('company_id', $request->company_id)
            ->where('branch_id', $request->branch_id)
            ->lockForUpdate()
            ->first();
        $lockedIntent = DynamicQrIntent::query()
            ->whereKey($intent->id)
            ->where('company_id', $request->company_id)
            ->where('branch_id', $request->branch_id)
            ->where('order_id', $lockedOrder?->id)
            ->lockForUpdate()
            ->first();
        $operation = DB::table('online_qr_operations')
            ->where('online_order_request_id', $request->id)
            ->where('company_id', $request->company_id)
            ->where('branch_id', $request->branch_id)
            ->where('pos_order_id', $lockedOrder?->id)
            ->where('dynamic_qr_intent_id', $lockedIntent?->id)
            ->lockForUpdate()
            ->first();
        $lockedRequest = OnlineOrderRequest::query()
            ->whereKey($request->id)
            ->where('company_id', $request->company_id)
            ->where('branch_id', $request->branch_id)
            ->where('pos_order_id', $lockedOrder?->id)
            ->lockForUpdate()
            ->first();
        $membership = Membership::query()
            ->where('company_id', $request->company_id)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        if (! $lockedOrder
            || ! $lockedIntent
            || ! $operation
            || ! $lockedRequest
            || ! $membership
            || ! in_array($membership->role, [MembershipRole::Owner, MembershipRole::Admin], true)) {
            throw new DomainException('El contexto de entrega administrativa no cuenta con autorización verificada.');
        }

        if ($lockedIntent->status !== DynamicQrStatus::ReconciliationRequired
            || $lockedIntent->bank_status !== '1'
            || $lockedIntent->payment_id !== null
            || $lockedOrder->payments()->exists()) {
            throw new DomainException('El estado bancario no admite disposición administrativa de inventario.');
        }

        $disposition = DB::table('online_qr_dispositions')
            ->where('online_qr_operation_id', $operation->id)
            ->where('company_id', $lockedRequest->company_id)
            ->where('branch_id', $lockedRequest->branch_id)
            ->where('order_id', $lockedOrder->id)
            ->where('dynamic_qr_intent_id', $lockedIntent->id)
            ->lockForUpdate()
            ->first();

        if (! $disposition || ! in_array($disposition->disposition, ['accounting', 'refund'], true)) {
            throw new DomainException('No existe una disposición administrativa válida para consumir reservas.');
        }

        $bank = $lockedIntent->reconciliation_data ?? [];
        if (! $lockedIntent->bank_qr_id
            || ($bank['qrId'] ?? null) !== $lockedIntent->bank_qr_id
            || ($bank['currency'] ?? null) !== $lockedIntent->currency
            || ! is_string($bank['amount'] ?? null)
            || ! preg_match('/^\d+(?:\.\d{1,2})?$/D', $bank['amount'])
            || ! BigDecimal::of($bank['amount'])->isEqualTo($lockedIntent->amount)
            || ! BigDecimal::of($disposition->amount)->isEqualTo($lockedIntent->amount)) {
            throw new DomainException('La evidencia bancaria verificada no coincide con la disposición.');
        }

        if (DB::table('online_qr_inventory_outcomes')->where('online_qr_disposition_id', $disposition->id)->exists()) {
            throw new DomainException('El resultado de inventario para esta disposición ya fue registrado.');
        }

        return new self(
            (int) $lockedRequest->id,
            (int) $lockedOrder->id,
            (int) $lockedIntent->id,
            (int) $disposition->id,
            (int) $lockedRequest->company_id,
            (int) $lockedRequest->branch_id,
            (int) $actor->id,
        );
    }

    public function assertAuthorizedOrder(Order $order, User $actor): void
    {
        if (DB::transactionLevel() < 1
            || (int) $order->id !== $this->orderId
            || (int) $order->company_id !== $this->companyId
            || (int) $order->branch_id !== $this->branchId
            || (int) $actor->id !== $this->actorId) {
            throw new DomainException('El contexto de entrega administrativa no corresponde a esta orden.');
        }

        $intentStillValid = DynamicQrIntent::query()
            ->whereKey($this->intentId)
            ->where('company_id', $this->companyId)
            ->where('branch_id', $this->branchId)
            ->where('order_id', $this->orderId)
            ->where('status', DynamicQrStatus::ReconciliationRequired->value)
            ->where('bank_status', '1')
            ->whereNull('payment_id')
            ->exists();

        $dispositionStillValid = DB::table('online_qr_dispositions')
            ->where('id', $this->dispositionId)
            ->where('online_order_request_id', $this->requestId)
            ->where('order_id', $this->orderId)
            ->where('dynamic_qr_intent_id', $this->intentId)
            ->where('company_id', $this->companyId)
            ->where('branch_id', $this->branchId)
            ->whereIn('disposition', ['accounting', 'refund'])
            ->exists();

        if (! $intentStillValid || ! $dispositionStillValid) {
            throw new DomainException('La disposición administrativa de la orden cambió durante la transacción.');
        }
    }
}
