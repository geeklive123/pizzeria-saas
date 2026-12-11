<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="Carta artesanal y pedidos de {{ $company->name }}.">
    <title>@yield('title', 'Tienda') · {{ $company->name }}</title>
    @vite(['resources/css/storefront.css', 'resources/js/storefront.js'])
    <script type="module" src="{{ asset('js/storefront-catalog.js') }}?v={{ @filemtime(public_path('js/storefront-catalog.js')) ?: '004b' }}"></script>
</head>
@php
    $currentPage = trim($__env->yieldContent('page', 'default'));
    $storePhone = $branch->phone ?: $company->phone;
    $footerData = \App\Support\StorefrontFooterData::forStorefront($company, $branch, request()->getHost());
    $headerCategories = isset($categories)
        ? $categories
        : ($storefrontHeaderCategories ?? app(\App\Services\StorefrontCatalogService::class)->catalog($company, $branch)['categories']);
@endphp
<body data-storefront-page="{{ $currentPage }}">
<a class="skip-link" href="#contenido">Saltar al contenido</a>

@if($demoMode ?? config('storefront.demo_mode', true))
    <div class="demo-banner" role="status">Modo demostración: puedes recorrer el pedido completo, pero no se enviará nada al restaurante.</div>
@endif

<header class="site-header">
    <div class="shell header-bar">
        <a class="brand-logo" href="{{ route('storefront.home') }}#inicio" data-category-link="inicio" aria-label="Ir al inicio de {{ $company->name }}">
            <svg class="brand-crest" viewBox="0 0 84 22" width="58" height="15" aria-hidden="true" focusable="false">
                <path d="M8 19C17 7 29 3 42 3c13 0 25 4 34 16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
                <path d="M27 17c4-6 9-9 15-9s11 3 15 9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                <circle cx="42" cy="14.5" r="2.3" fill="currentColor"/>
            </svg>
            <strong class="brand-wordmark">{{ $company->name }}</strong>
            <small class="brand-submark">Pizzería artesanal</small>
        </a>

        <nav class="category-bar" id="site-nav" data-site-nav data-category-bar aria-label="Categorías del catálogo">
            <a @class(['category-pill', 'active' => request()->routeIs('storefront.home')]) href="{{ route('storefront.home') }}#inicio" data-category-link="inicio">Inicio</a>
            <a @class(['category-pill', 'active' => request()->routeIs('storefront.promotions')]) href="{{ route('storefront.home') }}#promociones" data-category-link="promociones">Promociones</a>
            @foreach($headerCategories as $navCategory)
                @php $navSlug = \Illuminate\Support\Str::slug($navCategory->name); @endphp
                <a class="category-pill" href="{{ route('storefront.home') }}#{{ $navSlug }}" data-category-link="{{ $navSlug }}">{{ $navCategory->name }}</a>
            @endforeach
        </nav>

        <div class="header-utilities">
            <nav class="header-links" aria-label="Accesos de la tienda">
                <a @class(['header-util-link', 'active' => request()->routeIs('storefront.menu')]) href="{{ route('storefront.menu') }}" title="Carta completa">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="5" y="3" width="14" height="18" rx="2"/>
                        <path d="M9 7h6M9 11h6M9 15h4"/>
                    </svg>
                    <span>Carta</span>
                </a>
            </nav>

            <button class="order-button header-cart-button" type="button" data-cart-open aria-label="Ver carrito de pedido">
                <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="9" cy="20" r="1.6"/>
                    <circle cx="17" cy="20" r="1.6"/>
                    <path d="M3 4h2.4l2.2 10.4a1.6 1.6 0 0 0 1.6 1.3h7.9a1.6 1.6 0 0 0 1.5-1.1L21 7H6.2"/>
                </svg>
                <span class="sr-only">Carrito</span>
                <span class="cart-count js-cart-count" aria-label="Productos en el carrito">0</span>
            </button>
        </div>
    </div>
</header>

<main id="contenido">
    @yield('content')
</main>

