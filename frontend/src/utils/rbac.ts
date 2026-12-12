/**
 * Role-Based Access Control (RBAC) System
 * Geoportal Aceh Frontend Architecture
 *
 * Sinkron dengan otorisasi backend Laravel (EnsureUserHasRole Middleware):
 * - admin: Akses penuh (Read, Create, Update, Delete, Verify, Settings)
 * - operator: Pengelolaan data operasional (Read, Create, Update), TIDAK boleh Delete atau Verify
 * - analis: Analisis data dan laporan (Read, View, Export), TIDAK boleh Create, Update, Delete
 * - user / viewer: Akses publik terotentikasi hanya-baca (Read, View)
 */

import { useMemo } from 'react';
import { useAuthStore } from '../store/authStore';

export type UserRole = 'admin' | 'admin_ml' | 'operator' | 'analis' | 'user';

export type AppAction =
  | 'view'
  | 'read'
  | 'create'
  | 'update'
  | 'edit'
  | 'delete'
  | 'verify'
  | 'export'
  | 'manage_users'
  | 'settings';

export type AppResource =
  | 'dashboard'
  | 'kependudukan'
  | 'kesehatan'
  | 'pendidikan'
  | 'pertanian'
  | 'kebencanaan'
  | 'instansi'
  | 'petani'
  | 'annual_metrics'
  | 'individu'
  | 'keluarga'
  | 'rumah'
  | 'aset_keluarga'
  | 'bantuan_sosial'
  | 'statistik_sosial'
  | 'ml'
  | 'users'
  | 'settings';

/**
 * Matriks otorisasi hak akses frontend berdasarkan kebijakan backend
 */
export const ROLE_PERMISSIONS: Record<UserRole, AppAction[]> = {
  admin: [
    'view',
    'read',
    'create',
    'update',
    'edit',
    'delete',
    'verify',
    'export',
    'manage_users',
    'settings',
  ],
  operator: [
    'view',
    'read',
    'create',
    'update',
    'edit',
    'export',
    // TIDAK diizinkan: 'delete', 'verify', 'manage_users', 'settings'
  ],
  admin_ml: [
    'view',
    'read',
    'create',
    'update',
    'edit',
    'verify',
    'export',
  ],
  analis: [
    'view',
    'read',
    'export',
    // TIDAK diizinkan write/delete/verify
  ],
  user: [
    'view',
    'read',
    // Hanya baca
  ],
};

/**
 * Normalisasi string role agar aman terhadap variasi casing atau spasi
 */
export function normalizeRole(role?: string | null): UserRole {
  if (!role) return 'user';
  const clean = role.trim().toLowerCase();
  if (clean === 'admin' || clean === 'administrator') return 'admin';
  if (clean === 'admin_ml') return 'admin_ml';
  if (clean === 'operator' || clean === 'petugas') return 'operator';
  if (clean === 'analis' || clean === 'analyst') return 'analis';
  return 'user';
}

/**
 * Evaluasi izin pengguna berdasarkan role dan action yang diminta
 */
