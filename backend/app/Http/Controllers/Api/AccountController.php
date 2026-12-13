<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
        ]);

        $user->forceFill($validated)->save();

        AuditLog::query()->create([
            'actor_id' => $user->id,
            'action' => 'account.profile_update',
            'auditable_type' => $user::class,
            'auditable_id' => $user->id,
            'changes' => ['fields' => array_keys($validated)],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Profil berhasil diperbarui.',
            'data' => $user->refresh(),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVALID_CURRENT_PASSWORD',
                'message' => 'Password saat ini tidak sesuai.',
                'data' => null,
            ], 422);
        }

        $user->forceFill(['password' => Hash::make($validated['password'])])->save();

        $currentToken = $user->currentAccessToken();
        if ($currentToken instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $user->tokens()->where('id', '!=', $currentToken->getKey())->delete();
        } else {
            $user->tokens()->delete();
        }

        AuditLog::query()->create([
            'actor_id' => $user->id,
            'action' => 'account.password_update',
            'auditable_type' => $user::class,
            'auditable_id' => $user->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Password berhasil diperbarui.',
            'data' => null,
        ]);
    }

    public function activity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $logs = AuditLog::query()
            ->where('actor_id', $request->user()->id)
            ->latest()
            ->paginate($validated['per_page'] ?? 15);

        $items = collect($logs->items())->map(static function (AuditLog $log): array {
            $changes = is_array($log->changes) ? $log->changes : [];
            unset(
                $changes['ip_address'],
                $changes['user_agent'],
                $changes['email'],
                $changes['password'],
                $changes['current_password'],
                $changes['token'],
            );

            return [
                'id' => $log->id,
                'action' => $log->action,
                'auditable_type' => $log->auditable_type,
                'auditable_id' => $log->auditable_id,
                'changes' => $changes,
                'created_at' => $log->created_at?->toIso8601String(),
            ];
        })->values()->all();

        return response()->json([
            'status' => 'success',
            'message' => 'Aktivitas akun berhasil diambil.',
            'data' => $items,
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }
}
