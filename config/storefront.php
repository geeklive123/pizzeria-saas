<?php

return [
    // Requires the additive POS-link migration; disabled until explicitly enabled.
    'online_pos_conversion_enabled' => env('STOREFRONT_ONLINE_POS_CONVERSION_ENABLED', false),
    'online_configured_pizza_enabled' => env('STOREFRONT_ONLINE_CONFIGURED_PIZZA_ENABLED', false),
    'delivery_payment_preparation_enabled' => env('STOREFRONT_DELIVERY_PAYMENT_PREPARATION_ENABLED', false),
    // Online bank QR remains unavailable until its end-to-end flow is implemented and enabled.
    'online_dynamic_qr_enabled' => env('STOREFRONT_ONLINE_DYNAMIC_QR_ENABLED', false),
    'online_real_bank_enabled' => env('STOREFRONT_ONLINE_REAL_BANK_ENABLED', false),
    'delivery_payment_preparation_minutes' => 15,
    'online_qr_abandonment_minutes' => (int) env('STOREFRONT_ONLINE_QR_ABANDONMENT_MINUTES', 30),
    'delivery' => [
        'routing' => [
            'provider' => env('DELIVERY_ROUTING_PROVIDER', 'geoapify'),
            'api_key' => env('DELIVERY_ROUTING_API_KEY'),
            'mode' => env('DELIVERY_ROUTING_MODE', 'drive'),
            'type' => env('DELIVERY_ROUTING_TYPE', 'short'),
        ],
        'branches' => [
            '1:1' => ['latitude' => env('DELIVERY_LATITUDE', -17.3769946), 'longitude' => env('DELIVERY_LONGITUDE', -66.1771762), 'free_radius_m' => env('DELIVERY_FREE_RADIUS_M', 0)],
        ],
        'tile_url' => env('DELIVERY_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
        'photon_url' => env('DELIVERY_PHOTON_URL', 'https://photon.komoot.io/api/'),
        'photon_reverse_url' => env('DELIVERY_PHOTON_REVERSE_URL', 'https://photon.komoot.io/reverse'),
    ],
    /*
    |--------------------------------------------------------------------------
    | Modo de demostración
    |--------------------------------------------------------------------------
    |
    | Mientras permanezca activo, el servidor valida el carrito y los precios,
    | pero nunca construye ni devuelve enlaces de WhatsApp para enviar pedidos.
    |
    */
    'demo_mode' => env('STOREFRONT_DEMO_MODE', true),

    // The public checkout destination is scoped to the configured storefront.
    'checkout_whatsapp' => [
        'company_id' => 1,
        'branch_id' => 1,
        'number' => '59157718695',
    ],

    /*
    |--------------------------------------------------------------------------
    | Contexto inicial de la tienda pública
    |--------------------------------------------------------------------------
    |
    | La primera tienda usa los registros existentes de Masa & Maña. Cuando
    | existan dominios propios, cada host podrá apuntar a otra empresa/sucursal
    | sin cambiar las rutas ni confiar en identificadores enviados por el cliente.
    |
    */
    'default' => [
        'company_id' => 1,
        'branch_id' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | Información pública de atención
    |--------------------------------------------------------------------------
    |
    | Estos valores permanecen vacíos hasta que el restaurante confirme sus
    | horarios, enlace de mapa y condiciones de delivery. También pueden
    | sobrescribirse dentro de la entrada de un dominio en `domains`.
    |
    */
    'location' => [
        'hours' => [],
        'map_url' => null,
        'delivery_note' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Catálogo visible en la tienda
    |--------------------------------------------------------------------------
    |
    | La lista de categorías es obligatoria y falla de forma cerrada cuando
    | queda vacía. La lista de productos es opcional: vacía permite todos
    | los productos activos dentro de las categorías aprobadas.
    |
    */
    'visibility' => [
        'category_names' => [
            'Pizzas con maña',
            'Las de siempre - con maña',
            'Gaseosas',
            'Jugos naturales',
            'Bebidas alcohólicas',
        ],
        'category_ulids' => [],
        'product_names' => [],
        'product_ulids' => [],
    ],

    'domains' => [
        // 'pedidos.ejemplo.com' => [
        //     'company_id' => 2,
        //     'branch_id' => 4,
        //     'location' => ['hours' => [], 'map_url' => null, 'delivery_note' => null],
        // ],
    ],
];
