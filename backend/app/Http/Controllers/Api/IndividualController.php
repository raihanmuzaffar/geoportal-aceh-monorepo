<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Http\Resources\IndividualResource;
use App\Models\FamilyMember;
use App\Models\Individual;
use App\Services\OperatorScopeService;
use App\Services\SensitiveDataCipher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IndividualController extends Controller
{
    use IntegratesMasterRegion, RecordsSectorAuditLog;

    private const MAX_EXPORT_ROWS = 1000;

    public function __construct(
        private readonly OperatorScopeService $scopeService,
        private readonly SensitiveDataCipher $cipher,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());

        $validated = $request->validate(array_merge([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'jenis_kelamin' => ['sometimes', 'nullable', Rule::in(['L', 'P'])],
            'status_aktif' => ['sometimes', 'boolean'],
            'pekerjaan' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], $this->regionFilterRules()));

        $query = Individual::query()
            ->withMasterRegions()
            ->with([
                'educationLevel:id,kode_jenjang,nama_jenjang',
                'activeFamilyMembership.family:id,kode_keluarga',
            ])
            ->orderByDesc('id');

        $this->scopeService->applyQueryRegionScope($query, $request->user());
        $this->applyRegionFilters($query, $validated);

        if (! empty($validated['jenis_kelamin'])) {
            $query->where('jenis_kelamin', $validated['jenis_kelamin']);
        }
        if (array_key_exists('status_aktif', $validated)) {
            $query->where('status_aktif', filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($validated['pekerjaan'])) {
            $escapedJob = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $validated['pekerjaan']));
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where('pekerjaan', $op, "%{$escapedJob}%");
        }
        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $digits = preg_replace('/\D+/', '', $term) ?? '';
            if (strlen($digits) === 16) {
                $query->where('nik_hmac', $this->cipher->hmacLookup('nik', $digits));
            } else {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
                $query->where(function (Builder $q) use ($op, $escaped): void {
                    $q->where('kode_individu', $op, "%{$escaped}%")
                        ->orWhere('pekerjaan', $op, "%{$escaped}%")
                        ->orWhere('pendidikan_terakhir', $op, "%{$escaped}%")
                        ->orWhere('sumber_data', $op, "%{$escaped}%");
                });
            }
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar individu berhasil diambil.',
            'data' => $paginator->getCollection()
                ->map(fn (Individual $ind) => (new IndividualResource($ind, false))->resolve($request))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, Individual $individual): JsonResponse
    {
        $this->scopeService->assertRegionInScope(
            $request->user(),
            $individual->regency_id,
            $individual->district_id,
            $individual->village_id,
        );

        $individual->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'educationLevel:id,kode_jenjang,nama_jenjang',
            'activeFamilyMembership.family:id,kode_keluarga',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Detail individu berhasil diambil.',
            'data' => (new IndividualResource($individual, false))->resolve($request),
        ]);
    }

    public function sensitiveDetail(Request $request, Individual $individual): JsonResponse
    {
        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $individual->regency_id,
                $individual->district_id,
                $individual->village_id,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'individu', $e->getMessage(), $individual->id);
            throw $e;
        }

        $this->recordResidentAuditLog(
            $request,
            'individu',
            'read_sensitive',
            $individual,
            null,
            ['kode_individu' => $individual->kode_individu, 'fields_scope' => 'detail'],
            ['read_sensitive'],
        );

        $individual->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'educationLevel:id,kode_jenjang,nama_jenjang',
            'activeFamilyMembership.family:id,kode_keluarga',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Detail sensitif individu berhasil diambil.',
            'data' => (new IndividualResource($individual, true))->resolve($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);

        if (empty($validated['regency_id'])) {
            throw ValidationException::withMessages([
                'regency_id' => ['Individu wajib terhubung minimal ke kabupaten/kota resmi pada master wilayah.'],
            ]);
        }

        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                (int) $validated['regency_id'],
                $validated['district_id'] ?? null,
                $validated['village_id'] ?? null,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'individu', $e->getMessage());
            throw $e;
        }

        $attributes = $this->mapWritableAttributes($validated, null, $request);

        $individual = DB::transaction(function () use ($request, $attributes): Individual {
            $created = Individual::query()->create($attributes);
            $this->recordResidentAuditLog(
                $request,
                'individu',
                'create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($attributes),
            );

            return $created;
        });

        $individual->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'educationLevel:id,kode_jenjang,nama_jenjang']);

        return response()->json([
            'status' => 'success',
            'message' => 'Data individu berhasil disimpan.',
            'data' => (new IndividualResource($individual, true))->resolve($request),
        ], 201);
    }

    public function update(Request $request, Individual $individual): JsonResponse
    {
        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $individual->regency_id,
                $individual->district_id,
                $individual->village_id,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'individu', $e->getMessage(), $individual->id);
            throw $e;
        }

        $validated = $request->validate($this->rules($individual));
        $validated = $this->mergeResolvedRegionColumns($validated, $individual);

        $targetRegencyId = $validated['regency_id'] ?? $individual->regency_id;
        $targetDistrictId = array_key_exists('district_id', $validated) ? $validated['district_id'] : $individual->district_id;
        $targetVillageId = array_key_exists('village_id', $validated) ? $validated['village_id'] : $individual->village_id;

        if ($targetRegencyId === null) {
            throw ValidationException::withMessages([
                'regency_id' => ['Kabupaten/kota individu tidak boleh kosong.'],
            ]);
        }

        try {
            $this->scopeService->assertRegionInScope($request->user(), (int) $targetRegencyId, $targetDistrictId, $targetVillageId);
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'individu', $e->getMessage(), $individual->id);
            throw $e;
        }

        $attributes = $this->mapWritableAttributes($validated, $individual, $request);

        DB::transaction(function () use ($request, $individual, $attributes): void {
            $before = $this->snapshotSectorAttributes($individual);
            $individual->update($attributes);
            $this->recordResidentAuditLog(
                $request,
                'individu',
                'update',
                $individual,
                $before,
                $this->snapshotSectorAttributes($individual->fresh()),
                array_keys($attributes),
            );
        });

        $individual->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'educationLevel:id,kode_jenjang,nama_jenjang']);

        return response()->json([
            'status' => 'success',
            'message' => 'Data individu berhasil diperbarui.',
            'data' => (new IndividualResource($individual, true))->resolve($request),
        ]);
    }

    public function destroy(Request $request, Individual $individual): JsonResponse
    {
        $hasActiveMembership = FamilyMember::query()
            ->where('individu_id', $individual->id)
            ->where('status_aktif', true)
            ->whereNull('ended_at')
            ->exists();

        if ($hasActiveMembership) {
            return response()->json([
                'status' => 'error',
                'code' => 'INDIVIDUAL_HAS_ACTIVE_FAMILY',
                'message' => 'Individu masih berstatus anggota aktif dalam keluarga. Akhiri keanggotaan keluarga terlebih dahulu.',
            ], 409);
        }

        DB::transaction(function () use ($request, $individual): void {
            $before = $this->snapshotSectorAttributes($individual);
            $this->recordResidentAuditLog($request, 'individu', 'delete', $individual, $before, null, ['deleted_at']);
            $individual->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data individu berhasil dihapus secara lunak.',
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());
        $validated = $request->validate($this->regionFilterRules());

        $query = Individual::query()->withMasterRegions()->orderBy('kode_individu');
        $this->scopeService->applyQueryRegionScope($query, $request->user());
        $this->applyRegionFilters($query, $validated);

        $rows = $query->limit(self::MAX_EXPORT_ROWS)->get();

        $anchor = $rows->first() ?? new Individual(['id' => 0]);
        $this->recordResidentAuditLog(
            $request,
            'individu',
            'export',
            $anchor,
            null,
            ['exported_count' => $rows->count(), 'pii_included' => false, 'limit' => self::MAX_EXPORT_ROWS],
            ['export'],
        );

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            // Ekspor anonim default: tanpa NIK, tanpa nama lengkap, tanpa tanggal lahir lengkap, tanpa alamat rinci.
            fputcsv($out, [
                'kode_individu',
                'jenis_kelamin',
                'tahun_lahir',
                'status_perkawinan',
                'pendidikan_terakhir',
                'pekerjaan',
                'status_aktif',
                'kode_kabupaten_kota',
                'nama_kabupaten_kota',
                'kode_kecamatan',
                'nama_kecamatan',
            ]);
            foreach ($rows as $ind) {
                $region = $ind->toRegionMetadata();
                fputcsv($out, [
                    $this->sanitizeCsvCell($ind->kode_individu),
                    $this->sanitizeCsvCell($ind->jenis_kelamin),
                    $ind->tahun_lahir ?? '',
                    $this->sanitizeCsvCell($ind->status_perkawinan ?? ''),
                    $this->sanitizeCsvCell($ind->pendidikan_terakhir ?? ''),
                    $this->sanitizeCsvCell($ind->pekerjaan ?? ''),
                    $ind->status_aktif ? 'aktif' : 'nonaktif',
                    $this->sanitizeCsvCell($region['regency']['kode_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvCell($region['regency']['nama_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvCell($region['district']['kode_kecamatan'] ?? ''),
                    $this->sanitizeCsvCell($region['district']['nama_kecamatan'] ?? ''),
                ]);
            }
            fclose($out);
        }, 'rekap-individu-teranonimasi.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?Individual $existing = null): array
    {
        $presence = $existing === null ? ['required'] : ['sometimes', 'required'];

        return array_merge([
            'kode_individu' => [
                ...$presence,
                'string',
                'max:40',
                Rule::unique('individu', 'kode_individu')->ignore($existing?->id),
            ],
            'nik' => ['sometimes', 'nullable', 'string', 'regex:/^\d{16}$/'],
            'nama_lengkap' => [...$presence, 'string', 'min:2', 'max:180'],
            'jenis_kelamin' => [...$presence, Rule::in(['L', 'P'])],
            'tempat_lahir' => ['sometimes', 'nullable', 'string', 'max:120'],
            'tanggal_lahir' => ['sometimes', 'nullable', 'date', 'before_or_equal:today', 'after_or_equal:1900-01-01'],
            'tahun_lahir' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:' . date('Y')],
            'status_perkawinan' => ['sometimes', 'nullable', Rule::in(['Belum Kawin', 'Kawin', 'Cerai Hidup', 'Cerai Mati'])],
            'pekerjaan' => ['sometimes', 'nullable', 'string', 'max:120'],
            'jenjang_pendidikan_id' => ['sometimes', 'nullable', 'integer', 'exists:jenjang_pendidikan,id'],
            'pendidikan_terakhir' => ['sometimes', 'nullable', 'string', 'max:80'],
            'alamat_ktp' => ['sometimes', 'nullable', 'string', 'max:500'],
            'status_aktif' => ['sometimes', 'boolean'],
            'tanggal_pendataan' => [...$presence, 'date', 'before_or_equal:today'],
            'sumber_data' => [...$presence, 'string', 'max:180'],
        ], $this->regionWriteRules());
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function mapWritableAttributes(array $validated, ?Individual $existing, Request $request): array
    {
        $attributes = [];
        $directFields = [
            'kode_individu',
            'nama_lengkap',
            'jenis_kelamin',
            'status_perkawinan',
            'pekerjaan',
            'jenjang_pendidikan_id',
            'pendidikan_terakhir',
            'status_aktif',
            'province_id',
            'regency_id',
            'district_id',
            'village_id',
            'tanggal_pendataan',
            'sumber_data',
        ];

        foreach ($directFields as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field];
            }
        }

        if (array_key_exists('nik', $validated)) {
            $nik = $validated['nik'] !== null ? trim((string) $validated['nik']) : null;
            if ($nik === null || $nik === '') {
                $attributes['nik_encrypted'] = null;
                $attributes['nik_hmac'] = null;
                $attributes['nik_last4'] = null;
            } else {
                $hmac = $this->cipher->hmacLookup('nik', $nik);
                $dup = Individual::query()
                    ->withTrashed()
                    ->where('nik_hmac', $hmac)
                    ->when($existing !== null, fn (Builder $q) => $q->where('id', '!=', $existing->id))
                    ->exists();
                if ($dup) {
                    throw ValidationException::withMessages([
                        'nik' => ['NIK tersebut sudah terdaftar pada data individu lain.'],
                    ]);
                }
                $attributes['nik_encrypted'] = $nik;
                $attributes['nik_hmac'] = $hmac;
                $attributes['nik_last4'] = $this->cipher->extractLastFour($nik);
            }
        }

        if (array_key_exists('tempat_lahir', $validated)) {
            $attributes['tempat_lahir_encrypted'] = $validated['tempat_lahir'];
        }
        if (array_key_exists('tanggal_lahir', $validated)) {
            $dob = $validated['tanggal_lahir'];
            $attributes['tanggal_lahir_encrypted'] = $dob;
            if ($dob !== null && ! array_key_exists('tahun_lahir', $validated)) {
                $attributes['tahun_lahir'] = (int) substr((string) $dob, 0, 4);
            }
        }
        if (array_key_exists('tahun_lahir', $validated)) {
            $attributes['tahun_lahir'] = $validated['tahun_lahir'];
        }
        if (array_key_exists('alamat_ktp', $validated)) {
            $attributes['alamat_ktp_encrypted'] = $validated['alamat_ktp'];
        }

        if ($existing === null) {
            $attributes['status_aktif'] = $attributes['status_aktif'] ?? true;
            $attributes['created_by'] = $request->user()?->id;
        }
        $attributes['updated_by'] = $request->user()?->id;

        return $attributes;
    }

    private function sanitizeCsvCell(?string $value): string
    {
        $raw = (string) ($value ?? '');
        if ($raw !== '' && in_array($raw[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $raw;
        }

        return $raw;
    }
}
