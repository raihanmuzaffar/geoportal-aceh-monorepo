<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\AgencyMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AgencyMemberController extends Controller
{
    use RecordsSectorAuditLog;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_kantor' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'id_user' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'status_keanggotaan' => ['sometimes', 'nullable', Rule::in(['aktif', 'nonaktif'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $actor = $request->user();
        $isAdmin = $actor && $actor->role === 'admin';

        // Non-admin hanya boleh membaca keanggotaan miliknya sendiri (anti-IDOR & proteksi privasi akun).
        if (! $isAdmin && ! empty($validated['id_user']) && (int) $validated['id_user'] !== (int) $actor->id) {
            return response()->json([
                'status' => 'error',
                'code' => 'FORBIDDEN',
                'message' => 'Anda hanya berwenang melihat riwayat keanggotaan akun Anda sendiri.',
                'data' => null,
            ], 403);
        }

        $query = AgencyMember::query()
            ->with([
                'agency:id,kode_kantor,nama_kantor,domain_sistem,status_aktif',
                'user:id,name,role',
            ])
            ->orderByDesc('is_primary')
            ->orderByDesc('id');

        if (! $isAdmin) {
            $query->where('id_user', $actor->id);
        } elseif (! empty($validated['id_user'])) {
            $query->where('id_user', (int) $validated['id_user']);
        }

        if (! empty($validated['id_kantor'])) {
            $query->where('id_kantor', (int) $validated['id_kantor']);
        }
        if (! empty($validated['status_keanggotaan'])) {
            $query->where('status_keanggotaan', $validated['status_keanggotaan']);
        }
        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped, $isAdmin): void {
                $q->where('jabatan', $op, "%{$escaped}%")
                    ->orWhereHas('agency', function (Builder $aq) use ($op, $escaped): void {
                        $aq->where('nama_kantor', $op, "%{$escaped}%")
                            ->orWhere('kode_kantor', $op, "%{$escaped}%");
                    });
                if ($isAdmin) {
                    $q->orWhereHas('user', fn (Builder $uq) => $uq->where('name', $op, "%{$escaped}%"));
                }
            });
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar anggota instansi berhasil diambil.',
            'data' => $paginator->getCollection()->map(fn (AgencyMember $member) => $this->memberData($member, $isAdmin))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, AgencyMember $member): JsonResponse
    {
        $actor = $request->user();
        $isAdmin = $actor && $actor->role === 'admin';

        if (! $isAdmin && (int) $member->id_user !== (int) $actor?->id) {
            return response()->json([
                'status' => 'error',
                'code' => 'FORBIDDEN',
                'message' => 'Anda tidak berwenang mengakses keanggotaan pengguna lain.',
                'data' => null,
            ], 403);
        }

        $member->load([
            'agency:id,kode_kantor,nama_kantor,domain_sistem,status_aktif',
            'user:id,name,role',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Detail anggota instansi berhasil diambil.',
            'data' => $this->memberData($member, $isAdmin),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        $agency = Agency::query()->findOrFail($validated['id_kantor']);
        $targetStatus = $validated['status_keanggotaan'] ?? 'aktif';
        if ($targetStatus === 'aktif' && ! $agency->status_aktif) {
            throw ValidationException::withMessages([
                'id_kantor' => ['Instansi tidak aktif dan tidak dapat menerima anggota berstatus aktif.'],
            ]);
        }

        $exists = AgencyMember::query()
            ->where('id_kantor', $validated['id_kantor'])
            ->where('id_user', $validated['id_user'])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'id_user' => ['Pengguna sudah terdaftar sebagai anggota pada instansi ini; perbarui data yang ada atau ubah status_keanggotaan.'],
            ]);
        }

        $member = DB::transaction(function () use ($request, $validated, $targetStatus): AgencyMember {
            if (! empty($validated['is_primary'])) {
                AgencyMember::query()
                    ->where('id_user', $validated['id_user'])
                    ->update(['is_primary' => false]);
            }

            $payload = array_merge($validated, [
                'status_keanggotaan' => $targetStatus,
                'is_primary' => (bool) ($validated['is_primary'] ?? false),
            ]);

            $created = AgencyMember::query()->create($payload);
            $this->recordSectorAuditLog(
                $request,
                'instansi',
                'member_create',
                $created,
                null,
                $this->snapshotSectorAttributes($created),
                array_keys($payload),
            );

            return $created;
        });

        $member->load([
            'agency:id,kode_kantor,nama_kantor,domain_sistem,status_aktif',
            'user:id,name,role',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Anggota instansi berhasil ditambahkan.',
            'data' => $this->memberData($member, true),
        ], 201);
    }

    public function update(Request $request, AgencyMember $member): JsonResponse
    {
        $validated = $request->validate($this->rules($member));

        $nextKantorId = (int) ($validated['id_kantor'] ?? $member->id_kantor);
        $nextUserId = (int) ($validated['id_user'] ?? $member->id_user);
        $nextStatus = (string) ($validated['status_keanggotaan'] ?? $member->status_keanggotaan);

        $agency = Agency::query()->findOrFail($nextKantorId);
        if ($nextStatus === 'aktif' && ! $agency->status_aktif) {
            throw ValidationException::withMessages([
                'id_kantor' => ['Instansi tujuan tidak aktif untuk status keanggotaan aktif.'],
            ]);
        }

        $duplicate = AgencyMember::query()
            ->where('id_kantor', $nextKantorId)
            ->where('id_user', $nextUserId)
            ->where('id', '!=', $member->id)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'id_user' => ['Kombinasi pengguna dan instansi sudah ada.'],
            ]);
        }

        if ($nextStatus === 'nonaktif' && ! array_key_exists('ended_at', $validated) && $member->ended_at === null) {
            $validated['ended_at'] = now()->toDateString();
            $validated['is_primary'] = false;
        } elseif ($nextStatus === 'aktif' && $member->status_keanggotaan === 'nonaktif' && ! array_key_exists('ended_at', $validated)) {
            $validated['ended_at'] = null;
        }

        $updated = DB::transaction(function () use ($request, $member, $validated, $nextUserId): AgencyMember {
            $before = $this->snapshotSectorAttributes($member);

            if (! empty($validated['is_primary'])) {
                AgencyMember::query()
                    ->where('id_user', $nextUserId)
                    ->where('id', '!=', $member->id)
                    ->update(['is_primary' => false]);
            }

            $member->fill($validated)->save();
            $fresh = $member->refresh();

            $this->recordSectorAuditLog(
                $request,
                'instansi',
                'member_update',
                $fresh,
                $before,
                $this->snapshotSectorAttributes($fresh),
                array_keys($validated),
            );

            return $fresh;
        });

        $updated->load([
            'agency:id,kode_kantor,nama_kantor,domain_sistem,status_aktif',
            'user:id,name,role',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Keanggotaan instansi berhasil diperbarui.',
            'data' => $this->memberData($updated, true),
        ]);
    }

    public function deactivate(Request $request, AgencyMember $member): JsonResponse
    {
        $updated = DB::transaction(function () use ($request, $member): AgencyMember {
            $before = $this->snapshotSectorAttributes($member);
            $member->update([
                'status_keanggotaan' => 'nonaktif',
                'is_primary' => false,
                'ended_at' => $member->ended_at ?? now()->toDateString(),
            ]);
            $fresh = $member->refresh();

            $this->recordSectorAuditLog(
                $request,
                'instansi',
                'member_deactivate',
                $fresh,
                $before,
                $this->snapshotSectorAttributes($fresh),
                ['status_keanggotaan', 'is_primary', 'ended_at'],
            );

            return $fresh;
        });

        $updated->load([
            'agency:id,kode_kantor,nama_kantor,domain_sistem,status_aktif',
            'user:id,name,role',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Keanggotaan instansi berhasil dinonaktifkan tanpa menghapus riwayat.',
            'data' => $this->memberData($updated, true),
        ]);
    }

    public function destroy(Request $request, AgencyMember $member): JsonResponse
    {
        DB::transaction(function () use ($request, $member): void {
            $before = $this->snapshotSectorAttributes($member);
            $this->recordSectorAuditLog($request, 'instansi', 'member_delete', $member, $before, null, ['id']);
            $member->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Data keanggotaan instansi berhasil dihapus.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?AgencyMember $existing = null): array
    {
        $presence = $existing === null ? ['required'] : ['sometimes', 'required'];

        return [
            'id_kantor' => [...$presence, 'integer', 'exists:instansi_kantor,id'],
            'id_user' => [...$presence, 'integer', 'exists:users,id'],
            'jabatan' => [...$presence, 'string', 'max:120'],
            'status_keanggotaan' => ['sometimes', Rule::in(['aktif', 'nonaktif'])],
            'is_primary' => ['sometimes', 'boolean'],
            'started_at' => ['sometimes', 'nullable', 'date'],
            'ended_at' => ['sometimes', 'nullable', 'date'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function memberData(AgencyMember $member, bool $includeUserMeta): array
    {
        return [
            'id' => $member->id,
            'id_kantor' => $member->id_kantor,
            'id_user' => $member->id_user,
            'jabatan' => $member->jabatan,
            'status_keanggotaan' => $member->status_keanggotaan,
            'is_primary' => (bool) $member->is_primary,
            'started_at' => $member->started_at?->format('Y-m-d'),
            'ended_at' => $member->ended_at?->format('Y-m-d'),
            'agency' => $member->agency ? [
                'id' => $member->agency->id,
                'kode_kantor' => $member->agency->kode_kantor,
                'nama_kantor' => $member->agency->nama_kantor,
                'domain_sistem' => $member->agency->domain_sistem,
                'status_aktif' => (bool) $member->agency->status_aktif,
            ] : null,
            'user' => $member->user ? array_filter([
                'id' => $member->user->id,
                'name' => $member->user->name,
                'role' => $includeUserMeta ? $member->user->role : null,
            ], fn ($v) => $v !== null) : null,
            'created_at' => $member->created_at,
            'updated_at' => $member->updated_at,
        ];
    }
}
