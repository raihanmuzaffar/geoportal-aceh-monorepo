<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Models\HealthFacility;
use App\Models\HealthService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HealthServiceController extends Controller
{
    use RecordsSectorAuditLog;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'health_facility_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'status_aktif' => ['sometimes', 'boolean'],
            'province_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'regency_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'district_code' => ['sometimes', 'nullable', 'string', 'max:24'],
            'village_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = HealthService::query()
            ->with([
                'healthFacility:id,name,type,status_aktif,regency_id,district_id,village_id',
                'healthFacility.regencyRegion:id,province_id,kode_kabupaten_kota,nama_kabupaten_kota,tipe_wilayah',
                'healthFacility.districtRegion:id,regency_id,kode_kecamatan,nama_kecamatan',
            ])
            ->orderBy('jenis_layanan')
            ->orderBy('id');

        if (! empty($validated['health_facility_id'])) {
            $query->where('health_facility_id', (int) $validated['health_facility_id']);
        }
        if (array_key_exists('status_aktif', $validated)) {
            $query->where('status_aktif', filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($validated['village_code'])) {
            $code = trim((string) $validated['village_code']);
            $query->whereHas('healthFacility.villageRegion', fn (Builder $q) => $q->where('kode_kelurahan_desa', $code));
        } elseif (! empty($validated['district_code'])) {
            $code = trim((string) $validated['district_code']);
            $query->whereHas('healthFacility.districtRegion', fn (Builder $q) => $q->where('kode_kecamatan', $code));
        } elseif (! empty($validated['regency_code'])) {
            $code = trim((string) $validated['regency_code']);
            $query->whereHas('healthFacility.regencyRegion', fn (Builder $q) => $q->where('kode_kabupaten_kota', $code));
        } elseif (! empty($validated['province_code'])) {
            $code = trim((string) $validated['province_code']);
            $query->whereHas('healthFacility.regencyRegion.province', fn (Builder $q) => $q->where('kode_provinsi', $code));
        }

        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped): void {
                $q->where('jenis_layanan', $op, "%{$escaped}%")
                    ->orWhere('kode_layanan', $op, "%{$escaped}%")
                    ->orWhere('keterangan', $op, "%{$escaped}%")
                    ->orWhereHas('healthFacility', fn (Builder $fq) => $fq->where('name', $op, "%{$escaped}%"));
            });
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar layanan kesehatan berhasil diambil.',
            'data' => $paginator->getCollection()->map(fn (HealthService $svc) => $this->serviceData($svc))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(HealthService $service): JsonResponse
    {
        $service->load([
            'healthFacility:id,name,type,status_aktif,regency_id,district_id,village_id',
            'healthFacility.regencyRegion:id,province_id,kode_kabupaten_kota,nama_kabupaten_kota,tipe_wilayah',
            'healthFacility.districtRegion:id,regency_id,kode_kecamatan,nama_kecamatan',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Detail layanan kesehatan berhasil diambil.',
            'data' => $this->serviceData($service),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'health_facility_id' => ['required', 'integer', 'exists:health_facilities,id'],
            'kode_layanan' => ['sometimes', 'nullable', 'string', 'max:40'],
            'jenis_layanan' => ['required', 'string', 'max:120'],
            'keterangan' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status_aktif' => ['sometimes', 'boolean'],
        ]);

        $facility = HealthFacility::query()->findOrFail($validated['health_facility_id']);
        $nextActive = $validated['status_aktif'] ?? true;
        if ($nextActive && ! ($facility->status_aktif ?? true)) {
            throw ValidationException::withMessages([
                'health_facility_id' => ['Fasilitas kesehatan tidak aktif dan tidak dapat menerima layanan aktif baru.'],
            ]);
        }

        if (! empty($validated['kode_layanan'])) {
            $kode = trim((string) $validated['kode_layanan']);
            $dup = HealthService::query()
                ->where('health_facility_id', $facility->id)
                ->where('kode_layanan', $kode)
                ->exists();
            if ($dup) {
                throw ValidationException::withMessages([
                    'kode_layanan' => ['Kode layanan sudah terdaftar pada fasilitas kesehatan tersebut.'],
                ]);
            }
            $validated['kode_layanan'] = $kode;
        }

        $service = DB::transaction(function () use ($request, $validated): HealthService {
            $created = HealthService::query()->create($validated);
            $this->recordSectorAuditLog(
                $request,
                'kesehatan',
                'service_create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($validated),
            );

            return $created;
        });

        $service->load([
            'healthFacility:id,name,type,status_aktif,regency_id,district_id,village_id',
            'healthFacility.regencyRegion:id,province_id,kode_kabupaten_kota,nama_kabupaten_kota,tipe_wilayah',
            'healthFacility.districtRegion:id,regency_id,kode_kecamatan,nama_kecamatan',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Layanan kesehatan berhasil ditambahkan.',
            'data' => $this->serviceData($service),
        ], 201);
    }

    public function update(Request $request, HealthService $service): JsonResponse
    {
        $validated = $request->validate([
            'health_facility_id' => ['sometimes', 'required', 'integer', 'exists:health_facilities,id'],
            'kode_layanan' => ['sometimes', 'nullable', 'string', 'max:40'],
            'jenis_layanan' => ['sometimes', 'required', 'string', 'max:120'],
            'keterangan' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status_aktif' => ['sometimes', 'boolean'],
        ]);

        $targetFacilityId = (int) ($validated['health_facility_id'] ?? $service->health_facility_id);
        $targetActive = array_key_exists('status_aktif', $validated)
            ? filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN)
            : (bool) $service->status_aktif;

        $facility = HealthFacility::query()->findOrFail($targetFacilityId);
        if ($targetActive && ! ($facility->status_aktif ?? true)) {
            throw ValidationException::withMessages([
                'health_facility_id' => ['Fasilitas kesehatan target berstatus nonaktif.'],
            ]);
        }

        $targetKode = array_key_exists('kode_layanan', $validated)
            ? ($validated['kode_layanan'] !== null ? trim((string) $validated['kode_layanan']) : null)
            : $service->kode_layanan;
        if ($targetKode !== null && $targetKode !== '') {
            $dup = HealthService::query()
                ->where('health_facility_id', $targetFacilityId)
                ->where('kode_layanan', $targetKode)
                ->where('id', '!=', $service->id)
                ->exists();
            if ($dup) {
                throw ValidationException::withMessages([
                    'kode_layanan' => ['Kode layanan sudah terdaftar pada fasilitas kesehatan tersebut.'],
                ]);
            }
            $validated['kode_layanan'] = $targetKode;
        }

        $updated = DB::transaction(function () use ($request, $service, $validated): HealthService {
            $before = $this->snapshotSectorAttributes($service);
            $service->fill($validated)->save();
            $fresh = $service->refresh();

            $this->recordSectorAuditLog(
                $request,
                'kesehatan',
                'service_update',
                $fresh,
                $before,
                $this->snapshotSectorAttributes($fresh),
                array_keys($validated),
            );

            return $fresh;
        });

        $updated->load([
            'healthFacility:id,name,type,status_aktif,regency_id,district_id,village_id',
            'healthFacility.regencyRegion:id,province_id,kode_kabupaten_kota,nama_kabupaten_kota,tipe_wilayah',
            'healthFacility.districtRegion:id,regency_id,kode_kecamatan,nama_kecamatan',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Layanan kesehatan berhasil diperbarui.',
            'data' => $this->serviceData($updated),
        ]);
    }

    public function destroy(Request $request, HealthService $service): JsonResponse
    {
        DB::transaction(function () use ($request, $service): void {
            $before = $this->snapshotSectorAttributes($service);
            $this->recordSectorAuditLog($request, 'kesehatan', 'service_delete', $service, $before, null, ['id']);
            $service->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Layanan kesehatan berhasil dihapus.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceData(HealthService $service): array
    {
        return [
            'id' => $service->id,
            'health_facility_id' => $service->health_facility_id,
            'kode_layanan' => $service->kode_layanan,
            'jenis_layanan' => $service->jenis_layanan,
            'keterangan' => $service->keterangan,
            'status_aktif' => (bool) $service->status_aktif,
            'health_facility' => $service->healthFacility ? [
                'id' => $service->healthFacility->id,
                'name' => $service->healthFacility->name,
                'type' => $service->healthFacility->type,
                'status_aktif' => (bool) ($service->healthFacility->status_aktif ?? true),
                'region' => $service->healthFacility->toRegionMetadata(),
            ] : null,
            'created_at' => $service->created_at,
            'updated_at' => $service->updated_at,
        ];
    }
}