export function hasPermission(
  role: string | null | undefined,
  action: AppAction,
  resource?: AppResource
): boolean {
  const normRole = normalizeRole(role);
  const permissions = ROLE_PERMISSIONS[normRole] || ROLE_PERMISSIONS.user;

  // 0. Dashboard Admin hanya untuk peran pengelola & analis (bukan pengguna publik)
  if (resource === 'dashboard') {
    return normRole === 'admin' || normRole === 'admin_ml' || normRole === 'operator' || normRole === 'analis';
  }

  // Aturan khusus resource:
  // 1. Pengaturan sistem & manajemen pengguna hanya milik admin
  if ((resource === 'settings' || resource === 'users') && normRole !== 'admin') {
    return false;
  }

  // 2. Resource ML khusus dikelola oleh admin_ml (operator tetap dapat memakai prediksi via backend)
  if (resource === 'ml') {
    return normRole === 'admin_ml' && permissions.includes(action);
  }

  // 2b. Instansi: tersembunyi untuk admin_ml; mutasi hanya admin
  if (resource === 'instansi') {
    if (normRole === 'admin_ml') {
      return false;
    }
    if (action === 'create' || action === 'update' || action === 'edit' || action === 'delete') {
      return normRole === 'admin';
    }
    return true;
  }

  // 2c. Data Petani (PII): CRUD hanya admin & operator (delete admin); analis hanya ringkasan anonim
  if (resource === 'petani') {
    if (normRole === 'admin_ml' || normRole === 'user') {
      return false;
    }
    if (action === 'delete') {
      return normRole === 'admin';
    }
    if (action === 'create' || action === 'update' || action === 'edit' || action === 'read' || action === 'export') {
      return normRole === 'admin' || normRole === 'operator';
    }
    return normRole === 'admin' || normRole === 'operator' || normRole === 'analis';
  }

  // 2d. Metrik tahunan sektoral: teranonimasi; admin_ml boleh membaca; mutasi oleh admin/operator
  if (resource === 'annual_metrics') {
    if (action === 'create' || action === 'update' || action === 'edit') {
      return normRole === 'admin' || normRole === 'operator';
    }
    if (action === 'delete') {
      return normRole === 'admin';
    }
    return true;
  }

  // 2e. Modul sensitif penduduk/keluarga/rumah/aset/bansos: hanya admin & operator scoped
  const protectedResidentResources: ReadonlySet<AppResource> = new Set([
    'individu',
    'keluarga',
    'rumah',
    'aset_keluarga',
    'bantuan_sosial',
  ]);
  if (resource && protectedResidentResources.has(resource)) {
    if (normRole !== 'admin' && normRole !== 'operator') {
      return false;
    }
    if (action === 'delete' || action === 'verify') {
      return normRole === 'admin';
    }
    return permissions.includes(action);
  }

  // 2f. Statistik sosial teranonimasi (tanpa PII, suppression K=5): admin, operator, analis, admin_ml (ML readiness)
  if (resource === 'statistik_sosial') {
    if (normRole === 'user') {
      return false;
    }
    return action === 'view' || action === 'read' || action === 'export';
  }

  // 3. Operasi mutasi data pada 5 sektor hanya boleh dilakukan oleh admin atau operator
  const sectorResources: ReadonlySet<AppResource> = new Set([
    'kependudukan',
    'kesehatan',
    'pendidikan',
    'pertanian',
    'kebencanaan',
  ]);
  if (resource && sectorResources.has(resource)) {
    if (action === 'create' || action === 'update' || action === 'edit') {
      return normRole === 'admin' || normRole === 'operator';
    }
    if (action === 'delete' || action === 'verify') {
      return normRole === 'admin';
    }
  }

  // 4. Aksi verifikasi kebencanaan hanya dapat dilakukan oleh admin biasa
  if (action === 'verify') {
    if (resource === 'kebencanaan') {
      return normRole === 'admin';
    }
    if (normRole !== 'admin' && normRole !== 'admin_ml') {
      return false;
    }
  }

  // 4. Aksi hapus data secara permanen hanya dapat dilakukan oleh admin
  if (action === 'delete' && normRole !== 'admin') {
    return false;
  }

  return permissions.includes(action);
}

/**
 * Metadata visual badge untuk setiap role
 */
export function getRoleBadgeInfo(role?: string | null): {
  label: string;
  badgeClass: string;
  description: string;
} {
  const norm = normalizeRole(role);
  switch (norm) {
    case 'admin':
      return {
        label: 'Administrator',
        badgeClass: 'bg-rose-100 text-rose-800 border-rose-200',
        description: 'Akses penuh ke semua modul, CRUD, verifikasi, dan konfigurasi',
      };
    case 'admin_ml':
      return {
        label: 'Admin ML',
        badgeClass: 'bg-emerald-100 text-emerald-800 border-emerald-200',
        description: 'Mengelola dataset, model, approval, training, dan prediksi ML',
      };
    case 'operator':
      return {
        label: 'Operator Data',
        badgeClass: 'bg-amber-100 text-amber-800 border-amber-200',
        description: 'Dapat menginput dan memperbarui data spasial, tanpa izin hapus/verifikasi',
      };
    case 'analis':
      return {
        label: 'Analis Spasial',
        badgeClass: 'bg-indigo-100 text-indigo-800 border-indigo-200',
        description: 'Akses visualisasi analitik, eksplorasi data, dan ekspor laporan',
      };
    case 'user':
    default:
      return {
        label: 'Pengguna / Tamu',
        badgeClass: 'bg-slate-100 text-slate-700 border-slate-200',
        description: 'Akses baca dan penelusuran katalog data spasial',
      };
  }
}

/**
 * Hook reaktif untuk komponen React agar mudah mengecek hak akses pengguna saat ini
 */
export function useRBAC() {
  const user = useAuthStore((state) => state.user);
  const rawRole = user?.role;
  const role = useMemo(() => normalizeRole(rawRole), [rawRole]);

  const isAdmin = role === 'admin';
  const isAdminMl = role === 'admin_ml';
  const isOperator = role === 'operator';
  const isAnalis = role === 'analis';
  const isUser = role === 'user';

  const can = useMemo(
    () => (action: AppAction, resource?: AppResource) =>
      hasPermission(role, action, resource),
    [role]
  );

  const cannot = useMemo(
    () => (action: AppAction, resource?: AppResource) =>
      !hasPermission(role, action, resource),
    [role]
  );

  const badge = useMemo(() => getRoleBadgeInfo(role), [role]);

  return {
    user,
    role,
    isAdmin,
    isAdminMl,
    isOperator,
    isAnalis,
    isUser,
    can,
    cannot,
    badge,
  };
}
