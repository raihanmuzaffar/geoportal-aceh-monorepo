<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\District;
use App\Services\RegionHierarchyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Integrates 4-level master region validation, auto-derivation, filtering, and response metadata into sector controllers.
 */
trait IntegratesMasterRegion
{
    /**
     * @var array<int, string>
     */
    private const REGION_INPUT_KEYS = [
        'province_id',
        'province_code',
        'regency_id',
        'regency_code',
        'district_id',
        'district_code',
        'village_id',
        'village_code',
    ];

    /**
     * @return array<string, array<int, string>>
     */
    protected function regionFilterRules(bool $withBbox = false): array
    {
        $rules = [
            'province_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'regency_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'district_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'district_code' => ['sometimes', 'nullable', 'string', 'max:24'],
            'village_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'village_code' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];

        if ($withBbox) {
            $rules['bbox'] = ['sometimes', 'nullable', 'string', 'max:120'];
        }

        return $rules;
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function regionWriteRules(): array
    {
        return $this->regionFilterRules(withBbox: false);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applyRegionFilters(Builder $query, array $filters): Builder
    {
        /** @var RegionHierarchyService $service */
        $service = app(RegionHierarchyService::class);
        $service->assertValidFilterHierarchy($filters);

        return $service->applySectorRegionFilter($query, $filters);
    }

    /**
     * Resolve and validate region FK assignments on create or partial update.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function mergeResolvedRegionColumns(array $validated, ?Model $existing = null): array
    {
        $hasAnyRegionInput = false;
        foreach (self::REGION_INPUT_KEYS as $key) {
            if (array_key_exists($key, $validated)) {
                $hasAnyRegionInput = true;
                break;
            }
        }

        if (! $hasAnyRegionInput) {
            return $validated;
        }

        $input = [];
        foreach (self::REGION_INPUT_KEYS as $key) {
            if (array_key_exists($key, $validated)) {
                $input[$key] = $validated[$key];
                unset($validated[$key]);
            }
        }

        // Preserve consistent existing hierarchy on partial updates unless explicitly cleared or overridden.
        if ($existing !== null) {
            if (array_key_exists('regency_id', $input) && $input['regency_id'] === null && ! array_key_exists('regency_code', $input)) {
                $validated['regency_id'] = null;
                $validated['district_id'] = null;
                $validated['village_id'] = null;

                return $validated;
            }

            if (array_key_exists('district_id', $input) && $input['district_id'] === null && ! array_key_exists('district_code', $input)) {
                if (! array_key_exists('regency_id', $input) && ! array_key_exists('regency_code', $input)) {
                    $input['regency_id'] = $existing->getAttribute('regency_id');
                }
                /** @var RegionHierarchyService $service */
                $service = app(RegionHierarchyService::class);
                $resolved = $service->resolveAndValidateForWrite($input);
                $validated['regency_id'] = $resolved['regency_id'];
                $validated['district_id'] = null;
                $validated['village_id'] = null;

                return $validated;
            }

            if (
                (array_key_exists('regency_id', $input) || array_key_exists('regency_code', $input))
                && ! array_key_exists('district_id', $input)
                && ! array_key_exists('district_code', $input)
                && ! array_key_exists('village_id', $input)
                && ! array_key_exists('village_code', $input)
                && $existing->getAttribute('district_id') !== null
            ) {
                $existingDistrict = District::query()->find($existing->getAttribute('district_id'));
                /** @var RegionHierarchyService $service */
                $service = app(RegionHierarchyService::class);
                $targetRegency = $service->resolveAndValidateForWrite([
                    'regency_id' => $input['regency_id'] ?? null,
                    'regency_code' => $input['regency_code'] ?? null,
                ])['regency'];

                if ($existingDistrict !== null && $targetRegency !== null && $existingDistrict->regency_id !== $targetRegency->id) {
                    throw ValidationException::withMessages([
                        'district_id' => ['Kecamatan lama tidak sesuai dengan kabupaten/kota baru; perbarui atau kosongkan district_id.'],
                    ]);
                }
            }
        }

        /** @var RegionHierarchyService $service */
        $service = app(RegionHierarchyService::class);
        $resolved = $service->resolveAndValidateForWrite($input);

        if ($resolved['village_id'] !== null) {
            $validated['village_id'] = $resolved['village_id'];
            $validated['district_id'] = $resolved['district_id'];
            $validated['regency_id'] = $resolved['regency_id'];
        } elseif ($resolved['district_id'] !== null) {
            $validated['district_id'] = $resolved['district_id'];
            $validated['regency_id'] = $resolved['regency_id'];
            if (array_key_exists('village_id', $input) && $input['village_id'] === null) {
                $validated['village_id'] = null;
            }
        } elseif ($resolved['regency_id'] !== null) {
            $validated['regency_id'] = $resolved['regency_id'];
            if (array_key_exists('district_id', $input) && $input['district_id'] === null) {
                $validated['district_id'] = null;
            }
            if (array_key_exists('village_id', $input) && $input['village_id'] === null) {
                $validated['village_id'] = null;
            }
        } else {
            foreach (['regency_id', 'district_id', 'village_id'] as $col) {
                if (array_key_exists($col, $input) && $input[$col] === null) {
                    $validated[$col] = null;
                }
            }
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    protected function regionResponseData(Model $record): array
    {
        return [
            'regency_id' => $record->getAttribute('regency_id'),
            'district_id' => $record->getAttribute('district_id'),
            'village_id' => $record->getAttribute('village_id'),
            'region' => method_exists($record, 'toRegionMetadata')
                ? $record->toRegionMetadata()
                : null,
        ];
    }
}
