<?php

namespace App\Actions;

use App\Enums\CashSessionStatus;
use App\Enums\DynamicQrGenerationPhase;
use App\Enums\DynamicQrStatus;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\KitchenDispatchStatus;
use App\Enums\MembershipRole;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\PrintAttemptStatus;
use App\Enums\PrinterPurpose;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\DynamicQrIntent;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\InventoryStock;
use App\Models\Membership;
use App\Models\OnlineOrderCancellationAudit;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintAttempt;
use App\Models\User;
use App\Services\OnlineOrderLifecycleGuard;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class CancelUnpaidOnlineOrderAction
{
    public function __construct(
        private readonly DynamicQrAction $dynamicQr,
        private readonly ReverseInventoryMovementAction $reverseMovement,
        private readonly OnlineOrderLifecycleGuard $lifecycleGuard,
    ) {}

    /**
     * @return array{
     *     can_verify:bool,
     *     can_cancel:bool,
     *     requires_admin:bool,
     *     blocking_reason:?string,
     *     has_operational_effects:bool,
     *     has_consumed_inventory:bool,
     *     in_flight_or_printed_kitchen:int
     * }
     */
    public function eligibility(OnlineOrderRequest $onlineRequest, User $actor): array
    {
        $default = [
            'can_verify' => false,
            'can_cancel' => false,
            'requires_admin' => false,
            'blocking_reason' => null,
            'has_operational_effects' => false,
            'has_consumed_inventory' => false,
            'in_flight_or_printed_kitchen' => 0,
        ];

        if (! Schema::hasTable('online_order_cancellation_audits')) {
            return $default;
        }

        $membership = $this->activeMembership($onlineRequest->company_id, $actor->id);
        if (! $membership || ! in_array($membership->role, [MembershipRole::Owner, MembershipRole::Admin, MembershipRole::Cashier], true)) {
            return $default;
        }

        if (in_array($onlineRequest->status, ['paid', 'cancelled', 'preparation_cancelled', 'confirmed'], true)) {
            return $default;
        }

        if (OnlineOrderCancellationAudit::query()->where('online_order_request_id', $onlineRequest->id)->exists()) {
            return $default;
        }

        $operation = $this->findOperation($onlineRequest);
        $posOrder = $onlineRequest->pos_order_id
            ? Order::query()->where('company_id', $onlineRequest->company_id)
                ->where('branch_id', $onlineRequest->branch_id)
                ->find($onlineRequest->pos_order_id)
            : null;
        $intent = ($operation?->dynamic_qr_intent_id && $posOrder)
            ? DynamicQrIntent::query()->where('company_id', $onlineRequest->company_id)
                ->where('branch_id', $onlineRequest->branch_id)
                ->where('order_id', $posOrder->id)
                ->find($operation->dynamic_qr_intent_id)
            : null;

        if ($posOrder?->status === OrderStatus::Paid
            || $posOrder?->payments()->exists()
            || $intent?->payment_id !== null
            || $intent?->status === DynamicQrStatus::Paid
            || $intent?->bank_status === '1') {
            return $default;
        }

        $cashSessionId = $operation?->cash_session_id ?? $onlineRequest->preparation_cash_session_id;
        $cashSession = $cashSessionId
            ? CashSession::query()->where('company_id', $onlineRequest->company_id)
                ->where('branch_id', $onlineRequest->branch_id)
                ->find($cashSessionId)
            : null;

        $isCashier = $membership->role === MembershipRole::Cashier;
        $hasEffects = $posOrder ? $this->hasOperationalEffects($posOrder) : false;
        $hasConsumed = $posOrder ? $this->hasConsumedInventory($posOrder) : false;
        $inFlightOrPrintedKitchen = $posOrder ? $this->countInFlightOrPrintedKitchenAttempts($posOrder) : 0;

        $effectMeta = [
            'has_operational_effects' => $hasEffects,
            'has_consumed_inventory' => $hasConsumed,
            'in_flight_or_printed_kitchen' => $inFlightOrPrintedKitchen,
        ];

        if ($isCashier) {
            if (! $cashSession || $cashSession->status !== CashSessionStatus::Open || (int) $cashSession->opened_by !== (int) $actor->id) {
                return [
                    ...$default,
                    ...$effectMeta,
                    'requires_admin' => true,
                    'blocking_reason' => 'Este pedido pertenece a otro turno de caja o a una sesión ya cerrada. Solicita la revisión de un Administrador o Propietario.',
                ];
            }
        }

        $canVerify = $intent !== null
            && $intent->bank_qr_id !== null
            && (! $isCashier || $membership->allows(Permission::CreatePayments) || $membership->allows(Permission::ViewOrders));

        if (! $membership->allows(Permission::CancelOrders)) {
            return [...$default, ...$effectMeta, 'can_verify' => $canVerify];
        }

        if ($intent !== null && in_array($intent->status, [DynamicQrStatus::Creating, DynamicQrStatus::GenerationUnknown, DynamicQrStatus::ReconciliationRequired], true)) {
            return [
                ...$effectMeta,
                'can_verify' => $canVerify,
                'can_cancel' => false,
                'requires_admin' => true,
                'blocking_reason' => 'El QR presenta un estado bancario en curso o en conciliación ('.$intent->status->value.'). No puede cerrarse como impago sin verificar primero con el banco.',
            ];
        }

        if ($hasEffects) {
            if ($isCashier || ! $membership->allows(Permission::ManageInventory)) {
                return [
                    ...$effectMeta,
                    'can_verify' => $canVerify,
                    'can_cancel' => false,
                    'requires_admin' => true,
                    'has_operational_effects' => true,
                    'blocking_reason' => 'Este pedido registra despachos, impresiones o movimientos de inventario previos. Su recuperación está reservada a Propietario o Administrador.',
                ];
            }
        }

        if ($isCashier) {
            if (! $operation || ! $posOrder || ! $intent || ! $intent->bank_qr_id) {
                return [
                    ...$effectMeta,
                    'can_verify' => $canVerify,
                    'can_cancel' => false,
                    'requires_admin' => true,
                    'blocking_reason' => 'Este pedido no tiene un QR bancario estándar pendiente de confirmación y requiere revisión de un Administrador o Propietario.',
                ];
            }
            $transientIssue = $intent->issue_code !== null && in_array($intent->issue_code, ['bank_unreachable', 'status_check_failed'], true);
            if (! in_array($intent->status, [DynamicQrStatus::Pending, DynamicQrStatus::Cancelled], true)
                || ($intent->status === DynamicQrStatus::Cancelled && ($intent->bank_status !== '9' || ($intent->issue_code !== null && ! $transientIssue)))) {
                return [
                    ...$effectMeta,
                    'can_verify' => $canVerify,
                    'can_cancel' => false,
                    'requires_admin' => true,
                    'blocking_reason' => 'El estado actual del QR requiere revisión administrativa.',
                ];
            }
        } elseif ($intent !== null && $intent->bank_qr_id === null) {
            $unissuedConfirmed = in_array($intent->status, [DynamicQrStatus::Failed, DynamicQrStatus::Cancelled], true)
                && $intent->generation_phase === DynamicQrGenerationPhase::ErrorConfirmed->value
                && $intent->qr_image === null
                && $intent->reconciliation_data === null;
            if (! $unissuedConfirmed) {
                return [
                    ...$effectMeta,
                    'can_verify' => false,
                    'can_cancel' => false,
                    'requires_admin' => true,
                    'blocking_reason' => 'No existe evidencia técnica suficiente de que el QR no llegó a emitirse en el banco.',
                ];
            }
        }

        return [
            ...$effectMeta,
            'can_verify' => $canVerify,
            'can_cancel' => true,
            'requires_admin' => false,
            'blocking_reason' => null,
        ];
    }

    /** @return array{outcome:string,message:string} */
    public function verifyOnly(OnlineOrderRequest $onlineRequest, User $actor): array
    {
        $membership = $this->activeMembership($onlineRequest->company_id, $actor->id);
        if (! $membership || ! in_array($membership->role, [MembershipRole::Owner, MembershipRole::Admin, MembershipRole::Cashier], true)) {
            throw new AuthorizationException;
        }

        $operation = $this->findOperation($onlineRequest);
        if (! $operation || ! $operation->pos_order_id || ! $operation->dynamic_qr_intent_id) {
            $this->reject('Este pedido online no tiene un QR bancario emitido para consultar.');
        }

        if ($membership->role === MembershipRole::Cashier) {
            $cash = CashSession::query()->where('company_id', $onlineRequest->company_id)
                ->where('branch_id', $onlineRequest->branch_id)
                ->find($operation->cash_session_id);
            if (! $cash || $cash->status !== CashSessionStatus::Open || (int) $cash->opened_by !== (int) $actor->id) {
                throw new AuthorizationException('Solo el cajero titular del turno activo de este pedido o un administrador puede consultarlo.');
            }
        }

        $intent = DynamicQrIntent::query()->where('company_id', $onlineRequest->company_id)
            ->where('branch_id', $onlineRequest->branch_id)
            ->where('order_id', $operation->pos_order_id)
            ->findOrFail($operation->dynamic_qr_intent_id);

        if (! $intent->bank_qr_id) {
            $this->reject('El intento QR no posee un identificador bancario consultable.');
        }

        $entryTxLevel = DB::transactionLevel();
        $lockSeconds = max(1, (int) config('baneco.intent_lock_seconds', 120));
        $lock = Cache::lock('baneco:intent:'.$intent->id, $lockSeconds);
        if (! $lock->get()) {
            $this->reject('Hay una consulta o conciliación bancaria en curso para este QR. Inténtalo nuevamente.');
        }

        try {
            $checked = $this->dynamicQr->verifyHoldingLock($intent);
        } finally {
            $this->rollbackDanglingTransactions($entryTxLevel);
            try {
                $lock->release();
            } catch (Throwable) {
            }
        }

        if ($checked->status === DynamicQrStatus::Paid && $checked->payment_id !== null) {
            return [
                'outcome' => 'paid_confirmed',
                'message' => 'Pago confirmado por Banco Económico. El pedido quedó pagado y enviado a cocina.',
            ];
        }

        if ($checked->status === DynamicQrStatus::ReconciliationRequired) {
            return [
                'outcome' => 'reconciliation_required',
                'message' => 'Banco Económico devolvió un estado que requiere conciliación ('.($checked->issue_code ?? 'revisión').').',
            ];
        }

        if (in_array($checked->issue_code, ['bank_unreachable', 'status_check_failed'], true)) {
            $this->reject('No fue posible comunicarse con Banco Económico en este momento. No se modificó el estado del pedido.');
        }

        if ($checked->status === DynamicQrStatus::Cancelled && $checked->bank_status === '9') {
            return [
                'outcome' => 'bank_cancelled',
                'message' => 'Banco Económico informa que el QR se encuentra anulado (estado 9). Puedes completar la cancelación auditada para liberar las reservas.',
            ];
        }

        return [
            'outcome' => 'still_unpaid',
            'message' => 'Banco Económico informa que el QR continúa sin pago (estado '.($checked->bank_status ?? '0').').',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{outcome:string,message:string}
     */
    public function execute(OnlineOrderRequest $onlineRequest, User $actor, array $data): array
    {
        if (! Schema::hasTable('online_order_cancellation_audits')) {
            $this->reject('La tabla de auditoría de cancelaciones online no está disponible. Ejecuta las migraciones pendientes.');
        }

        $validated = Validator::make($data, [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'confirmed' => ['accepted'],
        ])->validate();
        $reason = trim($validated['reason']);
        if (mb_strlen($reason) < 10) {
            $this->reject('Indica un motivo verificable de al menos 10 caracteres.');
        }

        $membership = $this->activeMembership($onlineRequest->company_id, $actor->id);
        if (! $membership
            || ! in_array($membership->role, [MembershipRole::Owner, MembershipRole::Admin, MembershipRole::Cashier], true)
            || ! $membership->allows(Permission::CancelOrders)) {
            throw new AuthorizationException('No tienes autorización para cancelar pedidos online impagos.');
        }

        $existingAudit = OnlineOrderCancellationAudit::query()
            ->where('online_order_request_id', $onlineRequest->id)
            ->first();
        if ($existingAudit) {
            return $this->resolveExistingAudit($existingAudit, $reason);
        }

        if ($onlineRequest->status === 'paid') {
            $this->reject('Este pedido online ya tiene un pago confirmado y no puede cancelarse como impago.');
        }
        if (! in_array($onlineRequest->status, ['payment_preparation', 'preparation_invalidated'], true)) {
            $this->reject('El estado actual de la solicitud online no admite cancelación por abandono de pago.');
        }

        $operation = $this->findOperation($onlineRequest);
        $posOrder = $onlineRequest->pos_order_id
            ? Order::query()->where('company_id', $onlineRequest->company_id)
                ->where('branch_id', $onlineRequest->branch_id)
                ->findOrFail($onlineRequest->pos_order_id)
            : null;
        $intent = ($operation?->dynamic_qr_intent_id && $posOrder)
            ? DynamicQrIntent::query()->where('company_id', $onlineRequest->company_id)
                ->where('branch_id', $onlineRequest->branch_id)
                ->where('order_id', $posOrder->id)
                ->findOrFail($operation->dynamic_qr_intent_id)
            : null;

        $this->assertActorAuthorizedPreLock($membership, $actor, $onlineRequest, $operation, $posOrder, $intent);

        if ($posOrder !== null && $this->hasOperationalEffects($posOrder)) {
            $this->validatePhysicalPreparationConfirmation($data);
        }

        if ($intent !== null) {
            $entryTxLevel = DB::transactionLevel();
            $lockSeconds = max(1, (int) config('baneco.intent_lock_seconds', 120));
            $lockKey = 'baneco:intent:'.$intent->id;
            $bankLock = Cache::lock($lockKey, $lockSeconds);
            if (! $bankLock->get()) {
                $this->reject('Hay una consulta o resolución bancaria en curso para este QR. Inténtalo de nuevo en unos segundos.');
            }
            $startedNs = hrtime(true);
            $lockOwner = method_exists($bankLock, 'owner') ? $bankLock->owner() : null;
            $assertLockValid = fn () => $this->assertBankLockStillHeld($lockKey, $lockOwner, $startedNs, $lockSeconds);

            try {
                if ($intent->bank_qr_id !== null) {
                    $checked = $this->dynamicQr->verifyAndCancelHoldingLock($intent, $assertLockValid);
                    if ($checked->status === DynamicQrStatus::Paid || $checked->payment_id !== null) {
                        return [
                            'outcome' => 'paid_confirmed',
                            'message' => 'Banco Económico confirmó que el cliente ya realizó el pago. El pedido fue confirmado y enviado a cocina; no se canceló.',
                        ];
                    }
                    if ($checked->status === DynamicQrStatus::ReconciliationRequired || $checked->bank_status === '1') {
                        return [
                            'outcome' => 'reconciliation_required',
                            'message' => 'Banco Económico reportó una incidencia bancaria ('.($checked->issue_code ?? 'revisión').'). El pedido quedó protegido en conciliación y no fue cancelado.',
                        ];
                    }
                    if ($checked->status !== DynamicQrStatus::Cancelled || $checked->bank_status !== '9' || $checked->issue_code !== null) {
                        $this->reject('Banco Económico no confirmó la anulación definitiva del QR ('.($checked->issue_code ?? 'estado incierto').'). Por seguridad financiera, las reservas y el QR se mantienen protegidos.');
                    }
                }

                $assertLockValid();

                return $this->commitWithUniqueAuditRecovery($onlineRequest, $actor, $reason, $data, $operation?->id, $posOrder?->id, $intent->id);
            } finally {
                $this->rollbackDanglingTransactions($entryTxLevel);
                try {
                    $bankLock->release();
                } catch (Throwable) {
                }
            }
        }

        $entryTxLevel = DB::transactionLevel();
        $prepLock = Cache::lock('online-order-prepare:'.$onlineRequest->id, 30);
        if (! $prepLock->get()) {
            $this->reject('La preparación online está siendo procesada en este momento. Inténtalo nuevamente.');
        }
        try {
            return $this->commitWithUniqueAuditRecovery($onlineRequest, $actor, $reason, $data, $operation?->id, $posOrder?->id, null);
        } finally {
            $this->rollbackDanglingTransactions($entryTxLevel);
            try {
                $prepLock->release();
            } catch (Throwable) {
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{outcome:string,message:string}
     */
    private function commitWithUniqueAuditRecovery(
        OnlineOrderRequest $onlineRequest,
        User $actor,
        string $reason,
        array $data,
        ?int $operationId,
        ?int $posOrderId,
        ?int $intentId,
    ): array {
        try {
            return $this->commitCancellationTransaction($onlineRequest, $actor, $reason, $data, $operationId, $posOrderId, $intentId);
        } catch (UniqueConstraintViolationException) {
            $existing = OnlineOrderCancellationAudit::query()
                ->where('online_order_request_id', $onlineRequest->id)
                ->first();
            if ($existing) {
                return $this->resolveExistingAudit($existing, $reason);
            }

            $this->reject('Ya existe un registro único de auditoría de cancelación para esta operación.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{outcome:string,message:string}
     */
    private function commitCancellationTransaction(
        OnlineOrderRequest $onlineRequest,
        User $actor,
        string $reason,
        array $data,
        ?int $operationId,
        ?int $posOrderId,
        ?int $intentId,
    ): array {
        return DB::transaction(function () use ($onlineRequest, $actor, $reason, $data, $operationId, $posOrderId, $intentId): array {
            Company::query()->lockForUpdate()->findOrFail($onlineRequest->company_id);

            $prelimOperation = $operationId ? DB::table('online_qr_operations')->where('id', $operationId)->first() : null;
            $cashSessionId = $prelimOperation?->cash_session_id ?? $onlineRequest->preparation_cash_session_id;

            $cash = $cashSessionId
                ? CashSession::query()->where('company_id', $onlineRequest->company_id)
                    ->where('branch_id', $onlineRequest->branch_id)
                    ->lockForUpdate()->findOrFail($cashSessionId)
                : null;
            $posOrder = $posOrderId
                ? Order::query()->where('company_id', $onlineRequest->company_id)
                    ->where('branch_id', $onlineRequest->branch_id)
                    ->lockForUpdate()->findOrFail($posOrderId)
                : null;
            $dispatches = $posOrder
                ? $posOrder->kitchenDispatches()->orderBy('id')->lockForUpdate()->get()
                : collect();
            $items = $posOrder
                ? $posOrder->items()->orderBy('id')->lockForUpdate()->get()
                : collect();
            $intent = $intentId
                ? DynamicQrIntent::query()->where('company_id', $onlineRequest->company_id)
                    ->where('branch_id', $onlineRequest->branch_id)
                    ->lockForUpdate()->findOrFail($intentId)
                : null;
            $operation = $operationId
                ? DB::table('online_qr_operations')->where('id', $operationId)->lockForUpdate()->first()
                : null;
            $lockedRequest = OnlineOrderRequest::query()
                ->where('company_id', $onlineRequest->company_id)
                ->where('branch_id', $onlineRequest->branch_id)
                ->lockForUpdate()
                ->findOrFail($onlineRequest->id);

            $membership = Membership::query()
                ->where('company_id', $lockedRequest->company_id)
                ->where('user_id', $actor->id)
                ->where('is_active', true)
                ->with('permissionOverrides')
                ->lockForUpdate()
                ->first();

            if (! $membership
                || ! in_array($membership->role, [MembershipRole::Owner, MembershipRole::Admin, MembershipRole::Cashier], true)
                || ! $membership->allows(Permission::CancelOrders)) {
                throw new AuthorizationException('No tienes autorización activa para cancelar este pedido online.');
            }

            $existingAudit = OnlineOrderCancellationAudit::query()
                ->where('online_order_request_id', $lockedRequest->id)
                ->lockForUpdate()
                ->first();
            if ($existingAudit) {
                return $this->resolveExistingAudit($existingAudit, $reason);
            }

            if ($lockedRequest->status === 'paid'
                || $posOrder?->status === OrderStatus::Paid
                || $intent?->status === DynamicQrStatus::Paid
                || $intent?->payment_id !== null
                || $intent?->bank_status === '1'
                || ($posOrder && $posOrder->payments()->exists())) {
                $this->reject('El pedido registra un pago confirmado y no puede cancelarse como impago.');
            }

            if ((int) ($lockedRequest->pos_order_id ?? 0) !== (int) ($posOrder?->id ?? 0)
                || ($operation && (int) ($operation->pos_order_id ?? 0) !== (int) ($posOrder?->id ?? 0))
                || ($operation && (int) ($operation->dynamic_qr_intent_id ?? 0) !== (int) ($intent?->id ?? 0))) {
                $this->reject('El estado del pedido cambió durante la verificación. Vuelve a revisar el detalle.');
            }

            if ($posOrder) {
                if (DynamicQrIntent::query()->where('order_id', $posOrder->id)
                    ->when($intent, fn ($q) => $q->whereKeyNot($intent->id))
                    ->exists()
                    || DB::table('financial_payment_attempts')->where('active_order_id', $posOrder->id)->exists()) {
                    $this->reject('Existen otros intentos financieros vinculados a la orden que requieren revisión.');
                }
                if (! in_array($posOrder->status, [OrderStatus::Open, OrderStatus::ReadyForPayment], true)) {
                    $this->reject('La orden POS asociada ya no se encuentra abierta para cancelación.');
                }
            }

            $isCashier = $membership->role === MembershipRole::Cashier;
            $hadOperationalEffects = $posOrder ? $this->hasOperationalEffects($posOrder) : false;

            if ($isCashier) {
                if (! $cash || $cash->status !== CashSessionStatus::Open || (int) $cash->opened_by !== (int) $actor->id) {
                    throw new AuthorizationException('Solo el cajero titular del turno de caja abierto de este pedido puede cancelarlo.');
                }
                if ($hadOperationalEffects) {
                    throw new AuthorizationException('Este pedido tiene despachos, consumos o impresiones previas y está reservado a Propietario o Administrador.');
                }
                if (! $operation || ! $posOrder || ! $intent || ! $intent->bank_qr_id) {
                    throw new AuthorizationException('Este caso requiere revisión de un Administrador o Propietario.');
                }
            } elseif ($hadOperationalEffects && ! $membership->allows(Permission::ManageInventory)) {
                throw new AuthorizationException('Se requiere permiso de administración de inventario para gestionar consumos previos.');
            }

            $physicalPreparation = $hadOperationalEffects
                ? $this->validatePhysicalPreparationConfirmation($data)
                : null;

            if ($intent !== null) {
                if (! BigDecimal::of($lockedRequest->total)->isEqualTo($intent->amount)) {
                    $this->reject('El importe del QR no coincide con el total de la solicitud online.');
                }
                if ($intent->bank_qr_id !== null) {
                    if ($intent->status !== DynamicQrStatus::Cancelled
                        || $intent->bank_status !== '9'
                        || $intent->issue_code !== null
                        || $intent->last_checked_at === null) {
                        $this->reject('No existe confirmación bancaria estado 9 verificada para cancelar el pedido.');
                    }
                } else {
                    if ($isCashier
                        || ! in_array($intent->status, [DynamicQrStatus::Failed, DynamicQrStatus::Cancelled], true)
                        || $intent->generation_phase !== DynamicQrGenerationPhase::ErrorConfirmed->value
                        || $intent->qr_image !== null
                        || $intent->reconciliation_data !== null
                        || DB::table('bank_qr_observations')->where('dynamic_qr_intent_id', $intent->id)->exists()) {
                        $this->reject('No hay evidencia técnica suficiente de que el QR no llegó a emitirse.');
                    }
                }
            }

            $cancelledAt = now();
            $reservationsBefore = [];
            $releasedCount = 0;
            $reversedMovements = [];
            $retainedMovements = [];
            $retainedTotalCost = BigDecimal::zero();
            $retainedUnknownCostCount = 0;
            $inventoryDisposition = 'released_unconsumed';
            $invalidatedPrints = 0;
            $printSummaryBefore = ['pending_or_retryable' => 0, 'in_flight_claimed' => 0, 'already_printed' => 0];

            if ($posOrder) {
                $inventoryIds = InventoryReservation::query()
                    ->where('order_id', $posOrder->id)
                    ->orderBy('inventory_item_id')
                    ->pluck('inventory_item_id')
                    ->unique()
                    ->values();

                if ($inventoryIds->isNotEmpty()) {
                    InventoryStock::query()
                        ->where('company_id', $lockedRequest->company_id)
                        ->where('branch_id', $lockedRequest->branch_id)
                        ->whereIn('inventory_item_id', $inventoryIds)
                        ->orderBy('inventory_item_id')
                        ->lockForUpdate()
                        ->get();
                }

                $reservations = InventoryReservation::query()
                    ->where('order_id', $posOrder->id)
                    ->orderBy('inventory_item_id')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $reservationsBefore = $reservations->map(fn (InventoryReservation $r): array => [
                    'id' => $r->id,
                    'inventory_item_id' => $r->inventory_item_id,
                    'quantity' => $r->quantity,
                    'status' => $r->status->value,
                ])->all();

                foreach ($reservations as $reservation) {
                    if ((int) $reservation->company_id !== (int) $lockedRequest->company_id
                        || (int) $reservation->branch_id !== (int) $lockedRequest->branch_id) {
                        $this->reject('Las reservas de inventario presentan inconsistencia de ámbito.');
                    }
                    if ($reservation->status === InventoryReservationStatus::Reserved) {
                        $reservation->forceFill([
                            'status' => InventoryReservationStatus::Released,
                            'quantity' => '0.000',
                            'released_at' => $cancelledAt,
                        ])->save();
                        $releasedCount++;
                    } elseif ($reservation->status === InventoryReservationStatus::Consumed && $isCashier) {
                        throw new AuthorizationException('Una reserva consumida solo puede gestionarse por Propietario o Administrador.');
                    }
                }

                if ($hadOperationalEffects) {
                    $movements = InventoryMovement::query()
                        ->where('company_id', $lockedRequest->company_id)
                        ->where('branch_id', $lockedRequest->branch_id)
                        ->where('reference_type', OrderItem::class)
                        ->whereIn('reference_id', $items->pluck('id'))
                        ->where('type', InventoryMovementType::OrderConsumption->value)
                        ->whereDoesntHave('reversals')
                        ->orderBy('inventory_item_id')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    if ($physicalPreparation === 'not_prepared') {
                        $inventoryDisposition = 'reversed_not_prepared';
                        foreach ($movements as $movement) {
                            $reversal = $this->reverseMovement->execute(
                                $movement,
                                $actor,
                                "Cancelación pedido online no preparado {$lockedRequest->publicCode()}: {$reason}",
                                requiredPermission: Permission::ManageInventory,
                            );
                            $reversedMovements[] = [
                                'original_movement_id' => $movement->id,
                                'reversal_movement_id' => $reversal->id,
                                'inventory_item_id' => $movement->inventory_item_id,
                                'quantity' => $movement->quantity,
                            ];
                        }
                    } else {
                        // Products were already physically prepared: do NOT return consumed ingredients to stock.
                        $inventoryDisposition = 'retained_prepared_loss';
                        foreach ($movements as $movement) {
                            if ($movement->total_cost !== null) {
                                $retainedTotalCost = $retainedTotalCost->plus(BigDecimal::of($movement->total_cost));
                            } else {
                                $retainedUnknownCostCount++;
                            }
                            $retainedMovements[] = [
                                'movement_id' => $movement->id,
                                'inventory_item_id' => $movement->inventory_item_id,
                                'quantity' => $movement->quantity,
                                'unit_cost' => $movement->unit_cost,
                                'total_cost' => $movement->total_cost,
                            ];
                        }
                    }

                    foreach ($dispatches as $dispatch) {
                        if ($dispatch->status !== KitchenDispatchStatus::Cancelled) {
                            $dispatch->forceFill([
                                'status' => KitchenDispatchStatus::Cancelled,
                                'cancelled_at' => $cancelledAt,
                                'cancelled_by' => $actor->id,
                                'cancellation_reason' => $reason,
                            ])->save();
                        }
                    }
                }

                foreach ($items as $item) {
                    if ($item->status !== OrderItemStatus::Cancelled) {
                        $item->forceFill([
                            'status' => OrderItemStatus::Cancelled,
                            'cancelled_at' => $cancelledAt,
                            'cancelled_by' => $actor->id,
                            'cancellation_reason' => $reason,
                        ])->save();
                    }
                }

                $printSummaryBefore = $this->lifecycleGuard->summarizeOrderPrintStates($posOrder);
                $invalidatedPrints = $this->lifecycleGuard->invalidateUnprintedOrderAttempts(
                    $posOrder,
                    "Invalidada por cancelación verificada de {$lockedRequest->publicCode()}.",
                );

                $posOrder->forceFill([
                    'status' => OrderStatus::Cancelled,
                    'active_restaurant_table_id' => null,
                    'closed_at' => $cancelledAt,
                    'cancelled_at' => $cancelledAt,
                    'cancelled_by' => $actor->id,
                    'cancellation_reason' => $reason,
                ])->save();
            }

            if ($intent !== null) {
                $intent->forceFill([
                    'status' => DynamicQrStatus::Cancelled,
                    'active_order_id' => null,
                    'active_checkout_guard_id' => null,
                    'issue_code' => null,
                ])->save();
            }

            if ($operation !== null) {
                DB::table('online_qr_operations')
                    ->where('id', $operation->id)
                    ->update(['status' => 'cancelled', 'updated_at' => $cancelledAt]);
            }

            $lockedRequest->update([
                'status' => $posOrder ? 'cancelled' : 'preparation_cancelled',
                'resolved_at' => $cancelledAt,
                'resolved_by' => $actor->id,
            ]);

            OnlineOrderCancellationAudit::query()->create([
                'company_id' => $lockedRequest->company_id,
                'branch_id' => $lockedRequest->branch_id,
                'online_order_request_id' => $lockedRequest->id,
                'online_qr_operation_id' => $operation?->id,
                'order_id' => $posOrder?->id,
                'dynamic_qr_intent_id' => $intent?->id,
                'cash_session_id' => $cash?->id,
                'cancelled_by' => $actor->id,
                'actor_role' => $membership->role->value,
                'had_operational_effects' => $hadOperationalEffects,
                'bank_qr_id' => $intent?->bank_qr_id,
                'bank_status' => $intent?->bank_status,
                'bank_checked_at' => $intent?->last_checked_at,
                'reason' => Crypt::encryptString($reason),
                'bank_evidence' => Crypt::encryptString(json_encode([
                    'intent_ulid' => $intent?->ulid,
                    'intent_status' => $intent?->status?->value,
                    'bank_qr_id' => $intent?->bank_qr_id,
                    'bank_status' => $intent?->bank_status,
                    'generation_phase' => $intent?->generation_phase,
                    'checked_at' => $intent?->last_checked_at?->toIso8601String(),
                ], JSON_THROW_ON_ERROR)),
                'inventory_snapshot' => Crypt::encryptString(json_encode([
                    'inventory_disposition' => $inventoryDisposition,
                    'physical_preparation' => $physicalPreparation,
                    'reservations_before' => $reservationsBefore,
                    'released_reservations_count' => $releasedCount,
                    'reversed_movements' => $reversedMovements,
                    'retained_consumed_movements' => $retainedMovements,
                    'retained_consumed_total_cost' => (string) $retainedTotalCost->toScale(6, RoundingMode::HalfUp),
                    'retained_consumed_unknown_cost_count' => $retainedUnknownCostCount,
                    'invalidated_print_attempts' => $invalidatedPrints,
                    'in_flight_claimed_print_attempts' => $printSummaryBefore['in_flight_claimed'],
                    'already_printed_attempts' => $printSummaryBefore['already_printed'],
                ], JSON_THROW_ON_ERROR)),
                'cancelled_at' => $cancelledAt,
            ]);

            $message = match ($inventoryDisposition) {
                'reversed_not_prepared' => 'Pedido online impago cancelado con confirmación bancaria verificada. Al confirmarse que no hubo preparación física, los insumos consumidos fueron devueltos al inventario y el turno de caja quedó desbloqueado.',
                'retained_prepared_loss' => 'Pedido online impago cancelado con confirmación bancaria verificada. Al haberse preparado físicamente, los insumos consumidos NO se devolvieron al inventario (registrados en auditoría como merma operativa sin venta) y el turno de caja quedó desbloqueado.',
                default => 'Pedido online impago cancelado con confirmación bancaria verificada. Las reservas de inventario fueron liberadas y el turno de caja quedó desbloqueado.',
            };

            if ($printSummaryBefore['in_flight_claimed'] > 0 || $printSummaryBefore['already_printed'] > 0) {
                $message .= ' Atención: existen trabajos de impresión ya reclamados por el agente o impresos físicamente que no pueden recuperarse automáticamente; verifica en cocina el descarte del ticket en papel.';
            }

            return [
                'outcome' => 'cancelled',
                'message' => $message,
            ];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validatePhysicalPreparationConfirmation(array $data): string
    {
        $validated = Validator::make($data, [
            'physical_preparation' => ['required', 'string', Rule::in(['not_prepared', 'prepared'])],
            'physical_preparation_confirmed' => ['accepted'],
        ], [
            'physical_preparation.required' => 'Debes indicar explícitamente si los productos llegaron a prepararse físicamente en cocina.',
            'physical_preparation.in' => 'Selecciona una opción válida sobre el estado de preparación física.',
            'physical_preparation_confirmed.accepted' => 'Debes confirmar que verificaste físicamente con cocina el estado real de preparación.',
        ])->validate();

        return (string) $validated['physical_preparation'];
    }

    /**
     * @return array{outcome:string,message:string}
     */
    private function resolveExistingAudit(OnlineOrderCancellationAudit $existingAudit, string $reason): array
    {
        if (Crypt::decryptString($existingAudit->reason) === $reason) {
            return [
                'outcome' => 'already_cancelled',
                'message' => 'La cancelación de este pedido online ya estaba registrada.',
            ];
        }

        $this->reject('Este pedido online ya fue cancelado previamente con otro registro de auditoría.');
    }

    private function assertBankLockStillHeld(
        string $lockKey,
        mixed $lockOwner,
        int $startedNs,
        int $lockSeconds,
    ): void {
        $elapsedSeconds = (hrtime(true) - $startedNs) / 1_000_000_000;
        if ($elapsedSeconds >= $lockSeconds) {
            $this->reject('El bloqueo de seguridad bancaria expiró durante una respuesta lenta del banco. Vuelve a verificar el estado antes de cancelar.');
        }

        if (config('cache.default') === 'database'
            && is_string($lockOwner)
            && $lockOwner !== ''
            && Schema::hasTable('cache_locks')) {
            $prefix = (string) config('cache.prefix', '');
            $candidateKeys = array_values(array_unique([$prefix.$lockKey, $lockKey]));
            $row = DB::table('cache_locks')->whereIn('key', $candidateKeys)->first();
            if (! $row || (string) $row->owner !== $lockOwner || (int) $row->expiration <= time()) {
                $this->reject('El bloqueo de seguridad bancaria expiró o fue tomado por otra operación en curso. Vuelve a verificar el estado antes de cancelar.');
            }
        }
    }

    private function assertActorAuthorizedPreLock(
        Membership $membership,
        User $actor,
        OnlineOrderRequest $onlineRequest,
        ?object $operation,
        ?Order $posOrder,
        ?DynamicQrIntent $intent,
    ): void {
        $isCashier = $membership->role === MembershipRole::Cashier;
        $cashSessionId = $operation?->cash_session_id ?? $onlineRequest->preparation_cash_session_id;
        $cash = $cashSessionId
            ? CashSession::query()->where('company_id', $onlineRequest->company_id)
                ->where('branch_id', $onlineRequest->branch_id)
                ->find($cashSessionId)
            : null;

        $hasEffects = $posOrder ? $this->hasOperationalEffects($posOrder) : false;

        if ($isCashier) {
            if (! $cash || $cash->status !== CashSessionStatus::Open || (int) $cash->opened_by !== (int) $actor->id) {
                throw new AuthorizationException('Solo el cajero titular del turno de caja abierto de este pedido puede cancelarlo.');
            }
            if ($hasEffects) {
                throw new AuthorizationException('Este pedido tiene despachos, consumos o impresiones previas y está reservado a Propietario o Administrador.');
            }
            if (! $operation || ! $posOrder || ! $intent || ! $intent->bank_qr_id) {
                throw new AuthorizationException('Este caso está reservado a Propietario o Administrador.');
            }
            if (in_array($intent->status, [DynamicQrStatus::Creating, DynamicQrStatus::GenerationUnknown, DynamicQrStatus::ReconciliationRequired, DynamicQrStatus::Failed], true)) {
                throw new AuthorizationException('Los estados bancarios inciertos o en conciliación están reservados a Propietario o Administrador.');
            }
        } elseif ($hasEffects && ! $membership->allows(Permission::ManageInventory)) {
            throw new AuthorizationException('Se requiere permiso de administración de inventario para gestionar consumos previos.');
        }

        if ($intent !== null && in_array($intent->status, [DynamicQrStatus::Creating, DynamicQrStatus::GenerationUnknown, DynamicQrStatus::ReconciliationRequired], true)) {
            $this->reject('El QR presenta un estado bancario incierto o en conciliación ('.$intent->status->value.') y no puede cerrarse como impago.');
        }
    }

    private function hasConsumedInventory(Order $posOrder): bool
    {
        if ($posOrder->reservations()->where('status', InventoryReservationStatus::Consumed->value)->exists()) {
            return true;
        }

        return InventoryMovement::query()
            ->where('company_id', $posOrder->company_id)
            ->where('branch_id', $posOrder->branch_id)
            ->where('reference_type', OrderItem::class)
            ->whereIn('reference_id', $posOrder->items()->select('id'))
            ->where('type', InventoryMovementType::OrderConsumption->value)
            ->whereDoesntHave('reversals')
            ->exists();
    }

    private function countInFlightOrPrintedKitchenAttempts(Order $posOrder): int
    {
        return PrintAttempt::query()
            ->where('company_id', $posOrder->company_id)
            ->where('branch_id', $posOrder->branch_id)
            ->where('order_id', $posOrder->id)
            ->where('purpose', PrinterPurpose::Kitchen->value)
            ->whereIn('status', [
                PrintAttemptStatus::Claimed->value,
                PrintAttemptStatus::Printed->value,
                PrintAttemptStatus::Succeeded->value,
            ])
            ->count();
    }

    private function hasOperationalEffects(Order $posOrder): bool
    {
        if ($posOrder->kitchenDispatches()->exists()) {
            return true;
        }
        if ($this->hasConsumedInventory($posOrder)) {
            return true;
        }
        if ($posOrder->items()->whereNotIn('status', [
            OrderItemStatus::Draft->value,
            OrderItemStatus::PendingPayment->value,
        ])->exists()) {
            return true;
        }
        if (PrintAttempt::query()
            ->where('company_id', $posOrder->company_id)
            ->where('branch_id', $posOrder->branch_id)
            ->where('order_id', $posOrder->id)
            ->where('purpose', PrinterPurpose::Kitchen->value)
            ->exists()) {
            return true;
        }

        return false;
    }

    private function activeMembership(int $companyId, int $userId): ?Membership
    {
        return Membership::query()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->with('permissionOverrides')
            ->first();
    }

    private function findOperation(OnlineOrderRequest $onlineRequest): ?object
    {
        if (! Schema::hasTable('online_qr_operations') || ! Schema::hasColumn('online_qr_operations', 'dynamic_qr_intent_id')) {
            return null;
        }

        return DB::table('online_qr_operations')
            ->where('online_order_request_id', $onlineRequest->id)
            ->where('company_id', $onlineRequest->company_id)
            ->where('branch_id', $onlineRequest->branch_id)
            ->first();
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['cancel_unpaid' => $message]);
    }

    private function rollbackDanglingTransactions(int $targetLevel): void
    {
        while (DB::transactionLevel() > $targetLevel) {
            try {
                DB::rollBack();
            } catch (Throwable) {
                break;
            }
        }
    }
}
