<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Api\Concerns\ValidatesPostgisGeometry;
use App\Http\Controllers\Controller;
use App\Models\District;
use App\Models\Province;
use App\Models\Regency;
use App\Models\Village;
use App\Services\RegionHierarchyService;
use App\Services\RegionImportService;
use App\Services\RegionSpatialMatcherService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Provides 4-level administrative region hierarchy read/GeoJSON APIs and admin-only management.
 */
class RegionController extends Controller
{
    use RecordsSectorAuditLog;
    use ValidatesPostgisGeometry;

    public function __construct(
        private readonly RegionHierarchyService $hierarchyService,
        private readonly RegionImportService $importService,
        private readonly RegionSpatialMatcherService $spatialMatcherService,
    ) {}

    public function provinces(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 50);
        if (! Schema::hasTable('provinces')) {
            return $this->emptyPaginatedResponse('Daftar provinsi berhasil diambil.', $perPage);
        }

        $query = Province::query()
            ->select(['id', 'kode_provinsi', 'nama_provinsi', 'source', 'source_year', 'created_at', 'updated_at'])
            ->withCount('regencies')
            ->orderBy('kode_provinsi');

        $this->applyTextSearch($query, $validated['search'] ?? null, ['kode_provinsi', 'nama_provinsi']);

        $paginator = $query->paginate($perPage);

