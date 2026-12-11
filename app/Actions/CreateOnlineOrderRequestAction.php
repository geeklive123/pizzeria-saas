<?php

namespace App\Actions;

use App\Enums\ProductType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\OnlineOrderRequest;
use App\Models\ProductVariant;
use App\Services\CurrentCashSessionService;
use App\Services\DeliveryCoverageService;
use App\Services\DeliveryQuoteService;
use App\Services\OnlineCommercialVersion;
use App\Services\OnlinePizzaConfiguration;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateOnlineOrderRequestAction
{
    public function __construct(private readonly BuildStorefrontWhatsAppOrderAction $catalog, private readonly DeliveryCoverageService $coverage, private readonly CurrentCashSessionService $cash, private readonly DeliveryQuoteService $quotes) {}

    public function execute(Company $company, Branch $branch, array $data, bool $prepare = false, ?int $checkoutGuardId = null): OnlineOrderRequest
    {
        if ($prepare && ! $checkoutGuardId) {
            throw ValidationException::withMessages(['preparation' => 'No se pudo verificar el checkout.']);
        }
        if ($prepare && (! config('storefront.delivery_payment_preparation_enabled')
            || ! in_array($data['fulfillment'] ?? null, ['pickup', 'delivery'], true)
            || (($data['fulfillment'] ?? null) === 'pickup' && ! config('storefront.online_dynamic_qr_enabled')))) {
            throw ValidationException::withMessages(['fulfillment' => 'La preparación de este pedido no está disponible.']);
        }
        $items = collect($data['items'])->sortBy('variant_ulid')->values();
        $hasConfiguration = $items->contains(fn ($item) => array_key_exists('configuration', $item));
        if ($hasConfiguration && ! config('storefront.online_configured_pizza_enabled')) {
            throw ValidationException::withMessages(['items' => 'La compra de pizzas configuradas todavía no está disponible.']);
        }
        if ($items->groupBy('variant_ulid')->contains(fn ($group) => $group->count() > 1
            && $group->contains(fn ($item) => ! isset($item['configuration'])))) {
            throw ValidationException::withMessages(['items' => 'No se pueden repetir productos sin configuración independiente.']);
        }
        $canonical = [
            'customer_name' => $data['customer_name'],
            'customer_phone' => $data['customer_phone'],
            'notes' => $data['notes'] ?? null,
            'fulfillment' => 'pickup',
            'items' => $items->map(fn ($item) => ['variant_ulid' => $item['variant_ulid'], 'quantity' => (int) $item['quantity']]
                + (isset($item['configuration']) ? ['configuration' => $item['configuration']] : []))->all(),
        ];
        $delivery = [];
        if (($data['fulfillment'] ?? 'pickup') === 'delivery') {
            $latitude = number_format((float) $data['latitude'], 7, '.', '');
            $longitude = number_format((float) $data['longitude'], 7, '.', '');
            $canonical['fulfillment'] = 'delivery';
            $canonical['delivery'] = ['address' => $data['address'], 'reference' => $data['reference'] ?? null, 'latitude' => $latitude, 'longitude' => $longitude];
        }
        $hash = hash_hmac('sha256', json_encode($canonical, JSON_THROW_ON_ERROR), (string) config('app.key'));
        $existing = $this->find($company, $branch, $data['idempotency_key']);
        if ($existing) {
            if ($checkoutGuardId && (($prepare && $existing->checkout_guard_id === null)
                || ($existing->checkout_guard_id !== null && (int) $existing->checkout_guard_id !== $checkoutGuardId))) {
                throw ValidationException::withMessages(['idempotency_key' => 'La clave no corresponde a este checkout.']);
            }

            return $this->assertSameRequest($existing, $hash, $prepare);
        }
        if ($canonical['fulfillment'] === 'delivery') {
            $result = $this->quotes->validate($branch, $latitude, $longitude, $data['quote_token'] ?? '');
            $origin = $this->coverage->origin($branch);
            $delivery = ['delivery_address' => $data['address'], 'delivery_reference' => $data['reference'] ?? null,
                'delivery_latitude' => $latitude, 'delivery_longitude' => $longitude, 'delivery_distance_m' => $result['distance_m'],
                'delivery_origin_latitude' => $origin['latitude'], 'delivery_origin_longitude' => $origin['longitude'], 'delivery_radius_m' => $origin['free_radius_m'],
                'delivery_coverage' => $result['coverage'], 'delivery_quote_status' => $result['coverage'] === 'free' ? 'not_required' : 'quoted',
                'delivery_route_distance_m' => $result['route_distance_m'], 'delivery_amount' => $result['amount'],
                'delivery_quote_provider' => $result['provider'], 'delivery_tariff_version' => $result['tariff_version'],
                'delivery_quote_expires_at' => CarbonImmutable::createFromTimestampUTC($result['expires_at'])];
        }

        try {
            $created = DB::transaction(function () use ($company, $branch, $data, $items, $hash, $delivery, $prepare, $checkoutGuardId, $hasConfiguration): ?OnlineOrderRequest {
                $session = null;
                if ($prepare) {
                    $session = $this->cash->forBranch($company, $branch, true);
                    if (! $session) {
                        throw ValidationException::withMessages(['cash_session' => 'Estamos fuera de horario. Por el momento no podemos recibir pedidos online. Vuelve a intentarlo cuando el restaurante esté atendiendo.']);
                    }
                }
                if ($checkoutGuardId) {
                    $guard = DB::table('online_checkout_guards')->where('id', $checkoutGuardId)
                        ->where('company_id', $company->id)->where('branch_id', $branch->id)->lockForUpdate()->first();
                    if (! $guard) {
                        throw ValidationException::withMessages(['preparation' => 'No se pudo verificar el checkout.']);
                    }
                    if ($guard->capability_revoked_at !== null) {
                        throw new \DomainException('La autorización de este checkout fue revocada.');
                    }
                    // Release only an independently verified settled operation. Historical
                    // authorization remains attached to the request, not this active slot.
                    app(\App\Services\OnlineCheckoutSettlement::class)->releaseVerifiedPaid($company->id, $branch->id, $guard->id);
                    // The bank obligation is retained even after local expiry or cancellation.
                    $legacyObligation = DB::table('online_qr_operations as operation')
                        ->join('online_order_requests as previous', 'previous.id', '=', 'operation.online_order_request_id')
                        ->join('dynamic_qr_intents as intent', 'intent.id', '=', 'operation.dynamic_qr_intent_id')
                        ->where('previous.company_id', $company->id)->where('previous.branch_id', $branch->id)
                        ->whereNull('previous.checkout_guard_id')
                        ->whereNotExists(function ($query): void {
                            $query->selectRaw('1')->from('online_unissued_resolutions as resolution')
                                ->whereColumn('resolution.online_order_request_id', 'previous.id')
                                ->whereColumn('resolution.company_id', 'previous.company_id')
                                ->whereColumn('resolution.branch_id', 'previous.branch_id')
                                ->whereColumn('resolution.dynamic_qr_intent_id', 'intent.id')
                                ->whereColumn('operation.company_id', 'previous.company_id')
                                ->whereColumn('operation.branch_id', 'previous.branch_id')
                                ->whereColumn('operation.pos_order_id', 'previous.pos_order_id')
                                ->whereColumn('intent.company_id', 'previous.company_id')
                                ->whereColumn('intent.branch_id', 'previous.branch_id')
                                ->whereColumn('intent.order_id', 'operation.pos_order_id')
                                ->whereColumn('intent.cash_session_id', 'operation.cash_session_id')
                                ->whereColumn('intent.amount', 'previous.total')
                                ->whereIn('intent.status', ['failed', 'cancelled'])->where('intent.generation_phase', 'error_confirmed')
                                ->whereNotNull('intent.issue_code')->whereNull('intent.bank_qr_id')->whereNull('intent.qr_image')->whereNull('intent.bank_status')->whereNull('intent.confirmed_at')
                                ->whereNull('intent.payment_id')->whereNull('intent.active_checkout_guard_id')
                                ->whereNull('intent.last_checked_at')->whereNull('intent.reconciliation_data')
                                ->whereNotExists(fn ($observations) => $observations->selectRaw('1')->from('bank_qr_observations as observation')
                                    ->whereColumn('observation.dynamic_qr_intent_id', 'intent.id'))
                                ->whereNotExists(fn ($payments) => $payments->selectRaw('1')->from('payments as payment')
                                    ->whereColumn('payment.order_id', 'operation.pos_order_id'));
                        })->exists();
                    if ($legacyObligation || DB::table('dynamic_qr_intents')->where('active_checkout_guard_id', $guard->id)->exists()) {
                        // Preserve the issued snapshot so the customer can recover
                        // its QR and a later bank confirmation remains valid.
                        return null;
                    }
                    // Invalidate earlier unissued versions before creating the next one.
                    OnlineOrderRequest::query()->where('checkout_guard_id', $guard->id)
                        ->where('status', 'payment_preparation')->where('idempotency_key', '<>', $data['idempotency_key'])
                        ->update(['status' => 'preparation_invalidated']);
                }
                if ($prepare) {
                    ProductVariant::query()->forCompany($company)->whereIn('ulid', $items->pluck('variant_ulid'))->orderBy('id')->lockForUpdate()->get();
                }
                $visible = $this->catalog->visibleVariants($company, $items->unique('variant_ulid')->values());
                $aggregated = $items->groupBy('variant_ulid')->map(function ($group, $id) use ($visible): array {
                    $variant = $visible->get($id);
                    // Selectable-pizza promotion availability answers feasibility for one only.
                    // The conversion reserves the exact chosen ingredients transactionally.
                    $oneOnly = $variant->promotion && $variant->promotion->selectionGroups()->exists()
                        && $group->every(fn ($item) => isset($item['configuration']) && (int) $item['quantity'] === 1);

                    return ['variant_ulid' => $id, 'quantity' => $oneOnly ? 1 : $group->sum('quantity')];
                })->values();
                $variants = $this->catalog->validatedVariants($company, $branch, $aggregated);
                $subtotal = BigDecimal::zero();
                $lines = [];
                $stockLines = [];
                foreach ($items as $item) {
                    $variant = $variants->get($item['variant_ulid']);
                    $configuration = isset($item['configuration']) ? app(OnlinePizzaConfiguration::class)->calculate($company, $variant, $item['configuration']) : null;
                    if ($configuration && ! app(OnlinePizzaConfiguration::class)->supported($company, $configuration)) {
                        throw ValidationException::withMessages(['items' => 'Esta configuración todavía no está disponible para compra.']);
                    }
                    if ($configuration && (! isset($item['expected_unit_price'])
                        || ! BigDecimal::of($item['expected_unit_price'])->isEqualTo($configuration['unit_price']))) {
                        throw ValidationException::withMessages(['items' => 'El precio cambió. Revisa la configuración antes de confirmar.']);
                    }
                    if ($configuration && $variant->promotion && (int) $item['quantity'] !== 1) {
                        throw ValidationException::withMessages(['items' => 'Cada promoción configurada debe agregarse como una línea individual.']);
                    }
                    $stockLines[] = ['variant' => $variant, 'quantity' => (int) $item['quantity'], 'configuration' => $configuration];
                    $unitPrice = $configuration['unit_price'] ?? $variant->price;
                    $line = BigDecimal::of($unitPrice)->multipliedBy((int) $item['quantity'])->toScale(2, RoundingMode::HalfUp);
                    $subtotal = $subtotal->plus($line);
                    $lines[] = ['company_id' => $company->id, 'branch_id' => $branch->id,
                        'product_variant_id' => $variant->id, 'product_name' => $variant->product->name,
                        'variant_name' => $variant->name, 'quantity' => (int) $item['quantity'],
                        'was_promotion' => $variant->promotion !== null || $variant->product->type === ProductType::Combo,
                        'unit_price' => $unitPrice, 'subtotal' => (string) $line,
                        'configuration' => $configuration];
                }
                if ($hasConfiguration) {
                    try {
                        app(\App\Services\OnlineToppingAvailability::class)->assertOrderStock($company, $branch, $stockLines);
                    } catch (\DomainException $exception) {
                        throw ValidationException::withMessages(['items' => $exception->getMessage()]);
                    }
                }
                $productTotal = (string) $subtotal->toScale(2, RoundingMode::HalfUp);
                $total = (string) $subtotal->plus($delivery['delivery_amount'] ?? '0')->toScale(2, RoundingMode::HalfUp);
                $request = OnlineOrderRequest::query()->create([
                    'company_id' => $company->id, 'branch_id' => $branch->id,
                    'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash,
                    'customer_name' => $data['customer_name'], 'customer_phone' => $data['customer_phone'],
                    'notes' => $data['notes'] ?? null, 'fulfillment' => $delivery ? 'delivery' : 'pickup',
                    'status' => $prepare ? 'payment_preparation' : 'pending_confirmation', 'subtotal' => $productTotal, 'total' => $total,
                ] + $delivery + ($checkoutGuardId ? ['checkout_guard_id' => $checkoutGuardId] : [])
                    + ($prepare ? ['preparation_cash_session_id' => $session->id, 'preparation_expires_at' => now()->addMinutes((int) config('storefront.delivery_payment_preparation_minutes', 15))] : []));
                $request->items()->createMany($lines);
                if ($prepare || $hasConfiguration) {
                    app(OnlineCommercialVersion::class)->capture($request);
                }

                return $request;
            }, 3);
            if (! $created) {
                throw ValidationException::withMessages(['preparation' => 'El QR anterior puede seguir vigente. Contacta al restaurante para revisar el pago.']);
            }

            return $created;
        } catch (QueryException $exception) {
            $existing = $this->find($company, $branch, $data['idempotency_key']);
            if ($existing) {
                if ($checkoutGuardId && (($prepare && $existing->checkout_guard_id === null)
                    || ($existing->checkout_guard_id !== null && (int) $existing->checkout_guard_id !== $checkoutGuardId))) {
                    throw ValidationException::withMessages(['idempotency_key' => 'La clave no corresponde a este checkout.']);
                }

                return $this->assertSameRequest($existing, $hash, $prepare);
            }
            throw $exception;
        }
    }

    private function find(Company $company, Branch $branch, string $key): ?OnlineOrderRequest
    {
        return OnlineOrderRequest::query()->forCompany($company)->where('branch_id', $branch->id)
            ->where('idempotency_key', $key)->first();
    }

    private function assertSameRequest(OnlineOrderRequest $request, string $hash, bool $prepare): OnlineOrderRequest
    {
        $isPreparation = $request->status === 'payment_preparation' || str_starts_with($request->status, 'preparation_');
        if ($request->is_fence || $isPreparation !== $prepare || ($prepare && $request->status !== 'payment_preparation') || ! hash_equals($request->request_hash, $hash)) {
            throw ValidationException::withMessages(['idempotency_key' => 'La clave ya corresponde a otra solicitud.']);
        }

        return $request;
    }

    /** Atomically fence a key or return the request that won the race. */
    public function resolve(Company $company, Branch $branch, string $key): OnlineOrderRequest
    {
        $existing = $this->find($company, $branch, $key);
        if ($existing) {
            return $existing;
        }

        try {
            return OnlineOrderRequest::query()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'idempotency_key' => $key, 'request_hash' => str_repeat('0', 64), 'is_fence' => true,
                'customer_name' => '', 'customer_phone' => '', 'fulfillment' => 'pickup',
                'status' => 'cancelled', 'subtotal' => '0.00', 'total' => '0.00',
            ]);
        } catch (QueryException $exception) {
            $existing = $this->find($company, $branch, $key);
            if ($existing) {
                return $existing;
            }
            throw $exception;
        }
    }
}
