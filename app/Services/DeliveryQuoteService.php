<?php

namespace App\Services;

use App\Models\Branch;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class DeliveryQuoteService
{
    public function __construct(private readonly DeliveryCoverageService $coverage, private readonly DeliveryRouteService $routes) {}

    public static function priceForRoute(float $metres): ?string
    {
        if (! is_finite($metres) || $metres <= 0) {
            throw new DomainException('La distancia de ruta no es válida.');
        }
        foreach ([2000 => '10.00', 3000 => '12.00', 4000 => '15.00', 5000 => '18.00', 6000 => '20.00', 8000 => '25.00', 10000 => '30.00', 12000 => '35.00', 14000 => '40.00'] as $limit => $price) {
            if ($metres <= $limit) {
                return $price;
            }
        }

        return null;
    }

    public function create(Branch $branch, mixed $latitude, mixed $longitude): array
    {
        $lat = number_format((float) $latitude, 7, '.', '');
        $lon = number_format((float) $longitude, 7, '.', '');
        // Validate the original input before using the same precision that is persisted.
        $this->coverage->calculate($branch, $latitude, $longitude);
        $radial = $this->coverage->calculate($branch, $lat, $lon);
        $origin = $this->coverage->origin($branch);
        if ((float) $origin['free_radius_m'] !== 800.0) {
            throw new DomainException('La cobertura de delivery no está configurada correctamente.');
        }
        $distance = null;
        $price = '0.00';
        if ($radial['coverage'] !== 'free') {
            // Store at millimetre precision without moving a route into a cheaper bracket.
            $distance = ceil($this->routes->distanceMetres($origin['latitude'], $origin['longitude'], $lat, $lon) * 1000) / 1000;
            $price = self::priceForRoute($distance);
            if ($price === null) {
                return ['coverage' => 'consult', 'distance_m' => $radial['distance_m'], 'route_distance_m' => $distance, 'amount' => null];
            }
        }
        $quote = [
            'company_id' => (int) $branch->company_id, 'branch_id' => (int) $branch->id,
            'latitude' => $lat, 'longitude' => $lon,
            'origin_latitude' => $origin['latitude'], 'origin_longitude' => $origin['longitude'],
            'distance_m' => $radial['distance_m'], 'route_distance_m' => $distance,
            'coverage' => $distance === null ? 'free' : 'paid', 'amount' => $price,
            'provider' => $distance === null ? 'haversine' : 'geoapify',
            'tariff_version' => 'delivery-2026-1', 'expires_at' => now()->addMinutes(10)->timestamp,
        ];

        return $quote + ['token' => Crypt::encryptString(json_encode($quote, JSON_THROW_ON_ERROR))];
    }

    public function validate(Branch $branch, mixed $latitude, mixed $longitude, string $token): array
    {
        try {
            $quote = json_decode(Crypt::decryptString($token), true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new DomainException('La cotización no es válida.');
        }
        $origin = $this->coverage->origin($branch);
        $this->coverage->calculate($branch, $latitude, $longitude);
        $radial = $this->coverage->calculate($branch, number_format((float) $latitude, 7, '.', ''), number_format((float) $longitude, 7, '.', ''));
        if (! is_array($quote) || ($quote['company_id'] ?? null) !== (int) $branch->company_id
            || ($quote['branch_id'] ?? null) !== (int) $branch->id
            || ($quote['latitude'] ?? null) !== number_format((float) $latitude, 7, '.', '')
            || ($quote['longitude'] ?? null) !== number_format((float) $longitude, 7, '.', '')
            || ($quote['origin_latitude'] ?? null) !== $origin['latitude'] || ($quote['origin_longitude'] ?? null) !== $origin['longitude']
            || (float) $origin['free_radius_m'] !== 800.0 || ($quote['tariff_version'] ?? null) !== 'delivery-2026-1'
            || ! is_int($quote['expires_at'] ?? null) || $quote['expires_at'] <= now()->timestamp
            || ($quote['coverage'] ?? null) !== ($radial['coverage'] === 'free' ? 'free' : 'paid')) {
            throw new DomainException('La cotización venció o la ubicación cambió. Vuelve a cotizar.');
        }
        if ($quote['coverage'] === 'free') {
            if (($quote['amount'] ?? null) !== '0.00' || ($quote['route_distance_m'] ?? null) !== null) {
                throw new DomainException('La cotización no es válida.');
            }
        } elseif (! is_numeric($quote['route_distance_m'] ?? null)
            || self::priceForRoute((float) $quote['route_distance_m']) !== ($quote['amount'] ?? null)) {
            throw new DomainException('La cotización no es válida.');
        }

        return $quote;
    }
}