<footer class="site-footer" id="ubicacion" data-storefront-footer>
    <div class="shell sf-footer-layout">
        <section class="sf-footer-brand-col" aria-label="Marca">
            <a class="sf-footer-brand-mark" href="{{ route('storefront.home') }}#inicio" aria-label="Ir al inicio de {{ $company->name }}">
                <svg class="sf-footer-crest" viewBox="0 0 84 22" width="76" height="20" aria-hidden="true" focusable="false">
                    <path d="M8 19C17 7 29 3 42 3c13 0 25 4 34 16" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round"/>
                    <path d="M27 17c4-6 9-9 15-9s11 3 15 9" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>
                    <circle cx="42" cy="14.5" r="2.4" fill="currentColor"/>
                </svg>
                <strong class="sf-footer-wordmark">{{ $company->name }}</strong>
                <span class="sf-footer-accent-arc" aria-hidden="true"></span>
            </a>
            @if($footerData['commercial_description'])
                <p class="sf-footer-description">{{ $footerData['commercial_description'] }}</p>
            @endif
        </section>

        <div class="sf-footer-panels">
            <div @class(['sf-footer-cards-row', 'sf-footer-cards-row--single' => ! $footerData['has_contact']])>
                <section class="sf-footer-card sf-footer-card--branch" aria-labelledby="sf-footer-visit-heading">
                    <div class="sf-footer-card-content">
                        <div class="sf-footer-eyebrow-row">
                            <span class="sf-footer-icon-badge" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M12 21s-6-5.2-6-10a6 6 0 1 1 12 0c0 4.8-6 10-6 10Z"/>
                                    <circle cx="12" cy="11" r="2.2"/>
                                </svg>
                            </span>
                            <h2 id="sf-footer-visit-heading">Visítanos</h2>
                        </div>

                        <strong class="sf-footer-card-title">{{ $footerData['branch_name'] }}</strong>

                        @if($footerData['branch_address'])
                            <p class="sf-footer-meta-line">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 21s-6-5.2-6-10a6 6 0 1 1 12 0c0 4.8-6 10-6 10Z"/>
                                    <circle cx="12" cy="11" r="2"/>
                                </svg>
                                <span>{{ $footerData['branch_address'] }}</span>
                            </p>
                        @endif

                        @if(count($footerData['hours']) > 0)
                            <ul class="sf-footer-hours" aria-label="Horarios de atención">
                                @foreach($footerData['hours'] as $schedule)
                                    <li>
                                        <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <circle cx="12" cy="12" r="9"/>
                                            <path d="M12 7v5l3 2"/>
                                        </svg>
                                        <span><strong>{{ $schedule['days'] }}:</strong> {{ $schedule['time'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        @if($footerData['map_url'])
                            <a class="sf-footer-map-btn" href="{{ $footerData['map_url'] }}" target="_blank" rel="noopener noreferrer">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <polygon points="3 6 9 3 15 6 21 3 21 18 15 21 9 18 3 21"/>
                                    <line x1="9" y1="3" x2="9" y2="18"/>
                                    <line x1="15" y1="6" x2="15" y2="21"/>
                                </svg>
                                <span>Abrir en Google Maps</span>
                                <span aria-hidden="true">↗</span>
                            </a>
                        @endif
                    </div>

                    <svg class="sf-footer-watermark" viewBox="0 0 48 48" width="54" height="54" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M7 18l3-9h28l3 9"/>
                        <path d="M7 18a5 5 0 0 0 10 0 5 5 0 0 0 10 0 5 5 0 0 0 10 0 5 5 0 0 0 4-1.9"/>
                        <path d="M10 22v17h28V22"/>
                        <path d="M20 39V29h8v10"/>
                    </svg>
                </section>

                @if($footerData['has_contact'])
                    <section class="sf-footer-card sf-footer-card--contact" aria-labelledby="sf-footer-contact-heading">
                        <div class="sf-footer-card-content">
                            <div class="sf-footer-eyebrow-row">
                                <span class="sf-footer-icon-badge" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.8 19.8 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.8 19.8 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.12.9.33 1.78.63 2.62a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.46-1.2a2 2 0 0 1 2.11-.45c.84.3 1.72.51 2.62.63A2 2 0 0 1 22 16.92Z"/>
                                    </svg>
                                </span>
                                <h2 id="sf-footer-contact-heading">Pedidos y contacto</h2>
                            </div>

                            <div class="sf-footer-contact-list">
                                @if($footerData['whatsapp_url'])
                                    <a class="sf-footer-contact-primary" href="{{ $footerData['whatsapp_url'] }}" target="_blank" rel="noopener noreferrer">
                                        <span class="sf-footer-contact-value">{{ $footerData['whatsapp_number'] }}</span>
                                        <span class="sf-footer-contact-hint">Pedidos y consultas por WhatsApp</span>
                                    </a>
                                @endif

                                @if($footerData['tel_href'])
                                    @if(! $footerData['whatsapp_url'])
                                        <a class="sf-footer-contact-primary" href="{{ $footerData['tel_href'] }}">
                                            <span class="sf-footer-contact-value">{{ $footerData['contact_phone'] }}</span>
                                            <span class="sf-footer-contact-hint">Atención telefónica directa</span>
                                        </a>
                                    @else
                                        <a class="sf-footer-contact-item" href="{{ $footerData['tel_href'] }}">
                                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.8 19.8 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.8 19.8 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.12.9.33 1.78.63 2.62a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.46-1.2a2 2 0 0 1 2.11-.45c.84.3 1.72.51 2.62.63A2 2 0 0 1 22 16.92Z"/>
                                            </svg>
                                            <span>Teléfono: <strong>{{ $footerData['contact_phone'] }}</strong></span>
                                        </a>
                                    @endif
                                @endif

                                @if($footerData['mailto_href'])
                                    <a class="sf-footer-contact-item" href="{{ $footerData['mailto_href'] }}">
                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <rect x="3" y="5" width="18" height="14" rx="2"/>
                                            <path d="m3 7 9 6 9-6"/>
                                        </svg>
                                        <span>{{ $footerData['contact_email'] }}</span>
                                    </a>
                                @endif
                            </div>
                        </div>

                        <svg class="sf-footer-watermark" viewBox="0 0 48 48" width="52" height="52" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="24" cy="24" r="17"/>
                            <path d="M30.5 28.4v2.3a1.6 1.6 0 0 1-1.7 1.6 15.2 15.2 0 0 1-6.6-2.4 15 15 0 0 1-4.6-4.6 15.2 15.2 0 0 1-2.4-6.6 1.6 1.6 0 0 1 1.6-1.7h2.3a1.6 1.6 0 0 1 1.6 1.3c.1.7.3 1.4.5 2a1.6 1.6 0 0 1-.3 1.6l-1 1a12.4 12.4 0 0 0 4.6 4.6l1-1a1.6 1.6 0 0 1 1.6-.3c.6.2 1.3.4 2 .5a1.6 1.6 0 0 1 1.4 1.7Z"/>
                        </svg>
                    </section>
                @endif
            </div>

            @if(count($footerData['social_links']) > 0)
                <section class="sf-footer-social-bar" aria-labelledby="sf-footer-social-heading">
                    <div class="sf-footer-social-lead">
                        <span class="sf-footer-megaphone" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m3 11 14-5v12L3 13v-2Z"/>
                                <path d="M7 13.5V18a2 2 0 0 0 2 2h1.5"/>
                                <path d="M20 8.5c1.3 1.8 1.3 5.2 0 7" stroke="#D9F000"/>
                            </svg>
                        </span>
                        <h2 id="sf-footer-social-heading">Síguenos en <br>nuestras redes</h2>
                    </div>

                    <div class="sf-footer-social-pills">
                        @foreach($footerData['social_links'] as $social)
                            <a class="sf-social-pill sf-social-pill--{{ $social['key'] }}" href="{{ $social['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="{{ $social['label'] }} de {{ $company->name }}">
                                <span class="sf-social-icon" aria-hidden="true">
                                    @if($social['key'] === 'instagram')
                                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                                            <rect x="3" y="3" width="18" height="18" rx="5"/>
                                            <circle cx="12" cy="12" r="4"/>
                                            <circle cx="17.5" cy="6.5" r="1.1" fill="currentColor" stroke="none"/>
                                        </svg>
                                    @elseif($social['key'] === 'facebook')
                                        <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor">
                                            <path d="M13.5 22v-8.2h2.77l.41-3.2H13.5V8.56c0-.93.26-1.56 1.59-1.56h1.7V4.14A22.9 22.9 0 0 0 14.32 4c-2.45 0-4.12 1.49-4.12 4.24v2.36H7.43v3.2h2.77V22h3.3Z"/>
                                        </svg>
                                    @elseif($social['key'] === 'tiktok')
                                        <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor">
                                            <path d="M16.6 5.82A4.28 4.28 0 0 1 15.54 3h-3.09v12.4a2.59 2.59 0 0 1-2.59 2.5c-1.42 0-2.6-1.16-2.6-2.6 0-1.72 1.66-3.01 3.37-2.48V9.66c-3.45-.46-6.47 2.22-6.47 5.64 0 3.33 2.76 5.7 5.69 5.7 3.14 0 5.69-2.55 5.69-5.7V9.01a7.35 7.35 0 0 0 4.3 1.38V7.3s-1.88.09-3.24-1.48Z"/>
                                        </svg>
                                    @elseif($social['key'] === 'whatsapp')
                                        <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor">
                                            <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm5.82 14.01c-.24.68-1.41 1.3-1.97 1.38-.51.08-1.15.11-1.86-.12-.43-.14-.98-.32-1.69-.63-2.98-1.29-4.93-4.29-5.08-4.49-.15-.2-1.21-1.61-1.21-3.07 0-1.46.77-2.18 1.04-2.48.27-.3.6-.37.8-.37.2 0 .4 0 .57.01.18.01.43-.07.67.51.24.59.83 2.03.9 2.18.07.15.12.32.02.52-.1.2-.15.32-.3.49-.15.17-.31.38-.45.51-.15.15-.3.31-.13.6.17.3.77 1.27 1.65 2.06 1.13 1.01 2.09 1.32 2.39 1.47.3.15.47.12.65-.08.17-.2.75-.87.95-1.17.2-.3.4-.25.67-.15.27.1 1.74.82 2.04.97.3.15.5.22.57.35.07.12.07.72-.17 1.4Z"/>
                                        </svg>
                                    @endif
                                </span>
                                <span>{{ $social['label'] }}</span>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>
    </div>

    <div class="shell footer-bottom sf-footer-bottom">
        <span>© {{ now()->year }} {{ $company->name }}. Todos los derechos reservados.</span>
        <nav class="sf-footer-quick-links" aria-label="Enlaces rápidos del pie de página">
            <a href="{{ route('storefront.menu') }}">Carta</a>
            <a href="{{ route('storefront.promotions') }}">Promociones</a>
            <a href="{{ route('storefront.location') }}">Ubicación</a>
        </nav>
    </div>
</footer>

<div class="cart-backdrop" data-cart-close hidden></div>
<aside class="cart-drawer" data-cart-drawer aria-hidden="true" aria-labelledby="cart-title">
    <div class="cart-drawer-head">
        <div><span class="eyebrow">Tu pedido</span><h2 id="cart-title">Mi comanda</h2></div>
        <button class="icon-button" type="button" data-cart-close aria-label="Cerrar carrito">×</button>
    </div>
    <div class="cart-lines js-cart-lines"></div>
    <div class="cart-empty js-cart-empty">
        <span aria-hidden="true">🍕</span>
        <strong>Tu comanda está vacía</strong>
        <p>Elige un tamaño y agrega tus favoritas.</p>
    </div>
    <div class="cart-drawer-foot">
        <div class="cart-total"><span>Subtotal de productos</span><strong><span class="js-cart-total">0</span> Bs.</strong></div>
        <p>@if($demoMode ?? config('storefront.demo_mode', true))Esta demostración no envía pedidos reales.@else Revisa tu pedido y continúa al checkout para elegir recojo o delivery.@endif</p>
        <a class="button button-primary button-full js-checkout-link" href="{{ route('storefront.checkout') }}">Finalizar pedido <span>→</span></a>
        <button class="text-button" type="button" data-cart-close>Seguir viendo la carta</button>
    </div>
</aside>

<div class="toast" data-toast role="status" aria-live="polite"></div>
@if(config('storefront.online_configured_pizza_enabled'))
    @php
        $pizzaModifierCatalog = \App\Models\ModifierOption::query()
            ->forCompany($company)
            ->where('is_active', true)
            ->whereHas('modifier', fn ($query) => $query
                ->where('is_active', true)
                ->whereIn('purpose', [
                    \App\Enums\ProductModifierPurpose::OrderModifier->value,
                    \App\Enums\ProductModifierPurpose::ToppingCatalog->value,
                ]))
            ->with([
                'modifier',
                'sizeRules',
                'inventoryItem.inventoryStocks' => fn ($query) => $query->where('branch_id', $branch->getKey()),
                'inventoryItem.inventoryBatches' => fn ($query) => $query->where('branch_id', $branch->getKey())->where('quantity_remaining', '>', 0),
                'inventoryItem.inventoryReservations' => fn ($query) => $query->where('branch_id', $branch->getKey())->where('status', \App\Enums\InventoryReservationStatus::Reserved->value),
                'ingredient.inventoryItem.inventoryStocks' => fn ($query) => $query->where('branch_id', $branch->getKey()),
                'ingredient.inventoryItem.inventoryBatches' => fn ($query) => $query->where('branch_id', $branch->getKey())->where('quantity_remaining', '>', 0),
                'ingredient.inventoryItem.inventoryReservations' => fn ($query) => $query->where('branch_id', $branch->getKey())->where('status', \App\Enums\InventoryReservationStatus::Reserved->value),
            ])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $inventoryAvailabilitySvc = app(\App\Services\InventoryAvailabilityService::class);
        $pizzaModifierMeta = [];
        foreach ($pizzaModifierCatalog as $modifierOption) {
            $optInv = $modifierOption->inventoryItem ?? $modifierOption->ingredient?->inventoryItem;
            $optStatus = 'available';
            $optStatusLabel = 'Disponible';
            $optAvailable = true;
            if ($modifierOption->type === \App\Enums\ModifierOptionType::Add && $optInv) {
                if (! $optInv->is_active) {
                    $optStatus = 'unavailable';
                    $optStatusLabel = 'Sin stock';
                    $optAvailable = false;
                } elseif ($optInv->inventoryStocks->isNotEmpty() || $optInv->inventoryBatches->isNotEmpty()) {
                    $optStock = $optInv->inventoryStocks->firstWhere('branch_id', $branch->getKey());
                    $optBatches = $optInv->inventoryBatches->where('branch_id', $branch->getKey());
                    $optReserved = $inventoryAvailabilitySvc->reservedQuantity($optInv->inventoryReservations);
                    $optCalc = $inventoryAvailabilitySvc->forStock($optStock, $optBatches, $optReserved);
                    $optReq = (float) ($modifierOption->quantity ?? 0);
                    $optAvailQty = (float) $optCalc->availableQuantity;
                    if ($optAvailQty <= 0 || ($optReq > 0 && $optAvailQty < $optReq)) {
                        $optStatus = 'unavailable';
                        $optStatusLabel = 'Sin stock';
                        $optAvailable = false;
                    } elseif ($optReq > 0 && ($optAvailQty / $optReq) <= 3) {
                        $optStatus = 'limited';
                        $optStatusLabel = 'Pocas unidades';
                    }
                }
            }
            $sizePrices = app(\App\Services\PizzaExtraEligibility::class)->priceMap($modifierOption);
            $pizzaModifierMeta[$modifierOption->ulid] = [
                'name' => $modifierOption->name,
                'group' => $modifierOption->modifier?->name ?? 'Extras',
                'purpose' => $modifierOption->modifier?->purpose?->value ?? 'order_modifier',
                'is_pizza_extra' => $modifierOption->is_pizza_extra !== false,
                'type' => $modifierOption->type->value,
                'price_delta' => (string) ($modifierOption->price_delta ?? '0.00'),
                'size_prices' => $sizePrices,
                'status' => $optStatus,
                'status_label' => $optStatusLabel,
                'available' => $optAvailable,
            ];
        }

        $pizzaCatalogMeta = [];
        $sizeKeySvc = app(\App\Services\VariantSizeKeyService::class);
        $imgVariantsSvc = app(\App\Support\ProductImageVariants::class);
        foreach ($headerCategories as $catItem) {
            if (! $catItem->relationLoaded('products')) {
                continue;
            }
            foreach ($catItem->products as $prodItem) {
                if ($prodItem->type !== \App\Enums\ProductType::Pizza) {
                    continue;
                }
                $webpData = $imgVariantsSvc->storefront($prodItem->image_path);
                $resolvedData = $imgVariantsSvc->resolve($prodItem->image_path);
                $prodVariantsMeta = [];
                foreach ($prodItem->variants as $varItem) {
                    $varAvail = isset($variantAvailability) ? $variantAvailability->get($varItem->ulid) : null;
                    $prodVariantsMeta[] = [
                        'ulid' => $varItem->ulid,
                        'name' => $varItem->name,
                        'size' => $sizeKeySvc->fromVariant($varItem),
                        'price' => (string) $varItem->price,
                        'status' => $varAvail?->status->value ?? 'untracked',
                        'status_label' => $varAvail?->status->label() ?? 'Disponible',
                        'unavailable' => $varAvail?->status === \App\Enums\MenuAvailabilityStatus::Unavailable,
                    ];
                }
                $pizzaCatalogMeta[$prodItem->name] = [
                    'name' => $prodItem->name,
                    'description' => \App\Support\StorefrontCatalogPresenter::description($prodItem->description) ?: 'Masa madre artesanal horneada al momento con ingredientes frescos.',
                    'image_url' => $prodItem->image_url,
                    'modal_url' => $resolvedData['modal'] ?? $prodItem->image_url,
                    'srcset' => $webpData['srcset'] ?? null,
                    'fallback_src' => asset('images/product-placeholder.svg'),
                    'variants' => $prodVariantsMeta,
                ];
            }
        }
    @endphp
    <dialog
        class="pizza-configurator-modal"
        data-online-pizza-dialog
        data-options-url="{{ route('storefront.pizza.options') }}"
        data-preview-url="{{ route('storefront.pizza.preview') }}"
        aria-labelledby="online-pizza-title"
    >
        <script type="application/json" data-pizza-configurator-meta>@json(['modifiers' => $pizzaModifierMeta, 'products' => $pizzaCatalogMeta, 'placeholder' => asset('images/product-placeholder.svg')])</script>

        <form class="pizza-config-form" data-online-pizza-form>
            <button class="pizza-config-close" type="button" data-online-pizza-close aria-label="Cerrar configurador">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M18 6 6 18M6 6l12 12"/>
                </svg>
            </button>

            <div class="pizza-config-layout">
                <aside class="pizza-config-visual" aria-hidden="true">
                    <div class="pizza-config-photo-frame">
                        <img
                            class="pizza-config-photo"
                            data-pizza-config-photo
                            src="{{ asset('images/product-placeholder.svg') }}"
                            alt=""
                            decoding="async"
                        >
                    </div>
                </aside>

                <div class="pizza-config-main">
                    <div class="pizza-config-scroll" data-pizza-config-scroll>
                        <header class="pizza-config-header">
                            <h2 id="online-pizza-title" data-pizza-config-title>Configurar pedido</h2>
                            <p class="pizza-config-description" data-pizza-config-desc></p>
                        </header>

                        <section class="pizza-config-section" data-pizza-sizes-section hidden aria-labelledby="pizza-sizes-heading">
                            <div class="pizza-config-section-head">
                                <h3 id="pizza-sizes-heading">Elige tu tamaño</h3>
                            </div>
                            <div class="pizza-size-cards" data-pizza-size-cards role="radiogroup" aria-labelledby="pizza-sizes-heading"></div>
                        </section>

                        <div class="pizza-config-fields" data-online-pizza-fields></div>

                        <p class="pizza-config-error" data-online-pizza-error role="alert"></p>
                        <p class="sr-only" data-online-pizza-price></p>
                    </div>

                    <footer class="pizza-config-footer">
                        <div class="pizza-config-qty-block" data-pizza-qty-block>
                            <span class="pizza-config-qty-label">Cantidad</span>
                            <div class="pizza-config-stepper" role="group" aria-label="Cantidad del producto">
                                <button type="button" class="pizza-stepper-btn" data-pizza-qty-minus aria-label="Disminuir cantidad">−</button>
                                <output class="pizza-stepper-value" data-pizza-qty-value aria-live="polite">1</output>
                                <button type="button" class="pizza-stepper-btn" data-pizza-qty-plus aria-label="Aumentar cantidad">+</button>
                            </div>
                        </div>

                        <div class="pizza-config-total-block">
                            <span class="pizza-config-total-label">Total del pedido</span>
                            <strong class="pizza-config-total-amount" data-pizza-total-display>Bs —</strong>
                        </div>

                        <button class="pizza-config-submit" type="submit" data-pizza-submit-btn>
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="9" cy="20" r="1.6"/>
                                <circle cx="17" cy="20" r="1.6"/>
                                <path d="M3 4h2.4l2.2 10.4a1.6 1.6 0 0 0 1.6 1.3h7.9a1.6 1.6 0 0 0 1.5-1.1L21 7H6.2"/>
                            </svg>
                            <span data-pizza-submit-label>Agregar al pedido</span>
                            <span class="pizza-submit-sep" aria-hidden="true">·</span>
                            <span data-pizza-submit-price>Bs —</span>
                        </button>
                    </footer>
                </div>
            </div>
        </form>
    </dialog>
@endif
</body>
</html>
