<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="Carta artesanal y pedidos de {{ $company->name }}.">
    <title>@yield('title', 'Tienda') · {{ $company->name }}</title>
    @vite(['resources/css/storefront.css', 'resources/js/storefront.js'])
    <script type="module" src="{{ asset('js/storefront-catalog.js') }}"></script>
</head>
<body data-storefront-page="@yield('page', 'default')">
@php
    $storePhone = $branch->phone ?: $company->phone;
    $headerCategories = isset($categories)
        ? $categories
        : ($storefrontHeaderCategories ?? app(\App\Services\StorefrontCatalogService::class)->catalog($company, $branch)['categories']);
@endphp
<a class="skip-link" href="#contenido">Saltar al contenido</a>

@if($demoMode ?? config('storefront.demo_mode', true))
    <div class="demo-banner" role="status">Modo demostración: puedes recorrer el pedido completo, pero no se enviará nada al restaurante.</div>
@endif

<header class="site-header">
    <div class="header-top">
        <div class="shell header-top-inner">
            <a class="brand-logo" href="{{ route('storefront.home') }}#inicio" data-category-link="inicio" aria-label="Ir al inicio de {{ $company->name }}">
                <svg class="brand-crest" viewBox="0 0 84 22" width="66" height="17" aria-hidden="true" focusable="false">
                    <path d="M8 19C17 7 29 3 42 3c13 0 25 4 34 16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
                    <path d="M27 17c4-6 9-9 15-9s11 3 15 9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                    <circle cx="42" cy="14.5" r="2.3" fill="currentColor"/>
                </svg>
                <strong class="brand-wordmark">{{ $company->name }}</strong>
                <small class="brand-submark">Pizzería artesanal</small>
            </a>

            <div class="header-utilities">
                <nav class="header-links" aria-label="Accesos de la tienda">
                    <a @class(['header-util-link', 'active' => request()->routeIs('storefront.menu')]) href="{{ route('storefront.menu') }}">
                        <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="5" y="3" width="14" height="18" rx="2"/>
                            <path d="M9 7h6M9 11h6M9 15h4"/>
                        </svg>
                        <span>Carta</span>
                    </a>
                    <span class="header-divider" aria-hidden="true"></span>
                    <a @class(['header-util-link', 'active' => request()->routeIs('storefront.location')]) href="{{ route('storefront.location') }}">
                        <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 21s-6-5.2-6-10a6 6 0 1 1 12 0c0 4.8-6 10-6 10Z"/>
                            <circle cx="12" cy="11" r="2.2"/>
                        </svg>
                        <span>Ubicación</span>
                    </a>
                </nav>

                <button class="order-button header-cart-button" type="button" data-cart-open aria-label="Ver carrito de pedido">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="9" cy="20" r="1.6"/>
                        <circle cx="17" cy="20" r="1.6"/>
                        <path d="M3 4h2.4l2.2 10.4a1.6 1.6 0 0 0 1.6 1.3h7.9a1.6 1.6 0 0 0 1.5-1.1L21 7H6.2"/>
                    </svg>
                    <span class="sr-only">Carrito</span>
                    <span class="cart-count js-cart-count" aria-label="Productos en el carrito">0</span>
                </button>
            </div>
        </div>
    </div>

    <div class="header-categories">
        <div class="shell">
            <nav class="category-bar" id="site-nav" data-site-nav data-category-bar aria-label="Categorías del catálogo">
                <a @class(['category-pill', 'active' => request()->routeIs('storefront.home')]) href="{{ route('storefront.home') }}#inicio" data-category-link="inicio">Inicio</a>
                <a @class(['category-pill', 'active' => request()->routeIs('storefront.promotions')]) href="{{ route('storefront.home') }}#promociones" data-category-link="promociones">Promociones</a>
                @foreach($headerCategories as $navCategory)
                    @php $navSlug = \Illuminate\Support\Str::slug($navCategory->name); @endphp
                    <a class="category-pill" href="{{ route('storefront.home') }}#{{ $navSlug }}" data-category-link="{{ $navSlug }}">{{ $navCategory->name }}</a>
                @endforeach
            </nav>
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
    <dialog data-online-pizza-dialog data-options-url="{{ route('storefront.pizza.options') }}" data-preview-url="{{ route('storefront.pizza.preview') }}" aria-labelledby="online-pizza-title">
        <form data-online-pizza-form>
            <h2 id="online-pizza-title">Configurar pedido</h2>
            <div data-online-pizza-fields></div>
            <p data-online-pizza-error role="alert"></p>
            <p data-online-pizza-price></p>
            <button type="button" data-online-pizza-close>Cancelar</button>
            <button type="submit">Agregar al carrito</button>
        </form>
    </dialog>
@endif
</body>
</html>
