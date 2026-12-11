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
            data-whatsapp-url="{{ route('storefront.confirmation.whatsapp') }}"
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

                <div class="qr-whatsapp-notice qr-whatsapp-notice--cta">
                    <div class="qr-whatsapp-notice-head">
                        <span class="qr-whatsapp-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor">
                                <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm5.82 14.01c-.24.68-1.41 1.3-1.97 1.38-.51.08-1.15.11-1.86-.12-.43-.14-.98-.32-1.69-.63-2.98-1.29-4.93-4.29-5.08-4.49-.15-.2-1.21-1.61-1.21-3.07 0-1.46.77-2.18 1.04-2.48.27-.3.6-.37.8-.37.2 0 .4 0 .57.01.18.01.43-.07.67.51.24.59.83 2.03.9 2.18.07.15.12.32.02.52-.1.2-.15.32-.3.49-.15.17-.31.38-.45.51-.15.15-.3.31-.13.6.17.3.77 1.27 1.65 2.06 1.13 1.01 2.09 1.32 2.39 1.47.3.15.47.12.65-.08.17-.2.75-.87.95-1.17.2-.3.4-.25.67-.15.27.1 1.74.82 2.04.97.3.15.5.22.57.35.07.12.07.72-.17 1.4Z"/>
                            </svg>
                        </span>
                        <p>¿Necesitas coordinar algún detalle de tu pedido? Comunícate directamente con nosotros por WhatsApp.</p>
                    </div>
                    <a class="qr-whatsapp-contact-btn" data-confirmed-whatsapp-btn target="_blank" rel="noopener noreferrer" hidden>
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true">
                            <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm5.82 14.01c-.24.68-1.41 1.3-1.97 1.38-.51.08-1.15.11-1.86-.12-.43-.14-.98-.32-1.69-.63-2.98-1.29-4.93-4.29-5.08-4.49-.15-.2-1.21-1.61-1.21-3.07 0-1.46.77-2.18 1.04-2.48.27-.3.6-.37.8-.37.2 0 .4 0 .57.01.18.01.43-.07.67.51.24.59.83 2.03.9 2.18.07.15.12.32.02.52-.1.2-.15.32-.3.49-.15.17-.31.38-.45.51-.15.15-.3.31-.13.6.17.3.77 1.27 1.65 2.06 1.13 1.01 2.09 1.32 2.39 1.47.3.15.47.12.65-.08.17-.2.75-.87.95-1.17.2-.3.4-.25.67-.15.27.1 1.74.82 2.04.97.3.15.5.22.57.35.07.12.07.72-.17 1.4Z"/>
                        </svg>
                        <span>Contactar a la pizzería</span>
                    </a>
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
