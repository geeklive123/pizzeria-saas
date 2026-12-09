<?php

namespace App\Actions;

use App\Enums\ProductType;
use App\Models\Branch;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\DeliveryQuoteService;
use App\Services\OnlineCommercialVersion;
use App\Services\OnlineOrderActionContext;
use App\Services\OnlinePizzaConfiguration;
use App\Services\OrderTotalsService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Runs inside the transaction that has locked and authorized the online request. */
class ConvertOnlineOrderRequestAction
{
    public function __construct(
        private readonly CreateTakeawayOrderAction $createOrder,
        private readonly AddOrderItemAction $addItem,
        private readonly OrderTotalsService $totals,
        private readonly UpdateOrderDeliveryChargeAction $deliveryCharge,
        private readonly AddConfiguredPizzaAction $configuredPizza,
        private readonly AddPromotionToOrderAction $promotion,
        private readonly OnlinePizzaConfiguration $configurations,
        private readonly OnlineCommercialVersion $versions,
    ) {}

    public function execute(OnlineOrderRequest $request, User $user, ?OnlineOrderActionContext $online = null): Order
    {
        if ($online) {
            $online->assertRequest($request, $user);
        } else {
            if ($request->status !== 'pending_confirmation') {
                throw new DomainException('La solicitud no está disponible para conversión al POS.');
            }
            if (! config('storefront.online_pos_conversion_enabled')) {
                throw new DomainException('La conversión de pedidos online al POS está desactivada.');
            }
        }

        $request->loadMissing(['company', 'items']);
        $configured = $request->items->contains(fn ($line) => $line->configuration !== null);
        $hasCommercialVersion = DB::table('online_commercial_versions')->where('online_order_request_id', $request->id)->exists();
        if ($configured || $hasCommercialVersion) {
            $this->versions->assertUnchanged($request);
        }
        $branch = Branch::query()->where('company_id', $request->company_id)->findOrFail($request->branch_id);
        if (! in_array($request->fulfillment, ['pickup', 'delivery'], true) || $request->items->isEmpty()) {
            throw new DomainException('La solicitud no contiene un pedido válido de recojo.');
        }
        $deliveryAmount = '0.00';
        if ($request->fulfillment === 'delivery') {
            if (! $request->delivery_address) {
                throw new DomainException('El delivery necesita una dirección válida.');
            }
            if ($request->delivery_coverage === 'paid' && $request->delivery_quote_status === 'quoted') {
                if (($online && (! $request->delivery_quote_expires_at || $request->delivery_quote_expires_at->isPast()))
                    || $request->delivery_quote_provider !== 'geoapify'
                    || $request->delivery_tariff_version !== 'delivery-2026-1'
                    || ! is_numeric($request->delivery_route_distance_m)
                    || DeliveryQuoteService::priceForRoute((float) $request->delivery_route_distance_m) !== $request->delivery_amount) {
                    throw new DomainException('La cotización histórica no es válida para la conversión.');
                }
                $deliveryAmount = $request->delivery_amount;
            } elseif ($request->delivery_coverage !== 'free' || $request->delivery_quote_status !== 'not_required'
                || ($request->delivery_amount !== null && ! BigDecimal::of($request->delivery_amount)->isZero())) {
                throw new DomainException('El delivery necesita una cotización antes de poder confirmarse.');
            }
        } elseif ($request->delivery_amount !== null && ! BigDecimal::of($request->delivery_amount)->isZero()) {
            throw new DomainException('Un pedido de recojo no puede tener cargo de envío.');
        }

        $notes = $request->notes;
        if ($request->fulfillment === 'delivery') {
            $notes = trim("Delivery. Dirección: {$request->delivery_address}. Referencia: {$request->delivery_reference}. Coordenadas: {$request->delivery_latitude}, {$request->delivery_longitude}. ".$notes);
        }

        $order = $this->createOrder->execute($request->company, $branch, $user, [
            'customer_name' => $request->customer_name,
            'customer_phone' => $request->customer_phone,
            'notes' => $notes,
        ], $online);
        $sum = BigDecimal::zero();
        foreach ($request->items as $line) {
            if ($line->was_promotion === null) {
                throw new DomainException('La solicitud no conserva la clasificación histórica del producto. Revísala con el cliente.');
            }
            $variant = ProductVariant::query()->with(['product.category', 'promotion'])
                ->where('company_id', $request->company_id)->lockForUpdate()->find($line->product_variant_id);
            if (! $variant || ! $variant->is_active || ! $variant->product?->is_active || ! $variant->product->category?->is_active) {
                throw new DomainException('Un producto o variante ya no está disponible.');
            }
            if ($line->configuration !== null) {
                $saved = $line->configuration;
                $selection = $saved['selection'] ?? null;
                if (! is_array($selection)) {
                    throw new DomainException('La configuración histórica requiere revisión.');
                }
                $current = $this->configurations->calculate($request->company, $variant, $selection);
                if (! $this->configurations->matches($saved, $current)
                    || ! BigDecimal::of($current['unit_price'])->isEqualTo($line->unit_price)
                    || ! BigDecimal::of($line->unit_price)->multipliedBy($line->quantity)->isEqualTo($line->subtotal)) {
                    throw new DomainException('La configuración o el precio cambió. Contacta al cliente antes de continuar.');
                }
                if ($variant->promotion) {
                    if (! $line->was_promotion || (int) $line->quantity !== 1) {
                        throw new DomainException('La promoción histórica requiere revisión.');
                    }
                    $item = $this->promotion->execute($order, $variant->promotion, $line->quantity, $user, pizzas: $selection['pizzas'], online: $online);
                } else {
                    if ($line->was_promotion || $variant->product->type !== ProductType::Pizza || count($selection['pizzas']) !== 1) {
                        throw new DomainException('La pizza histórica requiere revisión.');
                    }
                    $pizza = $selection['pizzas'][0];
                    $item = $this->configuredPizza->execute($order, $pizza['sections'], $line->quantity, $user,
                        modifiers: $pizza['modifiers'] ?? [], toppings: $pizza['toppings'] ?? [], online: $online);
                }
                if (! BigDecimal::of($item->unit_price)->isEqualTo($line->unit_price)
                    || ! BigDecimal::of($item->line_total)->isEqualTo($line->subtotal)) {
                    throw new DomainException('El precio POS no coincide con la solicitud.');
                }
                $snapshot = $item->configuration_snapshot ?? [];
                $snapshot['online_request'] = ['request_id' => $request->id, 'item_id' => $line->id,
                    'product_name' => $line->product_name, 'variant_name' => $line->variant_name,
                    'unit_price' => $line->unit_price, 'converted_by' => $user->id];
                $item->update(['configuration_snapshot' => $snapshot]);
                $sum = $sum->plus($line->subtotal);

                continue;
            }
            // Existing online requests do not contain a promotion composition snapshot.
            if ($line->was_promotion || $variant->promotion || $variant->product->type === ProductType::Combo) {
                throw new DomainException('La promoción no contiene una configuración histórica verificable. Contacta al cliente antes de continuar.');
            }
            $price = BigDecimal::of($line->unit_price);
            $subtotal = $price->multipliedBy($line->quantity)->toScale(2, RoundingMode::HalfUp);
            if ($line->quantity < 1 || $price->isNegative() || ! $subtotal->isEqualTo($line->subtotal)) {
                throw new DomainException('Los importes históricos de la solicitud son inconsistentes.');
            }

            $item = $this->addItem->execute($order, $variant, $line->quantity, $user, online: $online);
            $snapshot = $item->configuration_snapshot ?? [];
            $snapshot['online_request'] = ['request_id' => $request->id, 'item_id' => $line->id,
                'product_name' => $line->product_name, 'variant_name' => $line->variant_name,
                'unit_price' => $line->unit_price, 'converted_by' => $user->id];
            $sections = $item->sections()->get();
            if ($sections->isNotEmpty()) {
                if ($sections->count() !== 1 || ! empty($snapshot['modifiers'])) {
                    throw new DomainException('La pizza necesita una configuración histórica que no está disponible.');
                }
                $section = $sections->first();
                $section->update(['unit_price_snapshot' => $line->unit_price, 'product_name_snapshot' => $line->product_name, 'variant_name_snapshot' => $line->variant_name]);
                $snapshot['sections'][0]['unit_price'] = $line->unit_price;
                $snapshot['sections'][0]['product'] = $line->product_name;
                $snapshot['sections'][0]['variant'] = $line->variant_name;
            }
            $item->update(['unit_price' => $line->unit_price, 'line_total' => (string) $subtotal, 'configuration_snapshot' => $snapshot]);
            $sum = $sum->plus($subtotal);
        }
        if (! $sum->isEqualTo($request->subtotal) || ! $sum->plus($deliveryAmount)->isEqualTo($request->total)) {
            throw new DomainException('El total histórico de la solicitud es inconsistente.');
        }
        if (BigDecimal::of($deliveryAmount)->isGreaterThan(0)) {
            $this->deliveryCharge->execute($order, $user, $deliveryAmount, online: $online);
        }
        $order = $this->totals->recalculate($order->fresh());
        if (! BigDecimal::of($order->total)->isEqualTo($request->total)
            || ! BigDecimal::of($order->subtotal)->isEqualTo($request->subtotal)) {
            throw new DomainException('El cálculo financiero del POS no coincide con la solicitud histórica.');
        }

        return $order;
    }
}
