@extends('layouts.storefront')

@php
    $catalogSnapshot = app(\App\Services\StorefrontCatalogService::class)->catalog($company, $branch);
    $catalogCategories = $catalogSnapshot['categories'];
    $commercialMedia = app(\App\Services\CommercialMedia::class);
    $catalogCategories->each(function ($category) use ($company, $categoryBanners, $commercialMedia) {
        $category->banner_url = $categoryBanners[$category->id] ?? null;
        if ($commercialMedia->available($category->commercial_photo_path, $company->id, 'category')) {
            $category->image_url = route('storefront.category-photo', $category->ulid);
        }
    });
    $catalogAvailability = $variantAvailability ?? $catalogSnapshot['variantAvailability'];
    $allPromotions = app(\App\Services\StorefrontPromotionCatalogService::class)->activeFor($company, $branch);
    view()->share('storefrontHeaderCategories', $catalogCategories);

    $firstCategory = $catalogCategories->first();
    $secondCategory = $catalogCategories->skip(1)->first();
    $firstCatalogSlug = $firstCategory
        ? \Illuminate\Support\Str::slug($firstCategory->name)
        : ($allPromotions->isNotEmpty() ? 'promociones' : 'inicio');

    $firstPromo = $featuredPromotions->first();
    $firstPromoProduct = $firstPromo?->productVariant?->product;
    $promoPhotoProduct = $allPromotions
        ->map(fn ($promo) => $promo->productVariant?->product)
        ->filter(fn ($product) => $product && filled($product->image_path))
        ->first()
        ?? $catalogCategories
            ->flatMap(fn ($category) => $category->products)
            ->first(fn ($product) => $product->type === \App\Enums\ProductType::Pizza && filled($product->image_path));

    // Preparado para recibir banners comerciales (imagen o video) desde administración sin deformar miniaturas de productos.
    $heroBanners = $banners ?? array_values(array_filter([
        [
            'media_type' => 'image',
            'media_url' => null,
            'poster_url' => null,
            'media_alt' => 'Pizza artesanal recién horneada',
            'badge' => $firstCategory?->name ?? 'Pizzería artesanal',
            'title' => 'Sabor artesanal en cada porción',
            'subtitle' => 'Ingredientes frescos, masa madre de fermentación lenta y combinaciones horneadas al momento.',
            'cta_label' => 'Comenzar pedido',
            'cta_href' => route('storefront.home').'#'.$firstCatalogSlug,
            'cta_slug' => $firstCatalogSlug,
            'theme' => 'pizza',
        ],
        $firstPromo && $firstPromoProduct ? [
            'media_type' => 'image',
            'media_url' => null,
            'poster_url' => null,
            'media_alt' => $firstPromoProduct->name,
            'badge' => 'Promociones vigentes',
            'title' => $firstPromoProduct->name,
            'subtitle' => (\App\Support\StorefrontCatalogPresenter::description($firstPromoProduct->description) ?: 'Propuesta vigente en sucursal').' · Bs '.$firstPromo->productVariant->price,
            'cta_label' => 'Ver promociones',
            'cta_href' => route('storefront.home').'#promociones',
            'cta_slug' => 'promociones',
            'theme' => 'promo',
        ] : null,
        $secondCategory ? [
            'media_type' => 'image',
            'media_url' => null,
            'poster_url' => null,
            'media_alt' => $secondCategory->name,
            'badge' => $secondCategory->name,
            'title' => 'Recetas clásicas con sello propio',
            'subtitle' => 'Elige el tamaño ideal y completa tu pedido online con precios reales del catálogo.',
            'cta_label' => 'Ver categoría',
            'cta_href' => route('storefront.home').'#'.\Illuminate\Support\Str::slug($secondCategory->name),
            'cta_slug' => \Illuminate\Support\Str::slug($secondCategory->name),
            'theme' => 'classic',
        ] : null,
    ]));
@endphp

@section('title', 'Pizzería artesanal')
@section('page', 'home')