        return $this->paginatedResponse('Daftar provinsi berhasil diambil.', $paginator);
    }

    public function regencies(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'province_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'tipe_wilayah' => ['sometimes', 'nullable', Rule::in(['Kabupaten', 'Kota'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 50);
        if (! Schema::hasTable('regencies') || ! Schema::hasTable('provinces')) {
            return $this->emptyPaginatedResponse('Daftar kabupaten/kota berhasil diambil.', $perPage);
        }

        $query = Regency::query()
            ->select(['id', 'province_id', 'kode_kabupaten_kota', 'kode_kemendagri', 'nama_kabupaten_kota', 'tipe_wilayah', 'source', 'source_year', 'created_at', 'updated_at'])
            ->selectRaw('CASE WHEN geom IS NOT NULL THEN true ELSE false END AS has_geom')
            ->with('province:id,kode_provinsi,nama_provinsi')
            ->withCount('districts')
            ->orderBy('kode_kabupaten_kota');

        if (! empty($validated['province_id'])) {
            $query->where('province_id', (int) $validated['province_id']);
        }
        if (! empty($validated['province_code'])) {
            $code = trim((string) $validated['province_code']);
            $query->whereHas('province', fn (Builder $q) => $q->where('kode_provinsi', $code));
        }
        if (! empty($validated['tipe_wilayah'])) {
            $query->where('tipe_wilayah', $validated['tipe_wilayah']);
        }

        $this->applyTextSearch($query, $validated['search'] ?? null, ['kode_kabupaten_kota', 'kode_kemendagri', 'nama_kabupaten_kota']);

        $paginator = $query->paginate($perPage);

        return $this->paginatedResponse('Daftar kabupaten/kota berhasil diambil.', $paginator);
    }

    public function districts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'province_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'regency_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 100);
        if (! Schema::hasTable('districts') || ! Schema::hasTable('regencies')) {
            return $this->emptyPaginatedResponse('Daftar kecamatan berhasil diambil.', $perPage);
        }

        $query = District::query()
            ->select(['id', 'regency_id', 'kode_kecamatan', 'kode_bps', 'nama_kecamatan', 'latitude', 'longitude', 'source', 'source_year', 'created_at', 'updated_at'])
            ->selectRaw('CASE WHEN geom IS NOT NULL THEN true ELSE false END AS has_geom')
            ->with([
                'regency:id,province_id,kode_kabupaten_kota,nama_kabupaten_kota,tipe_wilayah',
                'regency.province:id,kode_provinsi,nama_provinsi',
            ])
            ->withCount('villages')
            ->orderBy('kode_kecamatan');

        if (! empty($validated['regency_id'])) {
            $query->where('regency_id', (int) $validated['regency_id']);
        }
        if (! empty($validated['regency_code'])) {
            $code = trim((string) $validated['regency_code']);
            $query->whereHas('regency', fn (Builder $q) => $q->where('kode_kabupaten_kota', $code));
        }
        if (! empty($validated['province_id'])) {
            $pid = (int) $validated['province_id'];
            $query->whereHas('regency', fn (Builder $q) => $q->where('province_id', $pid));
        }
        if (! empty($validated['province_code'])) {
            $pcode = trim((string) $validated['province_code']);
            $query->whereHas('regency.province', fn (Builder $q) => $q->where('kode_provinsi', $pcode));
        }

        $this->applyTextSearch($query, $validated['search'] ?? null, ['kode_kecamatan', 'kode_bps', 'nama_kecamatan']);

        $paginator = $query->paginate($perPage);

        return $this->paginatedResponse('Daftar kecamatan berhasil diambil.', $paginator);
    }

    public function villages(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'province_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'regency_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'district_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'district_code' => ['sometimes', 'nullable', 'string', 'max:24'],
            'tipe' => ['sometimes', 'nullable', Rule::in(['Desa', 'Kelurahan', 'Gampong'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 100);
        if (! Schema::hasTable('villages') || ! Schema::hasTable('districts')) {
            return $this->emptyPaginatedResponse('Daftar desa/kelurahan berhasil diambil.', $perPage);
        }

        $query = Village::query()
            ->select(['id', 'district_id', 'kode_kelurahan_desa', 'nama_kelurahan_desa', 'tipe', 'source', 'source_year', 'created_at', 'updated_at'])
            ->selectRaw('CASE WHEN geom IS NOT NULL THEN true ELSE false END AS has_geom')
            ->with([
                'district:id,regency_id,kode_kecamatan,nama_kecamatan',
                'district.regency:id,province_id,kode_kabupaten_kota,nama_kabupaten_kota,tipe_wilayah',
                'district.regency.province:id,kode_provinsi,nama_provinsi',
            ])
            ->orderBy('kode_kelurahan_desa');

        if (! empty($validated['district_id'])) {
            $query->where('district_id', (int) $validated['district_id']);
        }
        if (! empty($validated['district_code'])) {
            $dcode = trim((string) $validated['district_code']);
            $query->whereHas('district', fn (Builder $q) => $q->where('kode_kecamatan', $dcode));
        }
        if (! empty($validated['regency_id'])) {
            $rid = (int) $validated['regency_id'];
            $query->whereHas('district', fn (Builder $q) => $q->where('regency_id', $rid));
        }
        if (! empty($validated['regency_code'])) {
            $rcode = trim((string) $validated['regency_code']);
            $query->whereHas('district.regency', fn (Builder $q) => $q->where('kode_kabupaten_kota', $rcode));
        }
        if (! empty($validated['province_id'])) {
            $pid = (int) $validated['province_id'];
            $query->whereHas('district.regency', fn (Builder $q) => $q->where('province_id', $pid));
        }
        if (! empty($validated['province_code'])) {
            $pcode = trim((string) $validated['province_code']);
            $query->whereHas('district.regency.province', fn (Builder $q) => $q->where('kode_provinsi', $pcode));
        }
        if (! empty($validated['tipe'])) {
            $query->where('tipe', $validated['tipe']);
        }

        $this->applyTextSearch($query, $validated['search'] ?? null, ['kode_kelurahan_desa', 'nama_kelurahan_desa']);

        $paginator = $query->paginate($perPage);

        return $this->paginatedResponse('Daftar desa/kelurahan berhasil diambil.', $paginator);
    }

    public function hierarchy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'district_code' => ['sometimes', 'nullable', 'string', 'max:24'],
        ]);

        if (
            ! Schema::hasTable('provinces')
            || ! Schema::hasTable('regencies')
            || ! Schema::hasTable('districts')
            || ! Schema::hasTable('villages')
        ) {
            return response()->json([
                'status' => 'success',
                'message' => 'Hierarki wilayah administratif berhasil diambil.',
                'data' => [
                    'provinces' => [],
                    'regencies' => [],
                    'districts' => [],
                    'villages' => [],
                    'counts' => [
                        'provinces' => 0,
                        'regencies' => 0,
                        'districts' => 0,
                        'villages' => 0,
                    ],
                ],
            ]);
        }

        $this->hierarchyService->assertValidFilterHierarchy($validated);

        $provinces = Province::query()
            ->select(['id', 'kode_provinsi', 'nama_provinsi'])
            ->orderBy('kode_provinsi')
            ->get();

        $provinceCode = isset($validated['province_code']) ? trim((string) $validated['province_code']) : null;
        $regencyCode = isset($validated['regency_code']) ? trim((string) $validated['regency_code']) : null;
        $districtCode = isset($validated['district_code']) ? trim((string) $validated['district_code']) : null;

        $regencies = Regency::query()
            ->select(['id', 'province_id', 'kode_kabupaten_kota', 'kode_kemendagri', 'nama_kabupaten_kota', 'tipe_wilayah'])
            ->when(
                $provinceCode !== null && $provinceCode !== '',
                fn (Builder $q) => $q->whereHas('province', fn (Builder $pq) => $pq->where('kode_provinsi', $provinceCode)),
            )
            ->orderBy('kode_kabupaten_kota')
            ->get();

        $districts = $regencyCode !== null && $regencyCode !== ''
            ? District::query()
                ->select(['id', 'regency_id', 'kode_kecamatan', 'kode_bps', 'nama_kecamatan', 'latitude', 'longitude'])
                ->whereHas('regency', fn (Builder $rq) => $rq->where('kode_kabupaten_kota', $regencyCode))
                ->orderBy('kode_kecamatan')
                ->get()
            : collect();

        $villages = $districtCode !== null && $districtCode !== ''
            ? Village::query()
                ->select(['id', 'district_id', 'kode_kelurahan_desa', 'nama_kelurahan_desa', 'tipe'])
                ->whereHas('district', fn (Builder $dq) => $dq->where('kode_kecamatan', $districtCode))
                ->orderBy('kode_kelurahan_desa')
                ->get()
            : collect();

        return response()->json([
            'status' => 'success',
            'message' => 'Hierarki wilayah administratif berhasil diambil.',
            'data' => [
                'provinces' => $provinces,
                'regencies' => $regencies,
                'districts' => $districts,
                'villages' => $villages,
                'counts' => [
                    'provinces' => Province::query()->count(),
                    'regencies' => Regency::query()->count(),
                    'districts' => District::query()->count(),
                    'villages' => Village::query()->count(),
                ],
            ],
        ]);
    }

    public function geojson(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'level' => ['sometimes', Rule::in(['regencies', 'districts', 'villages'])],
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'district_code' => ['sometimes', 'nullable', 'string', 'max:24'],
            'village_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'bbox' => ['sometimes', 'nullable', 'string', 'max:120'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        $level = $validated['level'] ?? 'regencies';
        if (! Schema::hasTable($level)) {
            return response()->json([
                'type' => 'FeatureCollection',
                'level' => $level,
                'count' => 0,
                'features' => [],
            ]);
        }

        $this->hierarchyService->assertValidFilterHierarchy($validated);

        $bbox = $validated['bbox'] ?? null;
        $limit = (int) ($validated['limit'] ?? 200);
        $isPg = DB::connection()->getDriverName() === 'pgsql';

        if ($level === 'villages') {
            $perPage = (int) ($validated['per_page'] ?? 100);
            if (! Schema::hasTable('villages') || ! Schema::hasTable('districts')) {
                return $this->emptyPaginatedResponse('Daftar desa/kelurahan berhasil diambil.', $perPage);
            }

            $query = Village::query()
                ->whereNotNull('geom')
                ->with(['district.regency.province']);
            if (! empty($validated['village_code'])) {
                $query->where('kode_kelurahan_desa', trim((string) $validated['village_code']));
            }
            if (! empty($validated['district_code'])) {
                $dcode = trim((string) $validated['district_code']);
                $query->whereHas('district', fn (Builder $q) => $q->where('kode_kecamatan', $dcode));
            }
            if (! empty($validated['regency_code'])) {
                $rcode = trim((string) $validated['regency_code']);
                $query->whereHas('district.regency', fn (Builder $q) => $q->where('kode_kabupaten_kota', $rcode));
            }
            if (! empty($validated['province_code'])) {
                $pcode = trim((string) $validated['province_code']);
                $query->whereHas('district.regency.province', fn (Builder $q) => $q->where('kode_provinsi', $pcode));
            }
            $this->applyBboxFilter($query, 'geom', $bbox);
            if ($isPg) {
                $query->select(['villages.*', DB::raw('ST_AsGeoJSON(geom) AS geojson_geom')]);
            }
            $rows = $query->orderBy('kode_kelurahan_desa')->limit($limit)->get();
        } elseif ($level === 'districts') {
            $perPage = (int) ($validated['per_page'] ?? 100);
            if (! Schema::hasTable('districts') || ! Schema::hasTable('regencies')) {
                return $this->emptyPaginatedResponse('Daftar kecamatan berhasil diambil.', $perPage);
            }

            $query = District::query()
                ->whereNotNull('geom')
                ->with(['regency.province']);
            if (! empty($validated['district_code'])) {
                $query->where('kode_kecamatan', trim((string) $validated['district_code']));
            }
            if (! empty($validated['regency_code'])) {
                $rcode = trim((string) $validated['regency_code']);
                $query->whereHas('regency', fn (Builder $q) => $q->where('kode_kabupaten_kota', $rcode));
            }
            if (! empty($validated['province_code'])) {
                $pcode = trim((string) $validated['province_code']);
                $query->whereHas('regency.province', fn (Builder $q) => $q->where('kode_provinsi', $pcode));
            }
            $this->applyBboxFilter($query, 'geom', $bbox);
            if ($isPg) {
                $query->select(['districts.*', DB::raw('ST_AsGeoJSON(geom) AS geojson_geom')]);
            }
            $rows = $query->orderBy('kode_kecamatan')->limit($limit)->get();
        } else {
            $perPage = (int) ($validated['per_page'] ?? 50);
            if (! Schema::hasTable('regencies') || ! Schema::hasTable('provinces')) {
                return $this->emptyPaginatedResponse('Daftar kabupaten/kota berhasil diambil.', $perPage);
            }

            $query = Regency::query()
                ->whereNotNull('geom')
                ->with(['province']);
            if (! empty($validated['regency_code'])) {
                $query->where('kode_kabupaten_kota', trim((string) $validated['regency_code']));
            }
            if (! empty($validated['province_code'])) {
                $pcode = trim((string) $validated['province_code']);
                $query->whereHas('province', fn (Builder $q) => $q->where('kode_provinsi', $pcode));
            }
            $this->applyBboxFilter($query, 'geom', $bbox);
            if ($isPg) {
                $query->select(['regencies.*', DB::raw('ST_AsGeoJSON(geom) AS geojson_geom')]);
            }
            $rows = $query->orderBy('kode_kabupaten_kota')->limit($limit)->get();
        }

        $features = $rows->map(function (Model $row) use ($level, $isPg): array {
            $geometry = $isPg
                ? json_decode((string) $row->getAttribute('geojson_geom'), true)
                : $row->getAttribute('geom');

            $properties = match ($level) {
                'villages' => [
                    'id' => $row->getKey(),
                    'level' => 'villages',
                    'kode_kelurahan_desa' => $row->getAttribute('kode_kelurahan_desa'),
                    'nama_kelurahan_desa' => $row->getAttribute('nama_kelurahan_desa'),
                    'tipe' => $row->getAttribute('tipe'),
                    'kode_kecamatan' => $row->district?->kode_kecamatan,
                    'nama_kecamatan' => $row->district?->nama_kecamatan,
                    'kode_kabupaten_kota' => $row->district?->regency?->kode_kabupaten_kota,
                    'nama_kabupaten_kota' => $row->district?->regency?->nama_kabupaten_kota,
                    'kode_provinsi' => $row->district?->regency?->province?->kode_provinsi,
                    'source' => $row->getAttribute('source'),
                    'source_year' => $row->getAttribute('source_year'),
                ],
                'districts' => [
                    'id' => $row->getKey(),
                    'level' => 'districts',
                    'kode_kecamatan' => $row->getAttribute('kode_kecamatan'),
                    'kode_bps' => $row->getAttribute('kode_bps'),
                    'nama_kecamatan' => $row->getAttribute('nama_kecamatan'),
                    'kode_kabupaten_kota' => $row->regency?->kode_kabupaten_kota,
                    'nama_kabupaten_kota' => $row->regency?->nama_kabupaten_kota,
                    'kode_provinsi' => $row->regency?->province?->kode_provinsi,
                    'source' => $row->getAttribute('source'),
                    'source_year' => $row->getAttribute('source_year'),
                ],
                default => [
                    'id' => $row->getKey(),
                    'level' => 'regencies',
                    'kode_kabupaten_kota' => $row->getAttribute('kode_kabupaten_kota'),
                    'kode_kemendagri' => $row->getAttribute('kode_kemendagri'),
                    'nama_kabupaten_kota' => $row->getAttribute('nama_kabupaten_kota'),
                    'tipe_wilayah' => $row->getAttribute('tipe_wilayah'),
                    'kode_provinsi' => $row->province?->kode_provinsi,
                    'nama_provinsi' => $row->province?->nama_provinsi,
                    'source' => $row->getAttribute('source'),
                    'source_year' => $row->getAttribute('source_year'),
                ],
            };

            return [
                'type' => 'Feature',
                'geometry' => $geometry,
                'properties' => $properties,
            ];
        })->values()->all();

        return response()->json([
            'type' => 'FeatureCollection',
            'level' => $level,
            'count' => count($features),
            'features' => $features,
        ]);
    }

    public function storeProvince(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode_provinsi' => ['required', 'string', 'max:16', 'regex:/^[0-9]+$/', 'unique:provinces,kode_provinsi'],
            'nama_provinsi' => ['required', 'string', 'max:120'],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
        ]);

        $province = DB::transaction(function () use ($request, $validated): Province {
            $created = Province::query()->create($validated);
            $this->recordRegionAuditLog(
                $request,
                'province',
                'create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($validated),
            );

            return $created;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data provinsi berhasil ditambahkan.',
            'data' => $province,
        ], 201);
    }

    public function updateProvince(Request $request, Province $province): JsonResponse
    {
        $validated = $request->validate([
            'kode_provinsi' => ['sometimes', 'string', 'max:16', 'regex:/^[0-9]+$/', Rule::unique('provinces', 'kode_provinsi')->ignore($province->id)],
            'nama_provinsi' => ['sometimes', 'string', 'max:120'],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
        ]);

        $updated = DB::transaction(function () use ($request, $province, $validated): Province {
            $before = $this->snapshotSectorAttributes($province);
            $province->fill($validated)->save();
            $this->recordRegionAuditLog(
                $request,
                'province',
                'update',
                $province,
                $before,
                $this->snapshotSectorAttributes($province),
                array_keys($validated),
            );

            return $province;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data provinsi berhasil diperbarui.',
            'data' => $updated,
        ]);
    }

    public function destroyProvince(Request $request, Province $province): JsonResponse
    {
        if ($province->regencies()->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Provinsi tidak dapat dihapus karena masih memiliki data kabupaten/kota terkait.',
            ], 409);
        }

        DB::transaction(function () use ($request, $province): void {
            $before = $this->snapshotSectorAttributes($province);
            $this->recordRegionAuditLog($request, 'province', 'delete', $province, $before, null, ['id']);
            $province->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data provinsi berhasil dihapus.',
        ]);
    }

    public function storeRegency(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'province_id' => ['required', 'integer', 'exists:provinces,id'],
            'kode_kabupaten_kota' => ['required', 'string', 'max:16', 'regex:/^[0-9]+$/', 'unique:regencies,kode_kabupaten_kota'],
            'kode_kemendagri' => ['sometimes', 'nullable', 'string', 'max:24', 'unique:regencies,kode_kemendagri'],
            'nama_kabupaten_kota' => ['required', 'string', 'max:160'],
            'tipe_wilayah' => ['required', Rule::in(['Kabupaten', 'Kota'])],
            'geom' => ['sometimes', 'nullable', 'array'],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
        ]);

        if (array_key_exists('geom', $validated) && is_array($validated['geom'])) {
            $validated['geom'] = $this->hierarchyService->parseRegionMultiPolygon($validated['geom'], 'geom');
        }

        $regency = DB::transaction(function () use ($request, $validated): Regency {
            $created = Regency::query()->create($validated);
            $this->recordRegionAuditLog(
                $request,
                'regency',
                'create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($validated),
            );

            return $created;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kabupaten/kota berhasil ditambahkan.',
            'data' => $this->formatRegencySummary($regency->load('province:id,kode_provinsi,nama_provinsi')),
        ], 201);
    }

    public function updateRegency(Request $request, Regency $regency): JsonResponse
    {
        $validated = $request->validate([
            'province_id' => ['sometimes', 'integer', 'exists:provinces,id'],
            'kode_kabupaten_kota' => ['sometimes', 'string', 'max:16', 'regex:/^[0-9]+$/', Rule::unique('regencies', 'kode_kabupaten_kota')->ignore($regency->id)],
            'kode_kemendagri' => ['sometimes', 'nullable', 'string', 'max:24', Rule::unique('regencies', 'kode_kemendagri')->ignore($regency->id)],
            'nama_kabupaten_kota' => ['sometimes', 'string', 'max:160'],
            'tipe_wilayah' => ['sometimes', Rule::in(['Kabupaten', 'Kota'])],
            'geom' => ['sometimes', 'nullable', 'array'],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
        ]);

        if (array_key_exists('geom', $validated) && is_array($validated['geom'])) {
            $validated['geom'] = $this->hierarchyService->parseRegionMultiPolygon($validated['geom'], 'geom');
        }

        $updated = DB::transaction(function () use ($request, $regency, $validated): Regency {
            $before = $this->snapshotSectorAttributes($regency);
            $regency->fill($validated)->save();
            $this->recordRegionAuditLog(
                $request,
                'regency',
                'update',
                $regency,
                $before,
                $this->snapshotSectorAttributes($regency),
                array_keys($validated),
            );

            return $regency;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kabupaten/kota berhasil diperbarui.',
            'data' => $this->formatRegencySummary($updated->load('province:id,kode_provinsi,nama_provinsi')),
        ]);
    }

    public function destroyRegency(Request $request, Regency $regency): JsonResponse
    {
        if ($regency->districts()->exists() || $this->hasSectorReferences('regency_id', $regency->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kabupaten/kota tidak dapat dihapus karena masih memiliki kecamatan atau data sektoral terkait.',
            ], 409);
        }

        DB::transaction(function () use ($request, $regency): void {
            $before = $this->snapshotSectorAttributes($regency);
            $this->recordRegionAuditLog($request, 'regency', 'delete', $regency, $before, null, ['id']);
            $regency->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kabupaten/kota berhasil dihapus.',
        ]);
    }

    public function storeDistrict(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'regency_id' => ['required', 'integer', 'exists:regencies,id'],
            'kode_kecamatan' => ['required', 'string', 'max:24', 'regex:/^[0-9.]+$/', 'unique:districts,kode_kecamatan'],
            'kode_bps' => ['sometimes', 'nullable', 'string', 'max:24'],
            'nama_kecamatan' => ['required', 'string', 'max:160'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'geom' => ['sometimes', 'nullable', 'array'],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
        ]);

        if (array_key_exists('geom', $validated) && is_array($validated['geom'])) {
            $validated['geom'] = $this->hierarchyService->parseRegionMultiPolygon($validated['geom'], 'geom');
        }

        $district = DB::transaction(function () use ($request, $validated): District {
            $created = District::query()->create($validated);
            $this->recordRegionAuditLog(
                $request,
                'district',
                'create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($validated),
            );

            return $created;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kecamatan berhasil ditambahkan.',
            'data' => $this->formatDistrictSummary($district->load('regency.province')),
        ], 201);
    }

    public function updateDistrict(Request $request, District $district): JsonResponse
    {
        $validated = $request->validate([
            'regency_id' => ['sometimes', 'integer', 'exists:regencies,id'],
            'kode_kecamatan' => ['sometimes', 'string', 'max:24', 'regex:/^[0-9.]+$/', Rule::unique('districts', 'kode_kecamatan')->ignore($district->id)],
            'kode_bps' => ['sometimes', 'nullable', 'string', 'max:24'],
            'nama_kecamatan' => ['sometimes', 'string', 'max:160'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'geom' => ['sometimes', 'nullable', 'array'],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
        ]);

        if (array_key_exists('geom', $validated) && is_array($validated['geom'])) {
            $validated['geom'] = $this->hierarchyService->parseRegionMultiPolygon($validated['geom'], 'geom');
        }

        $updated = DB::transaction(function () use ($request, $district, $validated): District {
            $before = $this->snapshotSectorAttributes($district);
            $district->fill($validated)->save();
            $this->recordRegionAuditLog(
                $request,
                'district',
                'update',
                $district,
                $before,
                $this->snapshotSectorAttributes($district),
                array_keys($validated),
            );

            return $district;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kecamatan berhasil diperbarui.',
            'data' => $this->formatDistrictSummary($updated->load('regency.province')),
        ]);
    }

    public function destroyDistrict(Request $request, District $district): JsonResponse
    {
        if ($district->villages()->exists() || $this->hasSectorReferences('district_id', $district->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kecamatan tidak dapat dihapus karena masih memiliki desa/kelurahan atau data sektoral terkait.',
            ], 409);
        }

        DB::transaction(function () use ($request, $district): void {
            $before = $this->snapshotSectorAttributes($district);
            $this->recordRegionAuditLog($request, 'district', 'delete', $district, $before, null, ['id']);
            $district->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data kecamatan berhasil dihapus.',
        ]);
    }

    public function storeVillage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'district_id' => ['required', 'integer', 'exists:districts,id'],
            'kode_kelurahan_desa' => ['required', 'string', 'max:32', 'regex:/^[0-9.]+$/', 'unique:villages,kode_kelurahan_desa'],
            'nama_kelurahan_desa' => ['required', 'string', 'max:160'],
            'tipe' => ['sometimes', 'nullable', Rule::in(['Desa', 'Kelurahan', 'Gampong'])],
            'geom' => ['sometimes', 'nullable', 'array'],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
        ]);

        if (array_key_exists('geom', $validated) && is_array($validated['geom'])) {
            $validated['geom'] = $this->hierarchyService->parseRegionMultiPolygon($validated['geom'], 'geom');
        }

        $village = DB::transaction(function () use ($request, $validated): Village {
            $created = Village::query()->create($validated);
            $this->recordRegionAuditLog(
                $request,
                'village',
                'create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($validated),
            );

            return $created;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data desa/kelurahan berhasil ditambahkan.',
            'data' => $this->formatVillageSummary($village->load('district.regency.province')),
        ], 201);
    }

    public function updateVillage(Request $request, Village $village): JsonResponse
    {
        $validated = $request->validate([
            'district_id' => ['sometimes', 'integer', 'exists:districts,id'],
            'kode_kelurahan_desa' => ['sometimes', 'string', 'max:32', 'regex:/^[0-9.]+$/', Rule::unique('villages', 'kode_kelurahan_desa')->ignore($village->id)],
            'nama_kelurahan_desa' => ['sometimes', 'string', 'max:160'],
            'tipe' => ['sometimes', 'nullable', Rule::in(['Desa', 'Kelurahan', 'Gampong'])],
            'geom' => ['sometimes', 'nullable', 'array'],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
        ]);

        if (array_key_exists('geom', $validated) && is_array($validated['geom'])) {
            $validated['geom'] = $this->hierarchyService->parseRegionMultiPolygon($validated['geom'], 'geom');
        }

        $updated = DB::transaction(function () use ($request, $village, $validated): Village {
            $before = $this->snapshotSectorAttributes($village);
            $village->fill($validated)->save();
            $this->recordRegionAuditLog(
                $request,
                'village',
                'update',
                $village,
                $before,
                $this->snapshotSectorAttributes($village),
                array_keys($validated),
            );

            return $village;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data desa/kelurahan berhasil diperbarui.',
            'data' => $this->formatVillageSummary($updated->load('district.regency.province')),
        ]);
    }

    public function destroyVillage(Request $request, Village $village): JsonResponse
    {
        if ($this->hasSectorReferences('village_id', $village->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Desa/kelurahan tidak dapat dihapus karena masih memiliki data sektoral terkait.',
            ], 409);
        }

        DB::transaction(function () use ($request, $village): void {
            $before = $this->snapshotSectorAttributes($village);
            $this->recordRegionAuditLog($request, 'village', 'delete', $village, $before, null, ['id']);
            $village->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data desa/kelurahan berhasil dihapus.',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'level' => ['required', Rule::in(['provinces', 'regencies', 'districts', 'villages'])],
            'format' => ['sometimes', Rule::in(['csv', 'geojson'])],
            'source' => ['sometimes', 'nullable', 'string', 'max:160'],
            'source_year' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
            'dry_run' => ['sometimes', 'boolean'],
            'file' => ['required_without:rows', 'file', 'max:10240'],
            'rows' => ['required_without:file', 'array', 'min:1'],
        ]);

        $source = $validated['source'] ?? null;
        $sourceYear = isset($validated['source_year']) ? (int) $validated['source_year'] : null;
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        if ($request->hasFile('file')) {
            $summary = $this->importService->importFromFile(
                $validated['level'],
                $request->file('file')->getRealPath(),
                $validated['format'] ?? 'csv',
                $source,
                $sourceYear,
                $dryRun,
            );
        } else {
            $summary = $this->importService->importRows(
                $validated['level'],
                $validated['rows'],
                $source,
                $sourceYear,
                $dryRun,
            );
        }

        if (! $dryRun && (($summary['created'] ?? 0) > 0 || ($summary['updated'] ?? 0) > 0)) {
            $anchor = Province::query()->first() ?? new Province(['id' => 0]);
            $this->recordRegionAuditLog(
                $request,
                $validated['level'],
                'import',
                $anchor,
                null,
                $summary,
                ['import'],
            );
        }

        $statusCode = count($summary['errors'] ?? []) > 0 ? 422 : 200;

        return response()->json([
            'status' => $statusCode === 200 ? 'success' : 'error',
            'message' => $statusCode === 200
                ? 'Impor data master wilayah selesai diproses.'
                : 'Impor data master wilayah selesai dengan catatan validasi.',
            'data' => $summary,
        ], $statusCode);
    }

    public function spatialMatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tables' => ['sometimes', 'array'],
            'tables.*' => ['string', Rule::in([
                'populations',
                'health_facilities',
                'schools',
                'agricultural_lands',
                'disaster_incidents',
                'disaster_zones',
            ])],
            'overwrite_existing' => ['sometimes', 'boolean'],
        ]);

        $report = $this->spatialMatcherService->matchSectorRecords(
            $validated['tables'] ?? null,
            (bool) ($validated['overwrite_existing'] ?? false),
        );

        return response()->json([
            'status' => ($report['supported'] ?? false) ? 'success' : 'error',
            'message' => ($report['supported'] ?? false)
                ? 'Pencocokan spasial wilayah selesai diproses.'
                : ($report['message'] ?? 'Pencocokan spasial tidak didukung pada koneksi database ini.'),
            'data' => $report,
        ], ($report['supported'] ?? false) ? 200 : 422);
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function applyTextSearch(Builder $query, ?string $search, array $columns): void
    {
        if (! is_string($search) || trim($search) === '') {
            return;
        }
        $term = trim($search);
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
        $pattern = "%{$escaped}%";
        $operator = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        $query->where(function (Builder $q) use ($columns, $operator, $pattern): void {
            foreach ($columns as $index => $column) {
                if ($index === 0) {
                    $q->where($column, $operator, $pattern);
                } else {
                    $q->orWhere($column, $operator, $pattern);
                }
            }
        });
    }

    private function hasSectorReferences(string $foreignKeyColumn, int $regionId): bool
    {
        foreach ([
            'populations',
            'health_facilities',
            'schools',
            'agricultural_lands',
            'disaster_incidents',
            'disaster_zones',
        ] as $table) {
            if (DB::table($table)->where($foreignKeyColumn, $regionId)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function paginatedResponse(string $message, $paginator): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    private function emptyPaginatedResponse(string $message, int $perPage = 50): JsonResponse
    {
        // Missing hierarchy tables must not be reported as empty data.
        $missing = array_values(array_filter(
            ['provinces', 'regencies', 'districts', 'villages'],
            fn (string $table): bool => ! Schema::hasTable($table),
        ));

        return response()->json([
            'status' => 'MIGRATION_REQUIRED',
            'code' => 'SCHEMA_NOT_READY',
            'message' => 'Hierarki wilayah administrasi belum tersedia. Tabel wilayah belum dibuat oleh migrasi.',
            'missing_resources' => $missing,
        ], 503);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRegencySummary(Regency $regency): array
    {
        return [
            'id' => $regency->id,
            'province_id' => $regency->province_id,
            'kode_kabupaten_kota' => $regency->kode_kabupaten_kota,
            'kode_kemendagri' => $regency->kode_kemendagri,
            'nama_kabupaten_kota' => $regency->nama_kabupaten_kota,
            'tipe_wilayah' => $regency->tipe_wilayah,
            'has_geom' => $regency->geom !== null,
            'source' => $regency->source,
            'source_year' => $regency->source_year,
            'province' => $regency->province,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatDistrictSummary(District $district): array
    {
        return [
            'id' => $district->id,
            'regency_id' => $district->regency_id,
            'kode_kecamatan' => $district->kode_kecamatan,
            'kode_bps' => $district->kode_bps,
            'nama_kecamatan' => $district->nama_kecamatan,
            'latitude' => $district->latitude,
            'longitude' => $district->longitude,
            'has_geom' => $district->geom !== null,
            'source' => $district->source,
            'source_year' => $district->source_year,
            'regency' => $district->regency ? [
                'id' => $district->regency->id,
                'kode_kabupaten_kota' => $district->regency->kode_kabupaten_kota,
                'nama_kabupaten_kota' => $district->regency->nama_kabupaten_kota,
                'tipe_wilayah' => $district->regency->tipe_wilayah,
                'province' => $district->regency->province,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatVillageSummary(Village $village): array
    {
        return [
            'id' => $village->id,
            'district_id' => $village->district_id,
            'kode_kelurahan_desa' => $village->kode_kelurahan_desa,
            'nama_kelurahan_desa' => $village->nama_kelurahan_desa,
            'tipe' => $village->tipe,
            'has_geom' => $village->geom !== null,
            'source' => $village->source,
            'source_year' => $village->source_year,
            'district' => $village->district ? [
                'id' => $village->district->id,
                'kode_kecamatan' => $village->district->kode_kecamatan,
                'nama_kecamatan' => $village->district->nama_kecamatan,
                'regency' => $village->district->regency ? [
                    'id' => $village->district->regency->id,
                    'kode_kabupaten_kota' => $village->district->regency->kode_kabupaten_kota,
                    'nama_kabupaten_kota' => $village->district->regency->nama_kabupaten_kota,
                    'province' => $village->district->regency->province,
                ] : null,
            ] : null,
        ];
    }
}
