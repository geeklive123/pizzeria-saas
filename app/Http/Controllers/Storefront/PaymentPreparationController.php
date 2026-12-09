<?php

namespace App\Http\Controllers\Storefront;

use App\Actions\CreateOnlineOrderRequestAction;
use App\Actions\DynamicQrAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\OnlineOrderRequest as OrderInput;
use App\Models\DynamicQrIntent;
use App\Models\OnlineOrderRequest;
use App\Models\OnlineOrderRequestItem;
use App\Services\ActiveBankCheckLimiter;
use App\Services\CreatePendingOnlineOrder;
use App\Services\CurrentCashSessionService;
use App\Services\EmitOnlineDynamicQr;
use App\Services\OnlineCheckoutGuard;
use App\Services\OnlineCommercialVersion;
use App\Services\OnlinePaymentPreparationService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentPreparationController extends Controller
{
    public function recoverIdentity(Request $request, OnlineCheckoutGuard $guard): JsonResponse
    {
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        $scoped = 'online_checkout_capability_'.$company->id.'_'.$branch->id;
        $guardId = $guard->recover($request, $company, $branch, $request->cookie($scoped) ?? $request->cookie('online_checkout_capability'));
        $linked = DB::table('dynamic_qr_intents as intent')
            ->join('online_qr_operations as operation', 'operation.dynamic_qr_intent_id', '=', 'intent.id')
            ->join('online_order_requests as request', 'request.id', '=', 'operation.online_order_request_id')
            ->where('intent.active_checkout_guard_id', $guardId)
            ->where('request.checkout_guard_id', $guardId)
            ->where('request.company_id', $company->id)->where('request.branch_id', $branch->id)
            ->select('request.idempotency_key')->first();
        if ($linked) {
            return response()->json(['found' => true, 'idempotency_key' => $linked->idempotency_key, 'bank_review' => true])->header('Cache-Control', 'no-store');
        }
        abort_if(DB::table('dynamic_qr_intents')->where('active_checkout_guard_id', $guardId)->exists(), 409, 'Este checkout requiere revisión.');
        $preparations = OnlineOrderRequest::query()->forCompany($company)->where('branch_id', $branch->id)
            ->where('checkout_guard_id', $guardId)->where('status', 'payment_preparation')->limit(2)->get(['idempotency_key']);
        abort_if($preparations->count() > 1, 409, 'Este checkout requiere revisión.');

        return response()->json($preparations->isEmpty() ? ['found' => false] : [
            'found' => true, 'idempotency_key' => $preparations->first()->idempotency_key, 'bank_review' => false,
        ])->header('Cache-Control', 'no-store');
    }

    public function revokeIdentity(Request $request, OnlineCheckoutGuard $guard): JsonResponse
    {
        $guard->revoke($request, $request->attributes->get('storefrontCompany'), $request->attributes->get('storefrontBranch'));

        return response()->json(['revoked' => true])->header('Cache-Control', 'no-store');
    }

    public function qrStatus(Request $request): JsonResponse
    {
        abort_if($request->query->count() !== 0, 422);
        abort_if(array_diff(array_keys($request->all()), ['idempotency_key']) !== [], 422);
        $data = $request->validate(['idempotency_key' => ['required', 'uuid:4']]);
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        // A UUID is a bearer capability. Verify the entire persisted context in
        // one query and never turn a public request into a bank API call.
        try {
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
            $intent = $this->authorizedQrQuery($company->id, $branch->id, $guardId, $data['idempotency_key'])
                ->select('intent.status', 'intent.expires_at', 'request.status as request_status', 'request.id as request_id',
                    'request.total as request_total', 'request.fulfillment', 'pos.status as pos_status', 'pos.operational_number',
                    'payment.amount as payment_amount', 'intent.qr_image', 'intent.amount as intent_amount',
                    'request.subtotal', 'request.delivery_amount', 'request.customer_name', 'request.customer_phone',
                    'request.delivery_address', 'request.delivery_reference', 'request.delivery_latitude', 'request.delivery_longitude', 'request.notes')
                ->selectRaw('CASE WHEN payment.id IS NULL THEN 0 ELSE 1 END AS paid_verified')->first();
        } catch (QueryException) {
            return $this->unavailable();
        }
        abort_unless($intent && in_array($intent->status, ['creating', 'pending', 'paid', 'failed', 'generation_unknown', 'cancelled', 'reconciliation_required'], true), 404);

        $publicStatus = match ($intent->status) {
            'pending' => $intent->request_status !== 'payment_preparation' || ($intent->expires_at && now()->gte(CarbonImmutable::parse($intent->expires_at, 'UTC'))) ? 'review' : 'pending',
            'paid' => $intent->paid_verified && $intent->request_status === 'paid' && $intent->pos_status === 'paid'
                && BigDecimal::of($intent->payment_amount)->isEqualTo($intent->request_total) ? 'paid' : 'review',
            default => 'review',
        };

        if ($publicStatus === 'pending') {
            try {
                DB::transaction(function () use ($intent, $company, $branch, $guardId): void {
                    $record = OnlineOrderRequest::query()->forCompany($company)->where('branch_id', $branch->id)
                        ->where('checkout_guard_id', $guardId)->whereKey($intent->request_id)->lockForUpdate()->firstOrFail();
                    app(OnlineCommercialVersion::class)->assertUnchanged($record);
                });
            } catch (ValidationException $exception) {
                $publicStatus = 'review';
            } catch (QueryException $exception) {
                return $this->unavailable();
            }
        }
        $body = ['status' => $publicStatus];
        if ($publicStatus === 'pending' && $intent->qr_image && $intent->expires_at
            && BigDecimal::of($intent->intent_amount)->isEqualTo($intent->request_total)) {
            $body += ['code' => 'WEB-'.str_pad((string) $intent->request_id, 6, '0', STR_PAD_LEFT),
                'order_number' => $intent->operational_number === null ? null : '#'.str_pad((string) $intent->operational_number, 6, '0', STR_PAD_LEFT),
                'amount' => (string) BigDecimal::of($intent->request_total)->toScale(2),
                'subtotal' => (string) BigDecimal::of($intent->subtotal)->toScale(2),
                'delivery_amount' => (string) BigDecimal::of($intent->delivery_amount ?? '0')->toScale(2),
                'fulfillment' => $intent->fulfillment, 'customer_name' => $intent->customer_name,
                'customer_phone' => $intent->customer_phone, 'delivery_address' => $intent->delivery_address,
                'delivery_reference' => $intent->delivery_reference, 'delivery_latitude' => $intent->delivery_latitude,
                'delivery_longitude' => $intent->delivery_longitude, 'notes' => $intent->notes,
                'qr_image' => $intent->qr_image, 'expires_at' => CarbonImmutable::parse($intent->expires_at, 'UTC')->toIso8601String(),
                'items' => OnlineOrderRequestItem::query()->where('online_order_request_id', $intent->request_id)
                    ->orderBy('id')->get(['product_name', 'variant_name', 'quantity', 'unit_price', 'subtotal', 'configuration'])];
        } elseif ($publicStatus === 'pending') {
            $body['status'] = 'review';
        }
        if ($publicStatus === 'paid') {
            $body += ['code' => 'WEB-'.str_pad((string) $intent->request_id, 6, '0', STR_PAD_LEFT),
                'order_number' => $intent->operational_number === null ? null : '#'.str_pad((string) $intent->operational_number, 6, '0', STR_PAD_LEFT),
                'amount' => (string) BigDecimal::of($intent->request_total)->toScale(2), 'fulfillment' => $intent->fulfillment];
            try {
                $body['items'] = OnlineOrderRequestItem::query()->where('online_order_request_id', $intent->request_id)
                    ->orderBy('id')->get(['product_name', 'variant_name', 'quantity', 'subtotal']);
            } catch (QueryException) {
                return $this->unavailable();
            }
        }

        return response()->json($body)->header('Cache-Control', 'no-store');
    }

    public function verifyQr(Request $request, DynamicQrAction $action): JsonResponse
    {
        // The local-status path performs the same strict context and capability checks.
        $status = $this->qrStatus($request);
        if ($status->getStatusCode() !== 200 || ($status->getData(true)['status'] ?? null) !== 'pending') {
            return $status;
        }
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        try {
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
            $row = $this->authorizedQrQuery($company->id, $branch->id, $guardId, $request->input('idempotency_key'))
                ->where('intent.status', 'pending')->select('intent.id')->first();
            abort_unless($row, 404);
            $intent = DynamicQrIntent::query()->findOrFail($row->id);
            $retryAfter = null;
            $checked = $action->check($intent, minimumPollSeconds: 15, skipPaid: true,
                beforeBankQuery: function () use (&$retryAfter): bool {
                    $retryAfter = app(ActiveBankCheckLimiter::class)->admit();

                    return $retryAfter === null;
                });
            if ($retryAfter !== null) {
                return response()->json(['message' => 'Espera antes de volver a comprobar el pago.'], 429)
                    ->header('Retry-After', (string) $retryAfter)->header('Cache-Control', 'no-store');
            }
            if (in_array($checked->issue_code, ['bank_unreachable', 'status_check_failed'], true)) {
                return response()->json(['message' => 'No se pudo consultar al banco.'], 503)
                    ->header('Retry-After', '30')->header('Cache-Control', 'no-store');
            }
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'No se pudo verificar el pago. Intentalo nuevamente.'], 503)
                ->header('Retry-After', '5')->header('Cache-Control', 'no-store');
        } catch (QueryException) {
            return $this->unavailable();
        }

        // Never expose bank identifiers or infer payment from a bank response alone.
        return $this->qrStatus($request);
    }

    private function authorizedQrQuery(int $companyId, int $branchId, int $guardId, string $key): Builder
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

    public function qr(Request $request, EmitOnlineDynamicQr $emitter): JsonResponse
    {
        abort_unless(config('storefront.delivery_payment_preparation_enabled') && config('storefront.online_dynamic_qr_enabled'), 404);
        abort_if(config('storefront.demo_mode', true), 403);
        $data = $request->validate(['idempotency_key' => ['required', 'uuid:4']]);
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        try {
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
            $preparation = OnlineOrderRequest::query()->forCompany($company)->where('branch_id', $branch->id)
                ->where('idempotency_key', $data['idempotency_key'])->where('checkout_guard_id', $guardId)->where('is_fence', false)->firstOrFail();
            $intent = $emitter->execute($company, $branch, $preparation);
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['qr' => $exception->getMessage()]);
        } catch (QueryException) {
            return $this->unavailable();
        }

        // The bank response may arrive after another request invalidated this
        // preparation. Never return its image for that stale version.
        try {
            $current = OnlineOrderRequest::query()->whereKey($preparation->id)->where('status', 'payment_preparation')->exists();
            $authorized = DB::table('online_checkout_guards')->where('id', $guardId)
                ->where('company_id', $company->id)->where('branch_id', $branch->id)
                ->whereNull('capability_revoked_at')->exists();
        } catch (QueryException) {
            return $this->unavailable();
        }
        abort_unless($authorized, 404);
        $expired = $intent->expires_at->isPast();

        return response()->json(['status' => (! $current || $expired) && $intent->status->value === 'pending' ? 'review' : $intent->status->value,
            'qr_image' => $current && ! $expired && $intent->status->value === 'pending' ? $intent->qr_image : null,
            'amount' => $intent->amount, 'expires_at' => $intent->expires_at->toIso8601String()])->header('Cache-Control', 'no-store');
    }

    public function order(Request $request, CreatePendingOnlineOrder $orders): JsonResponse
    {
        abort_unless(config('storefront.delivery_payment_preparation_enabled') && config('storefront.online_dynamic_qr_enabled'), 404);
        abort_if(config('storefront.demo_mode', true), 403);
        $data = $request->validate(['idempotency_key' => ['required', 'uuid:4']]);
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        try {
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
            $preparation = OnlineOrderRequest::query()->forCompany($company)->where('branch_id', $branch->id)
                ->where('idempotency_key', $data['idempotency_key'])->where('checkout_guard_id', $guardId)->where('is_fence', false)->firstOrFail();
            $orders->execute($company, $branch, $preparation);
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['order' => $exception->getMessage()]);
        } catch (QueryException) {
            return $this->unavailable();
        }

        return response()->json(['ready' => true])->header('Cache-Control', 'no-store');
    }

    public function availability(Request $request, CurrentCashSessionService $cash): JsonResponse
    {
        abort_unless(config('storefront.delivery_payment_preparation_enabled'), 404);

        try {
            $open = $cash->forBranch($request->attributes->get('storefrontCompany'), $request->attributes->get('storefrontBranch')) !== null;
        } catch (QueryException) {
            return $this->unavailable();
        }

        return response()->json(['open' => $open])->header('Cache-Control', 'no-store');
    }

    public function store(OrderInput $request, CreateOnlineOrderRequestAction $create, OnlinePaymentPreparationService $readiness): JsonResponse
    {
        abort_unless(config('storefront.delivery_payment_preparation_enabled'), 404);
        abort_if(config('storefront.demo_mode', true), 403);
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        try {
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
            $preparation = $create->execute($company, $branch, $request->validated(), true, $guardId);
            $readiness->assertUsable($company, $branch, $preparation);
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['location_confirmed' => $exception->getMessage()]);
        } catch (QueryException) {
            return $this->unavailable();
        }

        return $this->summary($preparation);
    }

    public function resolve(Request $request, CreateOnlineOrderRequestAction $create, OnlinePaymentPreparationService $readiness): JsonResponse
    {
        abort_unless(config('storefront.delivery_payment_preparation_enabled'), 404);
        $data = $request->validate(['idempotency_key' => ['required', 'uuid:4']]);
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        try {
            $preparation = $create->resolve($company, $branch, $data['idempotency_key']);
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
        } catch (QueryException) {
            return $this->unavailable();
        }
        if ($preparation->is_fence) {
            return response()->json(['created' => false])->header('Cache-Control', 'no-store');
        }
        abort_unless($preparation->checkout_guard_id !== null && (int) $preparation->checkout_guard_id === $guardId, 404);
        abort_unless(in_array($preparation->status, ['payment_preparation', 'preparation_cancelled', 'preparation_invalidated'], true), 404);
        if ($preparation->status === 'preparation_cancelled' && $preparation->pos_order_id === null) {
            return response()->json(['created' => true, 'ready' => false, 'cancelled' => true])->header('Cache-Control', 'no-store');
        }
        try {
            $readiness->assertUsable($company, $branch, $preparation);
        } catch (ValidationException $exception) {
            return response()->json(['created' => true, 'ready' => false, 'message' => collect($exception->errors())->flatten()->first()])->header('Cache-Control', 'no-store');
        } catch (QueryException) {
            return $this->unavailable();
        }

        return $this->summary($preparation);
    }

    public function cancel(Request $request): JsonResponse
    {
        abort_unless(config('storefront.delivery_payment_preparation_enabled'), 404);
        $data = $request->validate(['idempotency_key' => ['required', 'uuid:4']]);
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        try {
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
            $cancelled = DB::transaction(function () use ($request, $data, $guardId): bool {
                $preparation = OnlineOrderRequest::query()->forCompany($request->attributes->get('storefrontCompany'))
                    ->where('branch_id', $request->attributes->get('storefrontBranch')->id)
                    ->where('checkout_guard_id', $guardId)
                    ->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->firstOrFail();
                if ($preparation->status === 'paid') {
                    abort(409, 'Este pedido ya tiene un pago confirmado. Contacta al restaurante.');
                }
                abort_unless(in_array($preparation->status, ['payment_preparation', 'preparation_cancelled', 'preparation_invalidated'], true), 404);
                if ($preparation->pos_order_id !== null) {
                    if (DB::table('payments')->where('order_id', $preparation->pos_order_id)->where('status', 'completed')->exists()
                        || DB::table('dynamic_qr_intents')->where('order_id', $preparation->pos_order_id)->where('status', 'paid')->exists()) {
                        abort(409, 'Este pedido ya tiene un pago confirmado. Contacta al restaurante.');
                    }
                    if ($preparation->status === 'payment_preparation') {
                        $preparation->update(['status' => 'preparation_invalidated']);
                    }

                    return false;
                }
                if ($preparation->status !== 'preparation_cancelled') {
                    $preparation->update(['status' => 'preparation_cancelled']);
                }

                return true;
            }, 3);
        } catch (QueryException) {
            return $this->unavailable();
        }

        if (! $cancelled) {
            return response()->json(['message' => 'El QR anterior puede seguir vigente. Contacta al restaurante para revisar el pago.'], 409)->header('Cache-Control', 'no-store');
        }

        return response()->json(['cancelled' => true])->header('Cache-Control', 'no-store');
    }

    private function summary(OnlineOrderRequest $preparation): JsonResponse
    {
        return response()->json(['created' => true, 'ready' => true, 'subtotal' => $preparation->subtotal, 'total' => $preparation->total,
            'expires_at' => $preparation->preparation_expires_at->toIso8601String()])->header('Cache-Control', 'no-store');
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['message' => 'No se pudo verificar la preparación. Inténtalo nuevamente.'], 503)->header('Cache-Control', 'no-store');
    }
}
