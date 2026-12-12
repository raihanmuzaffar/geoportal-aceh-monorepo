<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Http\Resources\AssetDetailResource;
use App\Http\Resources\FamilyAssetResource;
use App\Models\AssetDetail;
use App\Models\Family;
use App\Models\FamilyAsset;
use App\Services\OperatorScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FamilyAssetController extends Controller
{
    use IntegratesMasterRegion, RecordsSectorAuditLog;

    private const MAX_EXPORT_ROWS = 1000;

    private const CATEGORIES = [
        'Properti',
        'Kendaraan',
        'Lahan',
        'Ternak',
        'Peralatan Usaha',
        'Aset Produktif Lainnya',
    ];

    private const OWNERSHIP_STATUSES = [
        'Milik Sendiri',
        'Bersama/Warisan',
        'Sewa/Kredit',
        'Hak Pakai',
    ];

    public function __construct(
        private readonly OperatorScopeService $scopeService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());

        $validated = $request->validate(array_merge([
            'keluarga_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'kategori' => ['sometimes', 'nullable', Rule::in(self::CATEGORIES)],
            'status_aktif' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], $this->regionFilterRules()));

        $query = FamilyAsset::query()
            ->with([
                'family' => fn ($q) => $q->withMasterRegions(),
            ])
            ->withCount('details')
            ->whereHas('family', function (Builder $fq) use ($request, $validated): void {
                $this->scopeService->applyQueryRegionScope($fq, $request->user());
                $this->applyRegionFilters($fq, $validated);
            })
            ->orderByDesc('id');

        if (! empty($validated['keluarga_id'])) {
            $query->where('keluarga_id', (int) $validated['keluarga_id']);
        }
        if (! empty($validated['kategori'])) {
            $query->where('kategori', $validated['kategori']);
        }
        if (array_key_exists('status_aktif', $validated)) {
            $query->where('status_aktif', filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($validated['search'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $validated['search']));
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped): void {
                $q->where('kode_aset', $op, "%{$escaped}%")
                    ->orWhere('nama_aset', $op, "%{$escaped}%")
                    ->orWhere('sumber_data', $op, "%{$escaped}%");
            });
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar aset keluarga berhasil diambil.',
            'data' => $paginator->getCollection()
                ->map(fn (FamilyAsset $asset) => (new FamilyAssetResource($asset, false))->resolve($request))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, FamilyAsset $asset): JsonResponse
    {
        $family = $asset->family()->firstOrFail();
        $this->scopeService->assertRegionInScope($request->user(), $family->regency_id, $family->district_id, $family->village_id);

        $asset->load([
            'family.regencyRegion.province',
            'family.districtRegion',
            'family.villageRegion',
            'details' => fn ($q) => $q->orderByDesc('tanggal_pencatatan')->orderByDesc('id'),
        ])->loadCount('details');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail aset keluarga berhasil diambil.',
            'data' => (new FamilyAssetResource($asset, false))->resolve($request),
        ]);
    }

    public function sensitiveDetail(Request $request, FamilyAsset $asset): JsonResponse
    {
        $family = $asset->family()->firstOrFail();
        try {
            $this->scopeService->assertRegionInScope($request->user(), $family->regency_id, $family->district_id, $family->village_id);
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'aset_keluarga', $e->getMessage(), $asset->id);
            throw $e;
        }

        $this->recordResidentAuditLog(
            $request,
            'aset_keluarga',
            'read_sensitive',
            $asset,
            null,
            ['kode_aset' => $asset->kode_aset],
            ['read_sensitive'],
        );

        $asset->load([
            'family.regencyRegion.province',
            'family.districtRegion',
            'family.villageRegion',
            'details' => fn ($q) => $q->orderByDesc('tanggal_pencatatan')->orderByDesc('id'),
        ])->loadCount('details');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail sensitif aset keluarga berhasil diambil.',
            'data' => (new FamilyAssetResource($asset, true))->resolve($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $family = Family::query()->findOrFail((int) $validated['keluarga_id']);

        $this->scopeService->assertRegionInScope($request->user(), $family->regency_id, $family->district_id, $family->village_id);

        $attributes = [
            'keluarga_id' => $family->id,
            'kode_aset' => trim((string) $validated['kode_aset']),
            'nama_aset' => trim((string) $validated['nama_aset']),
            'kategori' => $validated['kategori'],
            'jumlah' => (float) $validated['jumlah'],
            'nilai_estimasi' => array_key_exists('nilai_estimasi', $validated) && $validated['nilai_estimasi'] !== null
                ? (float) $validated['nilai_estimasi']
                : null,
            'status_kepemilikan' => $validated['status_kepemilikan'],
            'tanggal_pendataan' => $validated['tanggal_pendataan'],
            'sumber_data' => trim((string) $validated['sumber_data']),
            'keterangan_terbatas_encrypted' => $validated['keterangan_terbatas'] ?? null,
            'status_aktif' => $validated['status_aktif'] ?? true,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ];

        $asset = DB::transaction(function () use ($request, $attributes, $validated): FamilyAsset {
            $created = FamilyAsset::query()->create($attributes);

            AssetDetail::query()->create([
                'aset_keluarga_id' => $created->id,
                'jenis_perubahan' => 'pendataan_awal',
                'spesifikasi_ringkas' => $validated['spesifikasi_ringkas'] ?? $created->nama_aset,
                'jumlah_sebelumnya' => null,
                'jumlah_sesudah' => $created->jumlah,
                'nilai_sebelumnya' => null,
                'nilai_sesudah' => $created->nilai_estimasi,
                'tanggal_pencatatan' => $created->tanggal_pendataan->format('Y-m-d'),
                'sumber_data' => $created->sumber_data,
                'keterangan_terbatas_encrypted' => $validated['keterangan_terbatas'] ?? null,
                'recorded_by' => $request->user()?->id,
            ]);

            $this->recordResidentAuditLog(
                $request,
                'aset_keluarga',
                'create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($attributes),
            );

            return $created;
        });

        $asset->load(['family.regencyRegion.province', 'family.districtRegion', 'family.villageRegion', 'details'])->loadCount('details');

        return response()->json([
            'status' => 'success',
            'message' => 'Aset keluarga berhasil disimpan.',
            'data' => (new FamilyAssetResource($asset, true))->resolve($request),
        ], 201);
    }

    public function update(Request $request, FamilyAsset $asset): JsonResponse
    {
        $family = $asset->family()->firstOrFail();
        $this->scopeService->assertRegionInScope($request->user(), $family->regency_id, $family->district_id, $family->village_id);

        $validated = $request->validate($this->rules($asset));
        $attributes = [];
        foreach (['kode_aset', 'nama_aset', 'kategori', 'jumlah', 'nilai_estimasi', 'status_kepemilikan', 'tanggal_pendataan', 'sumber_data', 'status_aktif'] as $f) {
            if (array_key_exists($f, $validated)) {
                $attributes[$f] = $validated[$f];
            }
        }
        if (array_key_exists('keterangan_terbatas', $validated)) {
            $attributes['keterangan_terbatas_encrypted'] = $validated['keterangan_terbatas'];
        }
        $attributes['updated_by'] = $request->user()?->id;

        DB::transaction(function () use ($request, $asset, $attributes, $validated): void {
            $before = $this->snapshotSectorAttributes($asset);
            $prevQty = $asset->jumlah;
            $prevValue = $asset->nilai_estimasi;

            $asset->update($attributes);
            $fresh = $asset->fresh();

            $qtyChanged = array_key_exists('jumlah', $attributes) && (float) $prevQty !== (float) $fresh->jumlah;
            $valChanged = array_key_exists('nilai_estimasi', $attributes) && $prevValue !== $fresh->nilai_estimasi;
            if ($qtyChanged || $valChanged) {
                AssetDetail::query()->create([
                    'aset_keluarga_id' => $asset->id,
                    'jenis_perubahan' => $valChanged ? 'pembaruan_nilai' : 'perubahan_jumlah',
                    'spesifikasi_ringkas' => $validated['spesifikasi_ringkas'] ?? 'Pembaruan data aset',
                    'jumlah_sebelumnya' => $prevQty,
                    'jumlah_sesudah' => $fresh->jumlah,
                    'nilai_sebelumnya' => $prevValue,
                    'nilai_sesudah' => $fresh->nilai_estimasi,
                    'tanggal_pencatatan' => now()->toDateString(),
                    'sumber_data' => $fresh->sumber_data,
                    'recorded_by' => $request->user()?->id,
                ]);
            }

            $this->recordResidentAuditLog(
                $request,
                'aset_keluarga',
                'update',
                $asset,
                $before,
                $this->snapshotSectorAttributes($fresh),
                array_keys($attributes),
            );
        });

        $asset->load(['family.regencyRegion.province', 'family.districtRegion', 'family.villageRegion', 'details'])->loadCount('details');

        return response()->json([
            'status' => 'success',
            'message' => 'Aset keluarga berhasil diperbarui.',
            'data' => (new FamilyAssetResource($asset, true))->resolve($request),
        ]);
    }

    public function recordDetail(Request $request, FamilyAsset $asset): JsonResponse
    {
        $family = $asset->family()->firstOrFail();
        $this->scopeService->assertRegionInScope($request->user(), $family->regency_id, $family->district_id, $family->village_id);

        $validated = $request->validate([
            'jenis_perubahan' => ['required', Rule::in(['pendataan_awal', 'pembaruan_nilai', 'perubahan_jumlah', 'pelepasan'])],
            'spesifikasi_ringkas' => ['sometimes', 'nullable', 'string', 'max:255'],
            'jumlah_sesudah' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'nilai_sesudah' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'tanggal_pencatatan' => ['required', 'date', 'before_or_equal:today'],
            'sumber_data' => ['required', 'string', 'max:180'],
            'keterangan_terbatas' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $detail = DB::transaction(function () use ($request, $asset, $validated): AssetDetail {
            $created = AssetDetail::query()->create([
                'aset_keluarga_id' => $asset->id,
                'jenis_perubahan' => $validated['jenis_perubahan'],
                'spesifikasi_ringkas' => $validated['spesifikasi_ringkas'] ?? null,
                'jumlah_sebelumnya' => $asset->jumlah,
                'jumlah_sesudah' => $validated['jumlah_sesudah'] ?? $asset->jumlah,
                'nilai_sebelumnya' => $asset->nilai_estimasi,
                'nilai_sesudah' => array_key_exists('nilai_sesudah', $validated) ? $validated['nilai_sesudah'] : $asset->nilai_estimasi,
                'tanggal_pencatatan' => $validated['tanggal_pencatatan'],
                'sumber_data' => $validated['sumber_data'],
                'keterangan_terbatas_encrypted' => $validated['keterangan_terbatas'] ?? null,
                'recorded_by' => $request->user()?->id,
            ]);

            if ($validated['jenis_perubahan'] === 'pelepasan') {
                $asset->update(['status_aktif' => false, 'updated_by' => $request->user()?->id]);
            } elseif (isset($validated['jumlah_sesudah']) || array_key_exists('nilai_sesudah', $validated)) {
                $asset->update([
                    'jumlah' => $validated['jumlah_sesudah'] ?? $asset->jumlah,
                    'nilai_estimasi' => array_key_exists('nilai_sesudah', $validated) ? $validated['nilai_sesudah'] : $asset->nilai_estimasi,
                    'updated_by' => $request->user()?->id,
                ]);
            }

            $this->recordResidentAuditLog(
                $request,
                'aset_keluarga',
                'detail_record',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                ['jenis_perubahan', 'tanggal_pencatatan'],
            );

            return $created;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Riwayat detail aset berhasil dicatat.',
            'data' => (new AssetDetailResource($detail))->resolve($request),
        ], 201);
    }

    public function destroy(Request $request, FamilyAsset $asset): JsonResponse
    {
        DB::transaction(function () use ($request, $asset): void {
            $before = $this->snapshotSectorAttributes($asset);
            $this->recordResidentAuditLog($request, 'aset_keluarga', 'delete', $asset, $before, null, ['deleted_at']);
            $asset->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Aset keluarga berhasil dihapus secara lunak.',
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());
        $validated = $request->validate($this->regionFilterRules());

        $query = FamilyAsset::query()
            ->with(['family' => fn ($q) => $q->withMasterRegions()])
            ->whereHas('family', function (Builder $fq) use ($request, $validated): void {
                $this->scopeService->applyQueryRegionScope($fq, $request->user());
                $this->applyRegionFilters($fq, $validated);
            })
            ->orderBy('kode_aset');

        $rows = $query->limit(self::MAX_EXPORT_ROWS)->get();

        $anchor = $rows->first() ?? new FamilyAsset(['id' => 0]);
        $this->recordResidentAuditLog(
            $request,
            'aset_keluarga',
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
            // Ekspor anonim: tanpa nilai estimasi individual, tanpa keterangan sensitif, tanpa nomor KK.
            fputcsv($out, [
                'kode_aset',
                'kode_keluarga',
                'kategori',
                'jumlah',
                'status_kepemilikan',
                'status_aktif',
                'kode_kabupaten_kota',
                'nama_kabupaten_kota',
            ]);
            foreach ($rows as $asset) {
                $region = $asset->family?->toRegionMetadata() ?? ['regency' => null];
                fputcsv($out, [
                    $this->sanitizeCsvCell($asset->kode_aset),
                    $this->sanitizeCsvCell($asset->family?->kode_keluarga ?? ''),
                    $this->sanitizeCsvCell($asset->kategori),
                    $asset->jumlah,
                    $this->sanitizeCsvCell($asset->status_kepemilikan),
                    $asset->status_aktif ? 'aktif' : 'nonaktif',
                    $this->sanitizeCsvCell($region['regency']['kode_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvCell($region['regency']['nama_kabupaten_kota'] ?? ''),
                ]);
            }
            fclose($out);
        }, 'rekap-aset-keluarga-teranonimasi.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?FamilyAsset $existing = null): array
    {
        $presence = $existing === null ? ['required'] : ['sometimes', 'required'];

        return [
            'keluarga_id' => $existing === null ? ['required', 'integer', 'exists:keluarga,id'] : ['prohibited'],
            'kode_aset' => [
                ...$presence,
                'string',
                'max:40',
                Rule::unique('aset_keluarga', 'kode_aset')->ignore($existing?->id),
            ],
            'nama_aset' => [...$presence, 'string', 'max:180'],
            'kategori' => [...$presence, Rule::in(self::CATEGORIES)],
            'jumlah' => [...$presence, 'numeric', 'gt:0'],
            'nilai_estimasi' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'status_kepemilikan' => [...$presence, Rule::in(self::OWNERSHIP_STATUSES)],
            'tanggal_pendataan' => [...$presence, 'date', 'before_or_equal:today'],
            'sumber_data' => [...$presence, 'string', 'max:180'],
            'spesifikasi_ringkas' => ['sometimes', 'nullable', 'string', 'max:255'],
            'keterangan_terbatas' => ['sometimes', 'nullable', 'string', 'max:500'],
            'status_aktif' => ['sometimes', 'boolean'],
        ];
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
