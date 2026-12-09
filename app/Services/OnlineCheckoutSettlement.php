<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class OnlineCheckoutSettlement
{
    public function authorizedQrQuery(int $companyId, int $branchId, int $guardId, string $key): Builder
    {
        return DB::table('online_order_requests as request')
            ->join('online_qr_operations as operation', 'operation.online_order_request_id', '=', 'request.id')
            ->join('orders as pos', 'pos.id', '=', 'operation.pos_order_id')
            ->join('cash_sessions as cash', 'cash.id', '=', 'operation.cash_session_id')
            ->join('online_system_identities as identity', 'identity.user_id', '=', 'operation.system_user_id')
            ->join('dynamic_qr_intents as intent', 'intent.id', '=', 'operation.dynamic_qr_intent_id')
            ->join('bank_qr_settings as setting', 'setting.id', '=', 'intent.bank_qr_setting_id')
            ->leftJoin('payments as payment', function ($join): void {
                $join->on('payment.id', '=', 'intent.payment_id')
                    ->on('payment.company_id', '=', 'intent.company_id')->on('payment.branch_id', '=', 'intent.branch_id')
                    ->on('payment.order_id', '=', 'intent.order_id')->on('payment.cash_session_id', '=', 'intent.cash_session_id')
                    ->where('payment.status', '=', 'completed')->where('payment.method', '=', 'qr');
            })
            ->where('request.company_id', $companyId)->where('request.branch_id', $branchId)
            ->where('request.idempotency_key', $key)->where('request.is_fence', false)
            ->where('request.checkout_guard_id', $guardId)
            ->whereIn('request.fulfillment', ['pickup', 'delivery'])
            ->whereColumn('operation.company_id', 'request.company_id')->whereColumn('operation.branch_id', 'request.branch_id')
            ->whereColumn('request.pos_order_id', 'operation.pos_order_id')->whereColumn('request.preparation_cash_session_id', 'operation.cash_session_id')
            ->whereColumn('pos.company_id', 'request.company_id')->whereColumn('pos.branch_id', 'request.branch_id')
            ->whereColumn('pos.created_by', 'operation.system_user_id')
            ->whereColumn('cash.company_id', 'request.company_id')->whereColumn('cash.branch_id', 'request.branch_id')
            ->whereColumn('cash.opened_by', 'operation.original_cashier_id')
            ->whereColumn('identity.company_id', 'request.company_id')->whereColumn('identity.branch_id', 'request.branch_id')
            ->whereColumn('intent.company_id', 'request.company_id')->whereColumn('intent.branch_id', 'request.branch_id')
            ->whereColumn('intent.order_id', 'operation.pos_order_id')->whereColumn('intent.cash_session_id', 'operation.cash_session_id')
            ->whereColumn('intent.user_id', 'operation.system_user_id')->whereColumn('setting.company_id', 'request.company_id')
            ->where(fn ($query) => $query->whereNull('setting.branch_id')->orWhereColumn('setting.branch_id', 'request.branch_id'));
    }

    /** Caller holds the checkout guard lock within a transaction. */
    public function releaseVerifiedPaid(int $companyId, int $branchId, int $guardId): void
    {
        $intent = DB::table('dynamic_qr_intents')->where('active_checkout_guard_id', $guardId)
            ->lockForUpdate()->first();
        if (! $intent || $intent->status !== 'paid' || $intent->active_order_id !== null) {
            return;
        }
        $keys = DB::table('online_qr_operations as operation')
            ->join('online_order_requests as request', 'request.id', '=', 'operation.online_order_request_id')
            ->where('operation.dynamic_qr_intent_id', $intent->id)->where('request.checkout_guard_id', $guardId)
            ->where('request.company_id', $companyId)->where('request.branch_id', $branchId)
            ->pluck('request.idempotency_key');
        if ($keys->count() !== 1) {
            return;
        }
        $paid = $this->authorizedQrQuery($companyId, $branchId, $guardId, $keys->first())
            ->where('intent.id', $intent->id)->where('intent.status', 'paid')
            ->where('request.status', 'paid')->where('pos.status', 'paid')
            ->whereNotNull('intent.confirmed_at')->whereNotNull('payment.id')
            ->select('request.total', 'intent.amount as intent_amount', 'payment.amount as payment_amount')->first();
        if (! $paid || ! BigDecimal::of($paid->total)->isEqualTo($paid->intent_amount)
            || ! BigDecimal::of($paid->total)->isEqualTo($paid->payment_amount)) {
            return;
        }
        DB::table('dynamic_qr_intents')->where('id', $intent->id)
            ->where('active_checkout_guard_id', $guardId)->where('status', 'paid')
            ->update(['active_checkout_guard_id' => null, 'expires_at' => DB::raw('expires_at')]);
    }
}
