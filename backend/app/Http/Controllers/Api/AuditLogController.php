<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['sometimes', 'string', 'max:100'],
            'actor_id' => ['sometimes', 'integer'],
            'sector' => ['sometimes', 'string', 'max:50'],
            'target' => ['sometimes', 'string', 'max:100'],
            'result' => ['sometimes', 'string', 'max:50'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        // Admin ML hanya berwenang membaca audit log governance ML/dataset/publikasi tanpa PII (email, IP, user-agent).
        $query = AuditLog::query()
            ->with('actor:id,name,role')
            ->where(function ($q) {
                $q->where('action', 'like', 'dataset.%')
                    ->orWhere('action', 'like', 'training.%')
                    ->orWhere('action', 'like', 'prediction.%')
                    ->orWhere('action', 'like', 'model.%')
                    ->orWhere('action', 'like', 'publication.%');
            });

        if (isset($validated['action'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $validated['action']);
            $query->where('action', 'like', $escaped . '%');
        }
        if (isset($validated['actor_id'])) {
            $query->where('actor_id', $validated['actor_id']);
        }
        if (isset($validated['sector'])) {
            $query->where('changes->sector', strtolower(trim((string) $validated['sector'])));
        }
        if (isset($validated['target'])) {
            $query->where('changes->target', strtolower(trim((string) $validated['target'])));
        }
        if (isset($validated['result'])) {
            $query->where('changes->result', strtolower(trim((string) $validated['result'])));
        }
        if (isset($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }
        if (isset($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }

        $logs = $query->latest()->paginate($validated['per_page'] ?? 15);

        $sanitizedItems = collect($logs->items())->map(static function (AuditLog $log): array {
            $changes = is_array($log->changes) ? $log->changes : [];
            unset($changes['ip_address'], $changes['user_agent'], $changes['email'], $changes['password'], $changes['token']);

            return [
                'id' => $log->id,
                'actor_id' => $log->actor_id,
                'actor' => $log->actor ? [
                    'id' => $log->actor->id,
                    'name' => $log->actor->name,
                    'role' => $log->actor->role,
                ] : null,
                'action' => $log->action,
                'auditable_type' => $log->auditable_type,
                'auditable_id' => $log->auditable_id,
                'changes' => $changes,
                'created_at' => $log->created_at?->toIso8601String(),
                'updated_at' => $log->updated_at?->toIso8601String(),
            ];
        })->values()->all();

        return response()->json([
            'status' => 'success',
            'message' => 'Audit log ML berhasil diambil.',
            'data' => $sanitizedItems,
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }

    public function sectorAuditLogs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sector' => ['sometimes', 'string', 'in:kependudukan,kesehatan,pendidikan,pertanian,kebencanaan,instansi'],
            'action' => ['sometimes', 'string', 'max:100'],
            'actor_id' => ['sometimes', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()
            ->with('actor:id,name,email,role')
            ->where('action', 'like', 'sector.%');

        if (isset($validated['sector'])) {
            $query->where('action', 'like', "sector.{$validated['sector']}.%");
        }
        if (isset($validated['action'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $validated['action']);
            $query->where('action', 'like', $escaped . '%');
        }
        if (isset($validated['actor_id'])) {
            $query->where('actor_id', $validated['actor_id']);
        }

        $logs = $query->latest()->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Audit log sektoral berhasil diambil.',
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }

    public function regionAuditLogs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['sometimes', 'string', 'max:100'],
            'actor_id' => ['sometimes', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()
            ->with('actor:id,name,email,role')
            ->where('action', 'like', 'region.%');

        if (isset($validated['action'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $validated['action']);
            $query->where('action', 'like', $escaped . '%');
        }
        if (isset($validated['actor_id'])) {
            $query->where('actor_id', $validated['actor_id']);
        }

        $logs = $query->latest()->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Audit log master wilayah berhasil diambil.',
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }

    public function userAuditLogs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['sometimes', 'string', 'max:100'],
            'actor_id' => ['sometimes', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()
            ->with('actor:id,name,email,role')
            ->where(function ($q) {
                $q->where('action', 'like', 'user.%')
                    ->orWhere('auditable_type', \App\Models\User::class);
            });

        if (isset($validated['action'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $validated['action']);
            $query->where('action', 'like', $escaped . '%');
        }
        if (isset($validated['actor_id'])) {
            $query->where('actor_id', $validated['actor_id']);
        }

        $logs = $query->latest()->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Audit log pengguna berhasil diambil.',
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }

    public function residentAuditLogs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'module' => ['sometimes', 'string', 'in:individu,keluarga,rumah,aset_keluarga,bantuan_sosial'],
            'action' => ['sometimes', 'string', 'max:100'],
            'actor_id' => ['sometimes', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()
            ->with('actor:id,name,email,role')
            ->where('action', 'like', 'resident.%');

        if (isset($validated['module'])) {
            $query->where('action', 'like', "resident.{$validated['module']}.%");
        }
        if (isset($validated['action'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $validated['action']);
            $query->where('action', 'like', $escaped . '%');
        }
        if (isset($validated['actor_id'])) {
            $query->where('actor_id', $validated['actor_id']);
        }

        $logs = $query->latest()->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Audit log data penduduk & bantuan sosial berhasil diambil.',
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }
}
