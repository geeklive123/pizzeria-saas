@extends('layouts.app')

@section('title', 'Nuevo consumo interno')

@section('content')
@php
    $productCategories = collect($internalProducts)
        ->pluck('category')
        ->map(fn ($cat) => is_string($cat) && trim($cat) !== '' ? trim($cat) : 'Sin categoría')
        ->unique()
        ->sort()
        ->values();
    $oldItems = old('items');
@endphp
<div class="mx-auto max-w-6xl space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold">Nuevo consumo interno</h1>
            <p class="text-sm text-stone-500">Producción y consumo no comercial de pizzas y productos del catálogo. No genera venta, pago ni movimiento de caja.</p>
        </div>
        <a class="btn-secondary" href="{{ route('internal-consumptions.index') }}">Volver</a>
    </div>

    @if($errors->any())
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700" role="alert">
            <p class="font-semibold">Revisa el consumo interno:</p>
            <ul class="mt-1 list-disc pl-5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('internal-consumptions.preview') }}" class="space-y-5" data-internal-consumption-form>
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', $idempotencyKey) }}" data-internal-idempotency>

        <script type="application/json" data-internal-products-json>@json($internalProducts)</script>
        <script type="application/json" data-internal-old-items-json>@json(is_array($oldItems) ? array_values($oldItems) : null)</script>

        <section class="card grid gap-4 p-5 md:grid-cols-2">
            <div>
                <label class="label" for="reason">Motivo</label>
                <select class="input" id="reason" name="reason" required data-internal-reason>
                    @foreach($reasons as $reason)
                        <option value="{{ $reason->value }}" @selected(old('reason') === $reason->value)>{{ $reason->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="label" for="notes">Observación general</label>
                <input class="input" id="notes" name="notes" maxlength="2000" value="{{ old('notes') }}" placeholder="Ej. Degustación de equipo, reunión operativa…" data-internal-general-notes>
            </div>
        </section>

        <div class="space-y-4" data-internal-items-list data-internal-pizza-list></div>

        <p class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-internal-form-warning hidden role="alert"></p>

        <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
            <div class="flex flex-wrap gap-3">
                <button class="btn-secondary" type="button" data-add-internal-pizza @disabled($pizzaVariants->isEmpty())>+ Agregar pizza</button>
                <button class="btn-secondary" type="button" data-add-internal-product @disabled(collect($internalProducts)->isEmpty())>+ Agregar producto</button>
            </div>
            <button class="btn-primary" type="submit" data-internal-submit>Revisar consumo</button>
        </div>
    </form>

    <template data-internal-pizza-template>
        <section class="card space-y-4 p-5" data-internal-line data-line-type="pizza" data-internal-pizza>
            <input type="hidden" name="items[__INDEX__][type]" value="pizza">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-stone-100 pb-3">
                <div class="flex items-center gap-2.5">
                    <span class="badge bg-orange-100 text-orange-800">Pizza</span>
                    <h2 class="text-lg font-semibold">Pizza <span data-pizza-number data-line-type-number></span></h2>
                </div>
                <button class="text-sm font-semibold text-red-700 hover:text-red-800" type="button" data-remove-internal-line data-remove-internal-pizza>Quitar</button>
            </div>
            <div class="grid gap-4 md:grid-cols-3">
                <div>
                    <label class="label">Tamaño</label>
                    <select class="input" data-internal-size>
                        @foreach($pizzaVariants as $sizeKey => $variants)
                            <option value="{{ $sizeKey }}">{{ \App\Support\UiFormatter::variantName($variants->first()->name, $sizeKey) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="label">Cantidad</label>
                    <input class="input" type="number" min="1" max="99" step="1" name="items[__INDEX__][quantity]" value="1" required data-line-quantity>
                </div>
                <div>
                    <label class="label">Entrega</label>
                    <select class="input" name="items[__INDEX__][fulfillment_type]" data-line-fulfillment>
                        <option value="dine_in">Comer aquí</option>
                        <option value="takeaway">Para llevar (incluye packaging)</option>
                    </select>
                </div>
            </div>
            <div>
                <label class="label">Cantidad de sabores</label>
                <select class="input max-w-xs" data-internal-section-count>
                    <option value="1">1 sabor</option>
                    <option value="2">2 sabores</option>
                    <option value="3">3 sabores</option>
                    <option value="4">4 sabores</option>
                </select>
            </div>
            @foreach([0,1,2,3] as $section)
                <div data-internal-section="{{ $section }}" @if($section) hidden @endif>
                    <label class="label">Sabor {{ $section + 1 }}</label>
                    <select class="input" name="items[__INDEX__][sections][{{ $section }}][variant]" data-internal-variant @if(!$section) required @endif></select>
                </div>
            @endforeach
            @foreach($pizzaVariants as $sizeKey => $variants)
                <template data-internal-options="{{ $sizeKey }}">
                    <option value="">Selecciona un sabor</option>
                    @foreach($variants as $variant)
                        <option value="{{ $variant->ulid }}">{{ $variant->product->name }} · {{ \App\Support\UiFormatter::variantName($variant->name, $sizeKey) }}</option>
                    @endforeach
                </template>
            @endforeach

            @php($eligibleToppings = $toppingOptions->reject(fn ($option) => app(\App\Services\PizzaExtraEligibility::class)->isPackaging($option))->values())
            @if($eligibleToppings->isNotEmpty())
                <fieldset>
                    <legend class="label">Toppings / extras</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach($eligibleToppings as $option)
                            <label class="rounded-xl border border-stone-200 p-3">
                                <input type="checkbox" name="items[__INDEX__][toppings][]" value="{{ $option->ulid }}" data-pizza-topping-check> + {{ $option->name }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            @php($eligibleModifiers = $modifierOptions->reject(fn ($option) => app(\App\Services\PizzaExtraEligibility::class)->isPackaging($option))->values())
            @if($eligibleModifiers->isNotEmpty())
                <fieldset>
                    <legend class="label">Extras y removidos de receta</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach($eligibleModifiers as $modifierIndex => $option)
                            <div class="rounded-xl border border-stone-200 p-3" data-pizza-modifier-box="{{ $modifierIndex }}">
                                <label>
                                    <input type="checkbox" name="items[__INDEX__][modifiers][{{ $modifierIndex }}][option]" value="{{ $option->ulid }}" data-pizza-modifier-check>
                                    {{ $option->type->value === 'remove' ? '−' : '+' }} {{ $option->name }}
                                </label>
                                <select class="input mt-2" name="items[__INDEX__][modifiers][{{ $modifierIndex }}][section_position]" data-pizza-modifier-pos>
                                    <option value="">Pizza completa</option>
                                    <option value="1">Sabor 1</option>
                                    <option value="2">Sabor 2</option>
                                    <option value="3">Sabor 3</option>
                                    <option value="4">Sabor 4</option>
                                </select>
                            </div>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            <div>
                <label class="label">Observación de cocina</label>
                <input class="input" name="items[__INDEX__][notes]" maxlength="500" placeholder="Bien cocida, cortar en 8…" data-line-notes>
            </div>
        </section>
    </template>

    <template data-internal-product-template>
        <section class="card space-y-4 p-5" data-internal-line data-line-type="product" data-internal-product>
            <input type="hidden" name="items[__INDEX__][type]" value="product">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-stone-100 pb-3">
                <div class="flex items-center gap-2.5">
                    <span class="badge bg-stone-100 text-stone-700">Producto</span>
                    <h2 class="text-lg font-semibold">Producto <span data-product-number data-line-type-number></span></h2>
                </div>
                <button class="text-sm font-semibold text-red-700 hover:text-red-800" type="button" data-remove-internal-line>Quitar</button>
            </div>

            <div class="rounded-2xl border border-stone-200 bg-stone-50/70 p-4 space-y-3">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="label">Filtrar por categoría</label>
                        <select class="input" data-product-category-filter>
                            <option value="">Todas las categorías</option>
                            @foreach($productCategories as $categoryName)
                                <option value="{{ $categoryName }}">{{ $categoryName }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="label">Buscar producto</label>
                        <input class="input" type="search" placeholder="Buscar bebida, cerveza, chop u otro producto…" autocomplete="off" data-product-search-input>
                    </div>
                </div>

                <div class="max-h-52 overflow-y-auto rounded-xl border border-stone-200 bg-white divide-y divide-stone-100" data-product-results role="listbox" aria-label="Productos disponibles del catálogo"></div>
                <p class="text-xs text-stone-500" data-product-results-empty hidden>No se encontraron productos con ese nombre o categoría.</p>
            </div>

            <div class="grid gap-4 md:grid-cols-3">
                <div>
                    <label class="label">Variante seleccionada</label>
                    <select class="input" name="items[__INDEX__][variant]" required data-product-variant-select>
                        <option value="">Selecciona un producto primero</option>
                    </select>
                    <p class="mt-1.5 text-xs font-medium" data-product-availability-hint>Selecciona un producto del catálogo para ver su disponibilidad.</p>
                </div>
                <div>
                    <label class="label">Cantidad</label>
                    <input class="input" type="number" min="1" max="99" step="1" name="items[__INDEX__][quantity]" value="1" required data-line-quantity>
                </div>
                <div>
                    <label class="label">Entrega</label>
                    <select class="input" name="items[__INDEX__][fulfillment_type]" data-line-fulfillment>
                        <option value="dine_in">Comer aquí</option>
                        <option value="takeaway">Para llevar</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="label">Observación</label>
                <input class="input" name="items[__INDEX__][notes]" maxlength="500" placeholder="Ej. Bien fría, vaso chop, sin hielo…" data-line-notes>
            </div>
        </section>
    </template>
</div>
@endsection
