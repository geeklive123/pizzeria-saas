@extends('layouts.app')
@section('title', 'Configuración')
@section('heading', 'Configuración')
@section('content')
<div class="page-heading"><div><h1>Configuración</h1><p>Datos de la empresa, sucursal e impresoras de la sede activa.</p></div></div>
<form method="POST" action="{{ route('settings.update') }}" class="space-y-6">@csrf @method('PUT')
<section class="card p-5 sm:p-7"><h2 class="card-title">Empresa</h2><div class="form-grid mt-5"><div><label class="label">Nombre comercial</label><input class="input" name="company[name]" value="{{ old('company.name',$company->name) }}" required></div><div><label class="label">Razón social</label><input class="input" name="company[legal_name]" value="{{ old('company.legal_name',$company->legal_name) }}"></div><div><label class="label">NIT</label><input class="input" name="company[tax_id]" value="{{ old('company.tax_id',$company->tax_id) }}"></div><div><label class="label">Teléfono</label><input class="input" name="company[phone]" value="{{ old('company.phone',$company->phone) }}"></div><div class="sm:col-span-2"><label class="label">Correo</label><input class="input" type="email" name="company[email]" value="{{ old('company.email',$company->email) }}"></div></div></section>
<section class="card p-5 sm:p-7"><h2 class="card-title">Sucursal: {{ $branch->name }}</h2><div class="form-grid mt-5"><div><label class="label">Nombre</label><input class="input" name="branch[name]" value="{{ old('branch.name',$branch->name) }}" required></div><div><label class="label">Teléfono</label><input class="input" name="branch[phone]" value="{{ old('branch.phone',$branch->phone) }}"></div><div class="sm:col-span-2"><label class="label">Dirección</label><textarea class="input min-h-24" name="branch[address]">{{ old('branch.address',$branch->address) }}</textarea></div></div></section>
<section class="card p-5 sm:p-7">
    <h2 class="card-title">Impresoras</h2>
    <p class="card-subtitle">Configuración lógica por sucursal. El nombre físico final se resuelve en el agente Windows y el puerto USB no se almacena.</p>
    <div class="mt-5 grid gap-3 sm:grid-cols-5">
        <div class="rounded-xl bg-stone-100 p-4"><p class="text-xs text-stone-500">Agente</p><strong>{{ $printAgentOnline ? 'En línea' : 'Fuera de línea' }}</strong></div>
        <div class="rounded-xl bg-stone-100 p-4"><p class="text-xs text-stone-500">Último contacto</p><strong class="text-sm">{{ $printAgent?->last_seen_at ? \App\Support\UiFormatter::date($printAgent->last_seen_at, true) : 'Sin contacto' }}</strong></div>
        <div class="rounded-xl bg-stone-100 p-4"><p class="text-xs text-stone-500">Última impresión</p><strong class="text-sm">{{ $printAgent?->last_printed_at ? \App\Support\UiFormatter::date($printAgent->last_printed_at, true) : 'Sin impresiones' }}</strong></div>
        <div class="rounded-xl bg-amber-50 p-4 text-amber-900"><p class="text-xs">Pendientes</p><strong>{{ $printStats['pending'] }}</strong></div>
        <div class="rounded-xl bg-red-50 p-4 text-red-900"><p class="text-xs">Con error</p><strong>{{ $printStats['failed'] }}</strong></div>
    </div>
    <div class="mt-5 grid gap-5 lg:grid-cols-2">
        @foreach ([['key' => 'kitchen', 'title' => 'Cocina', 'setting' => $kitchenPrinter], ['key' => 'customer_ticket', 'title' => 'Ticket cliente/caja', 'setting' => $ticketPrinter]] as $printer)
            <div class="rounded-2xl border border-stone-200 p-5">
                <h3 class="font-semibold">{{ $printer['title'] }}</h3>
                <label class="mt-4 block"><span class="label">Nombre de impresora Windows</span><input class="input" name="printers[{{ $printer['key'] }}][windows_printer_name]" value="{{ old('printers.'.$printer['key'].'.windows_printer_name', $printer['setting']->windows_printer_name) }}" required></label>
                <div class="mt-4 flex flex-wrap gap-5 text-sm">
                    <label class="flex items-center gap-2"><input type="checkbox" name="printers[{{ $printer['key'] }}][is_active]" value="1" @checked(old('printers.'.$printer['key'].'.is_active', $printer['setting']->is_active))> Activa</label>
                    @if ($printer['key'] === 'kitchen')
                        <label class="flex items-center gap-2"><input type="checkbox" name="printers[kitchen][auto_print]" value="1" @checked(old('printers.kitchen.auto_print', $kitchenPrinter->auto_print))> Imprimir automáticamente al enviar a cocina</label>
                    @endif
                </div>
                <div class="mt-4 grid grid-cols-2 gap-3">
                    <label><span class="label">Copias</span><input class="input" type="number" min="1" max="5" name="printers[{{ $printer['key'] }}][copies]" value="{{ old('printers.'.$printer['key'].'.copies', $printer['setting']->copies) }}" required></label>
                    <label><span class="label">Ancho</span><input class="input" value="80 mm" disabled></label>
                </div>
                @if ($printer['setting']->exists)
                    <button class="btn-secondary mt-4" type="submit" form="printer-test-{{ $printer['key'] }}">Imprimir prueba</button>
                @else
                    <p class="mt-4 text-xs text-stone-500">Guarda la configuración antes de imprimir una prueba.</p>
                @endif
            </div>
        @endforeach
    </div>
