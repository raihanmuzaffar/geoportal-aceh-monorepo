<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecordsSectorAuditLog;
use App\Http\Controllers\Controller;
use App\Models\EducationLevel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EducationLevelController extends Controller
{
    use RecordsSectorAuditLog;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status_aktif' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = EducationLevel::query()
            ->withCount('schools')
            ->orderBy('urutan')
            ->orderBy('kode_jenjang');

        if (! empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $op = DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function (Builder $q) use ($op, $escaped): void {
                $q->where('kode_jenjang', $op, "%{$escaped}%")
                    ->orWhere('nama_jenjang', $op, "%{$escaped}%");
            });
        }

        if (array_key_exists('status_aktif', $validated)) {
            $query->where('status_aktif', filter_var($validated['status_aktif'], FILTER_VALIDATE_BOOLEAN));
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 50));

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar jenjang pendidikan berhasil diambil.',
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(EducationLevel $level): JsonResponse
    {
        $level->loadCount('schools');

        return response()->json([
            'status' => 'success',
            'message' => 'Detail jenjang pendidikan berhasil diambil.',
            'data' => $level,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode_jenjang' => ['required', 'string', 'max:20', 'unique:jenjang_pendidikan,kode_jenjang'],
            'nama_jenjang' => ['required', 'string', 'max:120'],
            'keterangan' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status_aktif' => ['sometimes', 'boolean'],
            'urutan' => ['sometimes', 'integer', 'min:0', 'max:500'],
        ]);
        $validated['kode_jenjang'] = strtoupper(trim($validated['kode_jenjang']));

        $created = DB::transaction(function () use ($request, $validated): EducationLevel {
            $row = EducationLevel::query()->create($validated);
            $this->recordSectorAuditLog(
                $request,
                'pendidikan',
                'jenjang_create',
                $row,
                null,
                $this->snapshotSectorAttributes($row),
                array_keys($validated),
            );

            return $row;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Master jenjang pendidikan berhasil ditambahkan.',
            'data' => $created->loadCount('schools'),
        ], 201);
    }

    public function update(Request $request, EducationLevel $level): JsonResponse
    {
        $validated = $request->validate([
            'kode_jenjang' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                Rule::unique('jenjang_pendidikan', 'kode_jenjang')->ignore($level->id),
            ],
            'nama_jenjang' => ['sometimes', 'required', 'string', 'max:120'],
            'keterangan' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status_aktif' => ['sometimes', 'boolean'],
            'urutan' => ['sometimes', 'integer', 'min:0', 'max:500'],
        ]);

        if (isset($validated['kode_jenjang'])) {
            $validated['kode_jenjang'] = strtoupper(trim($validated['kode_jenjang']));
        }

        $updated = DB::transaction(function () use ($request, $level, $validated): EducationLevel {
            $before = $this->snapshotSectorAttributes($level);
            $level->fill($validated)->save();
            $fresh = $level->refresh();

            $this->recordSectorAuditLog(
                $request,
                'pendidikan',
                'jenjang_update',
                $fresh,
                $before,
                $this->snapshotSectorAttributes($fresh),
                array_keys($validated),
            );

            return $fresh;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Master jenjang pendidikan berhasil diperbarui.',
            'data' => $updated->loadCount('schools'),
        ]);
    }

    public function destroy(Request $request, EducationLevel $level): JsonResponse
    {
        if ($level->schools()->exists() || DB::table('education_annual_metrics')->where('jenjang_id', $level->id)->exists()) {
            return response()->json([
                'status' => 'error',
                'code' => 'EDUCATION_LEVEL_IN_USE',
                'message' => 'Jenjang pendidikan tidak dapat dihapus karena masih digunakan pada data sekolah atau metrik pendidikan.',
            ], 409);
        }

        DB::transaction(function () use ($request, $level): void {
            $before = $this->snapshotSectorAttributes($level);
            $this->recordSectorAuditLog($request, 'pendidikan', 'jenjang_delete', $level, $before, null, ['id']);
            $level->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Master jenjang pendidikan berhasil dihapus.',
        ]);
    }
}
