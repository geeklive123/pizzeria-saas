@extends('layouts.app')
@section('title', 'Inventario')
@section('heading', 'Inventario')
@section('content')
<style>
.inv-list { color:#292321; }
.inv-list *, .inv-list *::before, .inv-list *::after { box-sizing:border-box; }
.inv-list .inv-heading { display:flex; align-items:center; justify-content:space-between; gap:1rem; flex-wrap:wrap; margin-bottom:1.25rem; }
.inv-list h1 { font-size:1.9rem; font-weight:750; line-height:1.2; }
.inv-list .inv-subtitle, .inv-list .inv-muted { color:#655e5b; font-size:.875rem; }
.inv-list .inv-movements, .inv-list .inv-submit { display:inline-flex; align-items:center; justify-content:center; gap:.5rem; min-height:44px; padding:.6rem .95rem; border-radius:.55rem; background:#850b20; border:1px solid #850b20; color:white; font-weight:650; }
.inv-list svg { width:1.2rem; height:1.2rem; flex:none; stroke:currentColor; fill:none; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }
.inv-list .inv-summary { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:1rem; margin-bottom:1.25rem; }
.inv-list .inv-stat { display:flex; gap:.85rem; align-items:center; min-width:0; background:#fff; border:1px solid #e8ded7; border-radius:.75rem; padding:1rem 1.15rem; }
.inv-list .inv-icon { display:grid; place-items:center; width:2.65rem; height:2.65rem; flex:none; border-radius:.65rem; background:#fbebec; color:#850b20; }
.inv-list .inv-stat strong { display:block; font-size:1.55rem; line-height:1.2; overflow-wrap:anywhere; }
.inv-list .inv-layout { display:grid; grid-template-columns:230px minmax(0,1fr); gap:1rem; align-items:start; }
.inv-list .inv-filter, .inv-list .inv-content { min-width:0; background:white; border:1px solid #e8ded7; border-radius:.75rem; }
.inv-list .inv-filter { padding:1rem; }
.inv-list .inv-filter fieldset { min-width:0; max-width:100%; }
.inv-list .inv-filter h2 { font-size:1rem; font-weight:700; margin-bottom:.8rem; }
.inv-list .inv-filter label, .inv-list .inv-search-label { font-size:.85rem; font-weight:600; }
.inv-list .inv-filter-options { display:grid; gap:.35rem; margin-bottom:1rem; }
.inv-list .inv-filter-option { position:relative; display:flex; align-items:center; gap:.5rem; padding:.55rem; border-radius:.45rem; cursor:pointer; }
.inv-list .inv-filter-option:has(input:checked) { color:#850b20; background:#fbebec; }
.inv-list .inv-filter-option input { accent-color:#850b20; }
.inv-list .inv-count { margin-left:auto; color:#716661; font-weight:400; }
.inv-list .inv-input { display:block; width:100%; min-width:0; min-height:44px; padding:.6rem .7rem; border:1px solid #d6ceca; border-radius:.5rem; background:white; }
.inv-list .inv-filter select { margin:.35rem 0 .8rem; }
.inv-list .inv-more > summary { display:none; }
.inv-list .inv-more { margin-top:.5rem; }
.inv-list .inv-submit { width:100%; }
.inv-list .inv-search { display:flex; gap:.65rem; align-items:end; padding:1rem; border-bottom:1px solid #eee7e2; }
.inv-list .inv-search-top { background:white; border:1px solid #e8ded7; border-radius:.75rem; margin-bottom:1.25rem; }
.inv-list .inv-search > div { flex:1; min-width:0; }
.inv-list .inv-search label { display:block; margin-bottom:.3rem; }
.inv-list .inv-search button { width:auto; }
.inv-list .inv-search-field { position:relative; }
.inv-list .inv-search-field svg { position:absolute; left:.8rem; top:50%; transform:translateY(-50%); color:#850b20; pointer-events:none; }
.inv-list .inv-search-field input { padding-left:2.45rem; padding-right:2.65rem; }
.inv-list .inv-search-field input::-webkit-search-cancel-button { display:none; }
.inv-list .inv-clear { position:absolute; right:.25rem; top:50%; transform:translateY(-50%); width:40px !important; height:40px; color:#655e5b; font-size:1.3rem; }
.inv-list .inv-loading { min-height:1.2rem; font-size:.8rem; color:#655e5b; }
.inv-list .inv-loading:empty { display:none; }
.inv-list .inv-mobile-label { display:none; }
.inv-list .inv-table-wrap { width:100%; overflow-x:auto; }
.inv-list table { width:100%; border-collapse:collapse; font-size:.875rem; }
.inv-list th { background:#faf7f4; color:#5b5450; text-align:left; font-size:.75rem; padding:.7rem .75rem; white-space:nowrap; }
.inv-list td { border-top:1px solid #eee7e2; padding:.8rem .75rem; vertical-align:middle; }
.inv-list .inv-name { font-weight:700; overflow-wrap:anywhere; }
.inv-list .inv-status { display:inline-block; padding:.23rem .6rem; border-radius:999px; font-size:.75rem; font-weight:700; white-space:nowrap; }
.inv-list .inv-normal { background:#dcf4e1; color:#17652d; }
.inv-list .inv-low { background:#fff0d5; color:#8a4b00; }
.inv-list .inv-out { background:#fce3e4; color:#9b1721; }
.inv-list .inv-manage { position:relative; display:inline-flex; align-items:center; justify-content:center; gap:.35rem; min-height:40px; border:1px solid #850b20; border-radius:.5rem; color:#850b20; padding:.45rem .7rem; font-weight:650; }
.inv-list .inv-cards { display:none; }
.inv-list .inv-footer { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.75rem; border-top:1px solid #eee7e2; padding:1rem; font-size:.875rem; }
.inv-list .inv-pagination { display:flex; gap:.4rem; align-items:center; }
.inv-list .inv-pagination a, .inv-list .inv-pagination span { border:1px solid #d6ceca; border-radius:.45rem; padding:.45rem .65rem; }
.inv-list .inv-pagination span[aria-disabled] { color:#aaa; }
.inv-list .inv-empty { padding:2rem 1rem; text-align:center; color:#655e5b; }
.inv-list :focus-visible { outline:3px solid #ea580c; outline-offset:2px; }
@media (max-width:767px) {
    .inv-list { display:flex; flex-direction:column; }
    .inv-list .inv-heading { order:0; margin-bottom:.6rem; }
    .inv-list .inv-heading .inv-subtitle { display:none; }
    .inv-list .inv-movements { background:transparent; border:0; color:#850b20; min-height:36px; padding:.3rem; font-size:.8rem; }
    .inv-list .inv-search-top { order:1; margin-bottom:.55rem; padding:0; border:0; background:transparent; }
    .inv-list .inv-search-field input { font-size:.75rem; }
    .inv-list .inv-search-label[for="inventory-search"] { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0,0,0,0); }
    .inv-list .inv-summary { order:4; }
    .inv-list h1 { font-size:1.5rem; }
    .inv-list .inv-summary { gap:.5rem; margin-bottom:.6rem; }
    .inv-list .inv-stat { padding:.55rem .7rem; gap:.5rem; }
    .inv-list .inv-stat strong { font-size:1rem; }
    .inv-list .inv-desktop-label { display:none; }
    .inv-list .inv-mobile-label { display:inline; }
    .inv-list .inv-stat .inv-muted { display:none; }
    .inv-list .inv-stat .inv-icon { display:none; }
    .inv-list .inv-layout, .inv-list .inv-filter, .inv-list .inv-filter fieldset { display:contents; }
    .inv-list .inv-filter h2, .inv-list .inv-filter legend { display:none; }
    .inv-list .inv-filter-options { order:2; display:flex; gap:.4rem; width:100%; overflow-x:auto; margin:0 0 .45rem; padding:0 0 .2rem; }
    .inv-list .inv-filter-option { flex:none; white-space:nowrap; border:1px solid #e0d5ce; min-height:40px; padding:.4rem .65rem; }
    .inv-list .inv-filter-option input { position:absolute; opacity:0; }
    .inv-list .inv-filter-option:focus-within { outline:3px solid #ea580c; outline-offset:1px; }
    .inv-list .inv-count { margin-left:.2rem; }
    .inv-list .inv-more { order:3; margin:0 0 .55rem; min-width:0; }
    .inv-list .inv-more > summary { display:block; width:max-content; max-width:100%; border:1px solid #e0d5ce; border-radius:.5rem; padding:.4rem .65rem; cursor:pointer; font-size:.85rem; }
    .inv-list .inv-more[open] { padding:.6rem; border:1px solid #e8ded7; border-radius:.5rem; background:white; }
    .inv-list .inv-filter-controls { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.5rem; margin-top:.5rem; }
    .inv-list .inv-filter-controls > div { min-width:0; }
    .inv-list .inv-filter-controls .inv-muted, .inv-list .inv-filter-controls button { grid-column:1 / -1; }
    .inv-list .inv-filter select { margin-bottom:0; }
    .inv-list .inv-content { order:5; width:100%; }
    .inv-list .inv-table-wrap { display:none; }
    .inv-list .inv-cards { display:grid; gap:.65rem; padding:.8rem; }
    .inv-list .inv-card { border:1px solid #e8ded7; border-radius:.65rem; padding:.7rem; min-width:0; }
    .inv-list .inv-card-head { display:flex; justify-content:space-between; align-items:start; gap:.6rem; }
    .inv-list .inv-card-name { display:flex; gap:.65rem; min-width:0; }
    .inv-list .inv-card-name > div { min-width:0; }
    .inv-list .inv-card-metrics { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:.5rem; margin:.8rem 0; }
    .inv-list .inv-card-metrics > div { min-width:0; overflow-wrap:anywhere; font-size:.8rem; }
    .inv-list .inv-card-metrics strong { display:block; font-size:.9rem; }
    .inv-list .inv-manage { width:100%; }
}
</style>
<div class="inv-list">
    <div class="inv-heading">
        <div><h1>Inventario</h1><p class="inv-subtitle">Ingredientes y productos de venta directa</p></div>
        <a class="inv-movements" href="{{ route('inventory.movements') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>Ver movimientos</a>
    </div>
    <div class="inv-search inv-search-top"><div><label class="inv-search-label" for="inventory-search">Buscar en inventario</label><div class="inv-search-field"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg><input class="inv-input" id="inventory-search" type="search" name="search" form="inventory-filters" value="{{ $search }}" placeholder="Buscar producto o ingrediente..."><button class="inv-clear" type="button" aria-label="Limpiar búsqueda" hidden>×</button></div><div class="inv-loading" role="status" aria-live="polite"></div></div><noscript><button type="submit" class="inv-submit" form="inventory-filters">Buscar</button></noscript></div>
    <section class="inv-summary" aria-label="Resumen de inventario">
        <div class="inv-stat"><span class="inv-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2 3 6.5v11L12 22l9-4.5v-11L12 2Z M3 6.5 12 11l9-4.5 M12 11v11"/></svg></span><div><p><span class="inv-desktop-label">Artículos controlados</span><span class="inv-mobile-label">Artículos</span></p><strong>{{ $summary->total }}</strong><p class="inv-muted">{{ $summary->ingredients ?? 0 }} ingredientes · {{ $summary->direct_sales ?? 0 }} venta directa</p></div></div>
        <div class="inv-stat"><span class="inv-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><ellipse cx="12" cy="5" rx="7" ry="3"/><path d="M5 5v5c0 1.7 3.1 3 7 3s7-1.3 7-3V5 M5 10v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5 M5 15v4c0 1.7 3.1 3 7 3s7-1.3 7-3v-4"/></svg></span><div><p><span class="inv-desktop-label">Valor registrado</span><span class="inv-mobile-label">Valor</span></p><strong>{{ \App\Support\UiFormatter::money($totalValue) }}</strong><p class="inv-muted">Según costo promedio actual</p></div></div>
    </section>
    <form method="GET" action="{{ route('inventory.index') }}" id="inventory-filters" class="inv-layout">
        <aside class="inv-filter" aria-label="Filtros de inventario">
            <h2>Filtrar inventario</h2>
            <fieldset aria-label="Tipo y estado"><legend class="inv-search-label">Tipo y estado</legend><div class="inv-filter-options">
                @foreach (['all' => ['Todos', $summary->total], 'ingredients' => ['Ingredientes', $summary->ingredients ?? 0], 'direct' => ['Venta directa', $summary->direct_sales ?? 0], 'out' => ['Agotados', $summary->out_count ?? 0]] as $key => [$label, $count])
                    <label class="inv-filter-option"><input type="radio" name="filter" value="{{ $key }}" @checked($filter === $key)><span>{{ $label }}</span><span class="inv-count">{{ $count }}</span></label>
                @endforeach
            </div></fieldset>
            <details class="inv-more" open><summary>Filtros y orden</summary><div class="inv-filter-controls"><div><label for="inventory-sort">Ordenar por</label><select class="inv-input" id="inventory-sort" name="sort"><option value="name_asc" @selected($sort === 'name_asc')>Nombre A–Z</option><option value="name_desc" @selected($sort === 'name_desc')>Nombre Z–A</option><option value="quantity_desc" @selected($sort === 'quantity_desc')>Mayor cantidad</option><option value="quantity_asc" @selected($sort === 'quantity_asc')>Menor cantidad</option></select></div>
            <div><label for="inventory-per-page">Artículos por página</label><select class="inv-input" id="inventory-per-page" name="per_page">@foreach ([10, 20, 50] as $size)<option value="{{ $size }}" @selected($perPage === $size)>{{ $size }} por página</option>@endforeach</select></div>
            <p class="inv-muted">Las cantidades se ordenan dentro de cada unidad de control.</p>
            <noscript><button type="submit" class="inv-submit">Aplicar filtros</button></noscript>
            </div></details>
        </aside>
        <div class="inv-content">
            <div class="inv-table-wrap"><table><thead><tr><th>Artículo</th><th>Disponible</th><th>Estado</th><th>Costo promedio</th><th>Valor físico</th><th>Próximo vencimiento</th><th></th></tr></thead><tbody>
                @forelse ($items as $item)
                    @php($statusClass = $item->stock_status === \App\Enums\InventoryStockStatus::Normal ? 'inv-normal' : ($item->stock_status === \App\Enums\InventoryStockStatus::Low ? 'inv-low' : 'inv-out'))
                    <tr><td><p class="inv-name">{{ $item->name }}</p><p class="inv-muted">{{ $item->ingredient_id ? 'Ingrediente' : 'Venta directa' }} · {{ $item->unit->name }}</p></td><td><strong>{{ \App\Support\UiFormatter::quantity($item->available_quantity, $item->unit->symbol) }}</strong><p class="inv-muted">Físico: {{ \App\Support\UiFormatter::quantity($item->physical_quantity, $item->unit->symbol) }}</p></td><td><span class="inv-status {{ $statusClass }}">{{ \App\Support\UiFormatter::stockStatus($item->stock_status) }}</span></td><td>{{ \App\Support\UiFormatter::money($item->display_average_cost) }}</td><td>{{ \App\Support\UiFormatter::money($item->display_value) }}</td><td>@if ($item->nextExpiringBatch){{ \App\Support\UiFormatter::date($item->nextExpiringBatch->expires_at) }}<p class="inv-muted">{{ \App\Support\UiFormatter::batchStatus($item->expiration_status) }}</p>@else<span class="inv-muted">Sin caducidad</span>@endif</td><td><a class="inv-manage" href="{{ route('inventory.show', $item->ulid) }}">Gestionar <span class="sr-only">{{ $item->name }}</span></a></td></tr>
                @empty<tr><td colspan="7"><div class="inv-empty">No se encontraron productos.</div></td></tr>@endforelse
            </tbody></table></div>
            <div class="inv-cards">
                @forelse ($items as $item)
                    @php($statusClass = $item->stock_status === \App\Enums\InventoryStockStatus::Normal ? 'inv-normal' : ($item->stock_status === \App\Enums\InventoryStockStatus::Low ? 'inv-low' : 'inv-out'))
                    <article class="inv-card"><div class="inv-card-head"><div class="inv-card-name"><span class="inv-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2 3 6.5v11L12 22l9-4.5v-11L12 2Z M3 6.5 12 11l9-4.5 M12 11v11"/></svg></span><div><h3 class="inv-name">{{ $item->name }}</h3><p class="inv-muted">{{ $item->ingredient_id ? 'Ingrediente' : 'Venta directa' }}</p></div></div><span class="inv-status {{ $statusClass }}">{{ \App\Support\UiFormatter::stockStatus($item->stock_status) }}</span></div>
                    <div class="inv-card-metrics"><div><span class="inv-muted">Disponible</span><strong>{{ \App\Support\UiFormatter::quantity($item->available_quantity, $item->unit->symbol) }}</strong></div><div><span class="inv-muted">Costo promedio</span><strong>{{ \App\Support\UiFormatter::money($item->display_average_cost) }}</strong></div><div><span class="inv-muted">Valor físico</span><strong>{{ \App\Support\UiFormatter::money($item->display_value) }}</strong></div></div>
                    @if ($item->nextExpiringBatch)<p class="inv-muted">Próximo vencimiento: {{ \App\Support\UiFormatter::date($item->nextExpiringBatch->expires_at) }} · {{ \App\Support\UiFormatter::batchStatus($item->expiration_status) }}</p>@endif
                    <a class="inv-manage" href="{{ route('inventory.show', $item->ulid) }}">Gestionar <span class="sr-only">{{ $item->name }}</span></a></article>
                @empty<div class="inv-empty">No se encontraron productos.</div>@endforelse
            </div>
            <div class="inv-footer"><p>@if ($items->count()) Mostrando {{ $items->firstItem() }}–{{ $items->lastItem() }} de {{ $items->total() }} artículos @elseif ($items->total()) Sin artículos en esta página · {{ $items->total() }} resultados @else 0 artículos @endif</p><nav class="inv-pagination" aria-label="Paginación de inventario">@if ($items->onFirstPage())<span aria-disabled="true">Anterior</span>@else<a href="{{ $items->previousPageUrl() }}">Anterior</a>@endif<span>Página {{ $items->currentPage() }} de {{ max(1, $items->lastPage()) }}</span>@if ($items->hasMorePages())<a href="{{ $items->nextPageUrl() }}">Siguiente</a>@else<span aria-disabled="true">Siguiente</span>@endif</nav></div>
        </div>
    </form>
</div>
<script>
(() => {
    const form = document.getElementById('inventory-filters');
    const search = document.getElementById('inventory-search');
    const clear = document.querySelector('.inv-clear');
    const status = document.querySelector('.inv-loading');
    const more = document.querySelector('.inv-more');
    const mobile = window.matchMedia('(max-width: 767px)');
    let timer;
    let controller;
    let sequence = 0;

    function syncClear() { clear.hidden = !search.value; }
    function requestUrl() {
        const url = new URL(form.action, window.location.href);
        url.search = new URLSearchParams(new FormData(form)).toString();
        return url;
    }
    function invalidate() {
        sequence++;
        clearTimeout(timer);
        if (controller) controller.abort();
    }
    async function load(url, token) {
        controller = new AbortController();
        status.textContent = 'Buscando…';
        form.querySelector('.inv-content').setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, { signal: controller.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok || response.redirected) throw new Error('No se pudo actualizar el inventario.');
            const html = await response.text();
            if (token !== sequence) return;
            const content = new DOMParser().parseFromString(html, 'text/html').querySelector('.inv-content');
            if (!content) throw new Error('No se pudo actualizar el inventario.');
            form.querySelector('.inv-content').replaceWith(content);
            status.textContent = '';
        } catch (error) {
            if (token !== sequence || error.name === 'AbortError') return;
            status.textContent = 'No se pudo actualizar el inventario. Inténtalo de nuevo.';
        } finally {
            if (token === sequence) form.querySelector('.inv-content').removeAttribute('aria-busy');
        }
    }
    function update(delay = 0) {
        invalidate();
        syncClear();
        const url = requestUrl();
        window.history.replaceState(null, '', url);
        status.textContent = 'Buscando…';
        const token = sequence;
        timer = setTimeout(() => load(url, token), delay);
    }
    search.addEventListener('input', () => update(300));
    clear.addEventListener('click', () => { search.value = ''; search.focus(); update(); });
    form.addEventListener('change', event => {
        if (event.target.matches('input[name="filter"], select')) {
            if (mobile.matches && event.target.matches('select')) more.open = false;
            update();
        }
    });
    form.addEventListener('submit', event => { event.preventDefault(); update(); });
    form.addEventListener('click', event => {
        const link = event.target.closest('.inv-pagination a');
        if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        invalidate();
        const url = requestUrl();
        url.searchParams.set('page', new URL(link.href, window.location.href).searchParams.get('page') || '1');
        window.history.pushState(null, '', url);
        load(url, sequence);
    });
    window.addEventListener('popstate', () => {
        const params = new URL(window.location.href).searchParams;
        search.value = params.get('search') || '';
        const filter = params.get('filter') || 'all';
        form.querySelectorAll('input[name="filter"]').forEach(input => { input.checked = input.value === filter; });
        document.getElementById('inventory-sort').value = params.get('sort') || 'name_asc';
        document.getElementById('inventory-per-page').value = params.get('per_page') || '10';
        syncClear();
        invalidate();
        load(new URL(window.location.href), sequence);
    });
    function adjustMore() { more.open = !mobile.matches; }
    mobile.addEventListener('change', adjustMore);
    adjustMore();
    syncClear();
})();
</script>
@endsection
