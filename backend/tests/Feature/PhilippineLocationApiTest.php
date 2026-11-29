<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhilippineLocationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_province_list_comes_from_psgc_and_includes_the_ncr_region_group(): void
    {
        Http::fake([
            'psgc.cloud/api/v2/provinces' => Http::response([
                ['code' => '1001300000', 'name' => 'Bukidnon'],
                ['code' => '1401100000', 'name' => 'Benguet'],
            ]),
            'psgc.cloud/api/v2/regions' => Http::response([
                ['code' => '1300000000', 'name' => 'National Capital Region'],
            ]),
            'psgc.cloud/api/v2/cities-municipalities' => Http::response([
                ['code' => '1430300000', 'name' => 'City of Baguio', 'type' => 'City', 'province' => 'Benguet'],
                ['code' => '1001312000', 'name' => 'City of Malaybalay', 'type' => 'City', 'province' => 'Bukidnon'],
            ]),
        ]);

        $this->getJson('/api/locations/provinces')
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonFragment(['code' => '1001300000', 'name' => 'Bukidnon'])
            ->assertJsonFragment(['code' => '1300000000', 'name' => 'National Capital Region (NCR)', 'isNcrGroup' => true])
            ->assertJsonFragment(['code' => 'independent-cities', 'name' => 'Independent cities / municipalities (no province)', 'isIndependentGroup' => true]);

        Http::assertSentCount(3);
    }

    public function test_wrapped_psgc_resource_lists_are_unwrapped_before_returning_provinces(): void
    {
        Http::fake([
            'psgc.cloud/api/v2/provinces' => Http::response(['data' => [
                ['code' => '1401100000', 'name' => 'Benguet'],
            ]]),
            'psgc.cloud/api/v2/regions' => Http::response(['data' => [
                ['code' => '1300000000', 'name' => 'National Capital Region'],
            ]]),
            'psgc.cloud/api/v2/cities-municipalities' => Http::response(['data' => [
                ['code' => '1430300000', 'name' => 'City of Baguio', 'type' => 'City', 'province' => 'Benguet'],
            ]]),
        ]);

        $this->getJson('/api/locations/provinces')
            ->assertOk()
            ->assertJsonFragment(['code' => '1401100000', 'name' => 'Benguet'])
            ->assertJsonFragment(['code' => '1300000000', 'name' => 'National Capital Region (NCR)', 'isNcrGroup' => true]);
    }

    public function test_empty_independent_city_group_is_not_shown_as_a_selectable_area(): void
    {
        Http::fake([
            'psgc.cloud/api/v2/provinces' => Http::response([
                ['code' => '1001300000', 'name' => 'Bukidnon'],
            ]),
            'psgc.cloud/api/v2/regions' => Http::response([
                ['code' => '1000000000', 'name' => 'Northern Mindanao'],
            ]),
            'psgc.cloud/api/v2/cities-municipalities' => Http::response([
                ['code' => '1001312000', 'name' => 'City of Malaybalay', 'type' => 'City', 'province' => 'Bukidnon'],
            ]),
        ]);

        $this->getJson('/api/locations/provinces')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonMissing(['isIndependentGroup' => true]);
    }

    public function test_empty_upstream_lists_are_not_cached_and_a_later_request_retries(): void
    {
        $provinceRequests = 0;
        Http::fake(function ($request) use (&$provinceRequests) {
            if (str_ends_with($request->url(), '/provinces')) {
                $provinceRequests++;
                return Http::response($provinceRequests === 1 ? [] : [
                    ['code' => '1001300000', 'name' => 'Bukidnon'],
                ]);
            }

            if (str_ends_with($request->url(), '/regions')) {
                return Http::response([['code' => '1000000000', 'name' => 'Region X']]);
            }

            return Http::response([], 404);
        });

        $this->getJson('/api/locations/provinces')->assertStatus(503);
        $this->assertFalse(Cache::has('psgc:v2:provinces'));

        $this->getJson('/api/locations/provinces')
            ->assertOk()
            ->assertJsonFragment(['code' => '1001300000', 'name' => 'Bukidnon']);
    }

    public function test_city_and_barangay_results_are_requested_from_the_selected_parent(): void
    {
        Http::fake([
            'psgc.cloud/api/v2/regions/1300000000/cities-municipalities' => Http::response([
                ['code' => '1381300000', 'name' => 'Quezon City', 'type' => 'city'],
            ]),
            'psgc.cloud/api/v2/cities-municipalities/1381300000/barangays' => Http::response([
                ['code' => '1381300001', 'name' => 'Alicia'],
            ]),
        ]);

        $this->getJson('/api/locations/areas/1300000000/cities-municipalities?type=region')
            ->assertOk()
            ->assertJsonPath('0.code', '1381300000')
            ->assertJsonPath('0.name', 'Quezon City');

        $this->getJson('/api/locations/cities-municipalities/1381300000/barangays')
            ->assertOk()
            ->assertJsonPath('0.code', '1381300001')
            ->assertJsonPath('0.name', 'Alicia');
    }

    public function test_independent_cities_are_filtered_from_the_psgc_parent_relationships(): void
    {
        Http::fake([
            'psgc.cloud/api/v2/provinces' => Http::response([
                ['code' => '1401100000', 'name' => 'Benguet'],
                ['code' => '1001300000', 'name' => 'Bukidnon'],
                ['code' => '0908300000', 'name' => 'Zamboanga Sibugay'],
            ]),
            'psgc.cloud/api/v2/cities-municipalities' => Http::response([
                ['code' => '1430300000', 'name' => 'City of Baguio', 'type' => 'City', 'province' => 'Benguet'],
                ['code' => '1001312000', 'name' => 'City of Malaybalay', 'type' => 'city', 'province' => 'Bukidnon'],
                ['code' => '1380600000', 'name' => 'City of Manila', 'type' => 'City', 'province' => 'Sarangani'],
                ['code' => '0990101000', 'name' => 'City of Isabela', 'type' => 'City', 'province' => 'Zamboanga Sibugay'],
                ['code' => '1999901000', 'name' => 'Carmen Cluster', 'type' => 'Cluster', 'province' => 'Maguindanao del Sur'],
            ]),
        ]);

        $this->getJson('/api/locations/independent-cities')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.code', '1430300000')
            ->assertJsonPath('0.name', 'City of Baguio')
            ->assertJsonFragment(['code' => '0990101000', 'name' => 'City of Isabela']);
    }

    public function test_directory_upstream_failure_returns_a_retryable_service_error(): void
    {
        Http::fake([
            'psgc.cloud/api/v2/provinces' => Http::response(['message' => 'unavailable'], 500),
        ]);

        $this->getJson('/api/locations/provinces')
            ->assertStatus(503)
            ->assertJsonPath('message', 'The Philippine location directory is temporarily unavailable. Please retry shortly.');
    }
}