</section>
<div class="flex justify-end"><button class="btn-primary">Guardar configuración</button></div></form>
@foreach (['kitchen' => $kitchenPrinter, 'customer_ticket' => $ticketPrinter] as $key => $setting)
    @if ($setting->exists)
        <form id="printer-test-{{ $key }}" method="POST" action="{{ route('settings.printers.test', $key) }}">@csrf</form>
    @endif
@endforeach

@php
    $sf = $storefrontSettings ?? \App\Support\StorefrontFooterData::formValues($company, $branch);
    $sfPreview = $storefrontPreview ?? \App\Support\StorefrontFooterData::forStorefront($company, $branch, request()->getHost());
    $sfDesc = old('commercial_description', $sf['commercial_description']);
    $sfPhone = old('contact_phone', $sf['contact_phone']);
    $sfEmail = old('contact_email', $sf['contact_email']);
    $sfWhatsapp = old('whatsapp_number', $sf['whatsapp_number']);
    $sfWhatsappOn = (bool) old('whatsapp_enabled', $sf['whatsapp_enabled']);
    $sfInstagram = old('instagram_url', $sf['instagram_url']);
    $sfInstagramOn = (bool) old('instagram_enabled', $sf['instagram_enabled']);
    $sfFacebook = old('facebook_url', $sf['facebook_url']);
    $sfFacebookOn = (bool) old('facebook_enabled', $sf['facebook_enabled']);
    $sfTiktok = old('tiktok_url', $sf['tiktok_url']);
    $sfTiktokOn = (bool) old('tiktok_enabled', $sf['tiktok_enabled']);
@endphp

