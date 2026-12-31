<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PrintAttemptStatus;
use App\Models\KitchenDispatch;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\PrintAttempt;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OnlineOrderLifecycleGuard
{
    public function isOnlineQrOrder(Order $order): bool
    {
        if (Schema::hasTable('online_qr_operations')
            && Schema::hasColumn('online_qr_operations', 'pos_order_id')
            && DB::table('online_qr_operations')
                ->where('company_id', $order->company_id)
                ->where('branch_id', $order->branch_id)
                ->where('pos_order_id', $order->id)
                ->exists()) {
            return true;
        }

        if (Schema::hasTable('online_order_requests')
            && Schema::hasColumn('online_order_requests', 'pos_order_id')) {
            $hasPrepCash = Schema::hasColumn('online_order_requests', 'preparation_cash_session_id');

            return OnlineOrderRequest::query()
                ->where('company_id', $order->company_id)
                ->where('branch_id', $order->branch_id)
                ->where('pos_order_id', $order->id)
                ->where(function ($qrFlow) use ($hasPrepCash): void {
                    $qrFlow->whereIn('status', [
                        'payment_preparation',
                        'preparation_invalidated',
                        'paid',
                        'preparation_cancelled',
                    ]);
                    if ($hasPrepCash) {
                        $qrFlow->orWhereNotNull('preparation_cash_session_id');
                    }
                })
                ->exists();
        }

        return false;
    }

    public function isUnpaidOnlineQrOrder(Order $order): bool
    {
        if ($order->status === OrderStatus::Paid) {
            return false;
        }
        if (! $this->isOnlineQrOrder($order)) {
            return false;
        }

        return ! $order->payments()->where('status', PaymentStatus::Completed->value)->exists();
    }

    public function onlineRequestIdForOrder(Order $order): ?int
    {
        if (Schema::hasTable('online_qr_operations')
            && Schema::hasColumn('online_qr_operations', 'pos_order_id')) {
            $requestId = DB::table('online_qr_operations')
                ->where('company_id', $order->company_id)
                ->where('branch_id', $order->branch_id)
                ->where('pos_order_id', $order->id)
                ->value('online_order_request_id');
            if ($requestId !== null) {
                return (int) $requestId;
            }
        }

        if (Schema::hasTable('online_order_requests')
            && Schema::hasColumn('online_order_requests', 'pos_order_id')) {
            $requestId = OnlineOrderRequest::query()
                ->where('company_id', $order->company_id)
                ->where('branch_id', $order->branch_id)
                ->where('pos_order_id', $order->id)
                ->value('id');

            return $requestId !== null ? (int) $requestId : null;
        }

        return null;
    }

    /** @param Builder<Order> $query */
    public function excludeUnpaidOnlineQrOrders(Builder $query): Builder
    {
        if (Schema::hasTable('online_qr_operations')
            && Schema::hasColumn('online_qr_operations', 'pos_order_id')) {
            $query->whereNotExists(function ($operation): void {
                $operation->selectRaw('1')
                    ->from('online_qr_operations')
                    ->whereColumn('online_qr_operations.pos_order_id', 'orders.id')
                    ->whereColumn('online_qr_operations.company_id', 'orders.company_id')
                    ->whereColumn('online_qr_operations.branch_id', 'orders.branch_id');
            });
        }

        if (Schema::hasTable('online_order_requests')
            && Schema::hasColumn('online_order_requests', 'pos_order_id')) {
            $hasPrepCash = Schema::hasColumn('online_order_requests', 'preparation_cash_session_id');
            $query->whereNotExists(function ($onlineRequest) use ($hasPrepCash): void {
                $onlineRequest->selectRaw('1')
                    ->from('online_order_requests')
                    ->whereColumn('online_order_requests.pos_order_id', 'orders.id')
                    ->whereColumn('online_order_requests.company_id', 'orders.company_id')
                    ->whereColumn('online_order_requests.branch_id', 'orders.branch_id')
                    ->where(function ($qrFlow) use ($hasPrepCash): void {
                        $qrFlow->whereIn('online_order_requests.status', [
                            'payment_preparation',
                            'preparation_invalidated',
                            'paid',
                            'preparation_cancelled',
                        ]);
                        if ($hasPrepCash) {
                            $qrFlow->orWhereNotNull('online_order_requests.preparation_cash_session_id');
                        }
                    });
            });
        }

        return $query;
    }

    public function assertKitchenDispatchAllowed(Order $order, ?OnlineOrderActionContext $online = null): void
    {
        if ($online === null && $this->isOnlineQrOrder($order)) {
            throw new DomainException('Los pedidos online con pago QR solo pueden enviarse a cocina después de confirmar el pago bancario.');
        }
    }

    public function assertInventoryConsumptionAllowed(
        Order $order,
        ?OnlineOrderActionContext $online = null,
        ?AuditedOnlineDeliveryContext $auditedDelivery = null,
        ?User $actor = null,
    ): void {
        if ($auditedDelivery !== null) {
            if ($actor === null) {
                throw new DomainException('El contexto de entrega administrativa requiere identificar al usuario autorizado.');
            }
            $auditedDelivery->assertAuthorizedOrder($order, $actor);

            return;
        }

        if ($online === null && $this->isOnlineQrOrder($order)) {
            throw new DomainException('El inventario de un pedido online con pago QR no puede consumirse sin confirmación bancaria verificada.');
        }
    }

    public function assertPosPaymentMutationAllowed(Order $order, ?OnlineOrderActionContext $online = null): void
    {
        if ($online === null && $this->isOnlineQrOrder($order)) {
            throw new DomainException('El pago de este pedido pertenece al checkout online y solo puede liquidarse por confirmación bancaria.');
        }
    }

    /**
     * @return array{pending_or_retryable:int,in_flight_claimed:int,already_printed:int}
     */
    public function summarizeOrderPrintStates(Order $order): array
    {
        $attempts = PrintAttempt::query()
            ->where('company_id', $order->company_id)
            ->where('branch_id', $order->branch_id)
            ->where('order_id', $order->id)
            ->get(['status', 'available_at']);

        $pendingOrRetryable = 0;
        $inFlightClaimed = 0;
        $alreadyPrinted = 0;

        foreach ($attempts as $attempt) {
            if ($attempt->status === PrintAttemptStatus::Pending
                || ($attempt->status === PrintAttemptStatus::Failed && $attempt->available_at !== null)) {
                $pendingOrRetryable++;
            } elseif ($attempt->status === PrintAttemptStatus::Claimed) {
                $inFlightClaimed++;
            } elseif (in_array($attempt->status, [PrintAttemptStatus::Printed, PrintAttemptStatus::Succeeded], true)) {
                $alreadyPrinted++;
            }
        }

        return [
            'pending_or_retryable' => $pendingOrRetryable,
            'in_flight_claimed' => $inFlightClaimed,
            'already_printed' => $alreadyPrinted,
        ];
    }

    public function invalidateUnprintedOrderAttempts(Order $order, string $reason): int
    {
        KitchenDispatch::query()
            ->where('company_id', $order->company_id)
            ->where('branch_id', $order->branch_id)
            ->where('order_id', $order->id)
            ->whereNull('auto_kitchen_print_enqueued_at')
            ->whereNotNull('auto_kitchen_print_requested_at')
            ->update(['auto_kitchen_print_requested_at' => null]);

        $attempts = PrintAttempt::query()
            ->where('company_id', $order->company_id)
            ->where('branch_id', $order->branch_id)
            ->where('order_id', $order->id)
            ->where(function ($query): void {
                $query->where('status', PrintAttemptStatus::Pending->value)
                    ->orWhere(function ($failed): void {
                        $failed->where('status', PrintAttemptStatus::Failed->value)
                            ->whereNotNull('available_at');
                    });
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($attempts as $attempt) {
            $attempt->update([
                'status' => PrintAttemptStatus::Failed,
                'available_at' => null,
                'error_message' => $reason,
            ]);
        }

        return $attempts->count();
    }
}
