@extends('layouts.app')
@section('title', $category->exists ? 'Editar categoría' : 'Nueva categoría')
@section('heading', 'Categorías')
@section('content')
<div class='mx-auto max-w-3xl'><div class='page-heading'><div><a class='back-link' href='{{ route('categories.index') }}'>← Volver</a><h1>{{ $category->exists ? 'Editar categoría' : 'Nueva categoría' }}</h1></div></div>
<form class='card space-y-5 p-6' enctype='multipart/form-data' method='POST' action='{{ $category->exists ? route('categories.update', $category->ulid) : route('categories.store') }}'>@csrf @if($category->exists)@method('PUT')@endif
<div><label class='label' for='name'>Nombre</label><input class='input' id='name' name='name' maxlength='255' value='{{ old('name', $category->name) }}' required></div>
<div><label class='label' for='description'>Descripción</label><textarea class='input' id='description' name='description' rows='3'>{{ old('description', $category->description) }}</textarea></div>
<div><label class='label' for='sort_order'>Orden</label><input class='input' id='sort_order' name='sort_order' type='number' min='0' value='{{ old('sort_order', $category->sort_order ?? 0) }}' required><p class='field-help'>Los números menores aparecen primero.</p></div>
<label class='flex items-center gap-3'><input type='checkbox' name='is_active' value='1' @checked(old('is_active', $category->is_active ?? true))><span>Categoría activa</span></label>
<div><label class="label" for="commercial_photo">Fotografía representativa</label>
@if($category->exists && $category->commercial_photo_path)<img src="{{ route('categories.commercial-photo', $category->ulid) }}" alt="{{ $category->name }}" style="max-width:240px;max-height:160px"><label><input type="checkbox" name="remove_commercial_photo" value="1"> Eliminar fotografía actual</label>@endif
<input class="input" type="file" name="commercial_photo" id="commercial_photo" accept="image/jpeg,image/png,image/webp"><p class="field-help">JPG, PNG o WebP, hasta 5 MB. Recomendado: 600 × 400 px.</p>@error('commercial_photo')<p role="alert">{{ $message }}</p>@enderror</div>
<button class='btn-primary'>Guardar categoría</button></form></div>
@endsection
