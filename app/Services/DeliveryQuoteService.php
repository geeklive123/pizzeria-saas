<?php

namespace App\Services;

use App\Models\Branch;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class DeliveryQuoteService
{
    public const TARIFF_VERSION = 'delivery-2026-2';

    /** @var array<string, array<int, string>> */
    private const TARIFFS = [
        self::TARIFF_VERSION => [
            1000 => '10.00',
            2000 => '12.00',
            3000 => '14.00',
            4000 => '16.00',
            5000 => '18.00',
            6000 => '20.00',
            7000 => '22.00',
            8200 => '24.00',
            9100 => '27.00',
            10300 => '30.00',
            11000 => '33.00',
            12000 => '35.00',
            13000 => '38.00',
            14000 => '40.00',
            15000 => '43.00',
            16000 => '45.00',
            17000 => '48.00',
            18000 => '50.00',
        ],
        'delivery-2026-1' => [
            2000 => '10.00',
            3000 => '12.00',
            4000 => '15.00',
            5000 => '18.00',
            6000 => '20.00',
            8000 => '25.00',
            10000 => '30.00',
            12000 => '35.00',
            14000 => '40.00',
        ],
    ];

    public function __construct(private readonly DeliveryCoverageService $coverage, private readonly DeliveryRouteService $routes) {}

    public static function priceForRoute(float $metres, string $version = self::TARIFF_VERSION): ?string
    {
        if (! is_finite($metres) || $metres < 0 || ($version === 'delivery-2026-1' && $metres <= 0)) {
            throw new DomainException('La distancia de ruta no es válida.');
        }
        $brackets = self::TARIFFS[$version] ?? null;
        if ($brackets === null) {
            return null;
        }
        foreach ($brackets as $limit => $price) {
            if ($metres <= $limit) {
                return $price;
            }
        }

        return null;
    }

    public static function supportsHistoricalVersion(?string $version): bool
    {
        return is_string($version) && isset(self::TARIFFS[$version]);
    }

    public function create(Branch $branch, mixed $latitude, mixed $longitude): array
    {
        $lat = number_format((float) $latitude, 7, '.', '');
        $lon = number_format((float) $longitude, 7, '.', '');
        // Validate the original input before using the same precision that is persisted.
        $this->coverage->calculate($branch, $latitude, $longitude);
        $radial = $this->coverage->calculate($branch, $lat, $lon);
        $origin = $this->coverage->origin($branch);
        // Always price via real street route; radial distance is informational only.
        // Store at millimetre precision without moving a route into a cheaper bracket.
        $distance = ceil($this->routes->distanceMetres($origin['latitude'], $origin['longitude'], $lat, $lon) * 1000) / 1000;
        $price = self::priceForRoute($distance);
        if ($price === null) {
            return ['coverage' => 'consult', 'distance_m' => $radial['distance_m'], 'route_distance_m' => $distance, 'amount' => null];
        }
        $quote = [
            'company_id' => (int) $branch->company_id, 'branch_id' => (int) $branch->id,
            'latitude' => $lat, 'longitude' => $lon,
            'origin_latitude' => $origin['latitude'], 'origin_longitude' => $origin['longitude'],
            'distance_m' => $radial['distance_m'], 'route_distance_m' => $distance,
            'coverage' => 'paid', 'amount' => $price,
            'provider' => 'geoapify',
            'tariff_version' => self::TARIFF_VERSION, 'expires_at' => now()->addMinutes(10)->timestamp,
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
        $this->coverage->calculate($branch, number_format((float) $latitude, 7, '.', ''), number_format((float) $longitude, 7, '.', ''));
        if (! is_array($quote) || ($quote['company_id'] ?? null) !== (int) $branch->company_id
            || ($quote['branch_id'] ?? null) !== (int) $branch->id
            || ($quote['latitude'] ?? null) !== number_format((float) $latitude, 7, '.', '')
            || ($quote['longitude'] ?? null) !== number_format((float) $longitude, 7, '.', '')
            || ($quote['origin_latitude'] ?? null) !== $origin['latitude'] || ($quote['origin_longitude'] ?? null) !== $origin['longitude']
            || ($quote['tariff_version'] ?? null) !== self::TARIFF_VERSION
            || ! is_int($quote['expires_at'] ?? null) || $quote['expires_at'] <= now()->timestamp
            || ($quote['coverage'] ?? null) !== 'paid'
            || ($quote['provider'] ?? null) !== 'geoapify') {
            throw new DomainException('La cotización venció o la ubicación cambió. Vuelve a cotizar.');
        }
        if (! is_numeric($quote['route_distance_m'] ?? null)
            || (float) $quote['route_distance_m'] < 0
            || self::priceForRoute((float) $quote['route_distance_m']) !== ($quote['amount'] ?? null)) {
            throw new DomainException('La cotización no es válida.');
        }

        return $quote;
    }
}
