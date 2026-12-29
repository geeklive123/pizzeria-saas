@extends('layouts.app')
@section('title', 'Confirmar consumo interno')
@section('content')
<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <h1 class="text-2xl font-bold">Confirmar consumo interno</h1>
        <p class="text-sm text-stone-500">Verifica configuración, existencias y costo de inventario antes de descontar stock.</p>
    </div>

    <section class="card p-5">
        <p><strong>Motivo:</strong> {{ $reason->label() }}</p>
        @if($data['notes'] ?? null)
            <p class="mt-2"><strong>Observación:</strong> {{ $data['notes'] }}</p>
        @endif
    </section>

    <section class="card overflow-hidden">
        <div class="border-b p-5">
            <h2 class="font-semibold">Detalle del consumo</h2>
        </div>
        <div class="divide-y">
            @foreach($preview['items'] as $item)
                @php
                    $snapshot = $item['composition']['snapshot'] ?? [];
                    $itemType = $snapshot['type'] ?? 'pizza';
                    $primaryVariant = $item['composition']['primary_variant'];
                    $fulfillmentLabel = ($item['fulfillment_type'] ?? null) === \App\Enums\OrderType::Takeaway ? 'Para llevar' : 'Comer aquí';
                @endphp
                <div class="p-5">
                    @if($itemType === 'product')
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="font-semibold">
                                {{ \App\Support\UiFormatter::inputQuantity($item['quantity']) }} × {{ $snapshot['product'] ?? $primaryVariant->product->name }} · {{ $snapshot['variant'] ?? $primaryVariant->name }}
                            </p>
                            <div class="flex items-center gap-2">
                                <span class="badge bg-stone-100 text-stone-700">Producto</span>
                                <span class="text-xs font-medium text-stone-500">{{ $fulfillmentLabel }}</span>
                            </div>
                        </div>
                    @else
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="font-semibold">
                                {{ \App\Support\UiFormatter::inputQuantity($item['quantity']) }} × Pizza {{ \App\Support\UiFormatter::variantName($primaryVariant->name, $snapshot['size_key'] ?? null) }}
                            </p>
                            <div class="flex items-center gap-2">
                                <span class="badge bg-orange-100 text-orange-800">Pizza</span>
                                <span class="text-xs font-medium text-stone-500">{{ $fulfillmentLabel }}</span>
                            </div>
                        </div>
                        <ul class="mt-2 space-y-0.5 text-sm text-stone-600">
                            @foreach($snapshot['sections'] ?? [] as $section)
                                <li>{{ count($snapshot['sections'] ?? []) > 1 ? ($section['fraction'] ?? '').' ' : '' }}{{ $section['product'] ?? '' }}</li>
                            @endforeach
                            @foreach($snapshot['modifiers'] ?? [] as $modifier)
                                <li>{{ ($modifier['type'] ?? null) === 'remove' ? '−' : '+' }} {{ $modifier['name'] ?? '' }}</li>
                            @endforeach
                        </ul>
                    @endif

                    @if($item['notes'] ?? null)
                        <p class="mt-2 text-sm text-stone-600">Obs: {{ $item['notes'] }}</p>
                    @endif
                </div>
            @endforeach
        </div>
    </section>

    <section class="card overflow-hidden">
        <div class="border-b p-5">
            <h2 class="font-semibold">Ingredientes e insumos requeridos y disponibilidad</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left">
                        <th class="p-3">Artículo de inventario</th>
                        <th class="p-3">Requerido</th>
                        <th class="p-3">Disponible</th>
                        <th class="p-3">Costo unitario</th>
                        <th class="p-3">Costo estimado</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($preview['requirements'] as $requirement)
                        @php
                            $invItem = $requirement['inventory_item']->loadMissing('unit');
                            $unitSymbol = $invItem->unit?->symbol;
                        @endphp
                        <tr class="border-t">
                            <td class="p-3">{{ $invItem->name }}</td>
                            <td class="p-3">{{ \App\Support\UiFormatter::quantity($requirement['quantity'], $unitSymbol) }}</td>
                            <td class="p-3">{{ \App\Support\UiFormatter::quantity($requirement['available_quantity'], $unitSymbol) }}</td>
                            <td class="p-3">{{ $requirement['unit_cost'] === null ? 'Desconocido' : \App\Support\UiFormatter::money($requirement['unit_cost']) }}</td>
                            <td class="p-3">{{ $requirement['total_cost'] === null ? 'Desconocido' : \App\Support\UiFormatter::money($requirement['total_cost']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="border-t p-5">
            @if($preview['cost_status'] === 'unknown')
                <strong>Costo estimado: Desconocido</strong>
                <p class="text-sm text-amber-700">Ningún artículo de inventario tiene costo promedio conocido.</p>
            @else
                <strong>Costo estimado conocido: {{ \App\Support\UiFormatter::money($preview['estimated_total_cost']) }}</strong>
                @if($preview['cost_status'] === 'partial')
                    <p class="text-sm text-amber-700">Estimación parcial: existen artículos o ingredientes sin costo promedio conocido.</p>
                @endif
            @endif
        </div>
    </section>

    <div class="flex flex-wrap gap-3">
        <a class="btn-secondary" href="{{ route('internal-consumptions.create', ['restore' => 1]) }}" data-internal-edit-draft>Editar</a>
        <form method="POST" action="{{ route('internal-consumptions.store') }}" data-internal-confirm-submit-form>
            @csrf
            <input type="hidden" name="payload" value="{{ $payload }}">
            <button class="btn-primary" type="submit">Confirmar y descontar inventario</button>
        </form>
    </div>
</div>
@endsection
