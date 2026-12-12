<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Http\Resources\AssistanceDisbursementResource;
use App\Http\Resources\AssistanceProgramResource;
use App\Http\Resources\AssistanceTypeResource;
use App\Http\Resources\SocialAssistanceRecipientResource;
use App\Models\AssistanceDisbursement;
use App\Models\AssistanceProgram;
use App\Models\AssistanceStatusHistory;
use App\Models\AssistanceType;
use App\Models\Family;
use App\Models\Individual;
use App\Models\SocialAssistanceRecipient;
use App\Services\OperatorScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SocialAssistanceController extends Controller
{
    use IntegratesMasterRegion, RecordsSectorAuditLog;

    private const MAX_EXPORT_ROWS = 1000;

    private const TYPE_CATEGORIES = [
        'Tunai',
        'Pangan/Sembako',
        'Pendidikan',
        'Kesehatan',
        'Perumahan',
        'Usaha Produktif',
        'Kebencanaan',
    ];

    public function __construct(
        private readonly OperatorScopeService $scopeService,
    ) {}

    public function listTypes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status_aktif' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AssistanceType::query()->withCount('programs')->orderBy('nama_jenis');
        if (array_key_exists('status_aktif', $validated)) {
            $query->where('status_aktif', filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN));
        }
        $paginator = $query->paginate((int) ($validated['per_page'] ?? 50));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar jenis bantuan berhasil diambil.',
            'data' => $paginator->getCollection()->map(fn (AssistanceType $t) => (new AssistanceTypeResource($t))->resolve($request))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function storeType(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode_jenis' => ['required', 'string', 'max:32', 'unique:jenis_bantuan,kode_jenis'],
            'nama_jenis' => ['required', 'string', 'max:140'],
            'kategori_bantuan' => ['required', Rule::in(self::TYPE_CATEGORIES)],
            'deskripsi' => ['sometimes', 'nullable', 'string', 'max:500'],
            'status_aktif' => ['sometimes', 'boolean'],
        ]);

        $created = DB::transaction(function () use ($request, $validated): AssistanceType {
            $type = AssistanceType::query()->create(array_merge($validated, [
                'kode_jenis' => strtoupper(trim((string) $validated['kode_jenis'])),
                'status_aktif' => $validated['status_aktif'] ?? true,
            ]));
            $this->recordResidentAuditLog($request, 'bantuan_sosial', 'type_create', $type, null, $this->snapshotSectorAttributes($type), array_keys($validated));

            return $type;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Jenis bantuan berhasil ditambahkan.',
            'data' => (new AssistanceTypeResource($created))->resolve($request),
        ], 201);
    }

    public function listPrograms(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status_program' => ['sometimes', 'nullable', Rule::in(['rencana', 'aktif', 'selesai', 'ditutup'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AssistanceProgram::query()
            ->with(['assistanceType:id,kode_jenis,nama_jenis,kategori_bantuan', 'agency:id,kode_kantor,nama_kantor'])
            ->withCount('recipients')
            ->orderByDesc('tanggal_mulai');

        if (! empty($validated['status_program'])) {
            $query->where('status_program', $validated['status_program']);
        }
        $paginator = $query->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar program bantuan berhasil diambil.',
            'data' => $paginator->getCollection()->map(fn (AssistanceProgram $p) => (new AssistanceProgramResource($p))->resolve($request))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function storeProgram(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode_program' => ['required', 'string', 'max:40', 'unique:program_bantuan,kode_program'],
            'jenis_bantuan_id' => ['required', 'integer', 'exists:jenis_bantuan,id'],
            'instansi_id' => ['sometimes', 'nullable', 'integer', 'exists:instansi_kantor,id'],
            'nama_program' => ['required', 'string', 'max:180'],
            'periode_program' => ['required', 'string', 'max:60'],
            'tanggal_mulai' => ['required', 'date'],
            'tanggal_selesai' => ['required', 'date', 'after_or_equal:tanggal_mulai'],
            'kriteria_kelayakan' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status_program' => ['sometimes', Rule::in(['rencana', 'aktif', 'selesai', 'ditutup'])],
            'sumber_data' => ['required', 'string', 'max:180'],
        ]);

        $program = DB::transaction(function () use ($request, $validated): AssistanceProgram {
            $created = AssistanceProgram::query()->create(array_merge($validated, [
                'kode_program' => strtoupper(trim((string) $validated['kode_program'])),
                'status_program' => $validated['status_program'] ?? 'aktif',
                'created_by' => $request->user()?->id,
            ]));
            $this->recordResidentAuditLog($request, 'bantuan_sosial', 'program_create', $created, null, $this->snapshotSectorAttributes($created), array_keys($validated));

            return $created;
        });

        $program->load(['assistanceType:id,kode_jenis,nama_jenis,kategori_bantuan', 'agency:id,kode_kantor,nama_kantor']);

        return response()->json([
            'status' => 'success',
            'message' => 'Program bantuan berhasil dibuat.',
            'data' => (new AssistanceProgramResource($program))->resolve($request),
        ], 201);
    }

    public function listRecipients(Request $request): JsonResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());

        $validated = $request->validate(array_merge([
            'program_bantuan_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'periode_penyaluran' => ['sometimes', 'nullable', 'string', 'max:40'],
            'status_verifikasi' => ['sometimes', 'nullable', Rule::in(['diajukan', 'terverifikasi', 'ditetapkan', 'ditolak', 'dibatalkan'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], $this->regionFilterRules()));

        $query = SocialAssistanceRecipient::query()
            ->withMasterRegions()
            ->with([
                'program:id,kode_program,nama_program,periode_program,status_program',
                'family:id,kode_keluarga',
                'individual:id,kode_individu,nama_lengkap',
            ])
            ->withCount('disbursements')
            ->orderByDesc('id');

        $this->scopeService->applyQueryRegionScope($query, $request->user());
        $this->applyRegionFilters($query, $validated);

        if (! empty($validated['program_bantuan_id'])) {
            $query->where('program_bantuan_id', (int) $validated['program_bantuan_id']);
        }
        if (! empty($validated['periode_penyaluran'])) {
            $query->where('periode_penyaluran', trim((string) $validated['periode_penyaluran']));
        }
        if (! empty($validated['status_verifikasi'])) {
            $query->where('status_verifikasi', $validated['status_verifikasi']);
        }
        if (! empty($validated['search'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $validated['search']));
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped): void {
                $q->where('periode_penyaluran', $op, "%{$escaped}%")
                    ->orWhereHas('program', fn (Builder $pq) => $pq->where('nama_program', $op, "%{$escaped}%")->orWhere('kode_program', $op, "%{$escaped}%"))
                    ->orWhereHas('family', fn (Builder $fq) => $fq->where('kode_keluarga', $op, "%{$escaped}%"))
                    ->orWhereHas('individual', fn (Builder $iq) => $iq->where('kode_individu', $op, "%{$escaped}%"));
            });
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar penerima bantuan sosial berhasil diambil.',
            'data' => $paginator->getCollection()
                ->map(fn (SocialAssistanceRecipient $r) => (new SocialAssistanceRecipientResource($r, false))->resolve($request))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function showRecipient(Request $request, SocialAssistanceRecipient $recipient): JsonResponse
    {
        $this->scopeService->assertRegionInScope($request->user(), $recipient->regency_id, $recipient->district_id, $recipient->village_id);

        $recipient->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'program:id,kode_program,nama_program,periode_program,status_program',
            'family:id,kode_keluarga',
            'individual:id,kode_individu,nama_lengkap',
            'disbursements' => fn ($q) => $q->orderByDesc('tanggal_penyaluran'),
            'statusHistory' => fn ($q) => $q->orderByDesc('changed_at'),
        ])->loadCount('disbursements');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail penerima bantuan sosial berhasil diambil.',
            'data' => (new SocialAssistanceRecipientResource($recipient, false))->resolve($request),
        ]);
    }

    public function sensitiveDetailRecipient(Request $request, SocialAssistanceRecipient $recipient): JsonResponse
    {
        try {
            $this->scopeService->assertRegionInScope($request->user(), $recipient->regency_id, $recipient->district_id, $recipient->village_id);
        } catch (\Throwable $e) {
            $this->recordDeniedResidentAccess($request, 'bantuan_sosial', $e->getMessage(), $recipient->id);
            throw $e;
        }

        $this->recordResidentAuditLog(
            $request,
            'bantuan_sosial',
            'read_sensitive',
            $recipient,
            null,
            ['recipient_id' => $recipient->id, 'program_bantuan_id' => $recipient->program_bantuan_id],
            ['read_sensitive'],
        );

        $recipient->load([
            'regencyRegion.province',
            'districtRegion',
            'villageRegion',
            'program:id,kode_program,nama_program,periode_program,status_program',
            'family:id,kode_keluarga',
            'individual:id,kode_individu,nama_lengkap',
            'disbursements' => fn ($q) => $q->orderByDesc('tanggal_penyaluran'),
            'statusHistory' => fn ($q) => $q->orderByDesc('changed_at'),
        ])->loadCount('disbursements');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail sensitif penerima bantuan sosial berhasil diambil.',
            'data' => (new SocialAssistanceRecipientResource($recipient, true))->resolve($request),
        ]);
    }

    public function storeRecipient(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'program_bantuan_id' => ['required', 'integer', 'exists:program_bantuan,id'],
            'periode_penyaluran' => ['required', 'string', 'max:40'],
            'keluarga_id' => ['required_without:individu_id', 'nullable', 'integer', 'exists:keluarga,id'],
            'individu_id' => ['required_without:keluarga_id', 'nullable', 'integer', 'exists:individu,id'],
            'tanggal_pengajuan' => ['required', 'date', 'before_or_equal:today'],
            'dokumen_pendukung_ref' => ['sometimes', 'nullable', 'string', 'max:255'],
            'catatan_terbatas' => ['sometimes', 'nullable', 'string', 'max:500'],
            'sumber_data' => ['required', 'string', 'max:180'],
        ], $this->regionWriteRules()));

        $program = AssistanceProgram::query()->findOrFail((int) $validated['program_bantuan_id']);
        if (! in_array($program->status_program, ['rencana', 'aktif'], true)) {
            throw ValidationException::withMessages(['program_bantuan_id' => ['Program bantuan sudah selesai atau ditutup.']]);
        }

        $family = ! empty($validated['keluarga_id']) ? Family::query()->findOrFail((int) $validated['keluarga_id']) : null;
        $individual = ! empty($validated['individu_id']) ? Individual::query()->findOrFail((int) $validated['individu_id']) : null;

        if ($family !== null) {
            $this->scopeService->assertRegionInScope($request->user(), $family->regency_id, $family->district_id, $family->village_id);
        }
        if ($individual !== null) {
            $this->scopeService->assertRegionInScope($request->user(), $individual->regency_id, $individual->district_id, $individual->village_id);
        }

        // Turunkan wilayah resmi dari keluarga/individu jika tidak dikirim eksplisit.
        $regionResolved = $this->mergeResolvedRegionColumns($validated);
        $regencyId = $regionResolved['regency_id'] ?? $family?->regency_id ?? $individual?->regency_id;
        $districtId = $regionResolved['district_id'] ?? $family?->district_id ?? $individual?->district_id;
        $villageId = $regionResolved['village_id'] ?? $family?->village_id ?? $individual?->village_id;
        $provinceId = $regionResolved['province_id'] ?? $family?->province_id ?? $individual?->province_id;

        if ($regencyId === null) {
            throw ValidationException::withMessages(['regency_id' => ['Wilayah kabupaten/kota penerima bantuan wajib terisi.']]);
        }

        $this->scopeService->assertRegionInScope($request->user(), (int) $regencyId, $districtId, $villageId);

        $periode = trim((string) $validated['periode_penyaluran']);
        if ($family !== null && SocialAssistanceRecipient::query()
            ->where('program_bantuan_id', $program->id)
            ->where('periode_penyaluran', $periode)
            ->where('keluarga_id', $family->id)
            ->exists()) {
            throw ValidationException::withMessages(['keluarga_id' => ['Keluarga ini sudah terdaftar pada program dan periode yang sama.']]);
        }
        if ($individual !== null && SocialAssistanceRecipient::query()
            ->where('program_bantuan_id', $program->id)
            ->where('periode_penyaluran', $periode)
            ->where('individu_id', $individual->id)
            ->exists()) {
            throw ValidationException::withMessages(['individu_id' => ['Individu ini sudah terdaftar pada program dan periode yang sama.']]);
        }

        $recipient = DB::transaction(function () use ($request, $program, $periode, $family, $individual, $provinceId, $regencyId, $districtId, $villageId, $validated): SocialAssistanceRecipient {
            $created = SocialAssistanceRecipient::query()->create([
                'program_bantuan_id' => $program->id,
                'periode_penyaluran' => $periode,
                'keluarga_id' => $family?->id,
                'individu_id' => $individual?->id,
                'province_id' => $provinceId,
                'regency_id' => $regencyId,
                'district_id' => $districtId,
                'village_id' => $villageId,
                'tanggal_pengajuan' => $validated['tanggal_pengajuan'],
                'status_verifikasi' => 'diajukan',
                'dokumen_pendukung_ref' => $validated['dokumen_pendukung_ref'] ?? null,
                'catatan_terbatas_encrypted' => $validated['catatan_terbatas'] ?? null,
                'sumber_data' => trim((string) $validated['sumber_data']),
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]);

            AssistanceStatusHistory::query()->create([
                'bantuan_sosial_id' => $created->id,
                'status_sebelumnya' => null,
                'status_sesudah' => 'diajukan',
                'alasan_encrypted' => $validated['catatan_terbatas'] ?? 'Pengajuan awal pendataan penerima',
                'changed_by' => $request->user()?->id,
                'changed_at' => now(),
            ]);

            $this->recordResidentAuditLog(
                $request,
                'bantuan_sosial',
                'recipient_create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                ['program_bantuan_id', 'periode_penyaluran', 'status_verifikasi'],
            );

            return $created;
        });

        $recipient->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'program:id,kode_program,nama_program,periode_program,status_program', 'family:id,kode_keluarga', 'individual:id,kode_individu,nama_lengkap']);

        return response()->json([
            'status' => 'success',
            'message' => 'Pengajuan calon penerima bantuan berhasil disimpan.',
            'data' => (new SocialAssistanceRecipientResource($recipient, true))->resolve($request),
        ], 201);
    }

    public function verifyRecipient(Request $request, SocialAssistanceRecipient $recipient): JsonResponse
    {
        $validated = $request->validate([
            'status_verifikasi' => ['required', Rule::in(['terverifikasi', 'ditetapkan', 'ditolak', 'dibatalkan'])],
            'tanggal_penetapan' => ['sometimes', 'nullable', 'date', 'after_or_equal:' . $recipient->tanggal_pengajuan->format('Y-m-d')],
            'alasan' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $recipient, $validated): void {
            $beforeStatus = $recipient->status_verifikasi;
            $before = $this->snapshotSectorAttributes($recipient);

            $update = [
                'status_verifikasi' => $validated['status_verifikasi'],
                'verified_by' => $request->user()?->id,
                'verified_at' => now(),
                'updated_by' => $request->user()?->id,
            ];
            if ($validated['status_verifikasi'] === 'ditetapkan') {
                $update['tanggal_penetapan'] = $validated['tanggal_penetapan'] ?? now()->toDateString();
            }

            $recipient->update($update);

            AssistanceStatusHistory::query()->create([
                'bantuan_sosial_id' => $recipient->id,
                'status_sebelumnya' => $beforeStatus,
                'status_sesudah' => $validated['status_verifikasi'],
                'alasan_encrypted' => $validated['alasan'] ?? 'Pembaruan status verifikasi/penetapan',
                'changed_by' => $request->user()?->id,
                'changed_at' => now(),
            ]);

            $this->recordResidentAuditLog(
                $request,
                'bantuan_sosial',
                'recipient_verify',
                $recipient,
                $before,
                $this->snapshotSectorAttributes($recipient->fresh()),
                ['status_verifikasi', 'verified_by'],
            );
        });

        $recipient->load(['regencyRegion.province', 'districtRegion', 'villageRegion', 'program:id,kode_program,nama_program,periode_program,status_program', 'statusHistory']);

        return response()->json([
            'status' => 'success',
            'message' => 'Status penerima bantuan sosial berhasil diperbarui.',
            'data' => (new SocialAssistanceRecipientResource($recipient, true))->resolve($request),
        ]);
    }

    public function recordDisbursement(Request $request, SocialAssistanceRecipient $recipient): JsonResponse
    {
        $this->scopeService->assertRegionInScope($request->user(), $recipient->regency_id, $recipient->district_id, $recipient->village_id);

        if (! in_array($recipient->status_verifikasi, ['terverifikasi', 'ditetapkan'], true)) {
            throw ValidationException::withMessages([
                'bantuan_sosial_id' => ['Penyaluran hanya dapat dicatat untuk penerima berstatus terverifikasi atau ditetapkan.'],
            ]);
        }

        $program = $recipient->program()->firstOrFail();

        $validated = $request->validate([
            'kode_penyaluran' => ['required', 'string', 'max:48', 'unique:penyaluran_bantuan,kode_penyaluran'],
            'tanggal_penyaluran' => [
                'required',
                'date',
                'after_or_equal:' . $program->tanggal_mulai->format('Y-m-d'),
                'before_or_equal:' . $program->tanggal_selesai->format('Y-m-d'),
            ],
            'tahap_ke' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status_penyaluran' => ['sometimes', Rule::in(['dijadwalkan', 'disalurkan', 'gagal', 'dibatalkan'])],
            'nominal_bantuan' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'bentuk_bantuan' => ['sometimes', 'nullable', 'string', 'max:120'],
            'catatan_penyaluran' => ['sometimes', 'nullable', 'string', 'max:500'],
            'dokumen_penyaluran_ref' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sumber_data' => ['required', 'string', 'max:180'],
        ]);

        $disbursement = DB::transaction(function () use ($request, $recipient, $validated): AssistanceDisbursement {
            $created = AssistanceDisbursement::query()->create([
                'bantuan_sosial_id' => $recipient->id,
                'kode_penyaluran' => strtoupper(trim((string) $validated['kode_penyaluran'])),
                'tanggal_penyaluran' => $validated['tanggal_penyaluran'],
                'tahap_ke' => (int) ($validated['tahap_ke'] ?? 1),
                'status_penyaluran' => $validated['status_penyaluran'] ?? 'disalurkan',
                'nominal_bantuan' => $validated['nominal_bantuan'] ?? null,
                'bentuk_bantuan' => $validated['bentuk_bantuan'] ?? null,
                'catatan_penyaluran_encrypted' => $validated['catatan_penyaluran'] ?? null,
                'dokumen_penyaluran_ref' => $validated['dokumen_penyaluran_ref'] ?? null,
                'petugas_id' => $request->user()?->id,
                'sumber_data' => trim((string) $validated['sumber_data']),
            ]);

            $this->recordResidentAuditLog(
                $request,
                'bantuan_sosial',
                'disbursement_create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                ['kode_penyaluran', 'tanggal_penyaluran', 'status_penyaluran'],
            );

            return $created;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Transaksi penyaluran bantuan berhasil dicatat.',
            'data' => (new AssistanceDisbursementResource($disbursement))->resolve($request),
        ], 201);
    }

    public function destroyRecipient(Request $request, SocialAssistanceRecipient $recipient): JsonResponse
    {
        if ($recipient->disbursements()->exists()) {
            return response()->json([
                'status' => 'error',
                'code' => 'RECIPIENT_HAS_DISBURSEMENTS',
                'message' => 'Data penerima sudah memiliki riwayat transaksi penyaluran dan tidak dapat dihapus.',
            ], 409);
        }

        DB::transaction(function () use ($request, $recipient): void {
            $before = $this->snapshotSectorAttributes($recipient);
            $this->recordResidentAuditLog($request, 'bantuan_sosial', 'recipient_delete', $recipient, $before, null, ['deleted_at']);
            $recipient->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data penerima bantuan berhasil dihapus secara lunak.',
        ]);
    }

    public function exportRecipientsCsv(Request $request): StreamedResponse
    {
        $this->scopeService->assertHasActiveOperatorScope($request->user());
        $validated = $request->validate($this->regionFilterRules());

        $query = SocialAssistanceRecipient::query()
            ->withMasterRegions()
            ->with(['program:id,kode_program,nama_program', 'family:id,kode_keluarga', 'individual:id,kode_individu'])
            ->orderByDesc('id');
        $this->scopeService->applyQueryRegionScope($query, $request->user());
        $this->applyRegionFilters($query, $validated);

        $rows = $query->limit(self::MAX_EXPORT_ROWS)->get();

        $anchor = $rows->first() ?? new SocialAssistanceRecipient(['id' => 0]);
        $this->recordResidentAuditLog(
            $request,
            'bantuan_sosial',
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
            // Ekspor anonim: tanpa nama individu, tanpa NIK/KK, tanpa alamat & dokumen pendukung.
            fputcsv($out, [
                'kode_program',
                'nama_program',
                'periode_penyaluran',
                'kode_keluarga',
                'kode_individu',
                'status_verifikasi',
                'tanggal_pengajuan',
                'kode_kabupaten_kota',
                'nama_kabupaten_kota',
            ]);
            foreach ($rows as $row) {
                $region = $row->toRegionMetadata();
                fputcsv($out, [
                    $this->sanitizeCsvCell($row->program?->kode_program ?? ''),
                    $this->sanitizeCsvCell($row->program?->nama_program ?? ''),
                    $this->sanitizeCsvCell($row->periode_penyaluran),
                    $this->sanitizeCsvCell($row->family?->kode_keluarga ?? ''),
                    $this->sanitizeCsvCell($row->individual?->kode_individu ?? ''),
                    $this->sanitizeCsvCell($row->status_verifikasi),
                    $row->tanggal_pengajuan?->format('Y-m-d') ?? '',
                    $this->sanitizeCsvCell($region['regency']['kode_kabupaten_kota'] ?? ''),
                    $this->sanitizeCsvCell($region['regency']['nama_kabupaten_kota'] ?? ''),
                ]);
            }
            fclose($out);
        }, 'rekap-bantuan-sosial-teranonimasi.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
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
