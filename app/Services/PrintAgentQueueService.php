<?php

namespace App\Services;

use App\Enums\InternalConsumptionStatus;
use App\Enums\KitchenDispatchStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\PrintAttemptStatus;
use App\Enums\PrinterPurpose;
use App\Models\InternalConsumption;
use App\Models\KitchenDispatch;
use App\Models\Order;
use App\Models\PrintAgent;
use App\Models\PrintAttempt;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PrintAgentQueueService
{
    public function claim(PrintAgent $agent): ?array
    {
        return DB::transaction(function () use ($agent): ?array {
            $now = now();
            $claimTimeout = max(30, (int) config('thermal-printing.agent.claim_timeout_seconds', 120));
            $onlineGuard = app(OnlineOrderLifecycleGuard::class);

            // Step 1: Select candidate rows unlocked, then acquire locks in canonical order
            // (Order -> KitchenDispatch -> InternalConsumption -> PrintAttempt) to avoid
            // lock-order inversion or stale REPEATABLE READ snapshots during concurrent cancellations.
            $candidates = PrintAttempt::query()
                ->select(['id', 'order_id', 'kitchen_dispatch_id', 'internal_consumption_id'])
                ->where('company_id', $agent->company_id)
                ->where('branch_id', $agent->branch_id)
                ->whereNotNull('document_payload')
                ->where(function ($query) use ($onlineGuard): void {
                    $query->whereNull('order_id')
                        ->orWhereHas('order', function ($order) use ($onlineGuard): void {
                            $order->where('status', '!=', OrderStatus::Cancelled->value)
                                ->where(function ($eligible) use ($onlineGuard): void {
                                    $eligible->where('status', OrderStatus::Paid->value)
                                        ->orWhereHas('payments', fn ($payment) => $payment->where('status', PaymentStatus::Completed->value))
                                        ->orWhere(function ($nonOnline) use ($onlineGuard): void {
                                            $onlineGuard->excludeUnpaidOnlineQrOrders($nonOnline);
                                        });
                                });
                        });
                })
                ->where(function ($query): void {
                    $query->whereNull('kitchen_dispatch_id')
                        ->orWhereHas('kitchenDispatch', function ($dispatch): void {
                            $dispatch->where('status', '!=', KitchenDispatchStatus::Cancelled->value)
                                ->where(function ($allowed): void {
                                    $allowed->whereRaw('print_attempts.purpose != ?', [PrinterPurpose::Kitchen->value])
                                        ->orWhere('status', '!=', KitchenDispatchStatus::AwaitingPayment->value)
                                        ->orWhereHas('order', fn ($order) => $order->where('type', '!=', OrderType::Takeaway->value))
                                        ->orWhereNotNull('released_at');
                                });
                        });
                })
                ->where(function ($query): void {
                    $query->whereNull('internal_consumption_id')
                        ->orWhereHas('internalConsumption', fn ($consumption) => $consumption
                            ->where('status', '!=', InternalConsumptionStatus::Cancelled->value));
                })
                ->where(function ($query) use ($now): void {
                    $query->where(function ($available) use ($now): void {
                        $available->whereIn('status', [PrintAttemptStatus::Pending->value, PrintAttemptStatus::Failed->value])
                            ->where(fn ($safe) => $safe->where('purpose', '!=', PrinterPurpose::CustomerTicket->value)
                                ->orWhere('status', PrintAttemptStatus::Pending->value))
                            ->whereNotNull('available_at')->where('available_at', '<=', $now);
                    })->orWhere(function ($stale) use ($now): void {
                        $stale->where('status', PrintAttemptStatus::Claimed->value)
                            ->where('purpose', '!=', PrinterPurpose::CustomerTicket->value)
                            ->whereNotNull('claim_expires_at')->where('claim_expires_at', '<=', $now);
                    });
                })
                ->orderBy('attempted_at')
                ->orderBy('id')
                ->limit(10)
                ->get();

            foreach ($candidates as $candidate) {
                $lockedOrder = $candidate->order_id !== null
                    ? Order::query()
                        ->where('company_id', $agent->company_id)
                        ->where('branch_id', $agent->branch_id)
                        ->lockForUpdate()
                        ->find($candidate->order_id)
                    : null;

                $lockedDispatch = $candidate->kitchen_dispatch_id !== null
                    ? KitchenDispatch::query()
                        ->where('company_id', $agent->company_id)
                        ->where('branch_id', $agent->branch_id)
                        ->lockForUpdate()
                        ->find($candidate->kitchen_dispatch_id)
                    : null;

                $lockedConsumption = $candidate->internal_consumption_id !== null
                    ? InternalConsumption::query()
                        ->where('company_id', $agent->company_id)
                        ->where('branch_id', $agent->branch_id)
                        ->lockForUpdate()
                        ->find($candidate->internal_consumption_id)
                    : null;

                $job = PrintAttempt::query()
                    ->where('company_id', $agent->company_id)
                    ->where('branch_id', $agent->branch_id)
                    ->lockForUpdate()
                    ->find($candidate->id);

                if (! $job || $job->document_payload === null) {
                    continue;
                }

                $job->setRelation('order', $lockedOrder);
                $job->setRelation('kitchenDispatch', $lockedDispatch);
                $job->setRelation('internalConsumption', $lockedConsumption);

                if (! $this->isClaimableUnderLock($job, $now)
                    || $this->isJobObsolete($job)
                    || $this->isKitchenAwaitingTakeawayPayment($job)) {
                    continue;
                }

                $claimToken = Str::random(64);
                $job->update([
                    'status' => PrintAttemptStatus::Claimed,
                    'claimed_by_agent_id' => $agent->getKey(),
                    'claimed_at' => $now,
                    'claim_expires_at' => $now->copy()->addSeconds($claimTimeout),
                    'claim_token_hash' => hash('sha256', $claimToken),
                    'attempts' => $job->attempts + 1,
                    'error_message' => null,
                ]);

                return ['job' => $job->refresh(), 'claim_token' => $claimToken];
            }

            return null;
        });
    }

    public function printed(PrintAgent $agent, string $ulid, string $claimToken): PrintAttempt
    {
        return $this->finish($agent, $ulid, $claimToken, true, null);
    }

    public function failed(PrintAgent $agent, string $ulid, string $claimToken, string $error): PrintAttempt
    {
        return $this->finish($agent, $ulid, $claimToken, false, Str::limit(trim($error), 500, ''));
    }

    private function finish(PrintAgent $agent, string $ulid, string $claimToken, bool $printed, ?string $error): PrintAttempt
    {
        return DB::transaction(function () use ($agent, $ulid, $claimToken, $printed, $error): PrintAttempt {
            $prelim = PrintAttempt::query()
                ->select(['id', 'order_id', 'kitchen_dispatch_id', 'internal_consumption_id'])
                ->where('company_id', $agent->company_id)
                ->where('branch_id', $agent->branch_id)
                ->where('ulid', $ulid)
                ->firstOrFail();

            $lockedOrder = $prelim->order_id !== null
                ? Order::query()
                    ->where('company_id', $agent->company_id)
                    ->where('branch_id', $agent->branch_id)
                    ->lockForUpdate()
                    ->find($prelim->order_id)
                : null;

            $lockedDispatch = $prelim->kitchen_dispatch_id !== null
                ? KitchenDispatch::query()
                    ->where('company_id', $agent->company_id)
                    ->where('branch_id', $agent->branch_id)
                    ->lockForUpdate()
                    ->find($prelim->kitchen_dispatch_id)
                : null;

            $lockedConsumption = $prelim->internal_consumption_id !== null
                ? InternalConsumption::query()
                    ->where('company_id', $agent->company_id)
                    ->where('branch_id', $agent->branch_id)
                    ->lockForUpdate()
                    ->find($prelim->internal_consumption_id)
                : null;

            $job = PrintAttempt::query()
                ->where('company_id', $agent->company_id)
                ->where('branch_id', $agent->branch_id)
                ->lockForUpdate()
                ->findOrFail($prelim->id);

            $job->setRelation('order', $lockedOrder);
            $job->setRelation('kitchenDispatch', $lockedDispatch);
            $job->setRelation('internalConsumption', $lockedConsumption);

            if ($job->status !== PrintAttemptStatus::Claimed
                || $job->claimed_by_agent_id !== $agent->getKey()
                || ! hash_equals((string) $job->claim_token_hash, hash('sha256', $claimToken))) {
                throw new DomainException('El trabajo ya no pertenece a este claim.');
            }

            // A job already physically sent to the printer is truthfully recorded as Printed
            // for audit fidelity. If it failed before printing and the parent order/dispatch
            // was cancelled or is an unpaid online order, disable retries permanently.
            $obsolete = ! $printed && ($this->isJobObsolete($job) || $this->isKitchenAwaitingTakeawayPayment($job));
            $job->update([
                'status' => $printed ? PrintAttemptStatus::Printed : PrintAttemptStatus::Failed,
                'printed_at' => $printed ? now() : null,
                'available_at' => ($printed || $obsolete)
                    ? null
                    : now()->addSeconds(max(1, (int) config('thermal-printing.agent.retry_delay_seconds', 15))),
                'error_message' => $printed
                    ? null
                    : ($obsolete ? 'Invalidada porque la operación origen fue anulada o no está autorizada.' : ($error ?: 'El agente informó un error de impresión.')),
                'claimed_at' => null,
                'claim_expires_at' => null,
                'claim_token_hash' => null,
            ]);

            if ($printed) {
                $agent->update(['last_printed_at' => now()]);
            }

            return $job->refresh();
        });
    }

    private function isClaimableUnderLock(PrintAttempt $job, CarbonInterface $now): bool
    {
        if (in_array($job->status, [PrintAttemptStatus::Pending, PrintAttemptStatus::Failed], true)) {
            if ($job->purpose === PrinterPurpose::CustomerTicket && $job->status !== PrintAttemptStatus::Pending) {
                return false;
            }

            return $job->available_at !== null && $job->available_at->lte($now);
        }

        if ($job->status === PrintAttemptStatus::Claimed) {
            if ($job->purpose === PrinterPurpose::CustomerTicket) {
                return false;
            }

            return $job->claim_expires_at !== null && $job->claim_expires_at->lte($now);
        }

        return false;
    }

    private function isKitchenAwaitingTakeawayPayment(PrintAttempt $job): bool
    {
        if ($job->purpose !== PrinterPurpose::Kitchen || $job->kitchenDispatch === null) {
            return false;
        }

        if ($job->kitchenDispatch->status !== KitchenDispatchStatus::AwaitingPayment) {
            return false;
        }

        if ($job->kitchenDispatch->released_at !== null) {
            return false;
        }

        return $job->order !== null && $job->order->type === OrderType::Takeaway;
    }

    private function isJobObsolete(PrintAttempt $job): bool
    {
        if ($job->order_id !== null && $job->order === null) {
            return true;
        }

        if ($job->order !== null) {
            if ($job->order->status === OrderStatus::Cancelled) {
                return true;
            }
            if (app(OnlineOrderLifecycleGuard::class)->isUnpaidOnlineQrOrder($job->order)) {
                return true;
            }
        }

        if ($job->kitchen_dispatch_id !== null && $job->kitchenDispatch === null) {
            return true;
        }

        if ($job->kitchenDispatch !== null && $job->kitchenDispatch->status === KitchenDispatchStatus::Cancelled) {
            return true;
        }

        if ($job->internal_consumption_id !== null && $job->internalConsumption === null) {
            return true;
        }

        if ($job->internalConsumption !== null && $job->internalConsumption->status === InternalConsumptionStatus::Cancelled) {
            return true;
        }

        return false;
    }
}
