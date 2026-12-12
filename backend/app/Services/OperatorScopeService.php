<?php

namespace App\Services;

use App\Models\AgencyMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Enforces agency-region RBAC scoping for operator access across sensitive resident modules.
 * Admin has province-wide access; operator is strictly limited to active assigned agency regions.
 */
class OperatorScopeService
{
    /**
     * Resolve active region scopes assigned to an operator via anggota_instansi -> instansi_kantor.
     *
     * @return Collection<int, array{agency_id: int, regency_id: int, district_id: ?int, village_id: ?int}>
     */
    public function activeOperatorRegionScopes(?User $user): Collection
    {
        if (! $user || $user->role !== 'operator') {
            return collect();
        }

        return AgencyMember::query()
            ->where('id_user', $user->id)
            ->where('status_keanggotaan', 'aktif')
            ->whereNull('ended_at')
            ->whereHas('agency', fn (Builder $q) => $q->where('status_aktif', true)->whereNotNull('regency_id'))
            ->with('agency:id,regency_id,district_id,village_id,status_aktif')
            ->get()
            ->map(function (AgencyMember $member): ?array {
                $agency = $member->agency;
                if (! $agency || $agency->regency_id === null) {
                    return null;
                }

                return [
                    'agency_id' => (int) $agency->id,
                    'regency_id' => (int) $agency->regency_id,
                    'district_id' => $agency->district_id !== null ? (int) $agency->district_id : null,
                    'village_id' => $agency->village_id !== null ? (int) $agency->village_id : null,
                ];
            })
            ->filter()
            ->values();
    }

    public function assertHasActiveOperatorScope(?User $user): void
    {
        if (! $user) {
            throw new AccessDeniedHttpException('Autentikasi diperlukan.');
        }
        if ($user->role === 'admin') {
            return;
        }
        if ($user->role !== 'operator') {
            throw new AccessDeniedHttpException('Peran pengguna tidak berwenang mengakses data sensitif ini.');
        }

        if ($this->activeOperatorRegionScopes($user)->isEmpty()) {
            throw new AccessDeniedHttpException(
                'Operator wajib terdaftar aktif pada instansi dengan cakupan wilayah resmi sebelum mengakses data keluarga/individu.',
            );
        }
    }

    public function isRegionCovered(?User $user, ?int $regencyId, ?int $districtId = null, ?int $villageId = null): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->role === 'admin') {
            return true;
        }
        if ($user->role !== 'operator' || $regencyId === null) {
            return false;
        }

        return $this->activeOperatorRegionScopes($user)->contains(function (array $scope) use ($regencyId, $districtId, $villageId): bool {
            if ($scope['regency_id'] !== $regencyId) {
                return false;
            }
            if ($scope['district_id'] !== null && $scope['district_id'] !== $districtId) {
                return false;
            }
            if ($scope['village_id'] !== null && $scope['village_id'] !== $villageId) {
                return false;
            }

            return true;
        });
    }

    public function assertRegionInScope(?User $user, ?int $regencyId, ?int $districtId = null, ?int $villageId = null): void
    {
        if (! $user) {
            throw new AccessDeniedHttpException('Autentikasi diperlukan.');
        }
        if ($user->role === 'admin') {
            return;
        }

        $this->assertHasActiveOperatorScope($user);

        if (! $this->isRegionCovered($user, $regencyId, $districtId, $villageId)) {
            throw new AccessDeniedHttpException('Data berada di luar cakupan instansi/wilayah tugas operator.');
        }
    }

    public function applyQueryRegionScope(Builder $query, ?User $user, string $prefix = ''): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->role === 'admin') {
            return $query;
        }

        $scopes = $this->activeOperatorRegionScopes($user);
        if ($scopes->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        $colPrefix = $prefix !== '' ? rtrim($prefix, '.') . '.' : '';

        return $query->where(function (Builder $outer) use ($scopes, $colPrefix): void {
            foreach ($scopes as $scope) {
                $outer->orWhere(function (Builder $branch) use ($scope, $colPrefix): void {
                    $branch->where("{$colPrefix}regency_id", $scope['regency_id']);
                    if ($scope['district_id'] !== null) {
                        $branch->where("{$colPrefix}district_id", $scope['district_id']);
                    }
                    if ($scope['village_id'] !== null) {
                        $branch->where("{$colPrefix}village_id", $scope['village_id']);
                    }
                });
            }
        });
    }
}
