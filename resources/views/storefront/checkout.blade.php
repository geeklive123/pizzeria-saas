@extends('layouts.storefront')

@section('title', 'Finalizar comanda')
@section('page', 'checkout')

@section('content')
@php
    $domainsConfig = config('storefront.domains', []);
    $hostKey = strtolower((string) request()->getHost());
    $domainLocation = $domainsConfig[$hostKey]['location'] ?? [];
    $locationConfig = array_replace(
        is_array(config('storefront.location')) ? config('storefront.location') : [],
        is_array($domainLocation) ? $domainLocation : []
    );
    $checkoutHours = is_array($locationConfig['hours'] ?? null)
        ? array_values(array_filter($locationConfig['hours'], fn ($row) => is_array($row) && (!empty($row['days']) || !empty($row['time']))))
        : [];

    $checkoutCatalogMeta = [
        'placeholder' => asset('images/product-placeholder.svg'),
        'variants' => [],
        'products' => [],
        'promotions' => [],
        'modifiers' => [],
    ];

    try {
        $imgVariantsSvc = app(\App\Support\ProductImageVariants::class);
        $catalogData = app(\App\Services\StorefrontCatalogService::class)->catalog($company, $branch);

        foreach ($catalogData['categories'] as $catItem) {
            foreach ($catItem->products as $prodItem) {
                $webpData = $imgVariantsSvc->storefront($prodItem->image_path);
                $isContain = $prodItem->type !== \App\Enums\ProductType::Pizza;
                $prodDescription = \App\Support\StorefrontCatalogPresenter::description($prodItem->description);
                $prodEntry = [
                    'product_name' => $prodItem->name,
                    'type' => $prodItem->type?->value ?? 'other',
                    'is_contain' => $isContain,
                    'image_url' => $webpData['src'] ?? $prodItem->image_url,
                    'srcset' => $webpData['srcset'] ?? null,
                    'fallback_url' => $prodItem->image_url ?: asset('images/product-placeholder.svg'),
                    'description' => $prodDescription,
                ];
                $checkoutCatalogMeta['products'][$prodItem->name] = $prodEntry;

                foreach ($prodItem->variants as $varItem) {
                    $checkoutCatalogMeta['variants'][$varItem->ulid] = array_merge($prodEntry, [
                        'variant_name' => $varItem->name,
                        'is_promotion' => false,
                    ]);
                }
            }
        }

        $activePromos = \App\Models\Promotion::query()
            ->forCompany($company)
            ->where('is_active', true)
            ->with(['productVariant.product', 'components.inventoryItem', 'selectionGroups'])
            ->get();

        foreach ($activePromos as $promoItem) {
            $promoVariant = $promoItem->productVariant;
            $promoProduct = $promoVariant?->product;
            if (! $promoVariant || ! $promoProduct) {
                continue;
            }
            $webpData = $imgVariantsSvc->storefront($promoProduct->image_path);
            $promoDesc = \App\Support\StorefrontCatalogPresenter::description($promoProduct->description);

            $componentParts = [];
            foreach ($promoItem->selectionGroups as $selGroup) {
                $qty = (int) $selGroup->quantity;
                $sizeLabel = ucfirst((string) $selGroup->size_key);
                $componentParts[] = $qty.' '.($qty === 1 ? 'Pizza' : 'Pizzas').($sizeLabel !== '' ? ' '.$sizeLabel : '');
            }
            foreach ($promoItem->components as $comp) {
                if (! $comp->inventoryItem) {
                    continue;
                }
                $rawQty = rtrim(rtrim((string) $comp->quantity, '0'), '.');
                $componentParts[] = ($rawQty !== '' ? $rawQty.' ' : '').$comp->inventoryItem->name;
            }

            $promoEntry = [
                'product_name' => $promoProduct->name,
                'variant_name' => $promoVariant->name,
                'type' => 'promotion',
                'is_contain' => false,
                'is_promotion' => true,
                'image_url' => $webpData['src'] ?? $promoProduct->image_url,
                'srcset' => $webpData['srcset'] ?? null,
                'fallback_url' => $promoProduct->image_url ?: asset('images/product-placeholder.svg'),
                'description' => $promoDesc,
                'summary' => implode(' + ', $componentParts),
                'fixed_components' => array_values(array_filter(array_map(function ($comp) {
                    if (! $comp->inventoryItem) {
                        return null;
                    }
                    $rawQty = rtrim(rtrim((string) $comp->quantity, '0'), '.');

                    return ($rawQty !== '' ? $rawQty.' ' : '').$comp->inventoryItem->name;
                }, $promoItem->components->all()))),
            ];

            $checkoutCatalogMeta['promotions'][$promoVariant->ulid] = $promoEntry;
            $checkoutCatalogMeta['variants'][$promoVariant->ulid] = $promoEntry;
            $checkoutCatalogMeta['products'][$promoProduct->name] = $promoEntry;
        }

        $modOptions = \App\Models\ModifierOption::query()
            ->forCompany($company)
            ->get(['ulid', 'name', 'type']);

        foreach ($modOptions as $modOpt) {
            $checkoutCatalogMeta['modifiers'][$modOpt->ulid] = [
                'name' => $modOpt->name,
                'type' => $modOpt->type?->value ?? 'add',
            ];
        }
    } catch (\Throwable) {
        // Keep static fixture rendering operational when database tables are absent.
    }