<form method="POST" action="{{ route('settings.storefront.update') }}" class="mt-8 space-y-6" data-storefront-settings-root>
    @csrf
    @method('PUT')

    <section class="card p-5 sm:p-7" id="configuracion-tienda-online">
        <div class="flex flex-col justify-between gap-3 border-b border-stone-100 pb-5 sm:flex-row sm:items-center">
            <div>
                <h2 class="card-title">Configuración de tienda online</h2>
                <p class="card-subtitle">Administra la descripción comercial, canales de contacto y redes sociales públicas de <strong>{{ $company->name }}</strong> ({{ $branch->name }}). Los cambios guardados se reflejan automáticamente en la tienda pública.</p>
            </div>
            <a href="{{ route('storefront.home') }}" target="_blank" rel="noopener noreferrer" class="btn-secondary shrink-0 gap-1.5 text-xs">
                <span>Ver tienda pública</span>
                <span aria-hidden="true">↗</span>
            </a>
        </div>

        <div class="mt-6 grid gap-6 xl:grid-cols-[1.2fr_0.85fr]">
            <div class="space-y-6">
                <div class="rounded-2xl border border-stone-200 bg-stone-50/50 p-4 sm:p-5">
                    <h3 class="text-sm font-semibold text-stone-900">Identidad comercial y contacto</h3>
                    <p class="mt-0.5 text-xs text-stone-500">Los campos vacíos se ocultan automáticamente en el footer público sin mostrar avisos pendientes.</p>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="label" for="sf-commercial-description">Descripción comercial</label>
                            <textarea id="sf-commercial-description" class="input min-h-20" name="commercial_description" maxlength="320" placeholder="Ej. Pizzería artesanal con atención en salón, recojo en local y delivery." data-sf-input="commercial_description">{{ $sfDesc }}</textarea>
                            @error('commercial_description')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                        </div>

                        <div>
                            <label class="label" for="sf-contact-phone">Teléfono de contacto ({{ $branch->name }})</label>
                            <input id="sf-contact-phone" class="input" type="text" name="contact_phone" maxlength="40" value="{{ $sfPhone }}" placeholder="Ej. +591 4 4441234" data-sf-input="contact_phone">
                            @error('contact_phone')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                        </div>

                        <div>
                            <label class="label" for="sf-contact-email">Correo electrónico</label>
                            <input id="sf-contact-email" class="input" type="email" name="contact_email" maxlength="255" value="{{ $sfEmail }}" placeholder="Ej. contacto@restaurante.com" data-sf-input="contact_email">
                            @error('contact_email')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </div>

                <div class="rounded-2xl border border-stone-200 bg-stone-50/50 p-4 sm:p-5">
                    <h3 class="text-sm font-semibold text-stone-900">Redes sociales y WhatsApp</h3>
                    <p class="mt-0.5 text-xs text-stone-500">Activa o desactiva individualmente cada red social. Solo los canales activos y configurados aparecen en la tienda.</p>

                    <div class="mt-4 space-y-3.5">
                        <div class="rounded-xl border border-stone-200 bg-white p-3.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex items-center gap-2.5">
                                    <span class="grid size-8 place-items-center rounded-lg bg-emerald-50 text-emerald-600" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" class="size-4 fill-current"><path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm5.82 14.01c-.24.68-1.41 1.3-1.97 1.38-.51.08-1.15.11-1.86-.12-.43-.14-.98-.32-1.69-.63-2.98-1.29-4.93-4.29-5.08-4.49-.15-.2-1.21-1.61-1.21-3.07 0-1.46.77-2.18 1.04-2.48.27-.3.6-.37.8-.37.2 0 .4 0 .57.01.18.01.43-.07.67.51.24.59.83 2.03.9 2.18.07.15.12.32.02.52-.1.2-.15.32-.3.49-.15.17-.31.38-.45.51-.15.15-.3.31-.13.6.17.3.77 1.27 1.65 2.06 1.13 1.01 2.09 1.32 2.39 1.47.3.15.47.12.65-.08.17-.2.75-.87.95-1.17.2-.3.4-.25.67-.15.27.1 1.74.82 2.04.97.3.15.5.22.57.35.07.12.07.72-.17 1.4Z"/></svg>
                                    </span>
                                    <div>
                                        <label class="text-sm font-semibold text-stone-900" for="sf-whatsapp-number">WhatsApp (con código de país)</label>
                                        <span class="ml-2 rounded-full bg-stone-100 px-2 py-0.5 text-[11px] font-medium text-stone-600" data-sf-status="whatsapp">{{ $sfWhatsappOn ? 'Visible' : 'Oculto' }}</span>
                                    </div>
                                </div>
                                <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-semibold text-stone-700">
                                    <input type="hidden" name="whatsapp_enabled" value="0">
                                    <input type="checkbox" name="whatsapp_enabled" value="1" class="size-4 rounded border-stone-300 text-orange-600" data-sf-toggle="whatsapp" @checked($sfWhatsappOn)>
                                    <span>Activo</span>
                                </label>
                            </div>
                            <input id="sf-whatsapp-number" class="input mt-2.5" type="text" name="whatsapp_number" maxlength="30" value="{{ $sfWhatsapp }}" placeholder="Ej. +591 70701234" data-sf-input="whatsapp_number">
                            @error('whatsapp_number')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                        </div>

                        <div class="rounded-xl border border-stone-200 bg-white p-3.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex items-center gap-2.5">
                                    <span class="grid size-8 place-items-center rounded-lg bg-pink-50 text-pink-600" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" class="size-4 fill-none stroke-current" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="currentColor" stroke="none"/></svg>
                                    </span>
                                    <div>
                                        <label class="text-sm font-semibold text-stone-900" for="sf-instagram-url">Instagram</label>
                                        <span class="ml-2 rounded-full bg-stone-100 px-2 py-0.5 text-[11px] font-medium text-stone-600" data-sf-status="instagram">{{ $sfInstagramOn ? 'Visible' : 'Oculto' }}</span>
                                    </div>
                                </div>
                                <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-semibold text-stone-700">
                                    <input type="hidden" name="instagram_enabled" value="0">
                                    <input type="checkbox" name="instagram_enabled" value="1" class="size-4 rounded border-stone-300 text-orange-600" data-sf-toggle="instagram" @checked($sfInstagramOn)>
                                    <span>Activo</span>
                                </label>
                            </div>
                            <input id="sf-instagram-url" class="input mt-2.5" type="url" name="instagram_url" maxlength="500" value="{{ $sfInstagram }}" placeholder="https://www.instagram.com/tu_pizzeria" data-sf-input="instagram_url">
                            @error('instagram_url')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                        </div>

                        <div class="rounded-xl border border-stone-200 bg-white p-3.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex items-center gap-2.5">
                                    <span class="grid size-8 place-items-center rounded-lg bg-blue-50 text-blue-600" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" class="size-4 fill-current"><path d="M13.5 22v-8.2h2.77l.41-3.2H13.5V8.56c0-.93.26-1.56 1.59-1.56h1.7V4.14A22.9 22.9 0 0 0 14.32 4c-2.45 0-4.12 1.49-4.12 4.24v2.36H7.43v3.2h2.77V22h3.3Z"/></svg>
                                    </span>
                                    <div>
                                        <label class="text-sm font-semibold text-stone-900" for="sf-facebook-url">Facebook</label>
                                        <span class="ml-2 rounded-full bg-stone-100 px-2 py-0.5 text-[11px] font-medium text-stone-600" data-sf-status="facebook">{{ $sfFacebookOn ? 'Visible' : 'Oculto' }}</span>
                                    </div>
                                </div>
                                <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-semibold text-stone-700">
                                    <input type="hidden" name="facebook_enabled" value="0">
                                    <input type="checkbox" name="facebook_enabled" value="1" class="size-4 rounded border-stone-300 text-orange-600" data-sf-toggle="facebook" @checked($sfFacebookOn)>
                                    <span>Activo</span>
                                </label>
                            </div>
                            <input id="sf-facebook-url" class="input mt-2.5" type="url" name="facebook_url" maxlength="500" value="{{ $sfFacebook }}" placeholder="https://www.facebook.com/tu_pizzeria" data-sf-input="facebook_url">
                            @error('facebook_url')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                        </div>

                        <div class="rounded-xl border border-stone-200 bg-white p-3.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex items-center gap-2.5">
                                    <span class="grid size-8 place-items-center rounded-lg bg-stone-900 text-white" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" class="size-4 fill-current"><path d="M16.6 5.82A4.28 4.28 0 0 1 15.54 3h-3.09v12.4a2.59 2.59 0 0 1-2.59 2.5c-1.42 0-2.6-1.16-2.6-2.6 0-1.72 1.66-3.01 3.37-2.48V9.66c-3.45-.46-6.47 2.22-6.47 5.64 0 3.33 2.76 5.7 5.69 5.7 3.14 0 5.69-2.55 5.69-5.7V9.01a7.35 7.35 0 0 0 4.3 1.38V7.3s-1.88.09-3.24-1.48Z"/></svg>
                                    </span>
                                    <div>
                                        <label class="text-sm font-semibold text-stone-900" for="sf-tiktok-url">TikTok</label>
                                        <span class="ml-2 rounded-full bg-stone-100 px-2 py-0.5 text-[11px] font-medium text-stone-600" data-sf-status="tiktok">{{ $sfTiktokOn ? 'Visible' : 'Oculto' }}</span>
                                    </div>
                                </div>
                                <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-semibold text-stone-700">
                                    <input type="hidden" name="tiktok_enabled" value="0">
                                    <input type="checkbox" name="tiktok_enabled" value="1" class="size-4 rounded border-stone-300 text-orange-600" data-sf-toggle="tiktok" @checked($sfTiktokOn)>
                                    <span>Activo</span>
                                </label>
                            </div>
                            <input id="sf-tiktok-url" class="input mt-2.5" type="url" name="tiktok_url" maxlength="500" value="{{ $sfTiktok }}" placeholder="https://www.tiktok.com/@tu_pizzeria" data-sf-input="tiktok_url">
                            @error('tiktok_url')<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </div>
            </div>

            <aside class="flex flex-col justify-between rounded-2xl border border-[#3E2C26] bg-[#1E1613] p-5 text-[#F4EFEA] shadow-sm" aria-label="Vista previa del footer">
                <div class="space-y-4">
                    <div class="flex items-center justify-between border-b border-white/10 pb-3">
                        <span class="text-[11px] font-bold uppercase tracking-[0.14em] text-[#D9F000]">Vista previa · Footer tienda</span>
                        <span class="rounded-full bg-white/10 px-2.5 py-0.5 text-[11px] text-stone-300">{{ $branch->name }}</span>
                    </div>

                    <div class="rounded-xl border border-white/10 bg-[#291D19] p-4">
                        <div class="flex flex-col items-start">
                            <svg viewBox="0 0 84 22" width="54" height="14" class="text-[#E0313A]" aria-hidden="true">
                                <path d="M8 19C17 7 29 3 42 3c13 0 25 4 34 16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
                                <path d="M27 17c4-6 9-9 15-9s11 3 15 9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                <circle cx="42" cy="14.5" r="2.3" fill="currentColor"/>
                            </svg>
                            <p class="mt-1 text-base font-black uppercase tracking-tight text-white">{{ $company->name }}</p>
                            <p class="mt-2 text-xs leading-relaxed text-[#CFC6BF]" data-sf-preview="description" @if($sfDesc === '') hidden @endif>{{ $sfDesc }}</p>
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-1">
                        <div class="rounded-xl border border-white/10 bg-[#291D19] p-3.5">
                            <p class="text-[10px] font-bold uppercase tracking-[0.12em] text-[#D9F000]">Visítanos</p>
                            <p class="mt-1 text-sm font-bold text-white">{{ $branch->name }}</p>
                            @if($sfPreview['branch_address'])
                                <p class="mt-1 text-xs text-[#CFC6BF]">{{ $sfPreview['branch_address'] }}</p>
                            @else
                                <p class="mt-1 text-xs italic text-stone-400">Sin dirección configurada en sucursal</p>
                            @endif
                        </div>

                        <div class="rounded-xl border border-white/10 bg-[#291D19] p-3.5 transition" data-sf-preview="contact-card">
                            <p class="text-[10px] font-bold uppercase tracking-[0.12em] text-[#D9F000]">Pedidos y contacto</p>
                            <div class="mt-1.5 space-y-1 text-xs text-[#EAE2DC]">
                                <p data-sf-preview="phone-row" @if($sfPhone === '') hidden @endif>Tel: <strong class="text-white" data-sf-preview="phone-text">{{ $sfPhone }}</strong></p>
                                <p data-sf-preview="whatsapp-row" @if(!$sfWhatsappOn || $sfWhatsapp === '') hidden @endif>WhatsApp: <strong class="text-white" data-sf-preview="whatsapp-text">{{ $sfWhatsapp }}</strong></p>
                                <p data-sf-preview="email-row" @if($sfEmail === '') hidden @endif>Correo: <strong class="text-white" data-sf-preview="email-text">{{ $sfEmail }}</strong></p>
                                <p class="italic text-stone-400" data-sf-preview="contact-empty" @if($sfPhone !== '' || ($sfWhatsappOn && $sfWhatsapp !== '') || $sfEmail !== '') hidden @endif>Se ocultará en la tienda pública mientras no haya datos activos.</p>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl border border-white/10 bg-[#291D19] p-3.5 transition" data-sf-preview="social-card">
                        <p class="text-[10px] font-bold uppercase tracking-[0.12em] text-[#D9F000]">Síguenos en nuestras redes</p>
                        <div class="mt-2.5 flex flex-wrap gap-2">
                            <span class="inline-flex items-center gap-1.5 rounded-full border border-white/15 bg-white/5 px-3 py-1 text-xs font-semibold text-white" data-sf-preview-pill="instagram" @if(!$sfInstagramOn || $sfInstagram === '') hidden @endif>Instagram</span>
                            <span class="inline-flex items-center gap-1.5 rounded-full border border-white/15 bg-white/5 px-3 py-1 text-xs font-semibold text-white" data-sf-preview-pill="facebook" @if(!$sfFacebookOn || $sfFacebook === '') hidden @endif>Facebook</span>
                            <span class="inline-flex items-center gap-1.5 rounded-full border border-white/15 bg-white/5 px-3 py-1 text-xs font-semibold text-white" data-sf-preview-pill="tiktok" @if(!$sfTiktokOn || $sfTiktok === '') hidden @endif>TikTok</span>
                            <span class="inline-flex items-center gap-1.5 rounded-full border border-white/15 bg-white/5 px-3 py-1 text-xs font-semibold text-white" data-sf-preview-pill="whatsapp" @if(!$sfWhatsappOn || $sfWhatsapp === '') hidden @endif>WhatsApp</span>
                        </div>
                        <p class="mt-2 text-xs italic text-stone-400" data-sf-preview="social-empty">Ninguna red activa: la franja social permanecerá oculta al público.</p>
                    </div>
                </div>

                <div class="mt-5 border-t border-white/10 pt-3 text-[11px] text-stone-400">
                    © {{ now()->year }} {{ $company->name }} · Carta · Promociones · Ubicación
                </div>
            </aside>
        </div>

        <div class="mt-6 flex justify-end border-t border-stone-100 pt-5">
            <button type="submit" class="btn-primary">Guardar configuración de tienda online</button>
        </div>
    </section>
</form>
@endsection
