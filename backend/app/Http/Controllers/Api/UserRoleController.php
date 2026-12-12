<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserRoleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $users = User::query()
            ->orderBy('name')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar pengguna berhasil diambil.',
            'data' => $users->items(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    public function updateRole(User $user, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role' => [
                'required',
                'string',
                Rule::in(['admin', 'admin_ml', 'operator', 'analis', 'user']),
            ],
        ]);

        if ((int) $user->id === (int) $request->user()->id) {
            return response()->json([
                'status' => 'error',
                'code' => 'SELF_ROLE_CHANGE_NOT_ALLOWED',
                'message' => 'Perubahan role akun sendiri tidak diperbolehkan.',
                'data' => null,
            ], 422);
        }

        $previousRole = (string) $user->role;

        if ($previousRole === 'admin' && $validated['role'] !== 'admin') {
            $adminCount = User::query()->where('role', 'admin')->count();
            if ($adminCount <= 1) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'LAST_ADMIN_PROTECTED',
                    'message' => 'Admin terakhir tidak dapat diturunkan hak aksesnya.',
                    'data' => null,
                ], 422);
            }
        }

        $user->forceFill(['role' => $validated['role']])->save();

        if ($previousRole !== $validated['role']) {
            $user->tokens()->delete();
        }

        AuditLog::query()->create([
            'actor_id' => $request->user()->id,
            'action' => 'user.role_change',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'changes' => [
                'previous_role' => $previousRole,
                'role' => $validated['role'],
                'tokens_revoked' => $previousRole !== $validated['role'],
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Role pengguna berhasil diperbarui.',
            'data' => $user->refresh(),
        ]);
    }
}
