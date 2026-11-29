<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class PhilippineLocationController extends Controller
{
    private const BASE_URL = 'https://psgc.cloud/api/v2';

    public function provinces()
    {
        $provinces = $this->cachedList('/provinces', 'psgc:v2:provinces');
        $regions = $this->cachedList('/regions', 'psgc:v2:regions');
        $ncr = collect($regions)->first(fn (array $region) =>
            str_contains(strtolower($region['name'] ?? ''), 'national capital region')
            || preg_match('/\bncr\b/i', $region['name'] ?? '') === 1
        );

        if ($ncr) {
            $provinces[] = [
                'code' => $ncr['code'],
                'name' => 'National Capital Region (NCR)',
                'isNcrGroup' => true,
            ];
        }

        try {
            if ($this->independentCityList($provinces) !== []) {
                $provinces[] = [
                    'code' => 'independent-cities',
                    'name' => 'Independent cities / municipalities (no province)',
                    'isIndependentGroup' => true,
                ];
            }
        } catch (Throwable $exception) {
            // Keep ordinary province browsing available if the separate
            // independent-city directory is temporarily unavailable.
            report($exception);
        }

        usort($provinces, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return response()->json($provinces);
    }

    public function cities(Request $request, string $areaCode)
    {
        $validated = $request->validate(['type' => ['required', 'in:province,region']]);
        $level = $validated['type'] === 'region' ? 'regions' : 'provinces';
        $list = $this->cachedList(
            "/{$level}/{$areaCode}/cities-municipalities",
            "psgc:v2:{$level}:{$areaCode}:cities"
        );

        return response()->json($list);
    }

    public function independentCities()
    {
        return response()->json($this->independentCityList());
    }

    public function barangays(string $cityCode)
    {
        $list = $this->cachedList(
            "/cities-municipalities/{$cityCode}/barangays",
            "psgc:v2:cities:{$cityCode}:barangays"
        );

        return response()->json($list);
    }

    private function cachedList(string $path, string $cacheKey): array
    {
        // Older deployments may have cached an empty result when the upstream
        // returned a wrapped payload. Discard it so the next request retries PSGC.
        if (Cache::get($cacheKey) === []) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addDay(), function () use ($path): array {
            try {
                $payload = Http::acceptJson()
                    ->timeout(10)
                    ->get(self::BASE_URL.$path)
                    ->throw()
                    ->json();
            } catch (Throwable $exception) {
                report($exception);
                throw new HttpException(503, 'The Philippine location directory is temporarily unavailable. Please retry shortly.', $exception);
            }

            if (! is_array($payload)) {
                throw new HttpException(503, 'The Philippine location directory returned invalid data. Please retry shortly.');
            }

            // PSGC deployments may return a raw list or a Laravel resource
            // collection wrapped in { data: [...] }.
            $items = array_is_list($payload) ? $payload : ($payload['data'] ?? null);
            if (! is_array($items)) {
                throw new HttpException(503, 'The Philippine location directory returned invalid data. Please retry shortly.');
            }

            $locations = collect($items)
                ->filter(fn ($item) => is_array($item) && isset($item['code'], $item['name']))
                ->map(function (array $item) {
                    $province = $item['province'] ?? null;
                    if (is_array($province)) $province = $province['name'] ?? null;

                    return [
                        'code' => (string) $item['code'],
                        'name' => (string) $item['name'],
                        ...(! empty($item['type']) ? ['type' => (string) $item['type']] : []),
                        ...(array_key_exists('province', $item) ? ['province' => $province] : []),
                    ];
                })
                ->values()
                ->all();

            if ($locations === []) {
                throw new HttpException(503, 'The Philippine location directory returned no locations. Please retry shortly.');
            }

            return $locations;
        });
    }

    private function independentCityList(?array $provinces = null): array
    {
        $cities = $this->cachedList('/cities-municipalities', 'psgc:v2:cities-municipalities');
        $provinces ??= $this->cachedList('/provinces', 'psgc:v2:provinces');
        $provinceCodes = collect($provinces)->mapWithKeys(fn (array $province) => [
            mb_strtolower(trim($province['name'])) => $province['code'],
        ]);

        return array_values(array_filter($cities, function (array $city) use ($provinceCodes): bool {
            $code = (string) ($city['code'] ?? '');
            $type = strtolower(trim((string) ($city['type'] ?? '')));
            if (! in_array($type, ['city', 'mun', 'municipality'], true)) {
                return false;
            }

            // NCR has its own region option and must not be mislabeled as
            // independent cities or assigned a province from PSGC geography.
            if (str_starts_with($code, '13')) {
                return false;
            }

            $provinceName = trim((string) ($city['province'] ?? ''));
            if ($provinceName === '') {
                return true;
            }

            $provinceCode = $provinceCodes[mb_strtolower($provinceName)] ?? null;
            if (! $provinceCode || strlen($code) < 4 || strlen((string) $provinceCode) < 4) {
                return false;
            }

            // The first four PSGC digits identify the administrative parent
            // province. Some HUC/ICC records expose a geographic province name
            // even though their code belongs to a different parent code.
            return substr($code, 0, 4) !== substr((string) $provinceCode, 0, 4);
        }));
    }
}