@endphp

<section class="checkout-page" data-checkout-page>
    <script type="application/json" data-checkout-catalog-meta>@json($checkoutCatalogMeta)</script>

    <div class="shell checkout-shell">
        <header class="checkout-page-header">
            <a class="back-link checkout-back-link" href="{{ route('storefront.home') }}">
                <span aria-hidden="true">←</span>
                <span>Volver al menú</span>
            </a>
            <h1 class="checkout-page-title">Finalizar comanda</h1>
            <span class="sr-only" data-checkout-mode-label>2 Datos de recojo</span>
        </header>

        <form
            class="checkout-form checkout-grid"
            id="checkout-form"
            data-checkout-form
            data-confirmation-url="{{ route('storefront.checkout.confirmation') }}"
            data-demo="{{ $demoMode ? 'true' : 'false' }}"
            data-resolve-url="{{ route('storefront.checkout.resolve') }}"
            data-preparation-enabled="{{ config('storefront.delivery_payment_preparation_enabled') ? 'true' : 'false' }}"
            data-online-qr-enabled="{{ config('storefront.online_dynamic_qr_enabled') ? 'true' : 'false' }}"
            data-online-order-url="{{ route('storefront.preparation.order') }}"
            data-online-qr-url="{{ route('storefront.preparation.qr') }}"
            data-cash-availability-url="{{ route('storefront.preparation.availability') }}"
            data-preparation-url="{{ route('storefront.preparation.store') }}"
            data-preparation-resolve-url="{{ route('storefront.preparation.resolve') }}"
            data-preparation-cancel-url="{{ route('storefront.preparation.cancel') }}"
            data-identity-recover-url="{{ route('storefront.checkout.identity.recover') }}"
            data-identity-recovery-available="{{ ($identityRecoveryAvailable ?? false) ? 'true' : 'false' }}"
            action="{{ route('storefront.checkout.store') }}"
            method="POST"
            novalidate
        >
            @csrf

            <div class="checkout-main-col">
                {{-- B. Mi comanda --}}
                <section class="checkout-card checkout-order-card" aria-labelledby="checkout-order-heading">
                    <div class="checkout-card-head">
                        <h2 id="checkout-order-heading" class="checkout-section-title">
                            <span>Mi comanda</span>
                            <small class="checkout-count-tag" data-checkout-count-tag></small>
                        </h2>

                        <button type="button" class="checkout-clear-btn" data-checkout-clear-cart hidden>
                            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M3 6h18"/>
                                <path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/>
                                <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
                                <path d="M10 11v6M14 11v6"/>
                            </svg>
                            <span class="clear-label-desktop">Vaciar comanda</span>
                            <span class="clear-label-mobile">Vaciar</span>
                        </button>
                    </div>

                    <div class="summary-lines checkout-order-lines js-checkout-lines"></div>

                    <div class="summary-empty checkout-order-empty js-checkout-empty">
                        <div class="checkout-empty-visual" aria-hidden="true">
                            <svg viewBox="0 0 48 48" width="44" height="44" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="18" cy="40" r="3"/>
                                <circle cx="36" cy="40" r="3"/>
                                <path d="M6 8h5l4.4 20.8a3.2 3.2 0 0 0 3.1 2.5h16.6a3.2 3.2 0 0 0 3.1-2.3L42 14H12.5"/>
                            </svg>
                        </div>
                        <strong>No hay productos en tu comanda</strong>
                        <p>Agrega tus pizzas artesanales, promociones o bebidas favoritas desde nuestra carta para continuar con tu pedido.</p>
                        <a class="checkout-empty-btn" href="{{ route('storefront.home') }}">
                            <span>Volver al menú</span>
                            <span aria-hidden="true">→</span>
                        </a>
                    </div>
                </section>

                {{-- C. Método de entrega --}}
                <section class="checkout-card checkout-fulfillment-card" aria-labelledby="checkout-fulfillment-heading">
                    <div class="checkout-card-head">
                        <h2 id="checkout-fulfillment-heading" class="checkout-section-title">Método de entrega</h2>
                    </div>

                    <div class="fulfillment-grid checkout-fulfillment-grid" role="radiogroup" aria-labelledby="checkout-fulfillment-heading">
                        <label class="choice-card checkout-method-card">
                            <input type="radio" name="fulfillment" value="pickup" checked>
                            <span class="checkout-method-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M3 9l1.6-5h14.8L21 9"/>
                                    <path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/>
                                    <path d="M5 12v8h14v-8"/>
                                    <path d="M10 20v-5h4v5"/>
                                </svg>
                            </span>
                            <span class="checkout-method-copy">
                                <b>Recoger en tienda</b>
                                <small>{{ $branch->address ?: ('Listo para recoger en '.$branch->name) }}</small>
                            </span>
                            <span class="checkout-method-indicator" aria-hidden="true">✓</span>
                        </label>

                        @if($delivery)
                            <label class="choice-card checkout-method-card">
                                <input type="radio" name="fulfillment" value="delivery">
                                <span class="checkout-method-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="6.5" cy="17.5" r="2.5"/>
                                        <circle cx="17.5" cy="17.5" r="2.5"/>
                                        <path d="M9 17.5h6"/>
                                        <path d="M14 7h3l2.5 5.5v5H19"/>
                                        <path d="M4 17.5H3v-4a2 2 0 0 1 2-2h6l2-4.5h3"/>
                                        <rect x="4" y="7" width="5.5" height="4" rx="1"/>
                                    </svg>
                                </span>
                                <span class="checkout-method-copy">
                                    <b>Delivery</b>
                                    <small>Lo llevamos a tu dirección</small>
                                </span>
                                <span class="checkout-method-indicator" aria-hidden="true">✓</span>
                            </label>
                        @endif
                    </div>
                </section>

                {{-- D. Tus datos --}}
                <section class="checkout-card checkout-contact-card" aria-labelledby="checkout-contact-heading">
                    <div class="checkout-card-head">
                        <h2 id="checkout-contact-heading" class="checkout-section-title">Tus datos</h2>
                    </div>

                    <div class="field-grid checkout-contact-grid">
                        <div class="checkout-field-group" data-field-group="customer_name">
                            <label class="field" for="checkout-customer-name">
                                <span>Nombre completo <abbr class="checkout-req" title="Obligatorio">*</abbr></span>
                                <span class="checkout-input-shell">
                                    <span class="checkout-input-lead" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                            <circle cx="12" cy="8" r="4"/>
                                            <path d="M4 20a8 8 0 0 1 16 0"/>
                                        </svg>
                                    </span>
                                    <input
                                        id="checkout-customer-name"
                                        name="customer_name"
                                        type="text"
                                        autocomplete="name"
                                        maxlength="120"
                                        placeholder="Ej. Juan Pérez"
                                        required
                                    >
                                </span>
                            </label>
                            <p class="checkout-field-error" data-field-error="customer_name" hidden></p>
                        </div>

                        <div class="checkout-field-group" data-field-group="customer_phone">
                            <label class="field" for="checkout-customer-phone">
                                <span>WhatsApp <abbr class="checkout-req" title="Obligatorio">*</abbr></span>
                                <span class="checkout-input-shell">
                                    <span class="checkout-input-lead is-whatsapp" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.95" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M20.5 11.8a8.5 8.5 0 0 1-12.6 7.4L3.5 20.5l1.4-4.2a8.5 8.5 0 1 1 15.6-4.5Z"/>
                                            <path d="M9.5 9.2c.2-.5.4-.5.7-.5h.5c.2 0 .4.1.5.4l.7 1.6c.1.2.1.4 0 .6l-.4.5c-.2.2-.2.3 0 .6.4.7 1.1 1.4 2 1.8.3.1.4.1.6-.1l.6-.7c.2-.2.4-.2.6-.1l1.5.7c.3.1.4.3.4.5 0 .6-.4 1.3-1 1.6-.6.3-1.4.4-2.6-.1-1.9-.7-3.4-2.3-4.1-4-.5-1.1-.4-2.1 0-2.8Z"/>
                                        </svg>
                                    </span>
                                    <input
                                        id="checkout-customer-phone"
                                        name="customer_phone"
                                        type="tel"
                                        inputmode="tel"
                                        autocomplete="tel"
                                        maxlength="30"
                                        placeholder="+591 70000000"
                                        required
                                    >
                                </span>
                            </label>
                            <p class="checkout-field-error" data-field-error="customer_phone" hidden></p>
                        </div>
                    </div>
                </section>

                {{-- E. Dirección de entrega (solo cuando se selecciona Delivery) --}}
                @if($delivery)
                    <section
                        class="checkout-card delivery-fields checkout-delivery-card"
                        data-delivery-fields
                        hidden
                        data-latitude="{{ $delivery['latitude'] }}"
                        data-longitude="{{ $delivery['longitude'] }}"
                        data-radius="{{ $delivery['free_radius_m'] }}"
                        data-tile-url="{{ config('storefront.delivery.tile_url') }}"
                        data-search-url="{{ route('storefront.delivery.search') }}"
                        data-reverse-url="{{ route('storefront.delivery.reverse') }}"
                        data-coverage-url="{{ route('storefront.delivery.coverage') }}"
                        aria-labelledby="checkout-delivery-heading"
                    >
                        <div class="checkout-card-head is-wrap">
                            <h2 id="checkout-delivery-heading" class="checkout-section-title">Dirección de entrega</h2>

                            <button class="delivery-geolocate-btn" type="button" data-delivery-geolocate>
                                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="3"/>
                                    <circle cx="12" cy="12" r="8"/>
                                    <path d="M12 2v2M12 20v2M2 12h2M20 12h2"/>
                                </svg>
                                <span>Usar mi ubicación</span>
                            </button>
                        </div>

                        <div class="checkout-delivery-layout">
                            <div class="checkout-delivery-inputs">
                                <div class="checkout-field-group" data-field-group="address">
                                    <label class="sr-only" for="checkout-delivery-address">Dirección de entrega</label>
                                    <div class="delivery-address-box">
                                        <span class="delivery-pin-badge" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor">
                                                <path d="M12 2a7 7 0 0 0-7 7c0 5.2 7 13 7 13s7-7.8 7-13a7 7 0 0 0-7-7Zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5Z"/>
                                            </svg>
                                        </span>
                                        <div class="delivery-address-main">
                                            <input
                                                id="checkout-delivery-address"
                                                name="address"
                                                type="text"
                                                autocomplete="off"
                                                maxlength="500"
                                                placeholder="Busca tu calle o avenida, o marca el mapa…"
                                                data-delivery-address
                                            >
                                            <p class="delivery-address-hint" data-delivery-address-status role="status" aria-live="polite"></p>
                                        </div>
                                        <button type="button" class="delivery-change-btn" data-delivery-change-btn aria-label="Cambiar dirección de entrega">
                                            <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M12 20h9"/>
                                                <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5Z"/>
                                            </svg>
                                            <span>Cambiar</span>
                                        </button>
                                    </div>
                                    <ul class="delivery-suggestions" data-delivery-suggestions aria-label="Direcciones sugeridas"></ul>
                                    <p class="checkout-field-error" data-field-error="address" hidden></p>
                                </div>

                                <div class="checkout-field-group" data-field-group="reference">
                                    <label class="field" for="checkout-delivery-reference">
                                        <span>Referencia del domicilio <abbr class="checkout-req" title="Obligatorio para delivery">*</abbr></span>
                                        <textarea
                                            id="checkout-delivery-reference"
                                            name="reference"
                                            rows="2"
                                            maxlength="500"
                                            placeholder="Ej. Entre c. Los Pinos y Av. Libertad, portón verde, timbre"
                                        ></textarea>
                                    </label>
                                    <p class="checkout-field-error" data-field-error="reference" hidden></p>
                                </div>

                                <div class="delivery-quote-feedback">
                                    <p class="delivery-status" data-delivery-status role="status" aria-live="polite">Toca el mapa o busca una dirección para calcular el envío.</p>
                                    <p class="delivery-cost-warning" data-delivery-cost-warning hidden>Consulta el precio con el restaurante o elige recoger en tienda.</p>
                                    <p class="checkout-field-error" data-field-error="delivery_quote" hidden></p>
                                    <p class="summary-note delivery-policy-note">Gratis hasta {{ $delivery['free_radius_m'] }} m en línea recta. Fuera de esa zona calculamos el envío por calles.</p>
                                </div>
                            </div>

                            <div class="checkout-delivery-map-wrap">
                                <div class="delivery-map" data-delivery-map aria-label="Mapa para seleccionar el punto de entrega"></div>
                            </div>
                        </div>
                    </section>
                @endif
            </div>

            <div class="checkout-side-col">
                {{-- Columna derecha A: Resumen de la comanda --}}
                <aside class="checkout-summary" aria-labelledby="checkout-summary-heading">
                    <div class="summary-card checkout-summary-card">
                        @if($demoMode)
                            <div class="demo-checkout-note">
                                <strong>Modo demostración</strong>
                                <span>No se registrarán solicitudes mientras esté activado.</span>
                            </div>
                        @endif

                        <div class="checkout-card-head">
                            <h2 id="checkout-summary-heading" class="checkout-section-title">Resumen de la comanda</h2>
                        </div>

                        <div class="checkout-summary-rows">
                            <div class="checkout-summary-row">
                                <span>Subtotal <small data-summary-count-label></small></span>
                                <strong>Bs <span class="js-cart-total">0</span></strong>
                            </div>

                            <div class="checkout-summary-row">
                                <span class="checkout-summary-label-with-tip">
                                    <span>Delivery</span>
                                    @if($delivery)
                                        <span
                                            class="checkout-tip-badge"
                                            title="Gratis hasta {{ $delivery['free_radius_m'] }} m en línea recta; fuera de ese radio se cotiza según distancia vial."
                                            aria-label="Información de tarifa de delivery"
                                        >ⓘ</span>
                                    @endif
                                </span>
                                <strong data-delivery-summary>Bs 0</strong>
                            </div>

                            <div class="checkout-summary-row is-discount" data-checkout-discount-row hidden>
                                <span>Descuento</span>
                                <strong data-checkout-discount-amount>- Bs 0.00</strong>
                            </div>

                            <div class="summary-total checkout-grand-total">
                                <span>Total</span>
                                <strong data-order-summary>Bs 0</strong>
                            </div>
                        </div>

                        @if(config('storefront.delivery_payment_preparation_enabled'))
                            <p class="summary-note checkout-preparation-note" data-preparation-note hidden>
                                @if(config('storefront.online_dynamic_qr_enabled'))
                                    Se preparará el pedido y se generará un QR. El pago requiere confirmación bancaria.
                                @else
                                    Para delivery se prepararán los datos del pedido. No se generará un pago ni se confirmará la compra.
                                @endif
                            </p>
                        @endif

                        <div class="form-errors" data-form-errors role="alert" hidden></div>
                        <div class="form-errors is-cash-warning" data-cash-warning role="status" aria-live="polite" hidden></div>
                        <div class="demo-confirmation" data-demo-confirmation role="status" hidden></div>

                        <button type="button" class="button button-primary button-full checkout-qr-reopen-btn" data-online-qr-reopen hidden>Ver estado del pago</button>
                        <button class="button whatsapp-button button-full checkout-submit-btn" type="button" data-submit-order data-demo="{{ $demoMode ? 'true' : 'false' }}" @disabled($demoMode)>Realizar pedido</button>

                        <p class="legal-note" data-checkout-legal-note>El restaurante revisará tu solicitud. No se registra un pago ni se descuenta inventario.</p>
                    </div>
                </aside>

                {{-- Columna derecha B: Información complementaria (Horario real condicional + Observaciones) --}}
                <section class="checkout-card checkout-complement-card" aria-labelledby="checkout-notes-heading">
                    @if(count($checkoutHours) > 0)
                        <div class="checkout-hours-section">
                            <div class="checkout-complement-heading">
                                <span class="checkout-complement-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="3" y="4" width="18" height="18" rx="2"/>
                                        <path d="M16 2v4M8 2v4M3 10h18"/>
                                    </svg>
                                </span>
                                <div>
                                    <h3>Horario de atención</h3>
                                    @foreach($checkoutHours as $schedule)
                                        <p class="checkout-hours-entry">
                                            @if(!empty($schedule['days']))<span>{{ $schedule['days'] }}</span>@endif
                                            @if(!empty($schedule['time']))<strong>{{ $schedule['time'] }}</strong>@endif
                                        </p>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="checkout-notes-section">
                        <div class="checkout-complement-heading">
                            <span class="checkout-complement-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v10Z"/>
                                    <path d="M8 9h8M8 13h5"/>
                                </svg>
                            </span>
                            <label id="checkout-notes-heading" class="checkout-notes-title" for="checkout-notes-textarea">
                                Observaciones <small>(opcional)</small>
                            </label>
                        </div>

                        <textarea
                            id="checkout-notes-textarea"
                            class="checkout-notes-input"
                            name="notes"
                            rows="3"
                            maxlength="1000"
                            placeholder="Ej. Referencias de la dirección, timbre, indicaciones para cocina, etc."
                        ></textarea>
                        <div class="checkout-notes-counter">
                            <span data-checkout-notes-count>0/1000</span>
                        </div>
                    </div>
                </section>
            </div>
        </form>

        <section class="payment-success qr-confirmed-overlay" data-payment-success data-whatsapp-url="{{ route('storefront.confirmation.whatsapp') }}" role="status" tabindex="-1" hidden>
            <div class="payment-modal qr-modal-card is-confirmed-card">
                <a class="payment-close qr-modal-close" href="{{ route('storefront.home') }}" aria-label="Volver a la tienda">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M18 6 6 18M6 6l12 12"/>
                    </svg>
                </a>

                <div class="qr-confirmed-hero" aria-hidden="true">
                    <span class="qr-confirmed-rays is-left"><i></i><i></i><i></i></span>
                    <span class="qr-confirmed-badge">
                        <svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M5 12.5l4.5 4.5L19 7.5"/>
                        </svg>
                    </span>
                    <span class="qr-confirmed-rays is-right"><i></i><i></i><i></i></span>
                </div>

                <h1 class="qr-confirmed-title">¡Pedido confirmado!</h1>
                <p class="qr-confirmed-subtitle">Tu pago fue recibido correctamente.</p>

                <div class="qr-confirmed-summary">
                    <div class="qr-confirmed-row">
                        <span class="qr-confirmed-row-label">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M6 3h12a1 1 0 0 1 1 1v17l-3-2-3 2-3-2-3 2-3-2V4a1 1 0 0 1 1-1Z"/>
                                <path d="M9 8h6M9 12h6"/>
                            </svg>
                            <span>Pedido N.°</span>
                        </span>
                        <strong data-confirmed-order-val>—</strong>
                    </div>

                    <div class="qr-confirmed-row">
                        <span class="qr-confirmed-row-label">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="2" y="5" width="20" height="14" rx="2.5"/>
                                <path d="M2 10h20M6 15h4"/>
                            </svg>
                            <span>Total pagado</span>
                        </span>
                        <strong data-confirmed-amount-val>—</strong>
                    </div>

                    <div class="qr-confirmed-row">
                        <span class="qr-confirmed-row-label">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="6.5" cy="17.5" r="2.5"/>
                                <circle cx="17.5" cy="17.5" r="2.5"/>
                                <path d="M9 17.5h6M14 7h3l2.5 5.5v5H19M4 17.5H3v-4a2 2 0 0 1 2-2h6l2-4.5h3"/>
                            </svg>
                            <span>Entrega</span>
                        </span>
                        <strong data-confirmed-mode-val>—</strong>
                    </div>
                </div>

                <p class="sr-only" data-payment-order></p>
                <p class="sr-only" data-payment-amount></p>
                <p class="sr-only" data-payment-fulfillment></p>

                <div class="qr-whatsapp-notice qr-whatsapp-notice--cta">
                    <div class="qr-whatsapp-notice-head">
                        <span class="qr-whatsapp-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor">
                                <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm5.82 14.01c-.24.68-1.41 1.3-1.97 1.38-.51.08-1.15.11-1.86-.12-.43-.14-.98-.32-1.69-.63-2.98-1.29-4.93-4.29-5.08-4.49-.15-.2-1.21-1.61-1.21-3.07 0-1.46.77-2.18 1.04-2.48.27-.3.6-.37.8-.37.2 0 .4 0 .57.01.18.01.43-.07.67.51.24.59.83 2.03.9 2.18.07.15.12.32.02.52-.1.2-.15.32-.3.49-.15.17-.31.38-.45.51-.15.15-.3.31-.13.6.17.3.77 1.27 1.65 2.06 1.13 1.01 2.09 1.32 2.39 1.47.3.15.47.12.65-.08.17-.2.75-.87.95-1.17.2-.3.4-.25.67-.15.27.1 1.74.82 2.04.97.3.15.5.22.57.35.07.12.07.72-.17 1.4Z"/>
                            </svg>
                        </span>
                        <p>¿Necesitas coordinar algún detalle de tu pedido? Comunícate directamente con nosotros por WhatsApp.</p>
                    </div>
                    <a class="qr-whatsapp-contact-btn" data-confirmed-whatsapp-btn target="_blank" rel="noopener noreferrer" hidden>
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true">
                            <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm5.82 14.01c-.24.68-1.41 1.3-1.97 1.38-.51.08-1.15.11-1.86-.12-.43-.14-.98-.32-1.69-.63-2.98-1.29-4.93-4.29-5.08-4.49-.15-.2-1.21-1.61-1.21-3.07 0-1.46.77-2.18 1.04-2.48.27-.3.6-.37.8-.37.2 0 .4 0 .57.01.18.01.43-.07.67.51.24.59.83 2.03.9 2.18.07.15.12.32.02.52-.1.2-.15.32-.3.49-.15.17-.31.38-.45.51-.15.15-.3.31-.13.6.17.3.77 1.27 1.65 2.06 1.13 1.01 2.09 1.32 2.39 1.47.3.15.47.12.65-.08.17-.2.75-.87.95-1.17.2-.3.4-.25.67-.15.27.1 1.74.82 2.04.97.3.15.5.22.57.35.07.12.07.72-.17 1.4Z"/>
                        </svg>
                        <span>Contactar a la pizzería</span>
                    </a>
                </div>

                <a class="qr-confirmed-cta" href="{{ route('storefront.home') }}">
                    <span>Seguir comprando</span>
                    <span aria-hidden="true">→</span>
                </a>
            </div>
        </section>
    </div>

    {{-- Barra inferior fija en móvil --}}
    <div class="checkout-mobile-bar" data-checkout-mobile-bar>
        <div class="checkout-mobile-bar-total">
            <span>Total</span>
            <strong data-checkout-mobile-total>Bs 0.00</strong>
        </div>
        <button type="button" class="checkout-mobile-bar-btn is-reopen" data-checkout-mobile-reopen hidden>
            <span>Ver pago</span>
            <span aria-hidden="true">→</span>
        </button>
        <button type="button" class="checkout-mobile-bar-btn" data-checkout-mobile-submit @disabled($demoMode)>
            <span data-checkout-mobile-submit-label>Continuar</span>
            <span aria-hidden="true">→</span>
        </button>
    </div>
