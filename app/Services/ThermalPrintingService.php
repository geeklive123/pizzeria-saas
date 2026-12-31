<?php

namespace App\Services;

use App\Enums\InternalConsumptionStatus;
use App\Enums\KitchenDispatchStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PrintAttemptStatus;
use App\Enums\PrinterPurpose;
use App\Models\InternalConsumption;
use App\Models\KitchenDispatch;
use App\Models\Order;
use App\Models\PrintAttempt;
use App\Models\PrinterSetting;
use App\Models\User;
use App\Printing\Renderers\CustomerTicketRenderer;
use App\Printing\Renderers\InternalConsumptionCommandRenderer;
use App\Printing\Renderers\KitchenCommandRenderer;
use App\Printing\Renderers\TestPageRenderer;
use App\Printing\ThermalDocument;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ThermalPrintingService
{
    public function __construct(
        private readonly KitchenCommandRenderer $kitchenRenderer,
        private readonly CustomerTicketRenderer $ticketRenderer,
        private readonly TestPageRenderer $testRenderer,
        private readonly InternalConsumptionCommandRenderer $internalConsumptionRenderer,
    ) {}

    public function kitchen(KitchenDispatch $dispatch, User $user, bool $reprint): PrintAttempt
    {
        $dispatch->loadMissing('order');
        if ($dispatch->status === KitchenDispatchStatus::Cancelled || $dispatch->order->status === OrderStatus::Cancelled) {
            throw new DomainException('No se puede imprimir una comanda anulada.');
        }
        if (app(OnlineOrderLifecycleGuard::class)->isUnpaidOnlineQrOrder($dispatch->order)) {
            throw new DomainException('La comanda de un pedido online requiere el pago bancario confirmado.');
        }
        if ($dispatch->status === KitchenDispatchStatus::AwaitingPayment && $dispatch->order->type === OrderType::Takeaway && $dispatch->released_at === null) {
            throw new DomainException('La comanda requiere el pago previo de la tanda.');
        }
        $setting = $this->setting($dispatch->company_id, $dispatch->branch_id, PrinterPurpose::Kitchen);

        return $this->enqueue(
            $setting,
            $this->kitchenRenderer->render($dispatch, $reprint),
            $user,
            $reprint,
            $dispatch,
            $dispatch->order,
            $reprint ? 'kitchen_dispatch:'.$dispatch->ulid.':reprint:'.Str::ulid() : 'kitchen_dispatch:'.$dispatch->ulid.':original',
        );
    }

    public function kitchenOrder(Order $order, User $user): PrintAttempt
    {
        if ($order->status === OrderStatus::Cancelled) {
            throw new DomainException('No se puede imprimir una comanda de un pedido anulado.');
        }
        if (app(OnlineOrderLifecycleGuard::class)->isUnpaidOnlineQrOrder($order)) {
            throw new DomainException('La comanda de un pedido online requiere el pago bancario confirmado.');
        }
        $setting = $this->setting($order->company_id, $order->branch_id, PrinterPurpose::Kitchen);

        return $this->enqueue(
            $setting,
            $this->kitchenRenderer->renderOrder($order, $user),
            $user,
            true,
            null,
            $order,
            'kitchen_order:'.$order->ulid.':reprint:'.Str::ulid(),
            PrinterPurpose::Kitchen,
        );
    }

    /** Refresh only jobs that have not been claimed; an in-flight print cannot be recalled. */
    public function refreshQueuedTakeawayKitchenDocuments(KitchenDispatch $dispatch): void
    {
        $dispatch->loadMissing('order');
        if ($dispatch->order->type !== OrderType::Takeaway || $dispatch->released_at === null) {
            return;
        }
        if ($dispatch->status === KitchenDispatchStatus::Cancelled || $dispatch->order->status === OrderStatus::Cancelled) {
            return;
        }

        $dispatch->unsetRelation('items');
        $attempts = $dispatch->printAttempts()
            ->where('purpose', PrinterPurpose::Kitchen->value)
            ->whereIn('status', [PrintAttemptStatus::Pending->value, PrintAttemptStatus::Failed->value])
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($attempts as $attempt) {
            $document = $this->kitchenRenderer->render($dispatch, $attempt->is_reprint);
            $attempt->update(['document_payload' => base64_encode($document->bytes)]);
        }
    }

    public function ticket(Order $order, User $user, bool $reprint): PrintAttempt
    {
        if ($order->status === OrderStatus::Cancelled) {
            throw new DomainException('No se puede imprimir el ticket de un pedido anulado.');
        }
        if (app(OnlineOrderLifecycleGuard::class)->isUnpaidOnlineQrOrder($order)) {
            throw new DomainException('El ticket de un pedido online requiere el pago bancario confirmado.');
        }
        $setting = $this->setting($order->company_id, $order->branch_id, PrinterPurpose::CustomerTicket);

        return $this->enqueue(
            $setting,
            $this->ticketRenderer->render($order, $user),
            $user,
            $reprint,
            null,
            $order,
            $reprint ? 'customer_ticket:'.$order->ulid.':reprint:'.Str::ulid() : 'customer_ticket:'.$order->ulid.':original',
        );
    }

    public function provisionalAccount(Order $order, User $user): PrintAttempt
    {
        $setting = $this->setting($order->company_id, $order->branch_id, PrinterPurpose::CustomerTicket);

        return $this->enqueue(
            $setting,
            $this->ticketRenderer->renderProvisional($order, $user),
            $user,
            false,
            null,
            $order,
            'provisional_account:'.$order->ulid.':'.Str::ulid(),
        );
    }

    public function dispatchTicket(KitchenDispatch $dispatch, User $user, bool $reprint): PrintAttempt
    {
        $dispatch->loadMissing('order');
        if ($dispatch->status === KitchenDispatchStatus::Cancelled || $dispatch->order->status === OrderStatus::Cancelled) {
            throw new DomainException('No se puede imprimir el ticket de una tanda anulada.');
        }
        if (app(OnlineOrderLifecycleGuard::class)->isUnpaidOnlineQrOrder($dispatch->order)) {
            throw new DomainException('El ticket de un pedido online requiere el pago bancario confirmado.');
        }
        $setting = $this->setting($dispatch->company_id, $dispatch->branch_id, PrinterPurpose::CustomerTicket);

        return $this->enqueue(
            $setting,
            $this->ticketRenderer->renderDispatch($dispatch, $user),
            $user,
            $reprint,
            $dispatch,
            $dispatch->order,
            $reprint ? 'customer_ticket:dispatch:'.$dispatch->ulid.':reprint:'.Str::ulid() : 'customer_ticket:dispatch:'.$dispatch->ulid.':original',
            PrinterPurpose::CustomerTicket,
        );
    }

    public function testPage(PrinterSetting $setting, User $user): PrintAttempt
    {
        return $this->enqueue(
            $setting,
            $this->testRenderer->render((string) $setting->windows_printer_name),
            $user,
            false,
            null,
            null,
            'test_page:'.$setting->ulid.':'.Str::ulid(),
        );
    }

    public function internalConsumption(InternalConsumption $consumption, User $user, string $idempotencyKey): PrintAttempt
    {
        $setting = $this->setting($consumption->company_id, $consumption->branch_id, PrinterPurpose::Kitchen);
        $idempotencyKey = 'internal_consumption:'.$consumption->ulid.':'.hash('sha256', $idempotencyKey);

        try {
            return DB::transaction(function () use ($consumption, $user, $idempotencyKey, $setting): PrintAttempt {
                $consumption = InternalConsumption::query()->lockForUpdate()->findOrFail($consumption->getKey());
                if ($consumption->status !== InternalConsumptionStatus::Confirmed) {
                    throw new DomainException('Un consumo interno anulado no puede enviarse a cocina.');
                }
                $existing = PrintAttempt::query()
                    ->where('company_id', $consumption->company_id)
                    ->where('branch_id', $consumption->branch_id)
                    ->where('internal_consumption_id', $consumption->getKey())
                    ->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing;
                }
                $reprint = $consumption->printAttempts()->exists();
                $enabled = $setting?->is_active === true;
                $document = $this->internalConsumptionRenderer->render($consumption, $reprint);

                return PrintAttempt::query()->create([
                    'company_id' => $consumption->company_id,
                    'branch_id' => $consumption->branch_id,
                    'printer_setting_id' => $setting?->getKey(),
                    'internal_consumption_id' => $consumption->getKey(),
                    'purpose' => PrinterPurpose::Kitchen,
                    'windows_printer_name' => $setting?->windows_printer_name,
                    'copies' => $setting?->copies ?? 1,
                    'status' => $enabled ? PrintAttemptStatus::Pending : PrintAttemptStatus::Failed,
                    'is_reprint' => $reprint,
                    'requested_by' => $user->getKey(),
                    'attempted_at' => now(),
                    'available_at' => $enabled ? now() : null,
                    'error_message' => $enabled ? null : 'La impresora lógica no está activa.',
                    'idempotency_key' => $idempotencyKey,
                    'document_payload' => base64_encode($document->bytes),
                ]);
            });
        } catch (QueryException $exception) {
            $existing = PrintAttempt::query()
                ->where('company_id', $consumption->company_id)
                ->where('branch_id', $consumption->branch_id)
                ->where('internal_consumption_id', $consumption->getKey())
                ->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            throw $exception;
        }
    }

    public function retryNeverQueuedTicket(PrintAttempt $attempt): PrintAttempt
    {
        return DB::transaction(function () use ($attempt): PrintAttempt {
            $attempt = PrintAttempt::query()->whereKey($attempt)->lockForUpdate()->firstOrFail();
            if ($attempt->purpose !== PrinterPurpose::CustomerTicket || $attempt->status !== PrintAttemptStatus::Failed
                || $attempt->attempts !== 0 || $attempt->claimed_by_agent_id !== null
                || $attempt->error_message !== 'La impresora lógica no está activa.') {
                return $attempt;
            }
            $setting = $this->setting($attempt->company_id, $attempt->branch_id, PrinterPurpose::CustomerTicket);
            if (! $setting?->is_active) {
                return $attempt;
            }
            $attempt->update([
                'printer_setting_id' => $setting->getKey(),
                'windows_printer_name' => $setting->windows_printer_name,
                'copies' => $setting->copies ?? 1,
                'status' => PrintAttemptStatus::Pending,
                'available_at' => now(),
                'error_message' => null,
            ]);

            return $attempt->refresh();
        });
    }

    public function retry(PrintAttempt $attempt): PrintAttempt
    {
        return DB::transaction(function () use ($attempt): PrintAttempt {
            $attempt = PrintAttempt::query()->whereKey($attempt)->lockForUpdate()->firstOrFail();
            $attempt->loadMissing('printerSetting');
            $enabled = $attempt->printerSetting?->is_active === true;

            if ($attempt->status !== PrintAttemptStatus::Failed) {
                return $attempt;
            }

            $attempt->update([
                'status' => $enabled ? PrintAttemptStatus::Pending : PrintAttemptStatus::Failed,
                'available_at' => $enabled ? now() : null,
                'error_message' => $enabled ? null : 'La impresora lógica no está activa.',
                'claimed_by_agent_id' => null,
                'claimed_at' => null,
                'claim_expires_at' => null,
                'claim_token_hash' => null,
            ]);

            return $attempt->refresh();
        });
    }

    private function setting(int $companyId, int $branchId, PrinterPurpose $purpose): ?PrinterSetting
    {
        return PrinterSetting::query()
            ->where('company_id', $companyId)->where('branch_id', $branchId)
            ->where('purpose', $purpose->value)->first();
    }

    private function enqueue(
        ?PrinterSetting $setting,
        ThermalDocument $document,
        User $user,
        bool $reprint,
        ?KitchenDispatch $dispatch,
        ?Order $order,
        string $idempotencyKey,
        ?PrinterPurpose $fallbackPurpose = null,
    ): PrintAttempt {
        return DB::transaction(function () use ($setting, $document, $user, $reprint, $dispatch, $order, $idempotencyKey, $fallbackPurpose): PrintAttempt {
            if ($dispatch) {
                KitchenDispatch::query()->whereKey($dispatch->getKey())->lockForUpdate()->firstOrFail();
            }
            if ($order) {
                Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            }

            $existing = PrintAttempt::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            $purpose = $setting?->purpose ?? $fallbackPurpose ?? ($dispatch ? PrinterPurpose::Kitchen : PrinterPurpose::CustomerTicket);
            $enabled = $setting?->is_active === true;

            return PrintAttempt::query()->create([
                'company_id' => $dispatch?->company_id ?? $order?->company_id ?? $setting?->company_id,
                'branch_id' => $dispatch?->branch_id ?? $order?->branch_id ?? $setting?->branch_id,
                'printer_setting_id' => $setting?->getKey(),
                'kitchen_dispatch_id' => $dispatch?->getKey(),
                'order_id' => $order?->getKey(),
                'purpose' => $purpose,
                'windows_printer_name' => $setting?->windows_printer_name,
                'copies' => $setting?->copies ?? 1,
                'status' => $enabled ? PrintAttemptStatus::Pending : PrintAttemptStatus::Failed,
                'is_reprint' => $reprint,
                'requested_by' => $user->getKey(),
                'attempted_at' => now(),
                'available_at' => $enabled ? now() : null,
                'error_message' => $enabled ? null : 'La impresora lógica no está activa.',
                'idempotency_key' => $idempotencyKey,
                'document_payload' => base64_encode($document->bytes),
            ]);
        });
    }
}
