<?php

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Server-side route lookup. No public demo server is used. */
class DeliveryRouteService
{
    public function distanceMetres(string $originLat, string $originLon, string $lat, string $lon): float
    {
        $key = config('storefront.delivery.routing.api_key');
        if (config('storefront.delivery.routing.provider') !== 'geoapify' || ! is_string($key) || trim($key) === '') {
            throw new DomainException('La cotización de delivery no está disponible.');
        }

        $type = config('storefront.delivery.routing.type', 'short');
        if (! is_string($type) || trim($type) === '') {
            $type = 'short';
        }

        try {
            $response = Http::connectTimeout(3)->timeout(6)->acceptJson()->get('https://api.geoapify.com/v1/routing', [
                'waypoints' => $originLat.','.$originLon.'|'.$lat.','.$lon,
                'mode' => config('storefront.delivery.routing.mode', 'drive'),
                'type' => $type,
                'apiKey' => $key,
            ]);
            $distance = $response->successful() ? $response->json('features.0.properties.distance') : null;
        } catch (Throwable) {
            throw new DomainException('La cotización de delivery no está disponible.');
        }

        if (! is_numeric($distance) || ! is_finite((float) $distance) || (float) $distance < 0) {
            throw new DomainException('No se encontró una ruta de delivery válida.');
        }

        return (float) $distance;
    }
}
