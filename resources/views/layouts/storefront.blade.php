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
                <span class="header-divider" aria-hidden="true"></span>
                <a @class(['header-util-link', 'active' => request()->routeIs('storefront.location')]) href="{{ route('storefront.location') }}" title="Horarios y ubicación">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 21s-6-5.2-6-10a6 6 0 1 1 12 0c0 4.8-6 10-6 10Z"/>
                        <circle cx="12" cy="11" r="2.2"/>
                    </svg>
                    <span>Ubicación</span>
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

<footer class="site-footer" id="ubicacion">
    <div class="shell footer-grid">
        <section>
            <div class="footer-brand">{{ $company->name }}</div>
            <p>Pizza artesanal de masa madre, preparada con tiempo, oficio y fuego vivo.</p>
        </section>
        <section>
            <h2>Visítanos</h2>
            <p>{{ $branch->name }}</p>
            @if($branch->address)<p>{{ $branch->address }}</p>@endif
        </section>
        <section>
            <h2>Pedidos y contacto</h2>
            @if($storePhone)
                <a href="tel:{{ preg_replace('/[^0-9+]/', '', $storePhone) }}">{{ $storePhone }}</a>
            @else
                <p>Contacto pendiente de configuración.</p>
            @endif
            <a href="{{ route('storefront.menu') }}">Explorar la carta</a>
        </section>
    </div>
    <div class="shell footer-bottom">
        <span>© {{ now()->year }} {{ $company->name }}.</span>
        <span>Hecho con masa madre y oficio artesanal.</span>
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
            $sizePrices = [];
            foreach ($modifierOption->sizeRules as $sizeRule) {
                if ($sizeRule->price_delta !== null) {
                    $sizePrices[$sizeRule->size_key] = (string) $sizeRule->price_delta;
                }
            }
            $pizzaModifierMeta[$modifierOption->ulid] = [
                'name' => $modifierOption->name,
                'group' => $modifierOption->modifier?->name ?? 'Extras',
                'purpose' => $modifierOption->modifier?->purpose?->value ?? 'order_modifier',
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
