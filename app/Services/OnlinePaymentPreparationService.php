<?php

namespace App\Services;

use App\Actions\BuildStorefrontWhatsAppOrderAction;
use App\Enums\CashSessionStatus;
use App\Models\Branch;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\OnlineOrderRequest;
use App\Models\ProductVariant;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OnlinePaymentPreparationService
{
    public function __construct(private readonly BuildStorefrontWhatsAppOrderAction $catalog, private readonly DeliveryCoverageService $coverage, private readonly OnlineOrderReservationVerifier $reservations) {}

    public function assertUsable(Company $company, Branch $branch, OnlineOrderRequest $preparation): void
    {
        $this->withUsable($company, $branch, $preparation, fn () => null);
    }

    /** Execute local work while the original cash session, preparation and variants remain locked. */
    public function withUsable(Company $company, Branch $branch, OnlineOrderRequest $preparation, callable $operation): mixed
    {
        $validated = false;
        try {
            return DB::transaction(function () use ($company, $branch, $preparation, $operation, &$validated): mixed {
                $validated = false;
                if ($preparation->status !== 'payment_preparation' || ! $preparation->preparation_expires_at || $preparation->preparation_expires_at->isPast()) {
                    throw ValidationException::withMessages(['preparation' => 'La preparación ya no está disponible. Inicia una nueva.']);
                }
                $session = CashSession::query()->forCompany($company)->forBranch($branch)
                    ->whereKey($preparation->preparation_cash_session_id)->where('status', CashSessionStatus::Open->value)
                    ->whereNotNull('active_cash_register_id')->lockForUpdate()->first();
                if (! $session) {
                    throw ValidationException::withMessages(['cash_session' => 'Estamos fuera de horario. Por el momento no podemos recibir pedidos online. Vuelve a intentarlo cuando el restaurante esté atendiendo.']);
                }
                $guard = $preparation->checkout_guard_id ? DB::table('online_checkout_guards')
                    ->where('id', $preparation->checkout_guard_id)->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)->lockForUpdate()->first() : null;
                if (! $guard) {
                    throw ValidationException::withMessages(['preparation' => 'Este checkout necesita revision antes de generar un QR.']);
                }
                if ($guard->capability_revoked_at !== null) {
                    throw new \DomainException('La autorización de este checkout fue revocada.');
                }
                $preparation = OnlineOrderRequest::query()->forCompany($company)->where('branch_id', $branch->id)
                    ->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
                if ($preparation->status !== 'payment_preparation' || ! $preparation->preparation_expires_at || $preparation->preparation_expires_at->isPast()) {
                    throw ValidationException::withMessages(['preparation' => 'La preparación ya no está disponible. Inicia una nueva.']);
                }
                if ((int) $preparation->preparation_cash_session_id !== (int) $session->id) {
                    throw ValidationException::withMessages(['cash_session' => 'La caja de esta preparación cambió. Inicia una nueva.']);
                }
                app(OnlineCommercialVersion::class)->assertUnchanged($preparation);
                $issued = $preparation->pos_order_id && DB::table('online_qr_operations as operation')
                    ->join('dynamic_qr_intents as intent', 'intent.id', '=', 'operation.dynamic_qr_intent_id')
                    ->where('operation.online_order_request_id', $preparation->id)
                    ->where('operation.company_id', $company->id)->where('operation.branch_id', $branch->id)
                    ->whereColumn('intent.company_id', 'operation.company_id')->whereColumn('intent.branch_id', 'operation.branch_id')
                    ->whereIn('intent.generation_phase', ['send_armed', 'generated', 'generation_unknown'])->exists();
                $deliveryAmount = $preparation->delivery_amount ?? '0.00';
                if ($preparation->fulfillment === 'pickup') {
                    if (! BigDecimal::of($deliveryAmount)->isZero()) {
                        throw ValidationException::withMessages(['fulfillment' => 'El recojo no puede tener cargo de envío.']);
                    }
                } elseif ($preparation->fulfillment === 'delivery') {
                    try {
                        $coverage = $this->coverage->calculate($branch, $preparation->delivery_latitude, $preparation->delivery_longitude);
                    } catch (\DomainException) {
                        throw ValidationException::withMessages(['location_confirmed' => 'No se pudo validar la cobertura. Inicia una nueva preparación.']);
                    }
                    $tariffValid = $issued
                        ? DeliveryQuoteService::supportsHistoricalVersion($preparation->delivery_tariff_version)
                        : $preparation->delivery_tariff_version === DeliveryQuoteService::TARIFF_VERSION;
                    $quoteExpired = ! $preparation->delivery_quote_expires_at || (! $issued && $preparation->delivery_quote_expires_at->isPast());
                    $historicalIssuedFreeValid = $issued
                        && $preparation->delivery_tariff_version === 'delivery-2026-1'
                        && $preparation->delivery_coverage === 'free'
                        && $preparation->delivery_quote_status === 'not_required'
                        && $preparation->delivery_route_distance_m === null
                        && BigDecimal::of($deliveryAmount)->isZero()
                        && $coverage['distance_m'] <= ((float) ($preparation->delivery_radius_m ?: 800)) + 0.001;
                    $paidQuoteValid = $preparation->delivery_coverage === 'paid'
                        && $preparation->delivery_quote_status === 'quoted'
                        && $preparation->delivery_quote_provider === 'geoapify'
                        && is_numeric($preparation->delivery_route_distance_m)
                        && ((float) $preparation->delivery_route_distance_m > 0
                            || ($preparation->delivery_tariff_version === DeliveryQuoteService::TARIFF_VERSION && (float) $preparation->delivery_route_distance_m >= 0))
                        && DeliveryQuoteService::priceForRoute((float) $preparation->delivery_route_distance_m, (string) $preparation->delivery_tariff_version) === $deliveryAmount;
                    if ($quoteExpired || ! $tariffValid || (! $historicalIssuedFreeValid && ! $paidQuoteValid)) {
                        throw ValidationException::withMessages(['location_confirmed' => 'La cotizacion vencio o requiere revision. Vuelve a cotizar.']);
                    }
                } else {
                    throw ValidationException::withMessages(['fulfillment' => 'La modalidad del pedido requiere revisión.']);
                }
                $lines = $preparation->items()->get();
                ProductVariant::query()->forCompany($company)->whereIn('id', $lines->pluck('product_variant_id'))->orderBy('id')->lockForUpdate()->get();
                $variantsById = ProductVariant::query()->forCompany($company)->whereIn('id', $lines->pluck('product_variant_id'))->get()->keyBy('id');
                if ($lines->isEmpty() || $variantsById->count() !== $lines->pluck('product_variant_id')->unique()->count()) {
                    throw ValidationException::withMessages(['items' => 'Los productos cambiaron. Inicia una nueva preparación.']);
                }
                $items = $lines->groupBy('product_variant_id')->map(function ($group, $id) use ($variantsById): array {
                    $variant = $variantsById[$id];
                    $selectable = $variant->promotion && $variant->promotion->selectionGroups()->exists()
                        && $group->every(fn ($line) => $line->configuration !== null && (int) $line->quantity === 1);

                    return ['variant_ulid' => $variant->ulid, 'quantity' => $selectable ? 1 : $group->sum('quantity')];
                })->values();
                if ($preparation->pos_order_id) {
                    $variants = $this->catalog->visibleVariants($company, $items);
                    $this->reservations->verify($preparation, $session);
                } else {
                    $variants = $this->catalog->validatedVariants($company, $branch, $items);
                }
                $total = BigDecimal::zero();
                foreach ($lines as $line) {
                    $variant = $variants->get($variantsById[$line->product_variant_id]->ulid);
                    $configurationService = app(OnlinePizzaConfiguration::class);
                    try {
                        $current = $line->configuration !== null
                            ? $configurationService->calculate($company, $variant, $line->configuration['selection'] ?? []) : null;
                    } catch (\DomainException) {
                        $current = null;
                    }
                    if ($line->configuration !== null && ($current === null || ! $configurationService->matches($line->configuration, $current))) {
                        // The reservation verifier above must already have checked the original order.
                        // Only a previously issued intent may use the historical pricing rules.
                        try {
                            $current = $issued ? app(PizzaExtraEligibility::class)->withLegacy(
                                fn () => $configurationService->calculate($company, $variant, $line->configuration['selection'] ?? [])
                            ) : null;
                        } catch (\DomainException) {
                            $current = null;
                        }
                        if ($current === null || ! $configurationService->matches($line->configuration, $current)) {
                            throw ValidationException::withMessages(['items' => 'La configuracion cambio. Inicia una nueva preparacion.']);
                        }
                    }
                    if (! BigDecimal::of($current['unit_price'] ?? $variant->price)->isEqualTo($line->unit_price)) {
                        throw ValidationException::withMessages(['items' => 'Los precios cambiaron. Inicia una nueva preparación.']);
                    }
                    $lineTotal = BigDecimal::of($line->unit_price)->multipliedBy($line->quantity);
                    if ($line->quantity < 1 || ! $lineTotal->isEqualTo($line->subtotal)) {
                        throw ValidationException::withMessages(['preparation' => 'El importe de la preparación no es válido.']);
                    }
                    $total = $total->plus($lineTotal);
                }
                if (! $total->plus($deliveryAmount)->isEqualTo($preparation->total) || ! $total->isEqualTo($preparation->subtotal)) {
                    throw ValidationException::withMessages(['preparation' => 'El importe de la preparación no es válido.']);
                }
                $validated = true;

                return $operation($preparation, $session);
            }, 3);
        } catch (ValidationException $exception) {
            if (! $validated) {
                OnlineOrderRequest::query()->forCompany($company)->where('branch_id', $branch->id)->whereKey($preparation->id)
                    ->where('status', 'payment_preparation')->update(['status' => 'preparation_invalidated']);
            }
            throw $exception;
        }
    }
}
