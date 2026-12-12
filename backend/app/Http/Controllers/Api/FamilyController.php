<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Http\Resources\FamilyMemberResource;
use App\Http\Resources\FamilyResource;
use App\Models\Family;
use App\Models\FamilyAsset;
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

class FamilyController extends Controller
{
    use IntegratesMasterRegion, RecordsSectorAuditLog;

    private const MAX_EXPORT_ROWS = 1000;

    private const ALLOWED_RELATIONS = [
        'Kepala Keluarga',
        'Istri',
        'Suami',
        'Anak',
        'Orang Tua',
        'Famili Lain',
        'Lainnya',
    ];

    public function __construct(
        private readonly OperatorScopeService $scopeService,
        private readonly SensitiveDataCipher $cipher,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());

        $validated = $request->validate(array_merge([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'status_keluarga' => ['sometimes', 'nullable', Rule::in(['aktif', 'nonaktif', 'pindah', 'bubar'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], $this->regionFilterRules()));

        $query = Family::query()
            ->withMasterRegions()
            ->with([
                'headOfFamily:id,kode_individu,nama_lengkap',
                'activeOccupancy.house:id,kode_rumah,kondisi_bangunan',
            ])
            ->withCount(['activeMembers', 'assets'])
            ->orderByDesc('id');

        $this->scopeService->applyQueryRegionScope($query, $request->user());
        $this->applyRegionFilters($query, $validated);

        if (! empty($validated['status_keluarga'])) {
            $query->where('status_keluarga', $validated['status_keluarga']);
        }
        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $digits = preg_replace('/\D+/', '', $term) ?? '';
            if (strlen($digits) === 16) {
                $query->where('nomor_kk_hmac', $this->cipher->hmacLookup('nomor_kk', $digits));
            } else {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
                $query->where(function (Builder $q) use ($op, $escaped): void {
                    $q->where('kode_keluarga', $op, "%{$escaped}%")
                        ->orWhere('sumber_data', $op, "%{$escaped}%");
                });
            }
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar keluarga berhasil diambil.',
            'data' => $paginator->getCollection()
                ->map(fn (Family $family) => (new FamilyResource($family, false))->resolve($request))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, Family $family): JsonResponse
    {
        $this->scopeService->assertRegionInScope(
            $request->user(),
            $family->regency_id,
            $family->district_id,
            $family->village_id,
        );

        $family->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'headOfFamily:id,kode_individu,nama_lengkap',
            'activeOccupancy.house:id,kode_rumah,kondisi_bangunan',
            'members' => fn ($q) => $q->with('individual:id,kode_individu,nama_lengkap,jenis_kelamin,tahun_lahir,status_aktif')->orderByDesc('status_aktif')->orderByDesc('started_at'),
        ])->loadCount(['activeMembers', 'assets']);

        return response()->json([
            'status' => 'success',
            'message' => 'Detail keluarga berhasil diambil.',
            'data' => (new FamilyResource($family, false))->resolve($request),
        ]);
    }