</section>

<div class="payment-overlay" data-online-qr data-qr-stage="generating" role="dialog" aria-modal="true" aria-labelledby="payment-title" hidden>
    <div class="payment-modal qr-modal-card">
        <button type="button" class="payment-close qr-modal-close" data-online-qr-close aria-label="Cerrar ventana de pago">
            <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M18 6 6 18M6 6l12 12"/>
            </svg>
        </button>

        {{-- ESTADO 01: Pagar con QR --}}
        <div class="qr-stage-panel qr-stage-pay" data-qr-panel-pay>
            <span class="qr-recovered-chip" data-qr-recovered-chip hidden>Pago pendiente recuperado</span>

            <header class="qr-pay-header">
                <div class="qr-pay-heading-row">
                    <span class="qr-pay-title-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="3" width="7" height="7" rx="1"/>
                            <rect x="14" y="3" width="7" height="7" rx="1"/>
                            <rect x="3" y="14" width="7" height="7" rx="1"/>
                            <rect x="5.8" y="5.8" width="1.4" height="1.4" fill="currentColor"/>
                            <rect x="16.8" y="5.8" width="1.4" height="1.4" fill="currentColor"/>
                            <rect x="5.8" y="16.8" width="1.4" height="1.4" fill="currentColor"/>
                            <path d="M14 14h3v3h-3zM19 14v3h2M14 19h3v2M19 19h2v2"/>
                        </svg>
                    </span>
                    <h2 id="payment-title" class="qr-pay-title">Pagar con QR</h2>
                </div>
                <p class="qr-pay-lead">Escanea el código QR con la aplicación de tu banco de preferencia y realiza el pago.</p>
            </header>

            <div class="qr-code-frame">
                <img class="qr-bank-image" data-online-qr-image alt="QR de pago" width="248" height="248" hidden>
            </div>

            <div class="qr-code-utility-bar">
                <span class="qr-validity-tag" data-online-qr-time></span>
                <a class="qr-download-link" data-online-qr-download download="qr-pedido.png" hidden>
                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 3v12m0 0 4-4m-4 4-4-4M4 19h16"/>
                    </svg>
                    <span>Descargar QR</span>
                </a>
            </div>

            <div class="qr-amount-summary-box">
                <div class="qr-amount-main-row">
                    <span>Total a pagar</span>
                    <strong class="payment-amount" data-online-qr-amount>Bs 0.00</strong>
                </div>

                <div class="qr-order-number-row" data-qr-order-row hidden>
                    <span>Pedido N.° <strong data-qr-order-number></strong></span>
                    <button type="button" class="qr-copy-order-btn" data-qr-copy-order aria-label="Copiar número de pedido" title="Copiar número de pedido">
                        <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="9" y="9" width="12" height="12" rx="2"/>
                            <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
                        </svg>
                    </button>
                </div>
            </div>

            <p class="sr-only" data-online-qr-order></p>
            <p class="sr-only" data-online-qr-instructions hidden>Escanea el código QR con la aplicación de tu banco de preferencia y realiza el pago.</p>

            <section class="qr-how-to-box" aria-labelledby="qr-howto-heading">
                <h3 id="qr-howto-heading" class="qr-how-to-title">
                    <span aria-hidden="true">ⓘ</span>
                    <span>¿Cómo pago?</span>
                </h3>

                <ol class="qr-how-to-steps">
                    <li>
                        <span class="qr-step-num" aria-hidden="true">1</span>
                        <div class="qr-step-content">
                            <span>Abre la aplicación de pago de tu banco de preferencia.</span>
                            <div class="qr-bank-warning" role="note">
                                <strong>Importante:</strong> actualmente existen inconvenientes con YOLO y Banco Ganadero. No intentes realizar el pago desde estas aplicaciones. Utiliza otra entidad bancaria.
                            </div>
                        </div>
                    </li>
                    <li>
                        <span class="qr-step-num" aria-hidden="true">2</span>
                        <div class="qr-step-content">
                            <span>Escanea el código QR o carga la imagen desde tu aplicación bancaria, si lo permite.</span>
                        </div>
                    </li>
                    <li>
                        <span class="qr-step-num" aria-hidden="true">3</span>
                        <div class="qr-step-content">
                            <span>Verifica el importe y confirma el pago.</span>
                        </div>
                    </li>
                    <li>
                        <span class="qr-step-num" aria-hidden="true">4</span>
                        <div class="qr-step-content">
                            <span>Regresa a esta pantalla y espera la confirmación.</span>
                        </div>
                    </li>
                </ol>
            </section>

            <div class="qr-pay-actions">
                <button type="button" class="qr-switch-verify-btn" data-qr-switch-verifying>
                    Ya realicé el pago · Ver verificación
                </button>
                <button type="button" class="qr-outline-close-btn" data-qr-secondary-close>
                    Cerrar ventana (el QR sigue vigente)
                </button>
            </div>
        </div>

        {{-- ESTADO 02: Verificando tu pago (y generación inicial de QR) --}}
        <div class="qr-stage-panel qr-stage-verify" data-qr-panel-verify>
            <div class="qr-verify-spinner-wrap" aria-hidden="true">
                <span class="qr-verify-ring"></span>
                <span class="qr-verify-card-icon">
                    <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="2" y="5" width="20" height="14" rx="2.5"/>
                        <path d="M2 10h20M6 15h4"/>
                    </svg>
                </span>
            </div>

            <h2 class="qr-verify-title" data-qr-verify-title>Verificando tu pago</h2>
            <p class="qr-verify-lead" data-qr-verify-lead>Estamos verificando tu pago con el banco.</p>

            <div class="qr-timeline-card">
                <div class="qr-timeline-step is-done" data-qr-step-registered>
                    <span class="qr-timeline-dot" aria-hidden="true">✓</span>
                    <div class="qr-timeline-copy">
                        <strong>Pedido registrado</strong>
                        <small data-qr-step-order-label>Registrado correctamente</small>
                    </div>
                </div>

                <div class="qr-timeline-step is-active" data-qr-step-verifying>
                    <span class="qr-timeline-dot is-spinner" aria-hidden="true"></span>
                    <div class="qr-timeline-copy">
                        <strong data-qr-step-active-title>Verificando el pago</strong>
                        <small data-qr-step-active-desc>Consultando confirmación con la entidad bancaria.</small>
                    </div>
                </div>

                <div class="qr-timeline-step is-pending" data-qr-step-confirmed>
                    <span class="qr-timeline-dot" aria-hidden="true"></span>
                    <div class="qr-timeline-copy">
                        <strong>Confirmación del pedido</strong>
                        <small>Se actualizará automáticamente en cuanto se confirme.</small>
                    </div>
                </div>
            </div>

            <div class="qr-keep-open-notice" role="note">
                <span class="qr-keep-open-icon" aria-hidden="true">ⓘ</span>
                <p>Mantén esta pantalla abierta hasta que confirmemos tu pago. Si ya realizaste el pago y todavía no aparece confirmado, no vuelvas a pagar.</p>
            </div>

            <button type="button" class="qr-return-qr-btn" data-qr-back-to-code hidden>
                ← Volver a mostrar el código QR
            </button>
        </div>

        {{-- ESTADOS ADICIONALES: Revisión bancaria, QR vencido o error temporal de comunicación --}}
        <div class="qr-stage-panel qr-stage-incident" data-qr-panel-incident>
            <div class="qr-incident-icon-wrap" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="M12 8v4.5M12 16h.01"/>
                </svg>
            </div>

            <h2 class="qr-incident-title" data-qr-incident-title>Pago en revisión bancaria</h2>
            <p class="qr-incident-lead" data-qr-incident-lead>Estamos resguardando tu operación para evitar cobros duplicados.</p>

            <div class="qr-timeline-card is-incident-timeline">
                <div class="qr-timeline-step is-done">
                    <span class="qr-timeline-dot" aria-hidden="true">✓</span>
                    <div class="qr-timeline-copy">
                        <strong>Pedido registrado</strong>
                        <small data-qr-incident-order-label>Operación registrada</small>
                    </div>
                </div>

                <div class="qr-timeline-step is-warning">
                    <span class="qr-timeline-dot" aria-hidden="true">!</span>
                    <div class="qr-timeline-copy">
                        <strong data-qr-incident-step-title>Verificación de estado requerida</strong>
                        <small data-qr-incident-step-desc>Consulta el estado antes de realizar cualquier otra acción.</small>
                    </div>
                </div>
            </div>

            <div class="qr-keep-open-notice is-amber" role="note">
                <span class="qr-keep-open-icon" aria-hidden="true">ⓘ</span>
                <p>Si ya realizaste la transferencia desde tu aplicación bancaria, no vuelvas a pagar. Verifica el estado a continuación o comunícate con el restaurante.</p>
            </div>
        </div>

        {{-- Pie compartido del modal: estado en vivo, botón de consulta bancaria y resumen del snapshot --}}
        <div class="qr-modal-shared-foot">
            <p class="qr-live-status" data-online-qr-status role="status" aria-live="polite"></p>

            <button
                type="button"
                class="qr-check-status-btn"
                data-online-qr-check
                data-verify-url="{{ route('storefront.preparation.qr.verify') }}"
                data-status-url="{{ route('storefront.preparation.qr.status') }}"
                hidden
            >Verificar estado del pago</button>

            <details class="qr-snapshot-details">
                <summary>Ver datos del pedido</summary>
                <div class="qr-snapshot-content" data-online-qr-snapshot></div>
            </details>

            <p class="summary-note qr-safe-close-note">Cerrar esta ventana no cancela el pago.</p>
        </div>
    </div>
</div>
@endsection
