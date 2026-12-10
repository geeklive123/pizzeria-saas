@php
    $scope = $scope ?? 'catalog';
    $isPizzaCard = ($cardLayout ?? null)
        ? $cardLayout === 'horizontal'
        : $product->type === \App\Enums\ProductType::Pizza;
    $defaultVariant = $product->variants->first(fn ($variant) => $variantAvailability->get($variant->ulid)?->status !== \App\Enums\MenuAvailabilityStatus::Unavailable);
    $displayVariant = $defaultVariant ?? $product->variants->first();
    $publicDescription = \App\Support\StorefrontCatalogPresenter::description($product->description);
    $isConfigurablePizza = config('storefront.online_configured_pizza_enabled') && $product->type === \App\Enums\ProductType::Pizza;
    $multipleVariants = $product->variants->count() > 1;
    $prices = $product->variants->pluck('price')->map(fn ($price) => (float) $price);
    $hasDistinctPrices = $multipleVariants && $prices->min() !== $prices->max();
    $defaultAvailability = $defaultVariant ? $variantAvailability->get($defaultVariant->ulid) : null;
    $availabilityLabel = $defaultVariant
        ? ($defaultAvailability?->status->label() ?? 'Disponibilidad por confirmar')
        : ($product->variants->first() ? ($variantAvailability->get($product->variants->first()->ulid)?->status->label() ?? 'Sin stock') : 'Sin disponibilidad en esta sucursal');
    $availabilityStatus = $defaultVariant
        ? ($defaultAvailability?->status->value ?? 'untracked')
        : 'unavailable';
@endphp
<article
    @class([
        'commercial-product-card',
        'is-horizontal-pizza' => $isPizzaCard,
        'is-vertical-drink' => !$isPizzaCard,
        'is-out-of-stock' => !$defaultVariant,
    ])
    data-product-card
    data-product-name="{{ $product->name }}"
    data-variant-picked="{{ $hasDistinctPrices ? 'false' : 'true' }}"
    @if(!empty($categoryUlid))
        data-product-category="{{ $categoryUlid }}"
        data-product-search="{{ $product->name }} {{ $publicDescription }}"
    @endif
    @if($isConfigurablePizza) data-configurable="pizza" @endif
>
    <div @class(['commercial-product-media', 'is-contain' => !$isPizzaCard])>
        @include('storefront.partials.product-image', ['product' => $product])
    </div>

    <div class="commercial-product-body">
        <div class="commercial-product-header">
            <h3 class="commercial-product-title">{{ $product->name }}</h3>
            <p class="commercial-product-desc">{{ $publicDescription ?: 'Consulta sus detalles y disponibilidad al confirmar tu pedido.' }}</p>
        </div>

        <div class="commercial-product-controls">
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

            @if($isPizzaCard)
                <div class="pizza-card-footer">
                    <small class="availability-note status-{{ $availabilityStatus }}" data-selected-availability>{{ $availabilityLabel }}</small>

                    <button class="add-button commercial-add-btn is-pizza-order-btn" type="button" data-add-product @disabled(!$defaultVariant)>
                        @if($displayVariant && $defaultVariant)
                            <span class="pizza-btn-price">
                                @if($hasDistinctPrices)<span class="pizza-btn-from" data-price-from>Desde </span>@endif
                                <span>Bs <span data-selected-price>{{ $displayVariant->price }}</span></span>
                            </span>
                            <span class="pizza-btn-sep" aria-hidden="true">·</span>
                            <span class="pizza-btn-action">Pedir</span>
                        @else
                            <span class="sr-only" data-selected-price>{{ $displayVariant?->price ?? '—' }}</span>
                            <span>Sin stock</span>
                        @endif
                    </button>
                </div>
            @else
                <div class="commercial-product-meta">
                    <div class="commercial-price-row">
                        @if($hasDistinctPrices)
                            <small class="commercial-price-from" data-price-from>Desde</small>
                        @endif
                        <strong class="commercial-price">
                            @if($displayVariant)
                                Bs <span data-selected-price>{{ $displayVariant->price }}</span>
                            @else
                                <span data-selected-price>—</span>
                            @endif
                        </strong>
                    </div>
                    <small class="availability-note status-{{ $availabilityStatus }}" data-selected-availability>{{ $availabilityLabel }}</small>
                </div>

                <button class="add-button commercial-add-btn" type="button" data-add-product @disabled(!$defaultVariant)>
                    @if($defaultVariant)
                        <span aria-hidden="true">+</span> <span>Añadir</span>
                    @else
                        <span>Sin stock</span>
                    @endif
                </button>
            @endif
        </div>
    </div>
</article>
