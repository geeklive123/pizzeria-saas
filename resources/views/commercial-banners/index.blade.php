@extends('layouts.app')
@section('title', 'Banners de la tienda')
@section('heading', 'Banners de la tienda')
@section('content')
<div class="page-heading"><div><h1>Banners de la tienda</h1><p>Contenido comercial de la empresa activa.</p></div>@can('create', \App\Models\CommercialBanner::class)<a class="btn-primary" href="{{ route('commercial-banners.create') }}">Nuevo banner</a>@endcan</div>
<div class="card"><div class="table-wrap"><table><thead><tr><th>Orden</th><th>Contenido</th><th>Ubicación</th><th>Vigencia</th><th>Estado</th><th></th></tr></thead><tbody>
@forelse($banners as $banner)
<tr><td>{{ $banner->sort_order }}</td><td>{{ $banner->title ?: $banner->media_alt }} ({{ $banner->media_type === 'video' ? 'Video' : 'Imagen' }})</td><td>{{ $banner->placement === 'home' ? 'Inicio' : ($banner->placement === 'promotions' ? 'Promociones' : ($banner->category?->name ?? 'Categoría no disponible')) }}</td><td>{{ $banner->starts_at?->timezone(config('reports.timezone', 'America/La_Paz'))->format('d/m/Y H:i') ?? 'Sin inicio' }} – {{ $banner->ends_at?->timezone(config('reports.timezone', 'America/La_Paz'))->format('d/m/Y H:i') ?? 'Sin fin' }}</td><td>{{ $banner->is_active ? 'Activo' : 'Inactivo' }}</td><td><div class="flex gap-2">@can('update', $banner)<a class="btn-secondary" href="{{ route('commercial-banners.edit', $banner->ulid) }}">Editar</a><form method="POST" action="{{ route('commercial-banners.toggle', $banner->ulid) }}">@csrf<button class="btn-secondary">{{ $banner->is_active ? 'Desactivar' : 'Activar' }}</button></form>@endcan @can('delete', $banner)<form method="POST" action="{{ route('commercial-banners.destroy', $banner->ulid) }}" onsubmit="return confirm('¿Eliminar este banner?')">@csrf @method('DELETE')<button class="btn-secondary">Eliminar</button></form>@endcan</div></td></tr>
@empty<tr><td colspan="6">No hay banners configurados.</td></tr>@endforelse
</tbody></table></div>@if($banners->hasPages())<div class="border-t p-4">{{ $banners->links() }}</div>@endif</div>
@endsection
