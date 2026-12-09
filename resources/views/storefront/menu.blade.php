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
            <section class="catalog-section" data-category-section="{{ $category->ulid }}">
                @php $publicCategoryDescription = \App\Support\StorefrontCatalogPresenter::description($category->description); @endphp
                <div class="commercial-section-head">
                    <div>
                        <h2>{{ $category->name }}</h2>
                        @if($publicCategoryDescription)<p class="catalog-section-subtitle">{{ $publicCategoryDescription }}</p>@endif
                    </div>
                </div>
                <div class="commercial-products-grid">
                    @foreach($category->products as $product)
                        @include('storefront.partials.catalog-product-card', [
                            'product' => $product,
                            'variantAvailability' => $variantAvailability,
                            'categoryUlid' => $category->ulid,
                            'scope' => 'menu_'.$category->ulid,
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

<div class="floating-cta-bar" data-floating-cta>
    <div class="floating-cart" data-floating-cart hidden>
        <button type="button" data-cart-open>
            <span class="floating-cart-summary">
                <b class="js-cart-count">0</b>
                <span>Ver mi pedido</span>
            </span>
            <strong>Bs <span class="js-cart-total">0</span></strong>
            <em>Pedir →</em>
        </button>
    </div>
</div>
@endsection
