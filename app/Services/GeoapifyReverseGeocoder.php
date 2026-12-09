<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class GeoapifyReverseGeocoder
{
    public function reverse(float $latitude, float $longitude): ?string
    {
        $key = config('storefront.delivery.routing.api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('No se pudo obtener la direcci?n aproximada.');
        }

        try {
            $response = Http::connectTimeout(3)->timeout(4)->acceptJson()
                ->get('https://api.geoapify.com/v1/geocode/reverse', [
                    'lat' => $latitude, 'lon' => $longitude, 'lang' => 'es',
                    'format' => 'json', 'limit' => 1, 'apiKey' => $key,
                ]);
            if (! $response->successful()) {
                throw new RuntimeException('Proveedor no disponible.');
            }
            $address = $response->json('results.0.formatted');
            if (! is_string($address)) {
                return null;
            }
            $address = trim($address);

            return $address === '' ? null : mb_substr($address, 0, 300);
        } catch (Throwable) {
            // Do not propagate provider errors: URLs may include the API key.
            throw new RuntimeException('No se pudo obtener la direcci?n aproximada.');
        }
    }
}
