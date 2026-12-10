@extends('layouts.storefront')

@section('title', 'Menú y carta')
@section('page', 'menu')

@section('content')
<section class="menu-hero">
    <div class="shell">
        <div class="menu-intro">
            <div>
                <h1>Carta completa · {{ $company->name }}</h1>
                <p>Selecciona tus productos y presentaciones disponibles con los precios reales del catálogo.</p>
            </div>
            <label class="search-box">
                <span aria-hidden="true">⌕</span>
                <span class="sr-only">Buscar en la carta</span>
                <input type="search" data-menu-search placeholder="Buscar por nombre o ingrediente…" autocomplete="off">
            </label>
        </div>
        <div class="category-tabs" data-category-tabs>
            <button class="active" type="button" data-category="all">Toda la carta</button>
            @foreach($categories as $category)
                <button type="button" data-category="{{ $category->ulid }}">{{ $category->name }}</button>
            @endforeach
        </div>
    </div>
</section>

<section class="menu-content">
    <div class="shell">
        @forelse($categories as $category)
            @php
                $publicCategoryDescription = \App\Support\StorefrontCatalogPresenter::description($category->description);
                $isPizzaCategory = $category->products->contains(fn ($product) => $product->type === \App\Enums\ProductType::Pizza)
                    || \Illuminate\Support\Str::contains(\Illuminate\Support\Str::lower($category->name), ['pizza', 'maña', 'mana']);
            @endphp
            <section class="catalog-section" data-category-section="{{ $category->ulid }}">
                <div class="commercial-section-head">
                    <div>
                        <h2>{{ $category->name }}</h2>
                        @if($publicCategoryDescription)<p class="catalog-section-subtitle">{{ $publicCategoryDescription }}</p>@endif
                    </div>
                </div>
                <div class="{{ $isPizzaCategory ? 'commercial-pizza-grid' : 'commercial-drinks-grid' }}">
                    @foreach($category->products as $product)
                        @include('storefront.partials.catalog-product-card', [
                            'product' => $product,
                            'variantAvailability' => $variantAvailability,
                            'categoryUlid' => $category->ulid,
                            'scope' => 'menu_'.$category->ulid,
                            'cardLayout' => $isPizzaCategory ? 'horizontal' : 'vertical',
                        ])
                    @endforeach
                </div>
            </section>
        @empty
            <div class="catalog-empty"><strong>No hay productos activos en esta tienda.</strong><p>Revisa el catálogo administrativo antes de publicar la carta.</p></div>
        @endforelse

        <div class="search-empty" data-search-empty hidden><strong>No encontramos coincidencias.</strong><p>Prueba con otro nombre o ingrediente.</p></div>
    </div>
</section>

<div class="floating-cart-dock" data-floating-cart hidden>
    <button type="button" class="bottom-cart-bar" data-cart-open aria-label="Ver mi pedido">
        <span class="bottom-cart-summary">
            <span class="bottom-cart-icon-wrap" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="9" cy="20" r="1.6"/>
                    <circle cx="17" cy="20" r="1.6"/>
                    <path d="M3 4h2.4l2.2 10.4a1.6 1.6 0 0 0 1.6 1.3h7.9a1.6 1.6 0 0 0 1.5-1.1L21 7H6.2"/>
                </svg>
                <b class="bottom-cart-count js-cart-count">0</b>
            </span>
            <span class="bottom-cart-label">Ver mi pedido</span>
        </span>
        <strong class="bottom-cart-total">Bs <span class="js-cart-total">0</span></strong>
        <span class="bottom-cart-cta">Pedir ahora</span>
    </button>
</div>
@endsection
