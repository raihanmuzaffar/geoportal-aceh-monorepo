<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Services\AnnualSectorMetricService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Provides typed annual metrics CRUD and ML readiness inspection across 5 sectors.
 */
class AnnualMetricController extends Controller
{
    use IntegratesMasterRegion, RecordsSectorAuditLog;

    public function __construct(
        private readonly AnnualSectorMetricService $metricService,
    ) {}

    public function index(Request $request, string $sector): JsonResponse
    {
        if (! $this->metricService->isTableReady($sector)) {
            $missing = $this->metricService->missingAnnualMetricResources();

            return response()->json([
                'status' => 'MIGRATION_REQUIRED',
                'code' => 'SCHEMA_NOT_READY',
                'message' => "Tabel metrik tahunan {$sector} belum tersedia. Beberapa fitur tidak akan berfungsi hingga migrasi diterapkan.",
                'missing_resources' => $missing,
            ], 503);
        }

        $modelClass = $this->metricService->resolveModelClass($sector);

        $validated = $request->validate(array_merge([
            'tahun' => ['sometimes', 'nullable', 'integer', 'min:1945', 'max:2100'],
            'is_verified' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], $this->regionFilterRules()));

        $query = $modelClass::query()
            ->withMasterRegions()
            ->orderByDesc('tahun')
            ->orderBy('kode_wilayah');

        if (! empty($validated['tahun'])) {
            $query->where('tahun', (int) $validated['tahun']);
        }
        if (array_key_exists('is_verified', $validated)) {
            $query->where('is_verified', filter_var($validated['is_verified'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped, $sector): void {
                $q->where('kode_wilayah', $op, "%{$escaped}%")
                    ->orWhere('sumber_data', $op, "%{$escaped}%");
                if ($sector === 'pertanian') {
                    $q->orWhere('komoditas', $op, "%{$escaped}%");
                } elseif ($sector === 'kebencanaan') {
                    $q->orWhere('jenis_bencana', $op, "%{$escaped}%");
                }
            });
        }

        $this->applyRegionFilters($query, $validated);

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Metrik tahunan sektor berhasil diambil.',
            'sector' => strtolower(trim($sector)),
            'data' => $paginator->getCollection()->map(fn (Model $row) => $this->formatMetricRow($row))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function mlReadiness(string $sector): JsonResponse
    {
        $report = $this->metricService->evaluateMlReadiness($sector);

        return response()->json([
            'status' => 'success',
            'message' => 'Ringkasan kesiapan metrik tahunan untuk ML berhasil dihitung.',
            'data' => $report,
        ]);
    }

    public function store(Request $request, string $sector): JsonResponse
    {
        if (! $this->metricService->isTableReady($sector)) {
            return response()->json([
                'status' => 'error',
                'code' => 'SCHEMA_NOT_READY',
                'message' => 'Tabel metrik tahunan untuk sektor ini belum tersedia. Jalankan migrasi terlebih dahulu.',
                'data' => null,
            ], 503);
        }

        $modelClass = $this->metricService->resolveModelClass($sector);
        $validated = $request->validate($this->metricService->validationRules($sector, required: true));
        if (($request->user()?->role ?? null) !== 'admin') {
            $validated['is_verified'] = false;
        }
        $prepared = $this->metricService->preparePayload($sector, $validated);
        $prepared['created_by'] = $request->user()?->id;

        $record = DB::transaction(function () use ($request, $sector, $modelClass, $prepared): Model {
            $created = $modelClass::query()->create($prepared);
            $this->recordSectorAuditLog(
                $request,
                strtolower(trim($sector)),
                'annual_metric_create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($prepared),
            );

            return $created;
        });

        $record->load(['regencyRegion.province', 'districtRegion', 'villageRegion']);

        return response()->json([
            'status' => 'success',
            'message' => 'Metrik tahunan sektor berhasil disimpan.',
            'data' => $this->formatMetricRow($record),
        ], 201);
    }

    public function update(Request $request, string $sector, int $id): JsonResponse
    {
        if (! $this->metricService->isTableReady($sector)) {
            return response()->json([
                'status' => 'error',
                'code' => 'SCHEMA_NOT_READY',
                'message' => 'Tabel metrik tahunan untuk sektor ini belum tersedia. Jalankan migrasi terlebih dahulu.',
                'data' => null,
            ], 503);
        }

        $modelClass = $this->metricService->resolveModelClass($sector);
        $record = $modelClass::query()->findOrFail($id);

        $validated = $request->validate($this->metricService->validationRules($sector, required: false));
        if (($request->user()?->role ?? null) !== 'admin') {
            unset($validated['is_verified']);
        }
        $prepared = $this->metricService->preparePayload($sector, $validated, $record);

        $updated = DB::transaction(function () use ($request, $sector, $record, $prepared): Model {
            $before = $this->snapshotSectorAttributes($record);
            $record->fill($prepared)->save();
            $fresh = $record->refresh();

            $this->recordSectorAuditLog(
                $request,
                strtolower(trim($sector)),
                'annual_metric_update',
                $fresh,
                $before,
                $this->snapshotSectorAttributes($fresh),
                array_keys($prepared),
            );

            return $fresh;
        });

        $updated->load(['regencyRegion.province', 'districtRegion', 'villageRegion']);

        return response()->json([
            'status' => 'success',
            'message' => 'Metrik tahunan sektor berhasil diperbarui.',
            'data' => $this->formatMetricRow($updated),
        ]);
    }

    public function destroy(Request $request, string $sector, int $id): JsonResponse
    {
        if (! $this->metricService->isTableReady($sector)) {
            return response()->json([
                'status' => 'error',
                'code' => 'SCHEMA_NOT_READY',
                'message' => 'Tabel metrik tahunan untuk sektor ini belum tersedia. Jalankan migrasi terlebih dahulu.',
                'data' => null,
            ], 503);
        }

        $modelClass = $this->metricService->resolveModelClass($sector);
        $record = $modelClass::query()->findOrFail($id);

        DB::transaction(function () use ($request, $sector, $record): void {
            $before = $this->snapshotSectorAttributes($record);
            $this->recordSectorAuditLog(
                $request,
                strtolower(trim($sector)),
                'annual_metric_delete',
                $record,
                $before,
                null,
                ['id'],
            );
            $record->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Metrik tahunan sektor berhasil dihapus.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatMetricRow(Model $row): array
    {
        $attrs = $row->toArray();
        unset(
            $attrs['regency_region'],
            $attrs['district_region'],
            $attrs['village_region'],
        );

        return array_merge($attrs, $this->regionResponseData($row));
    }
}
