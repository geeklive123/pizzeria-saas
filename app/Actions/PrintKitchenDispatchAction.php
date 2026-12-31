<?php

namespace App\Actions;

use App\Enums\KitchenDispatchStatus;
use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\PrintAttemptStatus;
use App\Enums\PrinterPurpose;
use App\Models\KitchenDispatch;
use App\Models\PrintAttempt;
use App\Models\User;
use App\Services\CompanyAccessService;
use App\Services\OnlineOrderLifecycleGuard;
use App\Services\ThermalPrintingService;
use DomainException;

class PrintKitchenDispatchAction
{
    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly ThermalPrintingService $printing,
    ) {}

    public function execute(KitchenDispatch $dispatch, User $user): PrintAttempt
    {
        $dispatch->loadMissing(['company', 'order']);
        $this->access->ensure($user, $dispatch->company, Permission::ManageOrders);
        if (! $dispatch->order || (int) $dispatch->order->branch_id !== (int) $dispatch->branch_id) {
            throw new DomainException('La comanda no pertenece al pedido activo.');
        }
        if ($dispatch->status === KitchenDispatchStatus::Cancelled || $dispatch->order->status === OrderStatus::Cancelled) {
            throw new DomainException('No se puede imprimir una comanda anulada.');
        }
        if (app(OnlineOrderLifecycleGuard::class)->isUnpaidOnlineQrOrder($dispatch->order)) {
            throw new DomainException('La comanda de un pedido online requiere pago bancario confirmado.');
        }

        $lastAttempt = $dispatch->printAttempts()->where('purpose', PrinterPurpose::Kitchen->value)->latest('attempted_at')->first();
        if ($lastAttempt?->status === PrintAttemptStatus::Failed) {
            return $this->printing->retry($lastAttempt);
        }

        return $this->printing->kitchen($dispatch, $user, $lastAttempt !== null);
    }
}
