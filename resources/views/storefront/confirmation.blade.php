@extends('layouts.storefront')

@section('title', 'Confirmación del pedido')
@section('page', 'confirmation')

@section('content')
<section class="checkout-page">
    <div class="shell">
        <section class="checkout-card" data-final-confirmation data-status-url="{{ route('storefront.preparation.qr.status') }}">
            <h1>Confirmación de tu pedido</h1>
            <p data-final-status role="status">Verificando el pago y el pedido…</p>
            <p data-final-order></p>
            <p data-final-amount></p>
            <p data-final-mode></p>
            <ul data-final-items></ul>
            <p data-final-next></p>
            <a class="button button-primary" href="{{ route('storefront.menu') }}">Volver al menú</a>
        </section>
    </div>
</section>
@endsection
