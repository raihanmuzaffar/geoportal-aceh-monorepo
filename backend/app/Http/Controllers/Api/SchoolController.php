<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Api\Concerns\ValidatesPostgisGeometry;
use App\Http\Controllers\Controller;
use App\Models\EducationLevel;
use App\Models\School;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SchoolController extends Controller
{
    use IntegratesMasterRegion, ValidatesPostgisGeometry, RecordsSectorAuditLog;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'level' => ['sometimes', 'in:SD,SMP,SMA,SMK'],
            'jenjang_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:Negeri,Swasta'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = $this->filteredQuery($validated);
        $this->applyBboxFilter($query, 'location', $validated['bbox'] ?? null);

        $schools = $query
            ->orderBy('name')
            ->paginate($validated['per_page'] ?? 10);

        return response()->json([
            'status' => 'success',
            'message' => 'Schools data retrieved successfully',
            'data' => $schools->getCollection()
                ->map(fn (School $school) => $this->schoolData($school))
                ->values(),
            'meta' => [
                'current_page' => $schools->currentPage(),
                'last_page' => $schools->lastPage(),
                'per_page' => $schools->perPage(),
                'total' => $schools->total(),
            ],
        ]);
    }

    public function geojson(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'level' => ['sometimes', 'in:SD,SMP,SMA,SMK'],
            'jenjang_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:Negeri,Swasta'],
        ], $this->regionFilterRules(withBbox: true)));

        $query = $this->filteredQuery($validated);
        $this->applyBboxFilter($query, 'location', $validated['bbox'] ?? null);

        $schools = $query
            ->orderBy('name')
            ->limit(5000)
            ->get();

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $schools->map(fn (School $school) => [
                'type' => 'Feature',
                'id' => $school->id,
                'geometry' => $school->location?->toGeoJsonArray(),
                'properties' => array_merge([
                    'id' => $school->id,
                    'name' => $school->name,
                    'level' => $school->level,
                    'jenjang_id' => $school->jenjang_id,
                    'jenjang_nama' => $school->educationLevel?->nama_jenjang,
                    'status' => $school->status,
                ], $this->regionResponseData($school)),
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated = $this->resolveEducationLevel($validated);
        $validated = $this->mergeResolvedRegionColumns($validated);
        $validated['location'] = $this->parsePointWithSrid($validated['location']);

        $school = DB::transaction(function () use ($request, $validated): School {
            $school = School::query()->create($validated);

            $this->recordSectorAuditLog(
                $request,
                'pendidikan',
                'create',
                $school,
                before: null,
                after: $this->snapshotSectorAttributes($school),
                changedFields: array_keys($validated),
            );

            return $school;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'School created successfully',
            'data' => $this->schoolData($school->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'educationLevel:id,kode_jenjang,nama_jenjang'])),
        ], 201);
    }

    public function show(School $school): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'School retrieved successfully',
            'data' => $this->schoolData($school->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'educationLevel:id,kode_jenjang,nama_jenjang'])),
        ]);
    }

    public function update(Request $request, School $school): JsonResponse
    {
        $validated = $request->validate($this->rules(required: false));
        $validated = $this->resolveEducationLevel($validated, $school);
        $validated = $this->mergeResolvedRegionColumns($validated, $school);

        if (array_key_exists('location', $validated)) {
            $validated['location'] = $this->parsePointWithSrid($validated['location']);
        }

        $updated = DB::transaction(function () use ($request, $school, $validated): School {
            $before = $this->snapshotSectorAttributes($school);
            $school->update($validated);
            $fresh = $school->refresh();

            $this->recordSectorAuditLog(
                $request,
                'pendidikan',
                'update',
                $fresh,
                before: $before,
                after: $this->snapshotSectorAttributes($fresh),
                changedFields: array_keys($validated),
            );

            return $fresh;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'School updated successfully',
            'data' => $this->schoolData($updated),
        ]);
    }

    public function destroy(Request $request, School $school)
    {
        DB::transaction(function () use ($request, $school): void {
            $before = $this->snapshotSectorAttributes($school);
            $school->delete();

            $this->recordSectorAuditLog(
                $request,
                'pendidikan',
                'delete',
                $school,
                before: $before,
                after: null,
                changedFields: array_keys($before),
            );
        });

        return response()->noContent();
    }

    private function filteredQuery(array $filters)
    {
        $query = School::query()
            ->withMasterRegions()
            ->with('educationLevel:id,kode_jenjang,nama_jenjang,status_aktif')
            ->when($filters['level'] ?? null, fn ($query, $value) => $query->where('level', $value))
            ->when($filters['jenjang_id'] ?? null, fn ($query, $value) => $query->where('jenjang_id', (int) $value))
            ->when($filters['status'] ?? null, fn ($query, $value) => $query->where('status', $value));

        return $this->applyRegionFilters($query, $filters);
    }

    private function rules(bool $required = true): array
    {
        $presence = $required ? ['required'] : ['sometimes', 'required'];

        return array_merge(
            [
                'name' => [...$presence, 'string', 'max:255'],
                'level' => $required ? ['required_without:jenjang_id', 'in:SD,SMP,SMA,SMK'] : ['sometimes', 'required', 'in:SD,SMP,SMA,SMK'],
                'jenjang_id' => ['sometimes', 'nullable', 'integer', 'exists:jenjang_pendidikan,id'],
                'status' => [...$presence, 'in:Negeri,Swasta'],
            ],
            $this->regionWriteRules(),
            $this->pointGeometryRules(
                'location',
                $presence,
                'Lokasi sekolah harus berupa GeoJSON Point yang valid dan tidak boleh kosong.',
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function resolveEducationLevel(array $validated, ?School $existing = null): array
    {
        if (array_key_exists('jenjang_id', $validated) && $validated['jenjang_id'] !== null) {
            $eduLevel = EducationLevel::query()->findOrFail($validated['jenjang_id']);
            if (! $eduLevel->status_aktif) {
                throw ValidationException::withMessages([
                    'jenjang_id' => ['Master jenjang pendidikan yang dipilih berstatus nonaktif.'],
                ]);
            }

            $kode = strtoupper(trim($eduLevel->kode_jenjang));
            $requestedLevel = $validated['level'] ?? ($existing?->level);
            if (! isset($validated['level'])) {
                if (! in_array($kode, ['SD', 'SMP', 'SMA', 'SMK'], true)) {
                    throw ValidationException::withMessages([
                        'jenjang_id' => ["Kode jenjang '{$kode}' belum didukung pada constraint tabel schools (hanya SD, SMP, SMA, SMK)."],
                    ]);
                }
                $validated['level'] = $kode;
            } elseif ($requestedLevel !== $kode) {
                throw ValidationException::withMessages([
                    'level' => ["Field level ({$requestedLevel}) tidak konsisten dengan jenjang_id ({$kode})."],
                ]);
            }
        } elseif (! empty($validated['level'])) {
            $matching = EducationLevel::query()
                ->where('kode_jenjang', strtoupper((string) $validated['level']))
                ->where('status_aktif', true)
                ->first();
            if ($matching !== null) {
                $validated['jenjang_id'] = $matching->id;
            }
        }

        return $validated;
    }

    private function schoolData(School $school): array
    {
        return array_merge([
            'id' => $school->id,
            'name' => $school->name,
            'level' => $school->level,
            'jenjang_id' => $school->jenjang_id,
            'jenjang' => $school->educationLevel ? [
                'id' => $school->educationLevel->id,
                'kode_jenjang' => $school->educationLevel->kode_jenjang,
                'nama_jenjang' => $school->educationLevel->nama_jenjang,
            ] : null,
            'status' => $school->status,
            'location' => $school->location?->toGeoJsonArray(),
            'created_at' => $school->created_at,
            'updated_at' => $school->updated_at,
        ], $this->regionResponseData($school));
    }
}
