@php
    $scope = $scope ?? 'catalog';
    $defaultVariant = $product->variants->first(fn ($variant) => $variantAvailability->get($variant->ulid)?->status !== \App\Enums\MenuAvailabilityStatus::Unavailable);
    $displayVariant = $defaultVariant ?? $product->variants->first();
    $publicDescription = \App\Support\StorefrontCatalogPresenter::description($product->description);
    $isConfigurablePizza = config('storefront.online_configured_pizza_enabled') && $product->type === \App\Enums\ProductType::Pizza;
    $multipleVariants = $product->variants->count() > 1;
    $prices = $product->variants->pluck('price')->map(fn ($price) => (float) $price);
    $hasDistinctPrices = $multipleVariants && $prices->min() !== $prices->max();
    $defaultAvailability = $defaultVariant ? $variantAvailability->get($defaultVariant->ulid) : null;
@endphp
<article
    class="commercial-product-card"
    data-product-card
    data-product-name="{{ $product->name }}"
    @if(!empty($categoryUlid))
        data-product-category="{{ $categoryUlid }}"
        data-product-search="{{ $product->name }} {{ $publicDescription }}"
    @endif
    @if($isConfigurablePizza) data-configurable="pizza" @endif
>
    <div class="commercial-product-media">
        @include('storefront.partials.product-image', ['product' => $product])
    </div>

    <div class="commercial-product-body">
        <h3 class="commercial-product-title">{{ $product->name }}</h3>
        <p class="commercial-product-desc">{{ $publicDescription ?: 'Consulta sus detalles y disponibilidad al confirmar tu pedido.' }}</p>

        <fieldset @class(['variant-options', 'commercial-variants', 'sr-only' => !$multipleVariants])>
            <legend class="sr-only">Presentación de {{ $product->name }}</legend>
            @foreach($product->variants as $variant)
                @php
                    $availability = $variantAvailability->get($variant->ulid);
                    $unavailable = $availability?->status === \App\Enums\MenuAvailabilityStatus::Unavailable;
                @endphp
                <label class="commercial-variant-pill" title="{{ $variant->name }} · Bs {{ $variant->price }} ({{ $availability?->status->label() ?? 'Por confirmar' }})">
                    <input
                        type="radio"
                        name="variant_{{ $scope }}_{{ $product->ulid }}"
                        value="{{ $variant->ulid }}"
                        data-name="{{ $variant->name }}"
                        data-price="{{ $variant->price }}"
                        data-status="{{ $availability?->status->value ?? 'untracked' }}"
                        data-status-label="{{ $availability?->status->label() ?? 'Disponibilidad por confirmar' }}"
                        @checked($displayVariant?->is($variant))
                        @disabled($unavailable)
                    >
                    <span>{{ $variant->name }}<small class="sr-only status-{{ $availability?->status->value ?? 'untracked' }}">{{ $availability?->status->label() ?? 'Por confirmar' }}</small></span>
                </label>
            @endforeach
        </fieldset>

        <div class="commercial-product-meta">
            <div class="commercial-price-row">
                @if($hasDistinctPrices)
                    <small class="commercial-price-from" data-price-from @if(!$displayVariant || (float) $displayVariant->price > (float) $prices->min()) hidden @endif>Desde</small>
                @endif
                <strong class="commercial-price">
                    @if($displayVariant)
                        Bs <span data-selected-price>{{ $displayVariant->price }}</span>
                    @else
                        <span data-selected-price>—</span>
                    @endif
                </strong>
            </div>

            @if($defaultVariant)
                <small class="availability-note status-{{ $defaultAvailability?->status->value ?? 'untracked' }}" data-selected-availability>{{ $defaultAvailability?->status->label() ?? 'Disponibilidad por confirmar' }}</small>
            @else
                <small class="availability-note status-unavailable" data-selected-availability>{{ $product->variants->first() ? ($variantAvailability->get($product->variants->first()->ulid)?->status->label() ?? 'Sin stock') : 'Sin disponibilidad en esta sucursal' }}</small>
            @endif
        </div>

        <button class="add-button commercial-add-btn" type="button" data-add-product @disabled(!$defaultVariant)>
            @if($isConfigurablePizza)
                <span>Personalizar</span>
            @else
                <span aria-hidden="true">+</span> <span>Añadir</span>
            @endif
        </button>
    </div>
</article>
