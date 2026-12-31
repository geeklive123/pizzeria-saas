@extends('layouts.app')

@section('title', 'Pedido online · '.$order->publicCode())
@section('heading', 'Pedidos online')
@section('main-class', '!max-w-[1440px]')

@section('content')
@php
    $isDelivery = $order->fulfillment === 'delivery';
    $hasCoordinates = $isDelivery && is_numeric($order->delivery_latitude) && is_numeric($order->delivery_longitude);
    $latFormatted = $hasCoordinates ? (string) $order->delivery_latitude : null;
    $lngFormatted = $hasCoordinates ? (string) $order->delivery_longitude : null;

    $googleMapsUrl = $hasCoordinates
        ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($latFormatted.','.$lngFormatted)
        : ($isDelivery && filled($order->delivery_address)
            ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode((string) $order->delivery_address)
            : null);

    $cleanTelDigits = preg_replace('/[^\d+]+/', '', (string) $order->customer_phone) ?: '';
    if ($cleanTelDigits !== '' && ! str_starts_with($cleanTelDigits, '+') && strlen(preg_replace('/\D+/', '', $cleanTelDigits)) === 8) {
        $cleanTelDigits = '+591'.$cleanTelDigits;
    }

    $posOrder = $order->posOrder;
    $posIsPaid = $posOrder?->status === \App\Enums\OrderStatus::Paid;

    $hasBankIncident = $bankIntent !== null && (
        in_array($bankIntent->status, [
            \App\Enums\DynamicQrStatus::ReconciliationRequired,
            \App\Enums\DynamicQrStatus::Failed,
            \App\Enums\DynamicQrStatus::GenerationUnknown,
        ], true)
        || filled($bankIntent->issue_code)
    );

    if ($hasBankIncident && $order->status !== 'paid') {
        $paymentPillLabel = 'Incidencia bancaria';
        $paymentPillClass = 'is-incident';
        $paymentBannerLabel = 'Pago en revisión bancaria';
        $paymentBannerClass = 'is-incident';
        $courierPaymentState = 'En revisión bancaria (verificar con caja)';
    } elseif ($order->status === 'paid' || $posIsPaid) {
        $paymentPillLabel = 'PAGADO';
        $paymentPillClass = 'is-paid';
        $paymentBannerLabel = $hasBankIncident ? 'Pago confirmado (con observación QR)' : 'Pago confirmado';
        $paymentBannerClass = $hasBankIncident ? 'is-incident' : 'is-paid';
        $courierPaymentState = 'PAGADO';
    } elseif (in_array($order->status, ['cancelled', 'preparation_cancelled', 'preparation_invalidated'], true) || $bankIntent?->status === \App\Enums\DynamicQrStatus::Cancelled) {
        $paymentPillLabel = match ($order->status) {
            'preparation_cancelled' => 'Preparación cancelada',
            'preparation_invalidated' => 'Preparación invalidada',
            default => 'Cancelado',
        };
        $paymentPillClass = 'is-neutral';
        $paymentBannerLabel = 'Operación cancelada (sin cobro)';
        $paymentBannerClass = 'is-neutral';
        $courierPaymentState = 'Cancelado';
    } else {
        $paymentPillLabel = 'Pago pendiente';
        $paymentPillClass = 'is-pending';
        $paymentBannerLabel = $bankIntent?->status === \App\Enums\DynamicQrStatus::Pending
            ? 'QR emitido · Esperando confirmación bancaria'
            : 'Pago pendiente de confirmación';
        $paymentBannerClass = 'is-pending';
        $courierPaymentState = 'Pendiente de pago';
    }

    $takeawayDelivery = $posOrder?->takeawayDelivery;
    if ($order->status === 'cancelled') {
        $operationalLabel = 'Cancelado';
        $operationalClass = 'is-neutral';
    } elseif (in_array($order->status, ['preparation_cancelled', 'preparation_invalidated'], true)) {
        $operationalLabel = $order->status === 'preparation_cancelled' ? 'Preparación cancelada' : 'Preparación invalidada';
        $operationalClass = 'is-neutral';
    } elseif ($posOrder && $posOrder->status === \App\Enums\OrderStatus::Cancelled) {
        $operationalLabel = 'Orden POS cancelada';
        $operationalClass = 'is-incident';
    } elseif ($takeawayDelivery?->delivered_at) {
        $operationalLabel = 'Entregado';
        $operationalClass = 'is-paid';
    } elseif ($order->status === 'paid' || $posIsPaid) {
        $operationalLabel = $isDelivery ? 'Pendiente de entrega' : 'Pendiente de recojo';
        $operationalClass = 'is-pending';
    } elseif ($order->status === 'confirmed' || $posOrder) {
        $operationalLabel = 'Confirmado en POS';
        $operationalClass = 'is-pending';
    } elseif ($order->status === 'payment_preparation') {
        $operationalLabel = 'Preparación de pago';
        $operationalClass = 'is-pending';
    } else {
        $operationalLabel = 'Pendiente de confirmación';
        $operationalClass = 'is-pending';
    }

    $paymentMethodLabel = 'Por confirmar en caja';
    if ($bankIntent) {
        $paymentMethodLabel = 'Pago QR Banco Económico';
    } elseif ($posOrder) {
        $latestPosPayment = $posOrder->payments()->latest('id')->first();
        if ($latestPosPayment) {
            $paymentMethodLabel = \App\Support\UiFormatter::paymentMethod($latestPosPayment->method);
        }
    }

    $printAttempts = $posOrder ? $posOrder->printAttempts()->latest('id')->limit(12)->get() : collect();
    $totalPrintCount = $posOrder ? $posOrder->printAttempts()->count() : 0;
    $kitchenAttempt = $printAttempts->first(fn ($attempt) => $attempt->purpose === \App\Enums\PrinterPurpose::Kitchen);
    $ticketAttempt = $printAttempts->first(fn ($attempt) => $attempt->purpose === \App\Enums\PrinterPurpose::CustomerTicket);

    $resolvePrintBadge = static function ($attempt): array {
        if (! $attempt) {
            return ['label' => 'Sin registro', 'class' => 'is-neutral'];
        }

        return match ($attempt->status) {
            \App\Enums\PrintAttemptStatus::Pending => ['label' => 'En cola', 'class' => 'is-pending'],
            \App\Enums\PrintAttemptStatus::Claimed => ['label' => 'Enviando', 'class' => 'is-pending'],
            \App\Enums\PrintAttemptStatus::Printed, \App\Enums\PrintAttemptStatus::Succeeded => ['label' => 'Impreso', 'class' => 'is-paid'],
            \App\Enums\PrintAttemptStatus::Failed => ['label' => 'Error de impresión', 'class' => 'is-incident'],
        };
    };

    $kitchenPrintBadge = $resolvePrintBadge($kitchenAttempt);
    $ticketPrintBadge = $resolvePrintBadge($ticketAttempt);

    // Read-only name lookup for persisted promotion component IDs (no price recalculation)
    $promoComponentIds = $order->items
        ->flatMap(fn ($line) => collect($line->configuration['commercial']['components'] ?? [])->pluck('inventory_item_id'))
        ->filter()
        ->unique()
        ->values();
    $promoComponentNames = $promoComponentIds->isNotEmpty()
        ? \App\Models\InventoryItem::query()
            ->where('company_id', $order->company_id)
            ->whereIn('id', $promoComponentIds)
            ->pluck('name', 'id')
        : collect();

    $courierTotalLabel = $order->delivery_quote_status === 'pending'
        ? 'Bs '.$order->total.' (envío por cotizar)'
        : 'Bs '.$order->total;

    // Mandatory courier WhatsApp message format (strictly excludes tokens, credentials, and bank references)
    $courierMessageLines = [
        '🍕 MASA & MAÑA — DELIVERY',
        '',
        'Pedido: '.$order->publicCode(),
        'Cliente: '.$order->customer_name,
        'Teléfono: '.$order->customer_phone,
        'Dirección: '.($order->delivery_address ?: 'No registrada'),
        'Referencia: '.($order->delivery_reference ?: 'Sin referencia'),
        'Ubicación: '.($googleMapsUrl ?: 'Sin coordenadas guardadas'),
        'Estado del pago: '.$courierPaymentState,
        'Total del pedido: '.$courierTotalLabel,
    ];
    $courierWhatsappUrl = 'https://wa.me/?text='.rawurlencode(implode("\n", $courierMessageLines));

    $copyLocationText = implode("\n", array_filter([
        $order->publicCode().' · '.$order->customer_name,
        $order->delivery_address ? 'Dirección: '.$order->delivery_address : null,
        $order->delivery_reference ? 'Referencia: '.$order->delivery_reference : null,
        $hasCoordinates ? 'Coordenadas: '.$latFormatted.', '.$lngFormatted : null,
        $googleMapsUrl ? 'Google Maps: '.$googleMapsUrl : null,
    ]));

    $hasUnclassifiedLegacyItems = $order->items->contains(fn ($item) => $item->was_promotion === null);
    $tileUrl = config('storefront.delivery.tile_url', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png');
@endphp

<div class="oo-detail" data-online-order-detail>
    <a class="oo-back-link" href="{{ route('online-orders.index') }}">
        <span aria-hidden="true">←</span>
        <span>Volver a pedidos online</span>
    </a>

    <header class="oo-top-header">
        <div class="oo-title-cluster">
            <h1 class="oo-page-title">
                <span>Pedido online</span>
                <span class="oo-title-sep" aria-hidden="true">|</span>
                <span class="oo-title-code">{{ $order->publicCode() }}</span>
            </h1>

            <span class="oo-pill {{ $paymentPillClass }}" data-payment-status-pill>
                @if($paymentPillClass === 'is-paid')
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                @elseif($paymentPillClass === 'is-incident')
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4.5M12 16h.01"/></svg>
                @else
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                @endif
                <span>{{ $paymentPillLabel }}</span>
            </span>

            @if($hasBankIncident && $order->status === 'paid')
                <span class="oo-pill is-incident">
                    <span>⚠ Incidencia QR: {{ $bankIntent->issue_code ?: $bankIntent->status->value }}</span>
                </span>
            @endif

            <span class="oo-pill {{ $operationalClass }}" data-operational-status-pill>
                @if($isDelivery)
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="6.5" cy="17.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/><path d="M9 17.5h6M14 7h3l2.5 5.5v5H19M4 17.5H3v-4a2 2 0 0 1 2-2h6l2-4.5h3"/></svg>
                @else
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 9l1.6-5h14.8L21 9"/><path d="M5 12v8h14v-8"/></svg>
                @endif
                <span>{{ $operationalLabel }}</span>
            </span>
        </div>

        @if($posOrder)
            <span class="text-xs font-semibold text-stone-500">
                Orden POS #{{ $posOrder->order_number }} · {{ $posOrder->formattedOperationalNumber() }}
            </span>
        @endif
    </header>

    @if(session('online_order_notice'))
        <p class="mb-4 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900" role="status">
            {{ session('online_order_notice') }}
        </p>
    @endif

    @if($hasUnclassifiedLegacyItems)
        <div class="mb-4 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
            Esta solicitud antigua no conserva toda la información necesaria para comprobar sus productos o promociones. No se puede convertir al POS. Revisa el detalle y contacta al cliente antes de resolverla.
        </div>
    @endif

    <div class="oo-grid">
        {{-- COLUMNA IZQUIERDA (60%): Información del pedido, pago, estado operativo, conciliación e impresión --}}
        <div class="oo-col-main">
            {{-- 1. Resumen del pedido --}}
            <section class="oo-card" aria-labelledby="oo-summary-heading">
                <div class="oo-card-head">
                    <h2 id="oo-summary-heading" class="oo-card-heading">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="5" y="3" width="14" height="18" rx="2"/>
                            <path d="M9 7h6M9 11h6M9 15h4"/>
                        </svg>
                        <span>Resumen del pedido</span>
                    </h2>
                    <span class="text-xs font-semibold text-stone-500">
                        {{ ['pending_confirmation' => 'Pendiente', 'confirmed' => 'Confirmado', 'cancelled' => 'Cancelado', 'paid' => 'PAGADO', 'payment_preparation' => 'Preparación de pago', 'preparation_invalidated' => 'Preparación invalidada', 'preparation_cancelled' => 'Preparación cancelada'][$order->status] ?? $order->status }}
                    </span>
                </div>

                <div class="oo-card-body">
                    <div class="oo-meta-strip">
                        <div class="oo-meta-cell">
                            <span class="oo-meta-icon" aria-hidden="true">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="8" r="4"/>
                                    <path d="M4 20a8 8 0 0 1 16 0"/>
                                </svg>
                            </span>
                            <div class="oo-meta-copy">
                                <span class="oo-meta-primary">{{ $order->customer_name }}</span>
                                <span class="oo-meta-phone">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20.5 11.8a8.5 8.5 0 0 1-12.6 7.4L3.5 20.5l1.4-4.2a8.5 8.5 0 1 1 15.6-4.5Z"/></svg>
                                    <span>{{ $order->customer_phone }}</span>
                                </span>
                            </div>
                        </div>

                        <div class="oo-meta-cell">
                            <span class="oo-meta-icon" aria-hidden="true">
                                @if($isDelivery)
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.95" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="6.5" cy="17.5" r="2.5"/>
                                        <circle cx="17.5" cy="17.5" r="2.5"/>
                                        <path d="M9 17.5h6M14 7h3l2.5 5.5v5H19M4 17.5H3v-4a2 2 0 0 1 2-2h6l2-4.5h3"/>
                                    </svg>
                                @else
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.95" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 9l1.6-5h14.8L21 9"/>
                                        <path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/>
                                        <path d="M5 12v8h14v-8"/>
                                    </svg>
                                @endif
                            </span>
                            <div class="oo-meta-copy">
                                <span class="oo-meta-label">Tipo de pedido</span>
                                <span class="oo-meta-primary">{{ $isDelivery ? 'Delivery' : 'Recojo en local' }}</span>
                            </div>
                        </div>

                        <div class="oo-meta-cell">
                            <span class="oo-meta-icon" aria-hidden="true">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.95" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="4" width="18" height="17" rx="2"/>
                                    <path d="M16 2v4M8 2v4M3 10h18"/>
                                </svg>
                            </span>
                            <div class="oo-meta-copy">
                                <span class="oo-meta-label">Fecha y hora</span>
                                <span class="oo-meta-primary">{{ \App\Support\UiFormatter::date($order->created_at, true) }}</span>
                            </div>
                        </div>
                    </div>

                    @if($order->notes)
                        <div class="mt-3 rounded-xl border border-amber-200/80 bg-amber-50/60 px-3.5 py-2.5 text-xs text-stone-800">
                            <strong class="font-bold text-stone-900">Observaciones del cliente:</strong> {{ $order->notes }}
                        </div>
                    @endif

                    @if($order->resolved_at)
                        <p class="mt-2.5 text-xs text-stone-500">
                            Resuelta por <strong class="text-stone-700">{{ $order->resolvedBy?->name ?? 'Usuario no disponible' }}</strong> · {{ \App\Support\UiFormatter::date($order->resolved_at, true) }}
                        </p>
                    @endif

                    @if($order->legacy_reviewed_at)
                        <div class="mt-3 rounded-xl border border-stone-200 bg-stone-50 p-3 text-xs text-stone-700 space-y-1">
                            <p>Revisión registrada por <strong>{{ $order->legacyReviewedBy?->name ?? 'Usuario no disponible' }}</strong> · {{ \App\Support\UiFormatter::date($order->legacy_reviewed_at, true) }}</p>
                            <p>Resultado: cancelada tras contactar al cliente.</p>
                            <p>Nota de revisión: {{ $order->legacy_review_note }}</p>
                        </div>
                    @endif

                    <div class="oo-summary-split">
                        <div>
                            <h3 class="oo-subhead">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M4 3v7a3 3 0 0 0 6 0V3M7 3v18M17 3c-2.2 0-4 2.2-4 5v5h4v8"/>
                                </svg>
                                <span>Productos</span>
                            </h3>

                            <ul class="oo-items-list">
                                @foreach($order->items as $item)
                                    @php
                                        $config = is_array($item->configuration) ? $item->configuration : null;
                                        $commercial = is_array($config['commercial'] ?? null) ? $config['commercial'] : [];
                                        $commercialType = $commercial['type'] ?? null;
                                        $detailLines = [];

                                        if ($commercialType === 'pizza') {
                                            $snapshot = is_array($commercial['snapshot'] ?? null) ? $commercial['snapshot'] : [];
                                            $sections = is_array($snapshot['sections'] ?? null) ? $snapshot['sections'] : [];
                                            if (count($sections) > 1) {
                                                $flavorsText = collect($sections)
                                                    ->map(fn ($sec) => trim(($sec['fraction'] ?? '').' '.($sec['product'] ?? '')))
                                                    ->filter()
                                                    ->implode(' · ');
                                                if ($flavorsText !== '') {
                                                    $detailLines[] = ['label' => 'Sabores', 'value' => $flavorsText];
                                                }
                                            }

                                            $modifiers = collect($snapshot['modifiers'] ?? []);
                                            $extrasText = $modifiers->where('type', 'add')
                                                ->map(fn ($mod) => ($mod['name'] ?? '').((isset($mod['price_delta']) && (float) $mod['price_delta'] > 0) ? ' (+Bs '.$mod['price_delta'].')' : ''))
                                                ->filter()
                                                ->implode(', ');
                                            if ($extrasText !== '') {
                                                $detailLines[] = ['label' => 'Extras', 'value' => $extrasText];
                                            }

                                            $removedText = $modifiers->where('type', 'remove')
                                                ->map(fn ($mod) => $mod['name'] ?? '')
                                                ->filter()
                                                ->implode(', ');
                                            if ($removedText !== '') {
                                                $detailLines[] = ['label' => 'Sin ingredientes', 'value' => $removedText];
                                            }
                                        } elseif ($commercialType === 'promotion') {
                                            foreach (($commercial['pizzas'] ?? []) as $idx => $promoPizza) {
                                                $pSections = is_array($promoPizza['sections'] ?? null) ? $promoPizza['sections'] : [];
                                                $pFlavor = count($pSections) > 1
                                                    ? collect($pSections)->map(fn ($s) => trim(($s['fraction'] ?? '').' '.($s['product'] ?? '')))->filter()->implode(' · ')
                                                    : ($pSections[0]['product'] ?? 'Pizza');
                                                $pSize = \App\Support\UiFormatter::variantName($pSections[0]['variant'] ?? ($promoPizza['size_key'] ?? ''), $promoPizza['size_key'] ?? null);
                                                $pMods = collect($promoPizza['modifiers'] ?? []);
                                                $pAdd = $pMods->where('type', 'add')->pluck('name')->filter()->implode(', ');
                                                $pRem = $pMods->where('type', 'remove')
                                                    ->pluck('name')
                                                    ->map(fn ($n) => preg_replace('/^sin\s+/iu', '', trim((string) $n)))
                                                    ->filter()
                                                    ->implode(', ');
                                                $suffix = collect([
                                                    $pSize ? '('.$pSize.')' : null,
                                                    $pAdd !== '' ? 'Extras: '.$pAdd : null,
                                                    $pRem !== '' ? 'Sin: '.$pRem : null,
                                                ])->filter()->implode(' · ');
                                                $detailLines[] = [
                                                    'label' => 'Pizza '.($promoPizza['position'] ?? ($idx + 1)),
                                                    'value' => trim($pFlavor.' '.$suffix),
                                                ];
                                            }

                                            $compSummary = collect($commercial['components'] ?? [])
                                                ->map(function ($comp) use ($promoComponentNames) {
                                                    $compId = $comp['inventory_item_id'] ?? null;
                                                    $qty = \App\Support\UiFormatter::inputQuantity((string) ($comp['quantity'] ?? '1'));
                                                    $name = $compId && isset($promoComponentNames[$compId])
                                                        ? $promoComponentNames[$compId]
                                                        : ('Componente #'.$compId);

                                                    return $qty.' × '.$name;
                                                })
                                                ->filter()
                                                ->implode(', ');
                                            if ($compSummary !== '') {
                                                $detailLines[] = ['label' => 'Incluye', 'value' => $compSummary];
                                            }
                                        }
                                    @endphp
                                    <li class="oo-item-row">
                                        <div class="oo-item-main">
                                            <div class="oo-item-title">
                                                @if($item->was_promotion)
                                                    <span class="oo-item-promo-tag">Promo</span>
                                                @endif
                                                <span>{{ $item->quantity }} × {{ $item->product_name }}</span>
                                                @if(filled($item->variant_name))
                                                    <span class="oo-item-variant">({{ $item->variant_name }})</span>
                                                @endif
                                            </div>
                                            <div class="oo-item-price-col">
                                                <span class="oo-item-subtotal">Bs {{ $item->subtotal }}</span>
                                                @if((int) $item->quantity > 1)
                                                    <span class="oo-item-unit">Bs {{ $item->unit_price }} c/u</span>
                                                @endif
                                            </div>
                                        </div>

                                        @if($detailLines !== [])
                                            <div class="oo-item-details">
                                                @foreach($detailLines as $detail)
                                                    <div class="oo-item-detail-line">
                                                        <strong>{{ $detail['label'] }}:</strong> {{ $detail['value'] }}
                                                    </div>
                                                @endforeach
                                            </div>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>

                        <div class="oo-totals-box" aria-label="Importes del pedido">
                            <div class="oo-total-line">
                                <span>Subtotal</span>
                                <strong>Bs {{ $order->subtotal }}</strong>
                            </div>

                            <div class="oo-total-line">
                                <span>Envío</span>
                                <strong>
                                    @if(! $isDelivery)
                                        Bs 0.00
                                    @elseif($order->delivery_coverage === 'free')
                                        Gratuito (Bs 0.00)
                                    @elseif($order->delivery_coverage === 'paid' && $order->delivery_quote_status === 'quoted')
                                        Bs {{ $order->delivery_amount }}
                                    @else
                                        Por cotizar
                                    @endif
                                </strong>
                            </div>

                            @if($isDelivery && ! ($order->delivery_coverage === 'free' || ($order->delivery_coverage === 'paid' && $order->delivery_quote_status === 'quoted')))
                                <p class="rounded-lg bg-amber-50 px-2.5 py-1.5 text-[11px] font-semibold text-amber-900">
                                    Costo de envío por cotizar; no se puede convertir al POS.
                                </p>
                            @endif

                            <div class="oo-total-grand">
                                <span>{{ $order->delivery_quote_status === 'pending' ? 'Subtotal de productos' : 'Total' }}</span>
                                <strong>Bs {{ $order->total }}</strong>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            {{-- 2. Tarjetas paralelas: Pago + Estado operativo --}}
            <div class="oo-dual-cards">
                {{-- Tarjeta Financiera: Pago --}}
                <section class="oo-card" aria-labelledby="oo-payment-heading">
                    <div class="oo-card-head">
                        <h2 id="oo-payment-heading" class="oo-card-heading">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="2" y="5" width="20" height="14" rx="2.5"/>
                                <path d="M2 10h20M6 15h4"/>
                            </svg>
                            <span>Pago</span>
                        </h2>
                    </div>

                    <div class="oo-card-body">
                        <div class="oo-status-banner {{ $paymentBannerClass }}">
                            @if($paymentBannerClass === 'is-paid')
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                            @elseif($paymentBannerClass === 'is-incident')
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4.5M12 16h.01"/></svg>
                            @else
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                            @endif
                            <span>{{ $paymentBannerLabel }}</span>
                        </div>

                        <dl class="oo-kv-list">
                            <div class="oo-kv-row">
                                <dt>Estado</dt>
                                <dd>{{ $paymentPillLabel }}</dd>
                            </div>
                            <div class="oo-kv-row">
                                <dt>Método</dt>
                                <dd>{{ $paymentMethodLabel }}</dd>
                            </div>
                            <div class="oo-kv-row">
                                <dt>Referencia</dt>
                                <dd>
                                    <span>{{ $bankIntent?->bank_qr_id ?? 'Sin referencia' }}</span>
                                    @if($bankIntent?->bank_qr_id)
                                        <button
                                            type="button"
                                            class="oo-icon-copy-btn"
                                            data-copy-text="{{ $bankIntent->bank_qr_id }}"
                                            title="Copiar referencia bancaria"
                                            aria-label="Copiar referencia bancaria"
                                        >
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                <rect x="9" y="9" width="12" height="12" rx="2"/>
                                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
                                            </svg>
                                        </button>
                                    @endif
                                </dd>
                            </div>
                            <div class="oo-kv-row">
                                <dt>Fecha y hora del pago</dt>
                                <dd>{{ $bankIntent?->confirmed_at ? \App\Support\UiFormatter::date($bankIntent->confirmed_at, true) : 'Pendiente' }}</dd>
                            </div>
                            <div class="oo-kv-row">
                                <dt>Importe</dt>
                                <dd>Bs {{ $bankIntent?->amount ?? $order->total }}</dd>
                            </div>
                        </dl>
                    </div>
                </section>

                {{-- Tarjeta Estado operativo e impresión --}}
                <section class="oo-card" aria-labelledby="oo-ops-heading">
                    <div class="oo-card-head">
                        <h2 id="oo-ops-heading" class="oo-card-heading">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 2 2 7l10 5 10-5-10-5Z"/>
                                <path d="m2 17 10 5 10-5M2 12l10 5 10-5"/>
                            </svg>
                            <span>Estado operativo</span>
                        </h2>
                    </div>

                    <div class="oo-card-body">
                        <div class="oo-print-rows">
                            <div class="oo-print-item">
                                <span class="oo-print-label">
                                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.95" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M6 13.87A4 4 0 0 1 7.41 6a5.11 5.11 0 0 1 9.18 0A4 4 0 0 1 18 13.87V21H6Z"/>
                                        <path d="M6 17h12"/>
                                    </svg>
                                    <span>Ticket de cocina</span>
                                </span>
                                <span class="oo-pill {{ $kitchenPrintBadge['class'] }}">{{ $kitchenPrintBadge['label'] }}</span>
                            </div>

                            <div class="oo-print-item">
                                <span class="oo-print-label">
                                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.95" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M6 3h12a1 1 0 0 1 1 1v17l-3-2-3 2-3-2-3 2-3-2V4a1 1 0 0 1 1-1Z"/>
                                        <path d="M9 8h6M9 12h6"/>
                                    </svg>
                                    <span>Comanda / Ticket</span>
                                </span>
                                <span class="oo-pill {{ $ticketPrintBadge['class'] }}">{{ $ticketPrintBadge['label'] }}</span>
                            </div>
                        </div>

                        <div class="mt-3 space-y-1 text-xs text-stone-500">
                            @if($posOrder)
                                <p>Orden POS #{{ $posOrder->order_number }} · Pago {{ $posIsPaid ? 'registrado' : 'pendiente o por verificar en POS' }}</p>
                                <p>Impresión: {{ $totalPrintCount }} trabajo(s) registrado(s).</p>
                                @if($kitchenAttempt?->status === \App\Enums\PrintAttemptStatus::Failed && $kitchenAttempt->error_message)
                                    <p class="font-semibold text-red-700">Cocina: {{ $kitchenAttempt->error_message }}</p>
                                @endif
                                @if($ticketAttempt?->status === \App\Enums\PrintAttemptStatus::Failed && $ticketAttempt->error_message)
                                    <p class="font-semibold text-red-700">Ticket: {{ $ticketAttempt->error_message }}</p>
                                @endif
                            @else
                                <p>Aún no se generó una orden POS vinculada para esta solicitud.</p>
                            @endif
                        </div>
                    </div>
                </section>
            </div>

            {{-- 3. Panel desplegable de Conciliación QR y reservas de inventario --}}
            @if($canResolve && $bankIntent)
                <details class="oo-collapsible" @if($hasBankIncident || $errors->any()) open @endif>
                    <summary>
                        <span class="oo-collapsible-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="3" y="3" width="7" height="7" rx="1"/>
                                <rect x="14" y="3" width="7" height="7" rx="1"/>
                                <rect x="3" y="14" width="7" height="7" rx="1"/>
                                <path d="M14 14h3v3h-3zM19 14v3h2M14 19h3v2M19 19h2v2"/>
                            </svg>
                            <span>Conciliación QR</span>
                            @if(! $hasBankIncident && $bankIntent->status === \App\Enums\DynamicQrStatus::Paid)
                                <span class="oo-pill is-paid">✓ Sin incidencias</span>
                            @elseif($hasBankIncident)
                                <span class="oo-pill is-incident">⚠ Requiere revisión</span>
                            @else
                                <span class="oo-pill is-pending">{{ $bankIntent->status->value }}</span>
                            @endif
                        </span>
                        <svg class="oo-collapsible-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </summary>

                    <div class="oo-collapsible-body text-sm text-stone-700">
                        <div class="oo-reconcile-grid">
                            <div class="oo-reconcile-cell">
                                <span>QR</span>
                                <strong>{{ $bankIntent->bank_qr_id ?? 'sin identificador' }}</strong>
                            </div>
                            <div class="oo-reconcile-cell">
                                <span>Estado</span>
                                <strong>{{ ucfirst($bankIntent->status->value) }}</strong>
                            </div>
                            <div class="oo-reconcile-cell">
                                <span>Estado bancario</span>
                                <strong>{{ $bankIntent->bank_status ?? 'sin confirmar' }}</strong>
                            </div>
                            <div class="oo-reconcile-cell">
                                <span>Incidencia</span>
                                <strong>{{ $bankIntent->issue_code ?? 'Ninguna' }}</strong>
                            </div>
                        </div>

                        <p class="text-xs text-stone-500">
                            Caja original #{{ $bankIntent->cash_session_id }} · Importe Bs {{ $bankIntent->amount }}
                        </p>

                        <div class="rounded-xl border border-stone-200 bg-stone-50/70 p-3">
                            <p class="text-xs font-bold uppercase tracking-wide text-stone-600">Reservas de inventario</p>
                            <ul class="mt-2 space-y-1 text-xs text-stone-700">
                                @forelse($reservations as $reservation)
                                    <li class="flex items-center justify-between gap-2">
                                        <span>{{ $reservation->inventoryItem?->name ?? 'Inventario no disponible' }}</span>
                                        <strong class="font-semibold">{{ $reservation->quantity }} · {{ $reservation->status->value }}</strong>
                                    </li>
                                @empty
                                    <li class="text-stone-500">Sin reservas registradas.</li>
                                @endforelse
                            </ul>
                        </div>

                        @if(! $dispositionsAvailable)
                            <p class="text-xs text-stone-600">La disposición administrativa no está disponible en esta instalación.</p>
                        @elseif($disposition)
                            <div class="rounded-xl border border-stone-200 bg-white p-3 text-xs space-y-1.5">
                                <p>Disposición <strong>{{ $disposition->disposition }}</strong> · Responsable {{ $disposition->actor?->name ?? 'Usuario no disponible' }} · Fecha de acción {{ $disposition->action_date }} · Registrada {{ \App\Support\UiFormatter::date($disposition->resolved_at, true) }} · Resultado de orden {{ $disposition->order_result }}</p>
                                <p>Inventario: {{ $disposition->inventory_result['result'] ?? 'no disponible' }}</p>

                                @if($inventoryOutcome)
                                    <p role="status" class="rounded-lg bg-emerald-50 p-2 text-emerald-900 font-medium">Entrega documentada por {{ $inventoryOutcome->actor?->name ?? 'Usuario no disponible' }} · Fecha {{ $inventoryOutcome->action_date }}. Las reservas verificadas fueron consumidas; no se creó un pago POS.</p>
                                    <p>Motivo: {{ $inventoryOutcome->reason }}</p>
                                    <p>Evidencia: {{ $inventoryOutcome->evidence }}</p>
                                @elseif(($disposition->inventory_result['result'] ?? null) === 'unchanged')
                                    <p role="status" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-amber-900">Inventario pendiente: esta documentación no confirma la entrega ni dispone de las reservas. La incidencia operativa permanece abierta.</p>
                                    @if($inventoryOutcomeAvailable && $bankIntent->status === \App\Enums\DynamicQrStatus::ReconciliationRequired && $bankIntent->bank_status === '1' && ! $bankIntent->payment_id)
                                        <form method="POST" action="{{ route('online-orders.qr-delivery', $order->id) }}" class="mt-3 space-y-3" onsubmit="return confirm('¿Confirmar la entrega física y consumir las reservas verificadas?')">
                                            @csrf
                                            <p>Solo registra una entrega física ya realizada. El inventario se consumirá una vez y no se creará un pago POS.</p>
                                            @if($errors->any())<div class="text-red-700" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                                            <label class="block"><span class="label">Fecha de entrega</span><input class="input" type="date" name="action_date" required></label>
                                            <label class="block"><span class="label">Motivo</span><textarea class="input w-full" name="reason" minlength="10" maxlength="500" required></textarea></label>
                                            <label class="block"><span class="label">Evidencia de entrega</span><textarea class="input w-full" name="evidence" minlength="10" maxlength="2000" required></textarea></label>
                                            <label class="flex items-center gap-2"><input type="checkbox" name="confirmed" value="1" required> Confirmo que la entrega física ya se realizó y que la evidencia la respalda.</label>
                                            <button class="btn-secondary">Confirmar entrega e inventario</button>
                                        </form>
                                    @endif
                                @endif

                                @if(! empty($disposition->inventory_result['before']))
                                    <ul class="mt-2 space-y-1 text-stone-600">
                                        @foreach($disposition->inventory_result['before'] as $prior)
                                            <li>Reserva #{{ $prior['id'] }} · Inventario #{{ $prior['item'] }} · Cantidad {{ $prior['quantity'] }} · Estado anterior {{ $prior['status'] }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                                <p>Motivo: {{ $disposition->reason }}</p>
                                <p>Evidencia: {{ $disposition->evidence }}</p>
                            </div>
                        @else
                            @php
                                $canCancelQr = false;
                                $paymentEvidence = $bankIntent->reconciliation_data ?? [];
                                $paymentAmount = $paymentEvidence['amount'] ?? null;
                                $canDocumentPayment = $bankIntent->status === \App\Enums\DynamicQrStatus::ReconciliationRequired && $bankIntent->bank_status === '1' && $bankIntent->bank_qr_id && $bankIntent->last_checked_at && ! $bankIntent->payment_id && ($paymentEvidence['qrId'] ?? null) === $bankIntent->bank_qr_id && ($paymentEvidence['currency'] ?? null) === $bankIntent->currency && is_string($paymentAmount) && preg_match('/^\d+(?:\.\d{1,2})?$/D', $paymentAmount) && \Brick\Math\BigDecimal::of($paymentAmount)->isEqualTo($bankIntent->amount);
                            @endphp
                            @if($canCancelQr || $canDocumentPayment)
                                <p class="text-xs text-stone-600">La evidencia debe identificar la comprobación bancaria o la acción interna ya realizada. No se realiza ningún pago ni devolución.</p>
                                <form method="POST" action="{{ route('online-orders.qr-disposition', $order->id) }}" class="space-y-3" onsubmit="return confirm('¿Registrar esta disposición administrativa?')">
                                    @csrf
                                    @if($errors->any())<div class="text-red-700" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                                    <label class="block"><span class="label">Disposición</span><select name="disposition" class="input" required><option value="">Seleccionar</option>@if($canDocumentPayment && (! $resolution || $resolution->resolution === 'accounting'))<option value="accounting">Regularización para entrega</option>@endif @if($canDocumentPayment && (! $resolution || $resolution->resolution === 'refund'))<option value="refund">Devolución interna ya realizada</option>@endif @if($canCancelQr)<option value="cancel">Cancelar y liberar reservas</option>@endif</select></label>
                                    <label class="block"><span class="label">Importe Bs</span><input class="input" name="amount" value="{{ $bankIntent->amount }}" required></label>
                                    <label class="block"><span class="label">Fecha de la acción</span><input class="input" type="date" name="action_date" required></label>
                                    <label class="block"><span class="label">Motivo</span><textarea class="input w-full" name="reason" minlength="10" maxlength="500" required></textarea></label>
                                    <label class="block"><span class="label">Evidencia verificable</span><textarea class="input w-full" name="evidence" minlength="10" maxlength="2000" required></textarea></label>
                                    <label class="flex items-center gap-2 text-xs"><input type="checkbox" name="confirmed" value="1" required> Confirmo la verificación y la acción indicada.</label>
                                    @error('disposition')<p class="text-red-700 text-xs">{{ $message }}</p>@enderror
                                    <button class="btn-secondary">Registrar disposición</button>
                                </form>
                            @elseif($bankIntent->status === \App\Enums\DynamicQrStatus::Paid && $bankIntent->payment_id && ! $bankIntent->issue_code)
                                <p class="text-xs text-emerald-800 font-medium">Pago registrado. No hay una incidencia bancaria pendiente.</p>
                            @else
                                <p class="text-xs text-amber-900 font-medium">La incidencia permanece en revisión. La cancelación y liberación de reservas requieren confirmación bancaria de no pagabilidad definitiva.</p>
                            @endif
                        @endif

                        @if((! $disposition || $resolution) && $bankIntent->status === \App\Enums\DynamicQrStatus::ReconciliationRequired && $bankIntent->bank_status === '1' && $bankIntent->cashSession?->status === \App\Enums\CashSessionStatus::Closed)
                            <div class="rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-xs space-y-2.5">
                                <p class="font-semibold text-amber-950">Incidencia bancaria: {{ $bankIntent->issue_code }} · QR {{ $bankIntent->bank_qr_id }} · Bs {{ $bankIntent->amount }}</p>
                                @if($resolution)
                                    <p>Resolución: {{ $resolution->resolution === 'accounting' ? 'Regularización contable documentada' : 'Devolución interna documentada' }} · {{ $resolution->actor?->name ?? 'Usuario no disponible' }} · {{ \App\Support\UiFormatter::date($resolution->resolved_at, true) }}</p>
                                    <p>Motivo: {{ $resolution->reason }}</p>
                                    <p>Evidencia: {{ $resolution->evidence }}</p>
                                @else
                                    <p>Registra una acción ya documentada. No crea pagos ni ejecuta una devolución bancaria. La incidencia y la caja original se conservan.</p>
                                    <form method="POST" action="{{ route('online-orders.closed-payment-resolution', $order->id) }}" class="space-y-3">
                                        @csrf
                                        <label class="block"><span class="label">Resolución</span><select class="input" name="resolution" required><option value="">Seleccionar</option><option value="accounting">Regularización contable documentada</option><option value="refund">Devolución interna documentada</option></select></label>
                                        <label class="block"><span class="label">Motivo</span><textarea class="input w-full" name="reason" minlength="10" maxlength="1000" required>{{ old('reason') }}</textarea></label>
                                        <label class="block"><span class="label">Evidencia o referencia verificable</span><textarea class="input w-full" name="evidence" minlength="10" maxlength="2000" required>{{ old('evidence') }}</textarea></label>
                                        <label class="flex items-center gap-2"><input type="checkbox" name="confirmed" value="1" required> Confirmo que la acción seleccionada se realizó y que la evidencia la respalda.</label>
                                        @error('resolution')<p class="text-red-700">{{ $message }}</p>@enderror
                                        @error('reason')<p class="text-red-700">{{ $message }}</p>@enderror
                                        @error('evidence')<p class="text-red-700">{{ $message }}</p>@enderror
                                        <button class="btn-secondary">Registrar resolución</button>
                                    </form>
                                @endif
                            </div>
                        @endif
                    </div>
                </details>
            @endif

            {{-- Revisión histórica sin identidad (preservada para compatibilidad de auditoría) --}}
            @if($canResolve && $order->checkout_guard_id === null && \Illuminate\Support\Facades\Schema::hasTable('online_legacy_classifications'))
                <details class="oo-collapsible" @if($legacyClassifications->isNotEmpty() || $unissuedResolution) open @endif>
                    <summary>
                        <span class="oo-collapsible-title">
                            <span>Revisión de solicitud histórica</span>
                        </span>
                        <svg class="oo-collapsible-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </summary>
                    <div class="oo-collapsible-body text-xs text-stone-700">
                        <p>La clasificación documenta la revisión y no libera obligaciones ni vincula clientes.</p>
                        @foreach($legacyClassifications as $classification)
                            <div class="rounded-lg border border-amber-200 bg-amber-50 p-2.5">
                                <p class="font-semibold">{{ $classification->created_at }} · {{ $classification->classification }} · Usuario {{ $classification->reviewed_by }}</p>
                                <p>{{ $classification->evidence }}</p>
                            </div>
                        @endforeach
                        <form method="POST" action="{{ route('online-orders.legacy-classification', $order->id) }}" class="space-y-3">
                            @csrf
                            <label class="block"><span class="label">Clasificación</span><select class="input" name="classification" required><option value="investigate">Requiere investigación</option><option value="no_bank_evidence">Sin evidencia bancaria localizada</option><option value="payment_evidence">Evidencia de pago localizada</option></select></label>
                            <label class="block"><span class="label">Evidencia de la revisión</span><textarea class="input w-full" name="evidence" minlength="10" maxlength="2000" required></textarea></label>
                            <button class="btn-secondary">Registrar revisión</button>
                        </form>

                        @if(\Illuminate\Support\Facades\Schema::hasTable('online_unissued_resolutions'))
                            @if($unissuedResolution)
                                <div class="rounded-lg border border-stone-200 bg-stone-50 p-2.5 space-y-1">
                                    <p class="font-semibold">Emisión no realizada documentada por usuario {{ $unissuedResolution->resolved_by }} · {{ $unissuedResolution->resolved_at }}</p>
                                    <p>{{ $unissuedResolution->evidence }}</p>
                                    <p>Fase: {{ $unissuedResolution->technical_evidence['generation_phase'] }} · Motivo técnico: {{ $unissuedResolution->technical_evidence['issue_code'] }}</p>
                                </div>
                            @endif
                            <form method="POST" action="{{ route('online-orders.legacy-unissued-resolution', $order->id) }}" class="mt-3 space-y-3">
                                @csrf
                                <p>Solo para una emisión que el sistema demuestre que no llegó a enviarse. No libera inventario ni registra una devolución.</p>
                                <label class="block"><span class="label">Evidencia de revisión</span><textarea class="input w-full" name="evidence" minlength="10" maxlength="2000" required></textarea></label>
                                <label class="flex items-center gap-2"><input type="checkbox" name="confirmed" value="1" required> Confirmo la revisión de esta operación</label>
                                <button class="btn-secondary">Resolver emisión no realizada</button>
                            </form>
                        @endif
                    </div>
                </details>
            @endif

            {{-- 3.B Verificación bancaria activa y cancelación segura de pedido online impago --}}
            @php
                $cancellationAudit = $cancellationAudit ?? null;
                $cancellationEligibility = $cancellationEligibility ?? [
                    'can_verify' => false,
                    'can_cancel' => false,
                    'requires_admin' => false,
                    'blocking_reason' => null,
                    'has_operational_effects' => false,
                    'has_consumed_inventory' => false,
                    'in_flight_or_printed_kitchen' => 0,
                ];
            @endphp
            @if($cancellationAudit || $cancellationEligibility['can_verify'] || $cancellationEligibility['can_cancel'] || $cancellationEligibility['blocking_reason'])
                <section class="oo-card" aria-labelledby="oo-unpaid-cancel-heading">
                    <div class="oo-card-head">
                        <h2 id="oo-unpaid-cancel-heading" class="oo-card-heading">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                            </svg>
                            <span>Gestión bancaria de pedido online impago</span>
                        </h2>
                    </div>

                    <div class="oo-card-body space-y-3 text-sm text-stone-700">
                        @if($cancellationAudit)
                            @php
                                $invAudit = $cancellationAudit->inventory ?? [];
                                $invDisposition = $invAudit['inventory_disposition'] ?? 'released_unconsumed';
                            @endphp
                            <div class="rounded-xl border border-stone-200 bg-stone-50 p-3.5 text-xs space-y-2" role="status">
                                <p class="font-bold text-stone-900">
                                    Pedido cancelado con auditoría #{{ $cancellationAudit->ulid }}
                                </p>
                                <p>
                                    Responsable: <strong>{{ $cancellationAudit->actor_name }}</strong> ({{ strtoupper($cancellationAudit->actor_role) }})
                                    · Fecha: {{ \App\Support\UiFormatter::date($cancellationAudit->cancelled_at, true) }}
                                </p>
                                <p>
                                    Estado bancario verificado: <strong>{{ $cancellationAudit->bank_status ?? 'Sin emisión bancaria' }}</strong>
                                    @if($cancellationAudit->bank_qr_id)
                                        · QR {{ $cancellationAudit->bank_qr_id }}
                                    @endif
                                    · Reservas liberadas: <strong>{{ $invAudit['released_reservations_count'] ?? 0 }}</strong>
                                </p>
                                @if($invDisposition === 'reversed_not_prepared')
                                    <p class="font-semibold text-emerald-800">
                                        Inventario: No preparado físicamente · Movimientos revertidos a stock: <strong>{{ count($invAudit['reversed_movements'] ?? []) }}</strong>
                                    </p>
                                @elseif($invDisposition === 'retained_prepared_loss')
                                    <p class="font-semibold text-amber-900">
                                        Inventario: Preparado físicamente (merma operativa sin venta) · Insumos NO devueltos al inventario ({{ count($invAudit['retained_consumed_movements'] ?? []) }} movimiento(s), costo registrado Bs {{ $invAudit['retained_consumed_total_cost'] ?? '0.000000' }})
                                    </p>
                                @endif
                                @if(($invAudit['in_flight_claimed_print_attempts'] ?? 0) > 0 || ($invAudit['already_printed_attempts'] ?? 0) > 0)
                                    <p class="text-amber-900">
                                        Impresión al cancelar: {{ $invAudit['invalidated_print_attempts'] ?? 0 }} en cola invalidado(s), {{ $invAudit['in_flight_claimed_print_attempts'] ?? 0 }} reclamado(s) en tránsito, {{ $invAudit['already_printed_attempts'] ?? 0 }} ya impreso(s).
                                    </p>
                                @endif
                                <p>Motivo: {{ $cancellationAudit->reason }}</p>
                            </div>
                        @else
                            @if($cancellationEligibility['can_verify'])
                                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-stone-200 bg-stone-50 p-3">
                                    <p class="text-xs text-stone-600">
                                        Consulta directamente a Banco Económico para confirmar si el cliente ya pagó este QR antes de tomar cualquier acción.
                                    </p>
                                    <form method="POST" action="{{ route('online-orders.verify-bank-qr', $order->id) }}">
                                        @csrf
                                        <button type="submit" class="oo-btn oo-btn-outline-crimson">
                                            <span>Verificar pago en Banco Económico</span>
                                        </button>
                                    </form>
                                </div>
                            @endif

                            @if($cancellationEligibility['can_cancel'])
                                <div class="rounded-xl border border-amber-200 bg-amber-50 p-3.5 space-y-3">
                                    <p class="text-xs font-medium text-amber-950">
                                        Al cancelar, el sistema consultará primero a Banco Económico: si el QR ya fue pagado, el pago se confirmará normalmente y no se cancelará. Solo si el banco confirma la anulación del QR (estado 9), se cerrará el pedido impago y se desbloqueará el cierre de caja.
                                    </p>
                                    @if(($cancellationEligibility['in_flight_or_printed_kitchen'] ?? 0) > 0)
                                        <p class="rounded-lg border border-amber-300 bg-white p-2 text-xs font-semibold text-amber-950">
                                            Aviso de impresión física: este pedido registra {{ $cancellationEligibility['in_flight_or_printed_kitchen'] }} comanda(s) ya reclamada(s) por el agente o impresa(s) en papel. Un trabajo enviado físicamente a la impresora no puede recuperarse automáticamente; confirma en cocina el descarte del ticket.
                                        </p>
                                    @endif
                                    <form method="POST" action="{{ route('online-orders.cancel-unpaid', $order->id) }}" class="space-y-3" onsubmit="return confirm('¿Consultar a Banco Económico, anular el QR si continúa impago y cerrar este pedido online?')">
                                        @csrf
                                        @if($cancellationEligibility['has_operational_effects'])
                                            <div class="rounded-lg border border-red-200 bg-red-50 p-3 space-y-2 text-xs text-red-800">
                                                <p class="font-bold">
                                                    Verificación obligatoria de preparación física (Propietario / Administrador):
                                                </p>
                                                <p>
                                                    Este pedido inconsistente registra despachos o consumos de inventario previos. Indica si cocina llegó a preparar físicamente los productos para aplicar el tratamiento contable y de stock correcto:
                                                </p>
                                                <label class="flex items-start gap-2 rounded-lg border border-stone-200 bg-white p-2 text-stone-800">
                                                    <input type="radio" name="physical_preparation" value="not_prepared" @checked(old('physical_preparation') === 'not_prepared') required>
                                                    <span><strong>No preparado físicamente:</strong> cocina no elaboró los productos; revertir consumos y devolver los ingredientes al inventario.</span>
                                                </label>
                                                <label class="flex items-start gap-2 rounded-lg border border-stone-200 bg-white p-2 text-stone-800">
                                                    <input type="radio" name="physical_preparation" value="prepared" @checked(old('physical_preparation') === 'prepared') required>
                                                    <span><strong>Preparado físicamente en cocina:</strong> NO devolver ingredientes automáticamente al inventario; conservar la salida real de insumos como merma operativa sin venta.</span>
                                                </label>
                                                <label class="flex items-center gap-2 font-semibold text-red-800">
                                                    <input type="checkbox" name="physical_preparation_confirmed" value="1" required>
                                                    <span>Confirmo haber verificado físicamente en cocina el estado real de preparación de este pedido.</span>
                                                </label>
                                                @error('physical_preparation')<p class="text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                                                @error('physical_preparation_confirmed')<p class="text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                                            </div>
                                        @endif
                                        <label class="block text-xs">
                                            <span class="label">Motivo de la cancelación <span class="text-red-600" aria-hidden="true">*</span></span>
                                            <textarea class="input w-full" name="reason" rows="2" minlength="10" maxlength="500" placeholder="Ej. Cliente abandonó el pago QR; liberación para cierre de turno de caja" required>{{ old('reason') }}</textarea>
                                        </label>
                                        <label class="flex items-center gap-2 text-xs">
                                            <input type="checkbox" name="confirmed" value="1" required>
                                            <span>Confirmo verificar con Banco Económico y cancelar este pedido únicamente si continúa impago.</span>
                                        </label>
                                        @error('cancel_unpaid')<p class="text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                                        @error('reason')<p class="text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                                        @error('confirmed')<p class="text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                                        <button type="submit" class="oo-btn oo-btn-crimson">
                                            <span>Verificar con banco y cancelar pedido impago</span>
                                        </button>
                                    </form>
                                </div>
                            @elseif($cancellationEligibility['blocking_reason'])
                                <p class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs font-medium text-amber-950" role="status">
                                    {{ $cancellationEligibility['blocking_reason'] }}
                                </p>
                            @endif
                        @endif
                    </div>
                </section>
            @endif

            {{-- 4. Barra de acciones de impresión, POS y transición de solicitud --}}
            @if($posOrder || ($order->status === 'pending_confirmation'))
                <div class="oo-actions-bar">
                    @if($posOrder && ($order->status === 'paid' || $posIsPaid))
                        @can('reprintKitchen', $posOrder)
                            <form method="POST" action="{{ route('orders.reprint.kitchen', $posOrder->ulid) }}">
                                @csrf
                                <button type="submit" class="oo-btn oo-btn-outline-crimson">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/>
                                        <rect x="6" y="14" width="12" height="8"/>
                                    </svg>
                                    <span>Reimprimir comanda</span>
                                </button>
                            </form>
                        @endcan

                        @can('reprintCustomerTicket', $posOrder)
                            <form method="POST" action="{{ route('orders.reprint.ticket', $posOrder->ulid) }}">
                                @csrf
                                <button type="submit" class="oo-btn oo-btn-outline-crimson">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/>
                                        <rect x="6" y="14" width="12" height="8"/>
                                    </svg>
                                    <span>Reimprimir ticket</span>
                                </button>
                            </form>
                        @endcan
                    @endif

                    @if($posOrder && ($order->status === 'paid' || $posIsPaid || ! app(\App\Services\OnlineOrderLifecycleGuard::class)->isUnpaidOnlineQrOrder($posOrder)))
                        <a class="oo-btn oo-btn-crimson" href="{{ route('orders.show', $posOrder->ulid) }}">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="2" y="3" width="20" height="14" rx="2"/>
                                <path d="M8 21h8M12 17v4"/>
                            </svg>
                            <span>Abrir orden POS</span>
                        </a>
                    @endif

                    @if($order->status === 'pending_confirmation' && ! $hasUnclassifiedLegacyItems)
                        @can('update', $order)
                            @if(! $isDelivery || in_array($order->delivery_quote_status, ['not_required', 'quoted'], true))
                                <form method="POST" action="{{ route('online-orders.transition', $order->id) }}">
                                    @csrf
                                    <input type="hidden" name="status" value="confirmed">
                                    <button type="submit" class="oo-btn oo-btn-crimson">Confirmar pedido</button>
                                </form>
                            @endif
                        @endcan

                        @can('cancel', $order)
                            <form method="POST" action="{{ route('online-orders.transition', $order->id) }}" onsubmit="return confirm('¿Cancelar esta solicitud?')">
                                @csrf
                                <input type="hidden" name="status" value="cancelled">
                                <button type="submit" class="oo-btn oo-btn-neutral">Cancelar solicitud</button>
                            </form>
                        @endcan
                    @endif
                </div>
            @endif

            @if($order->status === 'pending_confirmation' && $hasUnclassifiedLegacyItems)
                @can('cancel', $order)
                    <form class="oo-card oo-card-body space-y-3" method="POST" action="{{ route('online-orders.legacy-review', $order->id) }}" onsubmit="return confirm('¿Registrar la revisión y cancelar esta solicitud?')">
                        @csrf
                        <p class="text-xs text-stone-600">Si el cliente desea continuar, deberá enviar una nueva solicitud con el detalle y los precios vigentes. Esta acción conserva el pedido original y no crea una venta.</p>
                        <label class="block" for="legacy-note"><span class="label">Resultado de la conversación (sin datos sensibles)</span></label>
                        <textarea id="legacy-note" name="note" class="input w-full" required minlength="3" maxlength="500">{{ old('note') }}</textarea>
                        @error('note')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                        <label class="flex items-center gap-2 text-xs"><input type="checkbox" name="contacted" value="1" required> Confirmo que contacté al cliente y le informé que esta solicitud se cancelará.</label>
                        @error('contacted')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                        <button class="btn-secondary" type="submit">Registrar revisión y cancelar solicitud</button>
                    </form>
                @endcan
            @endif
        </div>

        {{-- COLUMNA DERECHA (40%): Entrega y ubicación (solo Delivery) + Contacto rápido --}}
        <aside class="oo-col-side" aria-label="Entrega y contacto">
            @if($isDelivery)
                <section class="oo-card" data-delivery-location-card aria-labelledby="oo-delivery-heading">
                    <div class="oo-card-head is-crimson">
                        <h2 id="oo-delivery-heading" class="oo-card-heading">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 21s-7-5.8-7-11a7 7 0 1 1 14 0c0 5.2-7 11-7 11Z"/>
                                <circle cx="12" cy="10" r="2.5"/>
                            </svg>
                            <span>Entrega y ubicación</span>
                        </h2>
                    </div>

                    <div class="oo-card-body">
                        <div class="oo-address-box">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 21s-7-5.8-7-11a7 7 0 1 1 14 0c0 5.2-7 11-7 11Z"/>
                                <circle cx="12" cy="10" r="2.5"/>
                            </svg>
                            <div class="min-w-0">
                                <small>Dirección de entrega</small>
                                <strong>{{ $order->delivery_address ?: 'Sin dirección registrada' }}</strong>
                            </div>
                        </div>

                        <div class="oo-address-box">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/>
                                <line x1="4" y1="22" x2="4" y2="15"/>
                            </svg>
                            <div class="min-w-0">
                                <small>Referencia</small>
                                <strong>{{ $order->delivery_reference ?: 'Sin referencia registrada' }}</strong>
                            </div>
                        </div>

                        <div class="oo-coords-bar">
                            <span class="font-semibold text-stone-600">Coordenadas</span>
                            @if($hasCoordinates)
                                <code data-saved-coordinates>{{ $latFormatted }}, {{ $lngFormatted }}</code>
                            @else
                                <span class="font-semibold text-amber-800">No registradas</span>
                            @endif
                        </div>

                        <div class="oo-distance-grid">
                            <div class="oo-distance-cell">
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="5" cy="18" r="2.5"/>
                                    <circle cx="19" cy="6" r="2.5"/>
                                    <path d="M7 16 17 8"/>
                                </svg>
                                <div class="min-w-0">
                                    <small>Distancia en línea recta</small>
                                    <strong>
                                        @if(is_numeric($order->delivery_distance_m))
                                            {{ number_format((float) $order->delivery_distance_m, 0, '.', ',') }} m
                                        @else
                                            No registrada
                                        @endif
                                    </strong>
                                </div>
                            </div>

                            <div class="oo-distance-cell">
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="6" cy="19" r="2.5"/>
                                    <circle cx="18" cy="5" r="2.5"/>
                                    <path d="M8.5 19H14a3 3 0 0 0 0-6h-4a3 3 0 0 1 0-6h5.5"/>
                                </svg>
                                <div class="min-w-0">
                                    <small>Distancia de ruta</small>
                                    <strong>
                                        @if(is_numeric($order->delivery_route_distance_m))
                                            {{ number_format((float) $order->delivery_route_distance_m, 0, '.', ',') }} m ({{ number_format((float) $order->delivery_route_distance_m / 1000, 2) }} km)
                                        @elseif($order->delivery_coverage === 'free')
                                            Radio gratuito
                                        @else
                                            No registrada
                                        @endif
                                    </strong>
                                </div>
                            </div>
                        </div>

                        @if($hasCoordinates)
                            <div
                                class="oo-map-shell"
                                data-online-order-map
                                data-latitude="{{ $latFormatted }}"
                                data-longitude="{{ $lngFormatted }}"
                                data-tile-url="{{ $tileUrl }}"
                                data-customer-label="{{ $order->customer_name }} · {{ $order->delivery_address }}"
                                aria-label="Mapa con la ubicación exacta del cliente"
                            ></div>
                        @else
                            <div class="oo-map-empty" data-online-order-map-empty role="note">
                                Este pedido no tiene coordenadas GPS guardadas. Utiliza la dirección y referencia para coordinar con el cliente.
                            </div>
                        @endif

                        <div class="oo-delivery-btns">
                            @if($googleMapsUrl)
                                <a
                                    class="oo-btn oo-btn-neutral"
                                    href="{{ $googleMapsUrl }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    data-google-maps-link
                                >
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#1A73E8" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M12 21s-7-5.8-7-11a7 7 0 1 1 14 0c0 5.2-7 11-7 11Z"/>
                                        <circle cx="12" cy="10" r="2.5"/>
                                    </svg>
                                    <span>Abrir en Google Maps</span>
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M7 17 17 7M9 7h8v8"/></svg>
                                </a>
                            @else
                                <button type="button" class="oo-btn oo-btn-neutral opacity-50 cursor-not-allowed" disabled>
                                    <span>Sin enlace de mapa</span>
                                </button>
                            @endif

                            <button
                                type="button"
                                class="oo-btn oo-btn-neutral"
                                data-share-location
                                data-share-title="Entrega {{ $order->publicCode() }} · Masa & Maña"
                                data-share-text="{{ $order->publicCode() }} · {{ $order->customer_name }} · {{ $order->delivery_address }}"
                                data-share-url="{{ $googleMapsUrl ?? '' }}"
                                @disabled(! $googleMapsUrl && ! $order->delivery_address)
                            >
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="18" cy="5" r="3"/>
                                    <circle cx="6" cy="12" r="3"/>
                                    <circle cx="18" cy="19" r="3"/>
                                    <path d="m8.6 13.5 6.8 4M15.4 6.5l-6.8 4"/>
                                </svg>
                                <span>Compartir ubicación</span>
                            </button>

                            <a
                                class="oo-btn oo-btn-whatsapp"
                                href="{{ $courierWhatsappUrl }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                data-courier-whatsapp
                            >
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M20.5 11.8a8.5 8.5 0 0 1-12.6 7.4L3.5 20.5l1.4-4.2a8.5 8.5 0 1 1 15.6-4.5Z"/>
                                </svg>
                                <span>Enviar por WhatsApp al repartidor</span>
                            </a>

                            <button
                                type="button"
                                class="oo-btn oo-btn-neutral"
                                data-copy-location
                                data-copy-text="{{ $copyLocationText }}"
                                data-copied-label="Ubicación copiada"
                            >
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect x="9" y="9" width="12" height="12" rx="2"/>
                                    <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
                                </svg>
                                <span data-copy-label>Copiar ubicación</span>
                            </button>
                        </div>

                        <div class="oo-share-status-box" role="note">
                            <span class="oo-share-status-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m22 2-7 20-4-9-9-4Z"/>
                                    <path d="M22 2 11 13"/>
                                </svg>
                            </span>
                            <div class="min-w-0">
                                <strong>Despacho manual al repartidor</strong>
                                <p>Al pulsar WhatsApp podrás elegir manualmente al repartidor destinatario con todos los datos del pedido listos.</p>
                            </div>
                        </div>

                        <p class="oo-live-feedback" data-location-feedback role="status" aria-live="polite" hidden></p>
                    </div>
                </section>
            @else
                <section class="oo-card" data-pickup-mode-card aria-labelledby="oo-pickup-heading">
                    <div class="oo-card-head">
                        <h2 id="oo-pickup-heading" class="oo-card-heading">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M3 9l1.6-5h14.8L21 9"/>
                                <path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/>
                                <path d="M5 12v8h14v-8"/>
                            </svg>
                            <span>Entrega en sucursal</span>
                        </h2>
                    </div>
                    <div class="oo-card-body">
                        <p class="text-sm font-semibold text-stone-800">Modalidad: Recojo en local</p>
                        <p class="mt-1 text-xs text-stone-500">El cliente recogerá este pedido directamente en la sucursal activa. No requiere despacho ni ruta de delivery.</p>
                    </div>
                </section>
            @endif

            {{-- Contacto rápido con el cliente (visible tanto en Delivery como en Recojo) --}}
            <section class="oo-card" aria-labelledby="oo-contact-heading">
                <div class="oo-card-head">
                    <h2 id="oo-contact-heading" class="oo-card-heading">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.12.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.58 2.81.7A2 2 0 0 1 22 16.92Z"/>
                        </svg>
                        <span>Contacto rápido</span>
                    </h2>
                </div>

                <div class="oo-card-body">
                    <div class="oo-contact-grid">
                        @if($cleanTelDigits !== '')
                            <a class="oo-btn oo-btn-neutral" href="tel:{{ $cleanTelDigits }}" data-call-customer>
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#9A1B1F" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.12.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.58 2.81.7A2 2 0 0 1 22 16.92Z"/>
                                </svg>
                                <span>Llamar al cliente</span>
                            </a>
                        @endif

                        <a
                            class="oo-btn oo-btn-outline-whatsapp"
                            href="{{ $whatsapp }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            data-whatsapp-customer
                        >
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M20.5 11.8a8.5 8.5 0 0 1-12.6 7.4L3.5 20.5l1.4-4.2a8.5 8.5 0 1 1 15.6-4.5Z"/>
                            </svg>
                            <span>WhatsApp al cliente</span>
                            <span class="sr-only">Contactar por WhatsApp</span>
                        </a>
                    </div>
                </div>
            </section>
        </aside>
    </div>
</div>
@endsection
