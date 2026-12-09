@extends('layouts.app')

@section('title', $item->name)
@section('heading', 'Inventario')

@section('content')
<style>
.inventory-detail { color: #242424; }
.inventory-detail .inventory-top { display:flex; justify-content:space-between; align-items:end; flex-wrap:wrap; gap:1.25rem; margin-bottom:1.5rem; }
.inventory-detail .inventory-back, .inventory-detail .inventory-history a { color:#c84a00; font-weight:600; }
.inventory-detail h1 { font-size:clamp(1.6rem,3vw,2rem); font-weight:700; line-height:1.2; margin:.8rem 0 .4rem; }
.inventory-detail .inventory-title { display:flex; align-items:center; flex-wrap:wrap; gap:.75rem; min-width:0; }
.inventory-detail .inventory-top > div { min-width:0; max-width:100%; }
.inventory-detail .inventory-title h1 { min-width:0; max-width:100%; overflow-wrap:anywhere; }
.inventory-detail .inventory-metrics { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:.75rem; }
.inventory-detail .inventory-metric { border:1px solid #d6d3d1; border-radius:.65rem; padding:1rem; background:white; }
.inventory-detail .inventory-metric:first-child { border-left:4px solid #850b20; }
.inventory-detail .inventory-metric strong { display:block; font-size:1.25rem; line-height:1.2; margin-top:.5rem; }
.inventory-detail .inventory-history { border-top:1px solid #e7e5e4; padding:1rem 1.25rem; }
.inventory-detail .inventory-panel { margin-top:1.5rem; border:1px solid #d6d3d1; border-radius:.75rem; background:white; padding:1.25rem; }
.inventory-detail .inventory-panel-head { display:flex; align-items:start; justify-content:space-between; gap:1rem; }
.inventory-detail .inventory-panel-head h2 { font-size:1.3rem; font-weight:700; }
.inventory-detail .inventory-tabs, .inventory-detail .inventory-directions { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.4rem; }
.inventory-detail .inventory-tabs { margin:1rem 0; }
.inventory-detail .inventory-tabs button, .inventory-detail .inventory-directions span { min-width:0; display:flex; align-items:center; justify-content:center; text-align:center; line-height:1.2; overflow-wrap:anywhere; border:1px solid #d6d3d1; border-radius:.45rem; padding:.55rem .4rem; }
.inventory-detail .inventory-tabs button[aria-pressed=true] { background:#850b20; color:white; border-color:#850b20; }
.inventory-detail .inventory-directions label { position:relative; min-width:0; cursor:pointer; }
.inventory-detail .inventory-directions input { position:absolute; width:1px; height:1px; opacity:0; }
.inventory-detail .inventory-directions span { min-height:44px; height:100%; }
.inventory-detail .inventory-directions input:checked + span { color:#850b20; background:#fff4f5; border-color:#850b20; font-weight:700; }
.inventory-detail .inventory-directions input:focus-visible + span { outline:3px solid #ea580c; outline-offset:2px; }
.inventory-detail .inventory-operation { max-width:34rem; }
.inventory-detail .inventory-operation h3 { font-size:1.1rem; font-weight:700; }
.inventory-detail .inventory-operation p { color:#57534e; margin:.25rem 0 1rem; }
.inventory-detail .inventory-operation .label { margin-top:.8rem; }
.inventory-detail .inventory-cancel { margin-top:.75rem; width:100%; }
.inventory-detail .inventory-mobile-open, .inventory-detail .inventory-mobile-close { display:none; }
.inventory-detail .inventory-main, .inventory-detail .card, .inventory-detail .table-wrap { min-width:0; }
.inventory-detail .table-wrap { max-width:100%; overflow-x:auto; }
.inventory-detail .inventory-metric strong { white-space:nowrap; font-size:clamp(1rem, 1.8vw, 1.25rem); }
.inventory-detail .inventory-tabs button { min-height:44px; }
.inventory-detail .inventory-dialog { position:fixed; inset:0; margin:auto; width:min(31rem, calc(100% - 2rem)); max-height:calc(100% - 2rem); overflow:auto; border:1px solid #dedad8; border-radius:.85rem; background:white; color:#242424; padding:1.35rem; box-shadow:0 18px 55px #0003; }
.inventory-detail .inventory-dialog::backdrop { background:#17121ac0; }
.inventory-detail .inventory-dialog h2 { font-size:1.3rem; font-weight:700; }
.inventory-detail .inventory-dialog dl { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1.3fr); gap:.6rem 1rem; margin:1.1rem 0; }
.inventory-detail .inventory-dialog dt { color:#57534e; }
.inventory-detail .inventory-dialog dd { font-weight:600; overflow-wrap:anywhere; }
.inventory-detail .inventory-dialog-actions { display:flex; flex-wrap:wrap; justify-content:flex-end; gap:.6rem; margin-top:1.25rem; }
.inventory-detail .inventory-dialog-actions button { min-height:44px; padding:.6rem .9rem; border-radius:.5rem; font-weight:600; }
.inventory-detail .inventory-dialog-primary { background:#850b20; border:1px solid #850b20; color:white; }
.inventory-detail .inventory-dialog-primary[data-decrease=true] { background:#a31720; border-color:#a31720; }
.inventory-detail .inventory-dialog-primary:disabled { opacity:.65; cursor:wait; }
.inventory-detail .inventory-dialog-secondary { border:1px solid #a8a29e; background:white; }
.inventory-detail .inventory-success-icon { display:inline-grid; place-items:center; width:2.4rem; height:2.4rem; border-radius:50%; background:#dcfce7; color:#166534; font-size:1.5rem; font-weight:700; margin-bottom:.7rem; }
.inventory-detail :focus-visible { outline:3px solid #ea580c; outline-offset:2px; }
@media (min-width:1100px) { .inventory-detail { display:grid; grid-template-columns:minmax(0,1fr) minmax(300px,360px); gap:1.5rem; align-items:start; } .inventory-detail .inventory-panel { margin-top:0; position:sticky; top:6rem; } }
@media (min-width:1500px) { .inventory-detail .inventory-metrics { grid-template-columns:repeat(6,minmax(0,1fr)); } }
.inventory-detail .inventory-filters { display:flex; flex-wrap:wrap; align-items:end; gap:.5rem; }
.inventory-detail .inventory-filters .input { min-width:10rem; }
.inventory-detail .inventory-filters label { display:block; font-size:.8rem; margin-bottom:.25rem; }
.inventory-detail .inventory-operation button[type=submit], .inventory-detail .inventory-operation button:not([type]) { background:#850b20; border-color:#850b20; color:white; }
@media (max-width:1099px) {
    .inventory-detail.inventory-ready .inventory-mobile-open { display:inline-flex; min-height:44px; align-items:center; background:#850b20; color:white; border:1px solid #850b20; border-radius:.55rem; padding:.65rem 1rem; font-weight:600; }
    .inventory-detail.inventory-ready .inventory-panel { display:none; }
    .inventory-detail.inventory-ready .inventory-panel.is-open { display:block; position:fixed; inset:0; z-index:100; margin:0; width:100%; height:100%; height:100dvh; max-width:none; overflow-y:auto; overscroll-behavior:contain; border:0; border-radius:0; padding:1.25rem; background:white; }
    .inventory-detail .inventory-mobile-close { display:inline-flex; min-height:44px; align-items:center; border:1px solid #d6d3d1; border-radius:.5rem; padding:.5rem .75rem; }
}
@media (max-width:600px) {
    .inventory-detail .inventory-metrics { grid-template-columns:repeat(2,minmax(0,1fr)); }
    .inventory-detail .inventory-metric { padding:.8rem; }
    .inventory-detail .card-header { flex-direction:column; align-items:stretch; }
    .inventory-detail .inventory-filters > div { flex:1 1 100%; min-width:0; }
    .inventory-detail .inventory-filters .input { min-width:0; }
}
</style>
<div class="inventory-detail" id="inventory-detail">
<div class="inventory-main">
<div class="inventory-top">
    <div>
        <a class="inventory-back" href="{{ route('inventory.index') }}">← Volver al inventario</a>
        <div class="inventory-title"><h1>{{ $item->name }}</h1><span class="badge {{ $item->stock_status === \App\Enums\InventoryStockStatus::Normal ? 'badge-success' : 'badge-danger' }}">{{ \App\Support\UiFormatter::stockStatus($item->stock_status) }}</span></div>
        <p>{{ $item->ingredient_id ? 'Ingrediente' : 'Producto de venta directa' }} · Unidad de control: {{ $item->unit->symbol }}</p>
    </div>
    @can('update', $item)
        <button type="button" class="inventory-mobile-open" data-open-inventory-panel aria-controls="inventory-panel" aria-expanded="false">Registrar movimiento</button>
    @endcan
</div>
<section aria-label="Indicadores de inventario">
    <div class="inventory-metrics">
        <div class="inventory-metric">Disponible<strong>{{ \App\Support\UiFormatter::quantity($item->available_quantity, $item->unit->symbol) }}</strong></div>
        <div class="inventory-metric">Stock físico<strong>{{ \App\Support\UiFormatter::quantity($item->physical_quantity, $item->unit->symbol) }}</strong><small>Incluye lotes vencidos</small></div>
        <div class="inventory-metric">Reservado<strong>{{ \App\Support\UiFormatter::quantity($item->reserved_quantity, $item->unit->symbol) }}</strong></div>
        <div class="inventory-metric">Stock vencido<strong class="text-red-700">{{ \App\Support\UiFormatter::quantity($item->expired_quantity, $item->unit->symbol) }}</strong></div>
        <div class="inventory-metric">Costo promedio<strong>{{ \App\Support\UiFormatter::money($stock?->average_cost) }} / {{ $item->unit->symbol }}</strong></div>
        <div class="inventory-metric">Valor físico total<strong>{{ \App\Support\UiFormatter::money($item->display_value) }}</strong></div>
    </div>
</section>
@if ($item->expired_quantity !== '0.000')
    <div class="mt-5 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800"><strong>{{ \App\Support\UiFormatter::quantity($item->expired_quantity, $item->unit->symbol) }}</strong> corresponde a lotes vencidos y no está disponible para uso. El stock físico no se reducirá hasta registrar su retiro.</div>
@endif

<section class="card mt-6">
    <div class="card-header">
        <div>
            <h2 class="card-title">Lotes</h2>
            <p class="card-subtitle">Entradas físicas y control de caducidad</p>
        </div>
        <div class="inventory-filters">
            <div><label for="batch-search">Buscar lote</label><input class="input" id="batch-search" type="search" placeholder="Buscar lote..."></div>
            <div><label for="batch-status">Estado</label><select class="input" id="batch-status"><option value="">Todos</option><option value="available">Disponibles</option><option value="empty">Agotados</option><option value="expired">Vencidos</option></select></div>
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Ingreso</th>
                    <th>Lote</th>
                    <th>Caducidad</th>
                    <th>Cantidad inicial</th>
                    <th>Restante</th>
                    <th>Costo</th>
                    <th>Estado / acción</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($item->inventoryBatches as $batch)
                    <tr data-batch-row data-search="{{ $batch->ulid }} {{ \App\Support\UiFormatter::date($batch->received_at, true) }}" data-status="{{ $batch->quantity_remaining === '0.000' ? 'empty' : ($batch->expiration_status === \App\Enums\InventoryBatchStatus::Expired ? 'expired' : 'available') }}">
                        <td>{{ \App\Support\UiFormatter::date($batch->received_at, true) }}</td>
                        <td class="font-mono text-xs"><span title="{{ $batch->ulid }}">{{ \Illuminate\Support\Str::limit($batch->ulid, 16) }}</span> <button type="button" data-copy-batch="{{ $batch->ulid }}" aria-label="Copiar identificador del lote {{ $batch->ulid }}">Copiar</button></td>
                        <td>
                            @if ($batch->expires_at)
                                <p>{{ \App\Support\UiFormatter::date($batch->expires_at) }}</p>
                                <span class="badge {{ $batch->expiration_status === \App\Enums\InventoryBatchStatus::Expired ? 'badge-danger' : ($batch->expiration_status === \App\Enums\InventoryBatchStatus::ExpiringSoon ? 'bg-amber-100 text-amber-800' : 'badge-success') }}">
                                    {{ \App\Support\UiFormatter::batchStatus($batch->expiration_status) }}
                                </span>
                            @else
                                <span class="text-stone-500">Sin caducidad</span>
                            @endif
                        </td>
                        <td>{{ \App\Support\UiFormatter::quantity($batch->quantity_received, $item->unit->symbol) }}</td>
                        <td class="font-semibold">{{ \App\Support\UiFormatter::quantity($batch->quantity_remaining, $item->unit->symbol) }}</td>
                        <td>{{ \App\Support\UiFormatter::money($batch->unit_cost) }}</td>
                        <td>
                            <span class="badge {{ $batch->quantity_remaining === '0.000' ? 'badge-danger' : ($batch->expiration_status === \App\Enums\InventoryBatchStatus::Expired ? 'badge-danger' : 'badge-success') }}">{{ $batch->quantity_remaining === '0.000' ? 'Agotado' : \App\Support\UiFormatter::batchStatus($batch->expiration_status) }}</span>
                            @if ($batch->expiration_status === \App\Enums\InventoryBatchStatus::Expired && $batch->quantity_remaining !== '0.000')
                                @can('update', $item)
                                    <details class="min-w-52">
                                        <summary class="cursor-pointer text-sm font-medium text-red-700">Retirar vencido</summary>
                                        <form method="POST" action="{{ route('inventory.batches.discard-expired', [$item->ulid, $batch->ulid]) }}" class="mt-2 space-y-2" onsubmit="return confirm('¿Registrar esta cantidad como merma de stock vencido?')">
                                            @csrf
                                            <label class="label">Cantidad ({{ $item->unit->symbol }})</label>
                                            <input class="input" name="quantity" value="{{ $batch->quantity_remaining }}" inputmode="decimal" required>
                                            <label class="label">Motivo</label>
                                            <input class="input" name="reason" value="Retiro de lote vencido" required>
                                            <button class="btn-danger w-full">Registrar merma</button>
                                        </form>
                                    </details>
                                @endcan
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7"><div class="empty-state">No hay lotes para este artículo.</div></td></tr>
                @endforelse
                <tr data-batch-empty hidden><td colspan="7">No se encontraron lotes con esos filtros.</td></tr>
            </tbody>
        </table>
    </div>
</section>

<section class="card mt-6">
    <div class="card-header">
        <div>
            <h2 class="card-title">Movimientos recientes</h2>
            <p class="card-subtitle">Historial inmutable del artículo</p>
        </div>
        <form method="GET" class="inventory-filters" action="{{ route('inventory.show', $item->ulid) }}">
            <div><label for="movement-search">Buscar movimiento</label><input class="input" id="movement-search" name="movement_search" type="search" value="{{ request('movement_search') }}" placeholder="Fecha, tipo, usuario o motivo"></div>
            <div><label for="movement-type">Tipo</label><select class="input" id="movement-type" name="movement_type"><option value="">Todos</option>@foreach (\App\Enums\InventoryMovementType::cases() as $type)<option value="{{ $type->value }}" @selected(request('movement_type') === $type->value)>{{ $type === \App\Enums\InventoryMovementType::InternalConsumption ? 'Consumo interno' : \App\Support\UiFormatter::movement($type) }}</option>@endforeach</select></div>
            <button class="btn-secondary" type="submit">Buscar</button><a href="{{ route('inventory.show', $item->ulid) }}" class="btn-secondary">Limpiar</a>
            <small>Fecha: dd/mm/aaaa</small>
        </form>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Fecha</th>
                    <th>Tipo</th>
                    <th>Entrada / salida</th>
                    <th>Cantidad</th>
                    <th>Costo</th>
                    <th>Usuario</th>
                    <th>Motivo</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($movements as $movement)
                    <tr>
                        <td>{{ \App\Support\UiFormatter::date($movement->occurred_at, true) }}</td>
                        <td>{{ $movement->type === \App\Enums\InventoryMovementType::InternalConsumption ? 'Consumo interno' : \App\Support\UiFormatter::movement($movement->type) }}</td>
                        <td><span class="badge {{ $movement->direction() > 0 ? 'badge-success' : 'badge-danger' }}">{{ $movement->direction() > 0 ? 'Entrada' : 'Salida' }}</span></td>
                        <td>{{ \App\Support\UiFormatter::quantity($movement->quantity, $item->unit->symbol) }}</td>
                        <td>{{ $movement->unit_cost ? \App\Support\UiFormatter::money($movement->unit_cost) : '—' }}</td>
                        <td>{{ $movement->createdBy?->name ?: 'Sistema' }}</td>
                        <td>{{ $movement->reason ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7"><div class="empty-state">No se encontraron movimientos.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="inventory-history"><a href="{{ route('inventory.movements', ['item' => $item->ulid]) }}">Ver historial completo de movimientos →</a></div>
    @if ($movements->hasPages())
        <div class="border-t p-4">{{ $movements->links() }}</div>
    @endif
</section>
</div>
@can('update', $item)
<aside class="inventory-panel" id="inventory-panel" aria-labelledby="inventory-panel-title" tabindex="-1">
    <div class="inventory-panel-head"><div><h2 id="inventory-panel-title">Registrar movimiento</h2><p>La operación genera un movimiento auditable; el saldo no se edita directamente.</p></div><button type="button" class="inventory-mobile-close" data-close-inventory-panel>Cerrar</button></div>
    <div class="mt-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800" role="alert" data-operation-error hidden></div>
    @if ($errors->any() && old('operation'))
        <div class="mt-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800" role="alert"><p class="font-semibold">Revisa la información:</p><ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
            @if (! $hasOpeningMovement)
                <form method="POST" action="{{ route('inventory.operate', $item->ulid) }}" class="inventory-operation" data-operation-form>
                    @csrf
                    <input type="hidden" name="operation" value="opening">
                    <h3>Registrar stock inicial</h3>
                    <p>Primera carga para esta sucursal.</p>
                    <label class="label" for="opening-quantity">Cantidad inicial</label>
                    <input class="input" id="opening-quantity" name="quantity" value="{{ old('operation') === 'opening' ? old('quantity') : '' }}" inputmode="decimal" required>
                    <label class="label" for="opening-unit_id">Unidad</label>
                    <select class="input" id="opening-unit_id" name="unit_id">
                        @foreach ($units as $unit)
                            <option value="{{ $unit->id }}" @selected((string) (old('operation') === 'opening' ? old('unit_id', $item->unit_id) : $item->unit_id) === (string) $unit->id)>{{ $unit->symbol }}</option>
                        @endforeach
                    </select>
                    <label class="label" for="opening-unit_cost">Costo unitario (Bs)</label>
                    <input class="input" id="opening-unit_cost" name="unit_cost" value="{{ old('operation') === 'opening' ? old('unit_cost') : '' }}" inputmode="decimal" required>
                    <label class="label" for="opening-received_at">Fecha de ingreso</label>
                    <input class="input" type="datetime-local" id="opening-received_at" name="received_at" value="{{ old('operation') === 'opening' ? old('received_at') : now('America/La_Paz')->format('Y-m-d\TH:i') }}">
                    <label class="label" for="opening-expires_at">Caducidad</label>
                    <input class="input" type="date" id="opening-expires_at" name="expires_at" value="{{ old('operation') === 'opening' ? old('expires_at') : '' }}">
                    <label class="flex items-center gap-2 text-xs"><input type="checkbox" name="no_expiration" value="1" @checked(old('operation') !== 'opening' || old('no_expiration'))> Sin caducidad</label>
                    <button class="btn-primary mt-3 w-full">Cargar stock inicial</button>
                </form>
            @else
            <div class="inventory-tabs" aria-label="Tipo de movimiento">
                <button type="button" data-select-operation="adjustment" aria-pressed="true">Agregar / Descontar stock</button>
                <button type="button" data-select-operation="waste" aria-pressed="false">Registrar desperdicio</button>
            </div>

            <form method="POST" action="{{ route('inventory.operate', $item->ulid) }}" class="inventory-operation" data-operation-form>
                @csrf
                <input type="hidden" name="operation" value="adjustment">
                <h3>Agregar / Descontar stock</h3>
                <p>Suma o descuenta cantidades del inventario.</p>
                <fieldset>
                    <legend class="label">Dirección</legend>
                    <div class="inventory-directions">
                        <label><input type="radio" name="direction" value="adjustment_in" @checked(old('operation') !== 'adjustment' || old('direction', 'adjustment_in') !== 'adjustment_out')><span>+ Sumar al stock</span></label>
                        <label><input type="radio" name="direction" value="adjustment_out" @checked(old('operation') === 'adjustment' && old('direction') === 'adjustment_out')><span>− Restar del stock</span></label>
                    </div>
                </fieldset>
                <label class="label" for="adjustment-quantity">Cantidad</label>
                    <input class="input" id="adjustment-quantity" name="quantity" value="{{ old('operation') === 'adjustment' ? old('quantity') : '' }}" inputmode="decimal" required>
                <label class="label" for="adjustment-unit_id">Unidad</label>
                    <select class="input" id="adjustment-unit_id" name="unit_id">
                    @foreach ($units as $unit)
                        <option value="{{ $unit->id }}" @selected((string) (old('operation') === 'adjustment' ? old('unit_id', $item->unit_id) : $item->unit_id) === (string) $unit->id)>{{ $unit->symbol }}</option>
                    @endforeach
                </select>
                <label class="label" for="adjustment-reason">Motivo</label>
                    <input class="input" id="adjustment-reason" name="reason" value="{{ old('operation') === 'adjustment' ? old('reason') : '' }}" required>
                <button class="btn-primary mt-3 w-full" data-adjustment-submit>{{ old('operation') === 'adjustment' && old('direction') === 'adjustment_out' ? 'Descontar del stock' : 'Agregar al stock' }}</button>
            </form>

            <form method="POST" action="{{ route('inventory.operate', $item->ulid) }}" class="inventory-operation" data-operation-form>
                @csrf
                <input type="hidden" name="operation" value="waste">
                <h3>Registrar desperdicio</h3>
                <p>Descuenta stock utilizable dañado. Los vencidos se retiran desde su lote.</p>
                <label class="label" for="waste-quantity">Cantidad</label>
                    <input class="input" id="waste-quantity" name="quantity" value="{{ old('operation') === 'waste' ? old('quantity') : '' }}" inputmode="decimal" required>
                <label class="label" for="waste-unit_id">Unidad</label>
                    <select class="input" id="waste-unit_id" name="unit_id">
                    @foreach ($units as $unit)
                        <option value="{{ $unit->id }}" @selected((string) (old('operation') === 'waste' ? old('unit_id', $item->unit_id) : $item->unit_id) === (string) $unit->id)>{{ $unit->symbol }}</option>
                    @endforeach
                </select>
                <label class="label" for="waste-reason">Motivo</label>
                    <input class="input" id="waste-reason" name="reason" value="{{ old('operation') === 'waste' ? old('reason') : '' }}" required>
                <button class="btn-danger mt-3 w-full">Registrar merma</button>
            </form>
            @endif

    <button type="button" class="btn-secondary inventory-cancel" data-reset-operation>Cancelar</button>
</aside>
<dialog class="inventory-dialog" id="inventory-confirm-dialog" aria-labelledby="inventory-confirm-title" data-item-name="{{ $item->name }}" data-available="{{ \App\Support\UiFormatter::quantity($item->available_quantity, $item->unit->symbol) }}">
    <h2 id="inventory-confirm-title">¿Confirmar movimiento?</h2>
    <p>Revisa los datos antes de registrar la operación.</p>
    <dl>
        <dt>Artículo</dt><dd data-confirm-item></dd>
        <dt>Operación</dt><dd data-confirm-type></dd>
        <dt>Cantidad</dt><dd data-confirm-quantity></dd>
        <dt data-confirm-reason-label>Motivo</dt><dd data-confirm-reason></dd>
        <dt>Disponible actual</dt><dd data-confirm-available></dd>
    </dl>
    <p class="text-sm text-stone-600">El stock actualizado se confirmará después de registrar el movimiento.</p>
    <div class="inventory-dialog-actions"><button type="button" class="inventory-dialog-secondary" data-confirm-back>Volver</button><button type="button" class="inventory-dialog-primary" data-confirm-submit>Confirmar movimiento</button></div>
</dialog>
@php($operationResult = session('inventory_operation_result'))
@if (! $errors->any() && is_array($operationResult) && ($operationResult['item'] ?? null) === $item->ulid)
<dialog class="inventory-dialog" id="inventory-success-dialog" aria-labelledby="inventory-success-title">
    <span class="inventory-success-icon" aria-hidden="true">✓</span>
    <h2 id="inventory-success-title">Movimiento registrado correctamente</h2>
    <dl><dt>Operación</dt><dd>{{ $operationResult['type'] }}</dd><dt>Cantidad registrada</dt><dd>{{ $operationResult['quantity'] }}</dd><dt>Disponible actualizado</dt><dd>{{ \App\Support\UiFormatter::quantity($item->available_quantity, $item->unit->symbol) }}</dd></dl>
    <div class="inventory-dialog-actions"><button type="button" class="inventory-dialog-primary" data-success-close>Entendido</button></div>
</dialog>
@endif
@endcan
</div>
<script>
(() => {
    const panel = document.getElementById('inventory-panel');
    if (panel) {
        const root = document.getElementById('inventory-detail');
        const openButton = root.querySelector('[data-open-inventory-panel]');
        const closeButton = panel.querySelector('[data-close-inventory-panel]');
        const mobile = window.matchMedia('(max-width: 1099px)');
        let previousOverflow = '';
        function openPanel() {
            if (!mobile.matches || panel.classList.contains('is-open')) return;
            previousOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            panel.classList.add('is-open');
            panel.setAttribute('role', 'dialog');
            panel.setAttribute('aria-modal', 'true');
            openButton.setAttribute('aria-expanded', 'true');
            closeButton.focus();
        }
        function closePanel(restoreFocus = true) {
            if (!panel.classList.contains('is-open')) return;
            panel.classList.remove('is-open');
            panel.removeAttribute('role');
            panel.removeAttribute('aria-modal');
            document.body.style.overflow = previousOverflow;
            openButton.setAttribute('aria-expanded', 'false');
            if (restoreFocus && mobile.matches) openButton.focus();
        }
        openButton.addEventListener('click', openPanel);
        closeButton.addEventListener('click', () => closePanel());
        mobile.addEventListener('change', () => { if (!mobile.matches) closePanel(false); });
        panel.addEventListener('keydown', event => {
            if (!panel.classList.contains('is-open')) return;
            if (event.key === 'Escape') { event.preventDefault(); closePanel(); return; }
            if (event.key !== 'Tab') return;
            const focusable = [...panel.querySelectorAll('button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), a[href], textarea:not([disabled])')]
                .filter(element => element.getClientRects().length > 0);
            if (!focusable.length) { event.preventDefault(); panel.focus(); return; }
            const first = focusable[0], last = focusable[focusable.length - 1];
            if (event.shiftKey && (document.activeElement === first || document.activeElement === panel)) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        });
        const forms = [...panel.querySelectorAll('[data-operation-form]')];
        const tabs = [...panel.querySelectorAll('[data-select-operation]')];
        const directions = [...panel.querySelectorAll('input[name="direction"]')];
        const adjustmentSubmit = panel.querySelector('[data-adjustment-submit]');
        const confirmation = document.getElementById('inventory-confirm-dialog');
        const confirmButton = confirmation.querySelector('[data-confirm-submit]');
        const backButton = confirmation.querySelector('[data-confirm-back]');
        const operationError = panel.querySelector('[data-operation-error]');
        let pendingForm = null;
        let pendingSubmitter = null;
        function updateAdjustmentLabel() {
            const direction = directions.find(input => input.checked);
            if (direction && adjustmentSubmit && !adjustmentSubmit.disabled) adjustmentSubmit.textContent = direction.value === 'adjustment_out' ? 'Descontar del stock' : 'Agregar al stock';
        }
        directions.forEach(input => input.addEventListener('change', updateAdjustmentLabel));
        function select(type) {
            forms.forEach(form => { form.hidden = form.querySelector('[name="operation"]').value !== type; });
            tabs.forEach(tab => tab.setAttribute('aria-pressed', String(tab.dataset.selectOperation === type)));
        }
        tabs.forEach(tab => tab.addEventListener('click', () => select(tab.dataset.selectOperation)));
        panel.querySelector('[data-reset-operation]').addEventListener('click', () => {
            const form = forms.find(form => !form.hidden);
            if (form) { form.reset(); form.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio])').forEach(input => { input.value = ''; }); }
            updateAdjustmentLabel();
        });
        forms.forEach(form => form.addEventListener('submit', event => {
            event.preventDefault();
            if (form.dataset.uncertain) return;
            if (form.dataset.submitting) { event.preventDefault(); return; }
            if (confirmation.open) return;
            operationError.hidden = true;
            pendingForm = form;
            pendingSubmitter = event.submitter || form.querySelector('button[type="submit"], button:not([type])');
            const operation = form.querySelector('[name="operation"]').value;
            const direction = operation === 'adjustment' ? form.querySelector('[name="direction"]:checked')?.value : null;
            const decreasing = operation === 'waste' || direction === 'adjustment_out';
            const type = operation === 'opening' ? 'Stock inicial' : operation === 'waste' ? 'Desperdicio' : decreasing ? 'Descontar stock' : 'Agregar stock';
            const quantity = form.querySelector('[name="quantity"]').value;
            const unit = form.querySelector('[name="unit_id"]');
            const reason = form.querySelector('[name="reason"]')?.value.trim() || '';
            confirmation.querySelector('[data-confirm-item]').textContent = confirmation.dataset.itemName;
            confirmation.querySelector('[data-confirm-type]').textContent = type;
            confirmation.querySelector('[data-confirm-quantity]').textContent = quantity + ' ' + (unit.selectedOptions[0]?.textContent.trim() || '');
            confirmation.querySelector('[data-confirm-available]').textContent = confirmation.dataset.available;
            confirmation.querySelector('[data-confirm-reason]').textContent = reason;
            confirmation.querySelector('[data-confirm-reason]').hidden = !reason;
            confirmation.querySelector('[data-confirm-reason-label]').hidden = !reason;
            confirmButton.dataset.decrease = String(decreasing);
            confirmation.showModal();
            backButton.focus();
        }));
        backButton.addEventListener('click', () => { if (!pendingForm?.dataset.submitting) confirmation.close(); });
        confirmation.addEventListener('cancel', event => { if (pendingForm?.dataset.submitting) event.preventDefault(); });
        confirmation.addEventListener('close', () => { if (!pendingForm?.dataset.submitting) { pendingSubmitter?.focus(); pendingForm = null; pendingSubmitter = null; } });
        confirmButton.addEventListener('click', async () => {
            if (!pendingForm || pendingForm.dataset.submitting || confirmButton.disabled) return;
            confirmButton.disabled = true;
            backButton.disabled = true;
            confirmButton.textContent = 'Registrando…';
            const form = pendingForm;
            form.dataset.submitting = '1';
            try {
                const response = await fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                const data = await response.json();
                if (response.ok && typeof data.redirect === 'string' && new URL(data.redirect, window.location.href).origin === window.location.origin) {
                    window.location.assign(data.redirect);
                    return;
                }
                if (response.status >= 500 || response.ok) throw new Error('uncertain');
                const errors = response.status === 403 ? 'No tienes permiso para registrar este movimiento.' : (data.errors ? Object.values(data.errors).flat().join(' ') : data.message);
                operationError.textContent = errors || 'No se pudo registrar el movimiento. Revisa la información e inténtalo de nuevo.';
            } catch {
                form.dataset.uncertain = '1';
                operationError.textContent = 'No se pudo confirmar la respuesta del servidor. Revisa el historial antes de intentar otra operación.';
            }
            delete form.dataset.submitting;
            operationError.hidden = false;
            confirmation.close();
                confirmButton.disabled = false;
                backButton.disabled = false;
                confirmButton.textContent = 'Confirmar movimiento';
        });
        const success = document.getElementById('inventory-success-dialog');
        if (success) {
            success.querySelector('[data-success-close]').addEventListener('click', () => success.close());
            success.addEventListener('close', () => { if (mobile.matches) openButton.focus(); else panel.focus(); });
            success.showModal();
        }
        const oldOperation = @json(old('operation'));
        select(forms.some(form => form.querySelector('[name="operation"]').value === 'opening') ? 'opening' : (oldOperation === 'waste' ? 'waste' : 'adjustment'));
        updateAdjustmentLabel();
        root.classList.add('inventory-ready');
        if (@json($errors->any()) && oldOperation) openPanel();
    }
    const search = document.getElementById('batch-search');
    const status = document.getElementById('batch-status');
    const rows = [...document.querySelectorAll('[data-batch-row]')];
    const empty = document.querySelector('[data-batch-empty]');
    function filterBatches() {
        const term = search.value.trim().toLocaleLowerCase();
        let count = 0;
        rows.forEach(row => { const matches = row.dataset.search.toLocaleLowerCase().includes(term) && (!status.value || row.dataset.status === status.value); row.hidden = !matches; if (matches) count++; });
        empty.hidden = count > 0 || (rows.length === 0 && !term && !status.value);
    }
    search.addEventListener('input', filterBatches);
    status.addEventListener('change', filterBatches);
    document.querySelectorAll('[data-copy-batch]').forEach(button => button.addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(button.dataset.copyBatch); button.textContent = 'Copiado'; }
        catch { window.prompt('Identificador del lote:', button.dataset.copyBatch); }
    }));
})();
</script>
@endsection
