@extends('layouts.storefront')

@section('title', 'Pedido confirmado')
@section('page', 'confirmation')

@section('content')
<section class="checkout-page qr-confirmation-page">
    <div class="shell qr-confirmation-shell">
        <section
            class="qr-confirmation-stage"
            data-final-confirmation
            data-confirmation-state="verifying"
            data-status-url="{{ route('storefront.preparation.qr.status') }}"
        >
            {{-- Estado inicial mientras el servidor verifica la confirmación real del pago --}}
            <div class="payment-modal qr-modal-card qr-final-verifying-view" data-final-verifying-view>
                <div class="qr-verify-spinner-wrap" aria-hidden="true">
                    <span class="qr-verify-ring"></span>
                    <span class="qr-verify-card-icon">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="2" y="5" width="20" height="14" rx="2.5"/>
                            <path d="M2 10h20M6 15h4"/>
                        </svg>
                    </span>
                </div>

                <h1 class="qr-verify-title">Verificando tu pago</h1>
                <p class="qr-verify-lead" data-final-status role="status">Estamos verificando tu pago con el banco.</p>

                <div class="qr-keep-open-notice" role="note">
                    <span class="qr-keep-open-icon" aria-hidden="true">ⓘ</span>
                    <p>Mantén esta pantalla abierta hasta que confirmemos tu pago. Si ya realizaste el pago y todavía no aparece confirmado, no vuelvas a pagar.</p>
                </div>
            </div>

            {{-- ESTADO 03: ¡Pedido confirmado! (visible únicamente tras confirmación válida del servidor) --}}
            <div class="payment-modal qr-modal-card is-confirmed-card qr-final-confirmed-view" data-final-confirmed-view hidden>
                <a class="payment-close qr-modal-close" href="{{ route('storefront.home') }}" aria-label="Volver a la tienda">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M18 6 6 18M6 6l12 12"/>
                    </svg>
                </a>

                <div class="qr-confirmed-hero" aria-hidden="true">
                    <span class="qr-confirmed-rays is-left"><i></i><i></i><i></i></span>
                    <span class="qr-confirmed-badge">
                        <svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M5 12.5l4.5 4.5L19 7.5"/>
                        </svg>
                    </span>
                    <span class="qr-confirmed-rays is-right"><i></i><i></i><i></i></span>
                </div>

                <h2 class="qr-confirmed-title">¡Pedido confirmado!</h2>
                <p class="qr-confirmed-subtitle">Tu pago fue recibido correctamente.</p>

                <div class="qr-confirmed-summary">
                    <div class="qr-confirmed-row">
                        <span class="qr-confirmed-row-label">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M6 3h12a1 1 0 0 1 1 1v17l-3-2-3 2-3-2-3 2-3-2V4a1 1 0 0 1 1-1Z"/>
                                <path d="M9 8h6M9 12h6"/>
                            </svg>
                            <span>Pedido N.°</span>
                        </span>
                        <strong data-final-order-clean>—</strong>
                    </div>

                    <div class="qr-confirmed-row">
                        <span class="qr-confirmed-row-label">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="2" y="5" width="20" height="14" rx="2.5"/>
                                <path d="M2 10h20M6 15h4"/>
                            </svg>
                            <span>Total pagado</span>
                        </span>
                        <strong data-final-amount-clean>—</strong>
                    </div>

                    <div class="qr-confirmed-row">
                        <span class="qr-confirmed-row-label">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="6.5" cy="17.5" r="2.5"/>
                                <circle cx="17.5" cy="17.5" r="2.5"/>
                                <path d="M9 17.5h6M14 7h3l2.5 5.5v5H19M4 17.5H3v-4a2 2 0 0 1 2-2h6l2-4.5h3"/>
                            </svg>
                            <span>Entrega</span>
                        </span>
                        <strong data-final-mode-clean>—</strong>
                    </div>
                </div>

                <details class="qr-confirmed-items-details">
                    <summary>Ver productos del pedido</summary>
                    <ul class="qr-confirmed-items-list" data-final-items></ul>
                </details>

                <p class="sr-only" data-final-order></p>
                <p class="sr-only" data-final-amount></p>
                <p class="sr-only" data-final-mode></p>
                <p class="sr-only" data-final-next></p>

                <div class="qr-whatsapp-notice">
                    <span class="qr-whatsapp-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.95" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20.5 11.8a8.5 8.5 0 0 1-12.6 7.4L3.5 20.5l1.4-4.2a8.5 8.5 0 1 1 15.6-4.5Z"/>
                            <path d="M9.5 9.2c.2-.5.4-.5.7-.5h.5c.2 0 .4.1.5.4l.7 1.6c.1.2.1.4 0 .6l-.4.5c-.2.2-.2.3 0 .6.4.7 1.1 1.4 2 1.8.3.1.4.1.6-.1l.6-.7c.2-.2.4-.2.6-.1l1.5.7c.3.1.4.3.4.5 0 .6-.4 1.3-1 1.6-.6.3-1.4.4-2.6-.1-1.9-.7-3.4-2.3-4.1-4-.5-1.1-.4-2.1 0-2.8Z"/>
                        </svg>
                    </span>
                    <p>Si necesitamos coordinar algún detalle de tu pedido, nos pondremos en contacto contigo mediante el número de WhatsApp que registraste.</p>
                </div>

                <a class="qr-confirmed-cta" href="{{ route('storefront.home') }}">
                    <span>Seguir comprando</span>
                    <span aria-hidden="true">→</span>
                </a>
            </div>

            {{-- Estado de resguardo cuando la verificación no puede confirmarse en el navegador --}}
            <div class="payment-modal qr-modal-card qr-final-error-view" data-final-error-view hidden>
                <div class="qr-incident-icon-wrap" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="9"/>
                        <path d="M12 8v4.5M12 16h.01"/>
                    </svg>
                </div>

                <h2 class="qr-incident-title">Verificación pendiente</h2>
                <p class="qr-incident-lead" data-final-error-message></p>

                <div class="qr-keep-open-notice is-amber" role="note">
                    <span class="qr-keep-open-icon" aria-hidden="true">ⓘ</span>
                    <p>No vuelvas a realizar el pago. Recarga esta página o consulta con el restaurante para verificar tu pedido.</p>
                </div>

                <a class="qr-confirmed-cta" href="{{ route('storefront.home') }}">
                    <span>Volver a la tienda</span>
                    <span aria-hidden="true">→</span>
                </a>
            </div>
        </section>
    </div>
</section>
@endsection