@section('content')
<div class="storefront-catalog-root" data-storefront-catalog-root>
    <div class="storefront-home-panel" data-home-panel data-catalog-panel="inicio">
        {{-- A. Banner principal --}}
        <section class="hero-carousel-section" aria-label="Destacados principales">
            <div class="hero-carousel" data-hero-carousel data-autoplay-ms="6000">
                <div class="hero-carousel-track" data-carousel-track>
                    @foreach($heroBanners as $bannerIndex => $banner)
                        @php
                            $bannerTheme = $banner['theme'] ?? 'pizza';
                            $bannerMediaType = $banner['media_type'] ?? 'image';
                            $bannerMediaUrl = $banner['media_url'] ?? null;
                        @endphp
                        <article
                            @class([
                                'hero-slide',
                                'hero-theme-'.$bannerTheme,
                                'has-custom-media' => !empty($bannerMediaUrl),
                                'is-active' => $bannerIndex === 0,
                            ])
                            data-carousel-slide="{{ $bannerIndex }}"
                            @if($bannerIndex !== 0) aria-hidden="true" @endif
                        >
                            <div class="hero-slide-backdrop" aria-hidden="{{ empty($bannerMediaUrl) ? 'true' : 'false' }}">
                                @if($bannerMediaType === 'video' && !empty($bannerMediaUrl))
                                    <video
                                        class="hero-bg-media"
                                        @if($bannerIndex === 0)
                                            src="{{ $bannerMediaUrl }}"
                                            preload="metadata"
                                        @else
                                            data-video-src="{{ $bannerMediaUrl }}"
                                            preload="none"
                                        @endif
                                        @if(!empty($banner['poster_url'])) poster="{{ $banner['poster_url'] }}" @endif
                                        muted
                                        loop
                                        playsinline
                                        data-carousel-video
                                    ></video>
                                @elseif(!empty($bannerMediaUrl))
                                    <img
                                        class="hero-bg-media"
                                        src="{{ $bannerMediaUrl }}"
                                        alt="{{ $banner['media_alt'] ?? $banner['title'] }}"
                                        @if($bannerIndex === 0) fetchpriority="high" @else loading="lazy" @endif
                                        decoding="async"
                                    >
                                @else
                                    <div class="hero-surface-art" aria-hidden="true">
                                        <div class="hero-surface-glow"></div>
                                        <div class="hero-surface-pizza">
                                            <div class="platter-board">
                                                <div class="platter-pizza">
                                                    <span class="topping-pep p1"></span>
                                                    <span class="topping-pep p2"></span>
                                                    <span class="topping-pep p3"></span>
                                                    <span class="topping-pep p4"></span>
                                                    <span class="topping-pep p5"></span>
                                                    <span class="topping-pep p6"></span>
                                                    <span class="topping-pep p7"></span>
                                                    <span class="topping-basil b1"></span>
                                                    <span class="topping-basil b2"></span>
                                                    <span class="topping-basil b3"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endif
                                <div class="hero-slide-scrim" aria-hidden="true"></div>
                            </div>

                            <div class="shell hero-slide-inner">
                                <div class="hero-slide-copy">
                                    @if(!empty($banner['badge']))<span class="hero-ribbon">{{ $banner['badge'] }}</span>@endif
                                    @if($bannerIndex === 0)
                                        <h1>{{ $banner['title'] }}</h1>
                                    @else
                                        <h2 class="hero-slide-heading">{{ $banner['title'] }}</h2>
                                    @endif
                                    <p>{{ $banner['subtitle'] }}</p>
                                    @if(!empty($banner['cta_label']) && !empty($banner['cta_href']))<a class="hero-cta-btn" href="{{ $banner['cta_href'] }}" @if(!empty($banner['cta_slug'])) data-category-link="{{ $banner['cta_slug'] }}" @endif>
                                        <span>{{ $banner['cta_label'] }}</span>
                                        <span aria-hidden="true">→</span>
                                    </a>@endif
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>

                @if(count($heroBanners) > 1)
                    <button class="hero-carousel-arrow prev" type="button" data-carousel-prev aria-label="Banner anterior">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                    </button>
                    <button class="hero-carousel-arrow next" type="button" data-carousel-next aria-label="Siguiente banner">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                    </button>
                    <div class="hero-carousel-dots" role="tablist" aria-label="Seleccionar banner">
                        @foreach($heroBanners as $dotIndex => $banner)
                            <button
                                type="button"
                                @class(['hero-carousel-dot', 'is-active' => $dotIndex === 0])
                                data-carousel-dot="{{ $dotIndex }}"
                                aria-label="Ir al banner {{ $dotIndex + 1 }}"
                                aria-selected="{{ $dotIndex === 0 ? 'true' : 'false' }}"
                            ></button>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        {{-- B. Promociones destacadas (oculta cuando no existen promociones vigentes) --}}
        @if($featuredPromotions->isNotEmpty())
            <section class="commercial-section" aria-labelledby="home-promotions-heading">
                <div class="shell">
                    <div class="commercial-section-head">
                        <h2 id="home-promotions-heading">Promociones destacadas</h2>
                        <a class="section-more-link" href="{{ route('storefront.home') }}#promociones" data-category-link="promociones">
                            Ver todas las promociones <span aria-hidden="true">→</span>
                        </a>
                    </div>

                    <div class="promotion-grid">
                        @foreach($featuredPromotions as $promotion)
                            @include('storefront.partials.promotion-card', [
                                'promotion' => $promotion,
                                'index' => $loop->iteration,
                                'scope' => 'featured',
                            ])
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        {{-- C. Explora nuestras categorías --}}
        <section class="commercial-section" aria-labelledby="home-categories-heading">
            <div class="shell">
                <div class="commercial-section-head">
                    <h2 id="home-categories-heading">Explora nuestras categorías</h2>
                </div>

                <div class="explore-categories-grid">
                    <a class="explore-category-card is-promo" href="{{ route('storefront.home') }}#promociones" data-category-link="promociones">
                        <div class="explore-category-copy">
                            <svg class="explore-category-icon" viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z"/>
                                <circle cx="7.5" cy="7.5" r="1.3"/>
                            </svg>
                            <strong>Promociones</strong>
                        </div>
                        <div class="explore-category-thumb">
                            @if($promoPhotoProduct && filled($promoPhotoProduct->image_path))
                                @include('storefront.partials.product-image', ['product' => $promoPhotoProduct])
                            @else
                                <span class="category-art-badge art-pizza" aria-hidden="true"></span>
                            @endif
                        </div>
                    </a>

                    @foreach($catalogCategories as $category)
                        @php
                            $categorySlug = \Illuminate\Support\Str::slug($category->name);
                            $categoryImageUrl = !empty($category->image_url) ? $category->image_url : null;
                            $representativeProduct = $category->products->first(fn ($product) => filled($product->image_path));
                            $lowerCategory = \Illuminate\Support\Str::lower($category->name);
                            $isAlcohol = \Illuminate\Support\Str::contains($lowerCategory, ['alcoh', 'cerveza', 'vino']);
                            $isJuice = \Illuminate\Support\Str::contains($lowerCategory, ['jugo', 'natural']);
                            $isDrink = $isAlcohol
                                || $isJuice
                                || \Illuminate\Support\Str::contains($lowerCategory, ['gaseosa', 'bebida', 'refresco'])
                                || ($category->products->isNotEmpty() && !$category->products->contains(fn ($product) => $product->type === \App\Enums\ProductType::Pizza));
                        @endphp
                        <a class="explore-category-card" href="{{ route('storefront.home') }}#{{ $categorySlug }}" data-category-link="{{ $categorySlug }}">
                            <div class="explore-category-copy">
                                @if($isAlcohol)
                                    <svg class="explore-category-icon" viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M8 22h8M12 15v7M7 3h10l-1 7a4 4 0 0 1-8 0L7 3Z"/>
                                    </svg>
                                @elseif($isDrink)
                                    <svg class="explore-category-icon" viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M7 8h10l-1.2 12.2a1.8 1.8 0 0 1-1.8 1.6H10a1.8 1.8 0 0 1-1.8-1.6L7 8Z"/>
                                        <path d="M6 8h12M12 8V4l3-1"/>
                                    </svg>
                                @else
                                    <svg class="explore-category-icon" viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M12 3c4.2 0 7.9 1.6 10 4L12 21 2 7c2.1-2.4 5.8-4 10-4Z"/>
                                        <circle cx="11" cy="10" r="1.2"/><circle cx="14" cy="13" r="1.1"/>
                                    </svg>
                                @endif
                                <strong>{{ $category->name }}</strong>
                            </div>
                            <div @class(['explore-category-thumb', 'is-drink-thumb' => $isDrink])>
                                @if($categoryImageUrl)
                                    <img class="catalog-product-photo" src="{{ $categoryImageUrl }}" alt="{{ $category->name }}" loading="lazy" decoding="async" data-fallback-src="{{ asset('images/product-placeholder.svg') }}" onerror="this.onerror=null;this.src=this.dataset.fallbackSrc">
                                @elseif($representativeProduct)
                                    @include('storefront.partials.product-image', ['product' => $representativeProduct])
                                @else
                                    <span @class([
                                        'category-art-badge',
                                        'art-beer' => $isAlcohol,
                                        'art-juice' => !$isAlcohol && $isJuice,
                                        'art-soda' => !$isAlcohol && !$isJuice && $isDrink,
                                        'art-pizza' => !$isDrink,
                                    ]) aria-hidden="true"></span>
                                @endif
                            </div>
                        </a>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- D. Productos destacados (6 productos en 3 columnas y 2 filas en escritorio) --}}
        <section class="commercial-section commercial-section-last" aria-labelledby="home-featured-heading">
            <div class="shell">
                <div class="commercial-section-head">
                    <h2 id="home-featured-heading">Productos destacados de {{ $company->name }}</h2>
                    <a class="section-more-link" href="{{ route('storefront.menu') }}">
                        Ver menú completo <span aria-hidden="true">→</span>
                    </a>
                </div>

                @if($featuredProducts->isEmpty())
                    <div class="catalog-empty">
                        <strong>La carta estará disponible muy pronto.</strong>
                        <p>El catálogo activo de esta tienda todavía no contiene productos destacados.</p>
                    </div>
                @else
                    <div class="commercial-pizza-grid">
                        @foreach($featuredProducts->take(6) as $product)
                            @include('storefront.partials.catalog-product-card', [
                                'product' => $product,
                                'variantAvailability' => $catalogAvailability,
                                'scope' => 'featured',
                                'cardLayout' => $product->type === \App\Enums\ProductType::Pizza ? 'horizontal' : 'vertical',
                            ])
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    </div>

    {{-- Vista dedicada por categoría: Promociones --}}
    <section class="category-catalog-view" data-catalog-panel="promociones" hidden aria-labelledby="panel-title-promociones">
        <div class="shell">
            @if(!empty($promotionsBannerUrl))
                <div class="category-view-banner">
                    <img src="{{ $promotionsBannerUrl }}" alt="Promociones {{ $company->name }}" loading="lazy" decoding="async">
                </div>
            @endif

            <header class="category-view-header">
                <a class="category-back-link" href="{{ route('storefront.home') }}#inicio" data-category-link="inicio">← Volver a Inicio</a>
                <div class="category-view-title-row">
                    <h2 id="panel-title-promociones">Promociones</h2>
                    <span>{{ $allPromotions->count() }} {{ $allPromotions->count() === 1 ? 'promoción activa' : 'promociones activas' }}</span>
                </div>
            </header>

            @if($allPromotions->isEmpty())
                <div class="promotions-empty compact">
                    <strong>No hay promociones vigentes en este momento.</strong>
                    <p>Explora cualquiera de las categorías del menú superior para armar tu pedido.</p>
                </div>
            @else
                <div class="promotion-grid">
                    @foreach($allPromotions as $promotion)
                        @include('storefront.partials.promotion-card', [
                            'promotion' => $promotion,
                            'index' => $loop->iteration,
                            'scope' => 'panel',
                        ])
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    {{-- Vistas dedicadas por cada categoría real del catálogo --}}
    @foreach($catalogCategories as $category)
        @php
            $categorySlug = \Illuminate\Support\Str::slug($category->name);
            $publicCategoryDescription = \App\Support\StorefrontCatalogPresenter::description($category->description);
            $isPizzaCategory = $category->products->contains(fn ($product) => $product->type === \App\Enums\ProductType::Pizza)
                || \Illuminate\Support\Str::contains(\Illuminate\Support\Str::lower($category->name), ['pizza', 'maña', 'mana']);
        @endphp
        <section class="category-catalog-view" data-catalog-panel="{{ $categorySlug }}" hidden aria-labelledby="panel-title-{{ $categorySlug }}">
            <div class="shell">
                @if(!empty($category->banner_url))
                    <div class="category-view-banner">
                        <img src="{{ $category->banner_url }}" alt="{{ $category->name }}" loading="lazy" decoding="async">
                    </div>
                @endif

                <header class="category-view-header">
                    <a class="category-back-link" href="{{ route('storefront.home') }}#inicio" data-category-link="inicio">← Volver a Inicio</a>
                    <div class="category-view-title-row">
                        <div>
                            <h2 id="panel-title-{{ $categorySlug }}">{{ $category->name }}</h2>
                            @if($publicCategoryDescription)
                                <p>{{ $publicCategoryDescription }}</p>
                            @endif
                        </div>
                        <span>{{ $category->products->count() }} {{ $category->products->count() === 1 ? 'producto' : 'productos' }}</span>
                    </div>
                </header>

                <div class="{{ $isPizzaCategory ? 'commercial-pizza-grid' : 'commercial-drinks-grid' }}">
                    @foreach($category->products as $product)
                        @include('storefront.partials.catalog-product-card', [
                            'product' => $product,
                            'variantAvailability' => $catalogAvailability,
                            'scope' => 'cat_'.$category->ulid,
                            'cardLayout' => $isPizzaCategory ? 'horizontal' : 'vertical',
                        ])
                    @endforeach
                </div>
            </div>
        </section>
    @endforeach
</div>

{{-- Carrito inferior comercial compacto --}}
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
