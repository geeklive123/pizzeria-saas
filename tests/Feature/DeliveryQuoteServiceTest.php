<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Services\DeliveryQuoteService;
use App\Services\DeliveryCoverageService;
use DomainException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeliveryQuoteServiceTest extends TestCase
{
    public static function prices(): array
    {
        return [[1, '10.00'], [2000, '10.00'], [2000.001, '12.00'], [3000, '12.00'], [3000.001, '15.00'],
            [4000, '15.00'], [4000.001, '18.00'], [5000, '18.00'], [5000.001, '20.00'], [6000, '20.00'],
            [6000.001, '25.00'], [8000, '25.00'], [8000.001, '30.00'], [10000, '30.00'],
            [10000.001, '35.00'], [12000, '35.00'], [12000.001, '40.00'], [14000, '40.00'], [14000.001, null]];
    }

    #[DataProvider('prices')]
    public function test_route_price_boundaries(float $metres, ?string $expected): void
    {
        $this->assertSame($expected, DeliveryQuoteService::priceForRoute($metres));
    }

    public function test_quote_is_signed_bound_to_marker_and_expires(): void
    {
        $branch = new Branch;
        $branch->forceFill(['id' => 1, 'company_id' => 1]);
        config(['storefront.delivery.branches.1:1' => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'test-key']);
        Http::fake(['api.geoapify.com/*' => Http::response(['features' => [['properties' => ['distance' => 2500]]]], 200)]);
        $service = app(DeliveryQuoteService::class);
        $free = $service->create($branch, 0, 0);
        $this->assertSame('0.00', $service->validate($branch, 0, 0, $free['token'])['amount']);
        $paid = $service->create($branch, 0.01, 0);
        $this->assertSame('12.00', $service->validate($branch, 0.01, 0, $paid['token'])['amount']);
        Http::assertSentCount(1);
        try {
            $service->validate($branch, 0.011, 0, $paid['token']);
            $this->fail('Changed marker was accepted.');
        } catch (DomainException) {
            $this->assertTrue(true);
        }
        $this->travel(11)->minutes();
        $this->expectException(DomainException::class);
        $service->validate($branch, 0.01, 0, $paid['token']);
    }

    public function test_provider_failure_does_not_issue_a_quote(): void
    {
        $branch = new Branch;
        $branch->forceFill(['id' => 1, 'company_id' => 1]);
        config(['storefront.delivery.branches.1:1' => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'test-key']);
        Http::fake(['*' => Http::response([], 429)]);
        $this->expectException(DomainException::class);
        app(DeliveryQuoteService::class)->create($branch, 0.01, 0);
    }

    public function test_radial_free_boundary_is_eight_hundred_metres(): void
    {
        $branch = new Branch;
        $branch->forceFill(['id' => 1, 'company_id' => 1]);
        config(['storefront.delivery.branches.1:1' => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800]]);
        foreach ([0, 799, 800] as $metres) {
            $this->assertSame('free', app(DeliveryCoverageService::class)->calculate($branch, rad2deg($metres / 6371000), 0)['coverage']);
        }
        $this->assertSame('outside', app(DeliveryCoverageService::class)->calculate($branch, rad2deg(800.01 / 6371000), 0)['coverage']);
    }

    public function test_long_route_requires_consultation_without_a_confirmable_token(): void
    {
        $branch = new Branch;
        $branch->forceFill(['id' => 1, 'company_id' => 1]);
        config(['storefront.delivery.branches.1:1' => ['latitude' => 0, 'longitude' => 0, 'free_radius_m' => 800],
            'storefront.delivery.routing.provider' => 'geoapify', 'storefront.delivery.routing.api_key' => 'test-key']);
        Http::fake(['*' => Http::response(['features' => [['properties' => ['distance' => 14000.001]]]], 200)]);
        $quote = app(DeliveryQuoteService::class)->create($branch, 0.01, 0);
        $this->assertSame('consult', $quote['coverage']);
        $this->assertNull($quote['amount']);
        $this->assertArrayNotHasKey('token', $quote);
    }
}
