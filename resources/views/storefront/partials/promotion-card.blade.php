@php
    $variant = $promotion->productVariant;
    $product = $variant->product;
    $publicDescription = \App\Support\StorefrontCatalogPresenter::description($product->description);
    $orderable = (bool) $promotion->getAttribute('storefront_orderable');
    $scope = $scope ?? 'promo';
    $isConfigurablePromo = (bool) config('storefront.online_configured_pizza_enabled');
@endphp
<article
    @class(['promotion-card', 'promotion-banner-card', 'promotion-theme-green' => ($index ?? 1) % 3 === 2])
    data-product-card
    data-product-name="{{ $product->name }}"
    @if($isConfigurablePromo) data-configurable="promotion" @endif
>
    <div class="promotion-banner-copy">
        @if($promotion->ends_at)
            <span class="promotion-validity">Hasta {{ $promotion->ends_at->format('d/m/Y') }}</span>
        @endif
        <h3 class="promotion-banner-title">
            <span>{{ $product->name }}</span>
            <i class="promotion-spark" aria-hidden="true"></i>
        </h3>
        <p class="promotion-banner-desc">{{ $publicDescription ?: 'Combo promocional vigente en nuestro catálogo.' }}</p>

        <div class="promotion-banner-actions">
            <div class="promotion-price-pill">
                <strong>Bs {{ $variant->price }}</strong>
            </div>
            <button class="promotion-order" type="button" data-add-product @disabled(!$orderable)>
                @if($isConfigurablePromo)
                    Elegir
                @else
                    + Añadir
                @endif
            </button>
        </div>

        <small class="availability-note promotion-availability {{ $orderable ? 'status-available' : 'status-unavailable' }}">
            {{ $orderable ? 'Disponible ahora' : 'Sin disponibilidad en esta sucursal' }}
        </small>
    </div>

    <div class="promotion-banner-media">
        @include('storefront.partials.product-image', ['product' => $product])
    </div>

    <label class="sr-only" for="promotion-{{ $scope }}-{{ $promotion->ulid }}">Presentación de {{ $product->name }}</label>
    <select class="sr-only" id="promotion-{{ $scope }}-{{ $promotion->ulid }}" data-variant-select tabindex="-1" aria-hidden="true">
        <option value="{{ $variant->ulid }}" data-name="{{ $variant->name }}" data-price="{{ $variant->price }}" selected>{{ $variant->name }}</option>
    </select>
</article>