    public function sensitiveDetail(Request $request, Family $family): JsonResponse
    {
        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $family->regency_id,
                $family->district_id,
                $family->village_id,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'keluarga', $e->getMessage(), $family->id);
            throw $e;
        }

        $this->recordResidentAuditLog(
            $request,
            'keluarga',
            'read_sensitive',
            $family,
            null,
            ['kode_keluarga' => $family->kode_keluarga, 'fields_scope' => 'detail'],
            ['read_sensitive'],
        );

        $family->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'headOfFamily:id,kode_individu,nama_lengkap',
            'activeOccupancy.house:id,kode_rumah,kondisi_bangunan',
            'members' => fn ($q) => $q->with('individual:id,kode_individu,nama_lengkap,jenis_kelamin,tahun_lahir,status_aktif')->orderByDesc('status_aktif')->orderByDesc('started_at'),
        ])->loadCount(['activeMembers', 'assets']);

        return response()->json([
            'status' => 'success',
            'message' => 'Detail sensitif keluarga berhasil diambil.',
            'data' => (new FamilyResource($family, true))->resolve($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);

        if (empty($validated['regency_id'])) {
            throw ValidationException::withMessages([
                'regency_id' => ['Keluarga wajib memiliki referensi kabupaten/kota resmi pada master wilayah.'],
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
            $this->recordDeniedResidentAccess($request, 'keluarga', $e->getMessage());
            throw $e;
        }

        $headId = (int) $validated['kepala_keluarga_id'];
        $head = Individual::query()->findOrFail($headId);
        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $head->regency_id,
                $head->district_id,
                $head->village_id,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'keluarga', $e->getMessage(), $head->id);
            throw $e;
        }
        if (! $head->status_aktif) {
            throw ValidationException::withMessages([
                'kepala_keluarga_id' => ['Individu kepala keluarga berstatus nonaktif.'],
            ]);
        }

        // Cegah keanggotaan aktif ganda pada keluarga lain.
        $existingActive = FamilyMember::query()
            ->where('individu_id', $headId)
            ->where('status_aktif', true)
            ->whereNull('ended_at')
            ->first();
        if ($existingActive) {
            throw ValidationException::withMessages([
                'kepala_keluarga_id' => ['Individu ini sudah menjadi anggota aktif di keluarga lain. Gunakan proses pindah keluarga terlebih dahulu.'],
            ]);
        }

        $attributes = $this->mapWritableAttributes($validated, null, $request);

        $family = DB::transaction(function () use ($request, $attributes, $headId, $validated): Family {
            $created = Family::query()->create($attributes);

            FamilyMember::query()->create([
                'keluarga_id' => $created->id,
                'individu_id' => $headId,
                'hubungan_kepala_keluarga' => 'Kepala Keluarga',
                'started_at' => $validated['tanggal_pendataan'],
                'status_aktif' => true,
                'alasan_perubahan' => 'Pembentukan data keluarga awal',
                'created_by' => $request->user()?->id,
            ]);

            $this->recordResidentAuditLog(
                $request,
                'keluarga',
                'create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($attributes),
            );

            return $created;
        });

        $family->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'headOfFamily:id,kode_individu,nama_lengkap'])
            ->loadCount(['activeMembers', 'assets']);

        return response()->json([
            'status' => 'success',
            'message' => 'Data keluarga berhasil disimpan.',
            'data' => (new FamilyResource($family, true))->resolve($request),
        ], 201);
    }

    public function update(Request $request, Family $family): JsonResponse
    {
        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $family->regency_id,
                $family->district_id,
                $family->village_id,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'keluarga', $e->getMessage(), $family->id);
            throw $e;
        }

        $validated = $request->validate($this->rules($family));
        $validated = $this->mergeResolvedRegionColumns($validated, $family);

        $targetRegency = $validated['regency_id'] ?? $family->regency_id;
        $targetDistrict = array_key_exists('district_id', $validated) ? $validated['district_id'] : $family->district_id;
        $targetVillage = array_key_exists('village_id', $validated) ? $validated['village_id'] : $family->village_id;
        if ($targetRegency === null) {
            throw ValidationException::withMessages(['regency_id' => ['Kabupaten/kota keluarga wajib terisi.']]);
        }

        $this->scopeService->assertRegionInScope($request->user(), (int) $targetRegency, $targetDistrict, $targetVillage);

        if (isset($validated['kepala_keluarga_id']) && (int) $validated['kepala_keluarga_id'] !== (int) $family->kepala_keluarga_id) {
            $newHeadId = (int) $validated['kepala_keluarga_id'];
            $activeInSameFamily = FamilyMember::query()
                ->where('keluarga_id', $family->id)
                ->where('individu_id', $newHeadId)
                ->where('status_aktif', true)
                ->whereNull('ended_at')
                ->first();

            if (! $activeInSameFamily) {
                throw ValidationException::withMessages([
                    'kepala_keluarga_id' => ['Kepala keluarga baru wajib terlebih dahulu berstatus anggota aktif di keluarga yang sama.'],
                ]);
            }
        }

        $attributes = $this->mapWritableAttributes($validated, $family, $request);

        DB::transaction(function () use ($request, $family, $attributes): void {
            $before = $this->snapshotSectorAttributes($family);

            if (isset($attributes['kepala_keluarga_id']) && (int) $attributes['kepala_keluarga_id'] !== (int) $family->kepala_keluarga_id) {
                FamilyMember::query()
                    ->where('keluarga_id', $family->id)
                    ->where('status_aktif', true)
                    ->whereNull('ended_at')
                    ->where('hubungan_kepala_keluarga', 'Kepala Keluarga')
                    ->update(['hubungan_kepala_keluarga' => 'Famili Lain']);

                FamilyMember::query()
                    ->where('keluarga_id', $family->id)
                    ->where('individu_id', (int) $attributes['kepala_keluarga_id'])
                    ->where('status_aktif', true)
                    ->whereNull('ended_at')
                    ->update(['hubungan_kepala_keluarga' => 'Kepala Keluarga']);
            }

            $family->update($attributes);

            $this->recordResidentAuditLog(
                $request,
                'keluarga',
                'update',
                $family,
                $before,
                $this->snapshotSectorAttributes($family->fresh()),
                array_keys($attributes),
            );
        });

        $family->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'headOfFamily:id,kode_individu,nama_lengkap'])
            ->loadCount(['activeMembers', 'assets']);

        return response()->json([
            'status' => 'success',
            'message' => 'Data keluarga berhasil diperbarui.',
            'data' => (new FamilyResource($family, true))->resolve($request),
        ]);
    }

    public function addMember(Request $request, Family $family): JsonResponse
    {
        $this->scopeService->assertRegionInScope($request->user(), $family->regency_id, $family->district_id, $family->village_id);

        $validated = $request->validate([
            'individu_id' => ['required', 'integer', 'exists:individu,id'],
            'hubungan_kepala_keluarga' => ['required', Rule::in(self::ALLOWED_RELATIONS)],
            'started_at' => ['required', 'date', 'before_or_equal:today'],
            'alasan_perubahan' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);

        $individual = Individual::query()->findOrFail((int) $validated['individu_id']);
        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $individual->regency_id,
                $individual->district_id,
                $individual->village_id,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'keluarga', $e->getMessage(), $individual->id);
            throw $e;
        }
        if (! $individual->status_aktif) {
            throw ValidationException::withMessages(['individu_id' => ['Individu berstatus nonaktif.']]);
        }

        $activeElsewhere = FamilyMember::query()
            ->where('individu_id', $individual->id)
            ->where('status_aktif', true)
            ->whereNull('ended_at')
            ->exists();

        if ($activeElsewhere) {
            throw ValidationException::withMessages([
                'individu_id' => ['Individu sudah berstatus anggota keluarga aktif. Gunakan aksi pindah keluarga agar histori tetap utuh.'],
            ]);
        }

        if ($validated['hubungan_kepala_keluarga'] === 'Kepala Keluarga') {
            $hasHead = FamilyMember::query()
                ->where('keluarga_id', $family->id)
                ->where('status_aktif', true)
                ->whereNull('ended_at')
                ->where('hubungan_kepala_keluarga', 'Kepala Keluarga')
                ->exists();
            if ($hasHead) {
                throw ValidationException::withMessages([
                    'hubungan_kepala_keluarga' => ['Keluarga ini sudah memiliki Kepala Keluarga aktif.'],
                ]);
            }
        }

        $membership = DB::transaction(function () use ($request, $family, $validated, $individual): FamilyMember {
            $member = FamilyMember::query()->create([
                'keluarga_id' => $family->id,
                'individu_id' => $individual->id,
                'hubungan_kepala_keluarga' => $validated['hubungan_kepala_keluarga'],
                'started_at' => $validated['started_at'],
                'status_aktif' => true,
                'alasan_perubahan' => $validated['alasan_perubahan'] ?? 'Penambahan anggota keluarga',
                'created_by' => $request->user()?->id,
            ]);

            if ($validated['hubungan_kepala_keluarga'] === 'Kepala Keluarga') {
                $family->update(['kepala_keluarga_id' => $individual->id]);
            }

            $this->recordResidentAuditLog(
                $request,
                'keluarga',
                'member_add',
                $member,
                null,
                $this->snapshotSectorAttributes($member),
                ['keluarga_id', 'individu_id', 'hubungan_kepala_keluarga', 'started_at'],
            );

            return $member;
        });

        $membership->load(['individual:id,kode_individu,nama_lengkap,jenis_kelamin,tahun_lahir,status_aktif', 'family:id,kode_keluarga,status_keluarga']);

        return response()->json([
            'status' => 'success',
            'message' => 'Anggota keluarga berhasil ditambahkan.',
            'data' => (new FamilyMemberResource($membership))->resolve($request),
        ], 201);
    }

    /**
     * Move an existing individual cleanly to a destination family while preserving temporal history.
     */
    public function transferMember(Request $request, Family $destinationFamily): JsonResponse
    {
        $this->scopeService->assertRegionInScope(
            $request->user(),
            $destinationFamily->regency_id,
            $destinationFamily->district_id,
            $destinationFamily->village_id,
        );

        $validated = $request->validate([
            'individu_id' => ['required', 'integer', 'exists:individu,id'],
            'hubungan_kepala_keluarga' => ['required', Rule::in(self::ALLOWED_RELATIONS)],
            'effective_date' => ['required', 'date', 'before_or_equal:today'],
            'alasan_perubahan' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);

        $individualId = (int) $validated['individu_id'];
        $individual = Individual::query()->findOrFail($individualId);
        try {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $individual->regency_id,
                $individual->district_id,
                $individual->village_id,
            );
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'keluarga', $e->getMessage(), $individual->id);
            throw $e;
        }

        $currentActive = FamilyMember::query()
            ->with('family')
            ->where('individu_id', $individualId)
            ->where('status_aktif', true)
            ->whereNull('ended_at')
            ->first();

        if ($currentActive && $currentActive->family) {
            $this->scopeService->assertRegionInScope(
                $request->user(),
                $currentActive->family->regency_id,
                $currentActive->family->district_id,
                $currentActive->family->village_id,
            );
            if ((int) $currentActive->keluarga_id === (int) $destinationFamily->id) {
                throw ValidationException::withMessages([
                    'individu_id' => ['Individu sudah menjadi anggota aktif pada keluarga tujuan ini.'],
                ]);
            }
            if ($currentActive->hubungan_kepala_keluarga === 'Kepala Keluarga') {
                throw ValidationException::withMessages([
                    'individu_id' => ['Kepala Keluarga aktif harus diganti terlebih dahulu di keluarga asal sebelum dipindahkan.'],
                ]);
            }
            if ($validated['effective_date'] < $currentActive->started_at->format('Y-m-d')) {
                throw ValidationException::withMessages([
                    'effective_date' => ['Tanggal efektif kepindahan tidak boleh mendahului tanggal mulai keanggotaan sebelumnya.'],
                ]);
            }
        }

        $newMembership = DB::transaction(function () use ($request, $currentActive, $destinationFamily, $validated, $individualId): FamilyMember {
            if ($currentActive) {
                $before = $this->snapshotSectorAttributes($currentActive);
                $currentActive->update([
                    'status_aktif' => false,
                    'ended_at' => $validated['effective_date'],
                    'alasan_perubahan' => $validated['alasan_perubahan'] ?? 'Pindah keluarga',
                ]);
                $this->recordResidentAuditLog(
                    $request,
                    'keluarga',
                    'member_end',
                    $currentActive,
                    $before,
                    $this->snapshotSectorAttributes($currentActive->fresh()),
                    ['status_aktif', 'ended_at'],
                );
            }

            $created = FamilyMember::query()->create([
                'keluarga_id' => $destinationFamily->id,
                'individu_id' => $individualId,
                'hubungan_kepala_keluarga' => $validated['hubungan_kepala_keluarga'],
                'started_at' => $validated['effective_date'],
                'status_aktif' => true,
                'alasan_perubahan' => $validated['alasan_perubahan'] ?? 'Pindah masuk keluarga',
                'created_by' => $request->user()?->id,
            ]);

            if ($validated['hubungan_kepala_keluarga'] === 'Kepala Keluarga') {
                $destinationFamily->update(['kepala_keluarga_id' => $individualId]);
            }

            $this->recordResidentAuditLog(
                $request,
                'keluarga',
                'member_transfer',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                ['keluarga_id', 'individu_id', 'started_at'],
            );

            return $created;
        });

        $newMembership->load(['individual:id,kode_individu,nama_lengkap,jenis_kelamin,tahun_lahir,status_aktif', 'family:id,kode_keluarga,status_keluarga']);

        return response()->json([
            'status' => 'success',
            'message' => 'Perpindahan keanggotaan keluarga berhasil dicatat dengan riwayat tetap terjaga.',
            'data' => (new FamilyMemberResource($newMembership))->resolve($request),
        ], 201);
    }

    public function destroy(Request $request, Family $family): JsonResponse
    {
        if (FamilyAsset::query()->where('keluarga_id', $family->id)->exists()) {
            return response()->json([
                'status' => 'error',
                'code' => 'FAMILY_HAS_ASSETS',
                'message' => 'Keluarga tidak dapat dihapus karena masih memiliki catatan aset keluarga.',
            ], 409);
        }

        DB::transaction(function () use ($request, $family): void {
            FamilyMember::query()
                ->where('keluarga_id', $family->id)
                ->where('status_aktif', true)
                ->update(['status_aktif' => false, 'ended_at' => now()->toDateString()]);

            $before = $this->snapshotSectorAttributes($family);
            $this->recordResidentAuditLog($request, 'keluarga', 'delete', $family, $before, null, ['deleted_at']);
            $family->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data keluarga berhasil dihapus secara lunak.',
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());
        $validated = $request->validate($this->regionFilterRules());

        $query = Family::query()
            ->withMasterRegions()
            ->withCount('activeMembers')
            ->orderBy('kode_keluarga');
        $this->scopeService->applyQueryRegionScope($query, $request->user());
        $this->applyRegionFilters($query, $validated);

        $rows = $query->limit(self::MAX_EXPORT_ROWS)->get();

        $anchor = $rows->first() ?? new Family(['id' => 0]);
        $this->recordResidentAuditLog(
            $request,
            'keluarga',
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
            // Ekspor anonim: tanpa nomor KK, tanpa nama kepala keluarga, tanpa alamat rinci.
            fputcsv($out, [
                'kode_keluarga',
                'status_keluarga',
                'jumlah_anggota_aktif',
                'tanggal_pendataan',
                'kode_kabupaten_kota',
                'nama_kabupaten_kota',
                'kode_kecamatan',
                'nama_kecamatan',
            ]);
            foreach ($rows as $fam) {
                $region = $fam->toRegionMetadata();
                fputcsv($out, [
                    $this->sanitizeCsvCell($fam->kode_keluarga),
                    $this->sanitizeCsvCell($fam->status_keluarga),
                    (int) ($fam->active_members_count ?? 0),
                    $fam->tanggal_pendataan?->format('Y-m-d') ?? '',
                    $this->sanitizeCsvCell($region['regency']['kode_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvCell($region['regency']['nama_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvCell($region['district']['kode_kecamatan'] ?? ''),
                    $this->sanitizeCsvCell($region['district']['nama_kecamatan'] ?? ''),
                ]);
            }
            fclose($out);
        }, 'rekap-keluarga-teranonimasi.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?Family $existing = null): array
    {
        $presence = $existing === null ? ['required'] : ['sometimes', 'required'];

        return array_merge([
            'kode_keluarga' => [
                ...$presence,
                'string',
                'max:40',
                Rule::unique('keluarga', 'kode_keluarga')->ignore($existing?->id),
            ],
            'nomor_kk' => ['sometimes', 'nullable', 'string', 'regex:/^\d{16}$/'],
            'kepala_keluarga_id' => [...$presence, 'integer', 'exists:individu,id'],
            'alamat_domisili' => ['sometimes', 'nullable', 'string', 'max:500'],
            'status_keluarga' => ['sometimes', Rule::in(['aktif', 'nonaktif', 'pindah', 'bubar'])],
            'tanggal_pendataan' => [...$presence, 'date', 'before_or_equal:today'],
            'sumber_data' => [...$presence, 'string', 'max:180'],
            'catatan_terbatas' => ['sometimes', 'nullable', 'string', 'max:500'],
        ], $this->regionWriteRules());
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function mapWritableAttributes(array $validated, ?Family $existing, Request $request): array
    {
        $attributes = [];
        foreach (['kode_keluarga', 'kepala_keluarga_id', 'status_keluarga', 'province_id', 'regency_id', 'district_id', 'village_id', 'tanggal_pendataan', 'sumber_data'] as $f) {
            if (array_key_exists($f, $validated)) {
                $attributes[$f] = $validated[$f];
            }
        }

        if (array_key_exists('nomor_kk', $validated)) {
            $kk = $validated['nomor_kk'] !== null ? trim((string) $validated['nomor_kk']) : null;
            if ($kk === null || $kk === '') {
                $attributes['nomor_kk_encrypted'] = null;
                $attributes['nomor_kk_hmac'] = null;
            } else {
                $hmac = $this->cipher->hmacLookup('nomor_kk', $kk);
                $dup = Family::query()
                    ->withTrashed()
                    ->where('nomor_kk_hmac', $hmac)
                    ->when($existing !== null, fn (Builder $q) => $q->where('id', '!=', $existing->id))
                    ->exists();
                if ($dup) {
                    throw ValidationException::withMessages(['nomor_kk' => ['Nomor KK sudah terdaftar pada keluarga lain.']]);
                }
                $attributes['nomor_kk_encrypted'] = $kk;
                $attributes['nomor_kk_hmac'] = $hmac;
            }
        }

        if (array_key_exists('alamat_domisili', $validated)) {
            $attributes['alamat_domisili_encrypted'] = $validated['alamat_domisili'];
        }
        if (array_key_exists('catatan_terbatas', $validated)) {
            $attributes['catatan_terbatas_encrypted'] = $validated['catatan_terbatas'];
        }

        if ($existing === null) {
            $attributes['status_keluarga'] = $attributes['status_keluarga'] ?? 'aktif';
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
