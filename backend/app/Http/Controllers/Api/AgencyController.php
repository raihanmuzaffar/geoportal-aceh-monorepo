<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IntegratesMasterRegion;
use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Models\Agency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AgencyController extends Controller
{
    use IntegratesMasterRegion, RecordsSectorAuditLog;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'domain_sistem' => ['sometimes', 'nullable', 'string', 'max:60'],
            'status_aktif' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], $this->regionFilterRules()));

        $query = Agency::query()
            ->withMasterRegions()
            ->withCount('members')
            ->orderBy('nama_kantor');

        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped): void {
                $q->where('kode_kantor', $op, "%{$escaped}%")
                    ->orWhere('nama_kantor', $op, "%{$escaped}%")
                    ->orWhere('domain_sistem', $op, "%{$escaped}%");
            });
        }

        if (! empty($validated['domain_sistem'])) {
            $query->where('domain_sistem', trim((string) $validated['domain_sistem']));
        }
        if (array_key_exists('status_aktif', $validated)) {
            $query->where('status_aktif', filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN));
        }

        $this->applyRegionFilters($query, $validated);

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar instansi berhasil diambil.',
            'data' => $paginator->getCollection()->map(fn (Agency $agency) => $this->agencyData($agency))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Agency $agency): JsonResponse
    {
        $agency->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])->loadCount('members');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail instansi berhasil diambil.',
            'data' => $this->agencyData($agency),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated = $this->mergeResolvedRegionColumns($validated);

        $agency = DB::transaction(function () use ($request, $validated): Agency {
            $created = Agency::query()->create($validated);
            $this->recordSectorAuditLog(
                $request,
                'instansi',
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
            'message' => 'Instansi berhasil ditambahkan.',
            'data' => $this->agencyData($agency->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])->loadCount('members')),
        ], 201);
    }

    public function update(Request $request, Agency $agency): JsonResponse
    {
        $validated = $request->validate($this->rules($agency));
        $validated = $this->mergeResolvedRegionColumns($validated, $agency);

        $updated = DB::transaction(function () use ($request, $agency, $validated): Agency {
            $before = $this->snapshotSectorAttributes($agency);
            $agency->fill($validated)->save();
            $fresh = $agency->refresh();

            $this->recordSectorAuditLog(
                $request,
                'instansi',
                'update',
                $fresh,
                $before,
                $this->snapshotSectorAttributes($fresh),
                array_keys($validated),
            );

            return $fresh;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data instansi berhasil diperbarui.',
            'data' => $this->agencyData($updated->load(['regencyRegion.province', 'districtRegion', 'villageRegion'])->loadCount('members')),
        ]);
    }

    public function destroy(Request $request, Agency $agency): JsonResponse
    {
        if ($agency->members()->exists()) {
            return response()->json([
                'status' => 'error',
                'code' => 'AGENCY_HAS_MEMBERS',
                'message' => 'Instansi tidak dapat dihapus karena masih memiliki riwayat anggota instansi. Nonaktifkan status_aktif sebagai gantinya.',
            ], 409);
        }

        DB::transaction(function () use ($request, $agency): void {
            $before = $this->snapshotSectorAttributes($agency);
            $this->recordSectorAuditLog($request, 'instansi', 'delete', $agency, $before, null, ['id']);
            $agency->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data instansi berhasil dihapus.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?Agency $existing = null): array
    {
        $presence = $existing === null ? ['required'] : ['sometimes', 'required'];

        return array_merge([
            'kode_kantor' => [
                ...$presence,
                'string',
                'max:32',
                Rule::unique('instansi_kantor', 'kode_kantor')->ignore($existing?->id),
            ],
            'nama_kantor' => [...$presence, 'string', 'max:180'],
            'domain_sistem' => ['sometimes', 'nullable', 'string', 'max:60'],
            'alamat_kantor' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status_aktif' => ['sometimes', 'boolean'],
        ], $this->regionWriteRules());
    }

    /**
     * @return array<string, mixed>
     */
    private function agencyData(Agency $agency): array
    {
        return array_merge([
            'id' => $agency->id,
            'kode_kantor' => $agency->kode_kantor,
            'nama_kantor' => $agency->nama_kantor,
            'domain_sistem' => $agency->domain_sistem,
            'alamat_kantor' => $agency->alamat_kantor,
            'status_aktif' => (bool) $agency->status_aktif,
            'members_count' => $agency->members_count ?? null,
            'created_at' => $agency->created_at,
            'updated_at' => $agency->updated_at,
        ], $this->regionResponseData($agency));
    }
}
