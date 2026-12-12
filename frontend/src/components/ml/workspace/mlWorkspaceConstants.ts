import { sanitizeErrorMessage } from '../../../utils/formatters';

export type WorkspaceSectionId =
  | 'overview'
  | 'sectors'
  | 'datasets'
  | 'training'
  | 'evaluation'
  | 'models'
  | 'approvals'
  | 'audit';

export type SectorSlug =
  | 'kependudukan'
  | 'pendidikan'
  | 'kesehatan'
  | 'pertanian'
  | 'kebencanaan';

export type CanonicalTargetSlug =
  | 'population_cluster'
  | 'population_forecast'
  | 'education_indicator_rf'
  | 'agriculture_region_cluster'
  | 'health_region_cluster'
  | 'disaster_risk_classification';

export const DEPRECATED_LEGACY_TARGETS: ReadonlySet<string> = new Set([
  'student_distribution_cluster',
  'agricultural_productivity',
  'health_risk_classification',
  'disaster_hotspot_clustering',
]);

export const CANONICAL_SECTORS: Array<{
  slug: SectorSlug;
  name: string;
  shortDesc: string;
  targetSlugs: CanonicalTargetSlug[];
}> = [
  {
    slug: 'kependudukan',
    name: 'Kependudukan',
    shortDesc: 'Pengelompokan wilayah demografis dan proyeksi jumlah penduduk tahunan.',
    targetSlugs: ['population_cluster', 'population_forecast'],
  },
  {
    slug: 'pendidikan',
    name: 'Pendidikan',
    shortDesc: 'Prediksi indikator dan kondisi layanan pendidikan tingkat kabupaten/kota.',
    targetSlugs: ['education_indicator_rf'],
  },
  {
    slug: 'kesehatan',
    name: 'Kesehatan',
    shortDesc: 'Pengelompokan wilayah berdasarkan agregat fasilitas dan tenaga kesehatan.',
    targetSlugs: ['health_region_cluster'],
  },
  {
    slug: 'pertanian',
    name: 'Pertanian',
    shortDesc: 'Pengelompokan profil wilayah pertanian berdasarkan lahan, produksi, dan iklim.',
    targetSlugs: ['agriculture_region_cluster'],
  },
  {
    slug: 'kebencanaan',
    name: 'Kebencanaan',
    shortDesc: 'Klasifikasi estimasi tingkat risiko kejadian bencana historis Aceh.',
    targetSlugs: ['disaster_risk_classification'],
  },
];

export const CANONICAL_TARGETS: Array<{
  slug: CanonicalTargetSlug;
  sector: SectorSlug;
  name: string;
  algorithm: string;
  taskGroup: 'clustering' | 'forecasting' | 'classification_regression' | 'classification';
  purpose: string;
  requirementsSummary: string;
}> = [
  {
    slug: 'population_cluster',
    sector: 'kependudukan',
    name: 'Cluster Kependudukan Wilayah',
    algorithm: 'K-Means',
    taskGroup: 'clustering',
    purpose: 'Mengelompokkan kabupaten/kota berdasarkan jumlah penduduk, kepadatan, dan laju pertumbuhan.',
    requirementsSummary: 'Kolom wajib kode_wilayah, nama_wilayah, dan indikator kependudukan numerik.',
  },
  {
    slug: 'population_forecast',
    sector: 'kependudukan',
    name: 'Forecasting Jumlah Penduduk',
    algorithm: 'SARIMAX',
    taskGroup: 'forecasting',
    purpose: 'Memproyeksikan jumlah penduduk tahunan berdasarkan deret waktu historis per wilayah.',
    requirementsSummary: 'Minimal 6 tahun observasi berurutan per wilayah tanpa tahun duplikat.',
  },
  {
    slug: 'education_indicator_rf',
    sector: 'pendidikan',
    name: 'Prediksi Indikator Pendidikan',
    algorithm: 'Random Forest',
    taskGroup: 'classification_regression',
    purpose: 'Memprediksi rasio atau kategori kondisi pendidikan wilayah dari data sekolah dan guru.',
    requirementsSummary: 'Kolom wilayah, minimal 2 fitur prediktor sekolah/guru, dan kolom target pendidikan.',
  },
  {
    slug: 'health_region_cluster',
    sector: 'kesehatan',
    name: 'Clustering Layanan Kesehatan Wilayah',
    algorithm: 'K-Means',
    taskGroup: 'clustering',
    purpose: 'Mengelompokkan wilayah menurut rasio fasilitas dan tenaga kesehatan agregat tanpa PII.',
    requirementsSummary: 'Kolom wilayah dan minimal 2 indikator agregat fasilitas/tenaga medis lengkap.',
  },
  {
    slug: 'agriculture_region_cluster',
    sector: 'pertanian',
    name: 'Clustering Wilayah Pertanian',
    algorithm: 'K-Means',
    taskGroup: 'clustering',
    purpose: 'Mengelompokkan karakteristik produksi padi, luas lahan, dan kondisi iklim antarwilayah.',
    requirementsSummary: 'Kolom wilayah dan minimal 2 indikator pertanian lengkap (luas, produksi, iklim).',
  },
  {
    slug: 'disaster_risk_classification',
    sector: 'kebencanaan',
    name: 'Klasifikasi Risiko Kebencanaan Historis',
    algorithm: 'Random Forest',
    taskGroup: 'classification',
    purpose: 'Mengestimasi kategori risiko kejadian bencana dari fitur geografis dan pra-kejadian.',
    requirementsSummary: 'Koordinat wilayah, jenis bencana, minimal 2 fitur pra-kejadian, dan label risiko tanpa leakage.',
  },
];

export const ADMIN_ML_NAV_SECTIONS: Array<{
  id: WorkspaceSectionId;
  path: string;
  label: string;
  description: string;
}> = [
  {
    id: 'overview',
    path: '/admin/ml',
    label: 'Overview',
    description: 'Ringkasan kesiapan lima sektor dan antrean tindakan',
  },
  {
    id: 'sectors',
    path: '/admin/ml/sectors',
    label: 'Sectors & Models',
    description: 'Detail kesiapan, target kanonik, dan prasyarat tiap sektor',
  },
  {
    id: 'datasets',
    path: '/admin/ml/datasets',
    label: 'Datasets',
    description: 'Katalog, unggah bertahap, profil, validasi, dan sumber resmi',
  },
  {
    id: 'training',
    path: '/admin/ml/training',
    label: 'Training Center',
    description: 'Wizard training terpandu dan pemantauan job antrean',
  },
  {
    id: 'evaluation',
    path: '/admin/ml/evaluation',
    label: 'Evaluation',
    description: 'Metrik ilmiah, baseline, dan kelayakan 14 poin',
  },
  {
    id: 'models',
    path: '/admin/ml/models',
    label: 'Model Registry',
    description: 'Inventaris versi model, lifecycle, aktivasi, dan uji prediksi',
  },
  {
    id: 'approvals',
    path: '/admin/ml/approvals',
    label: 'Approvals & Publication',
    description: 'Persetujuan maker-checker dan tata kelola publikasi portal',
  },
  {
    id: 'audit',
    path: '/admin/ml/audit',
    label: 'Activity & Audit',
    description: 'Riwayat aktivitas tata kelola dan audit log ML',
  },
];

export function isCanonicalTarget(slug: string | null | undefined): slug is CanonicalTargetSlug {
  if (!slug) return false;
  if (DEPRECATED_LEGACY_TARGETS.has(slug)) return false;
  return CANONICAL_TARGETS.some((t) => t.slug === slug);
}

export function getCanonicalTargetMeta(slug: string | null | undefined) {
  return CANONICAL_TARGETS.find((t) => t.slug === slug) ?? null;
}

export function getCanonicalSectorMeta(slug: string | null | undefined) {
  return CANONICAL_SECTORS.find((s) => s.slug === slug) ?? null;
}

export const STATUS_LABELS: Record<string, string> = {
  // UX Status Mapping (Section 13)
  READY: 'Siap',
  ready: 'Siap',
  not_ready: 'Belum siap',
  MIGRATION_REQUIRED: 'Struktur database perlu diperbarui',
  SCHEMA_NOT_READY: 'Struktur data belum tersedia',
  PARTIALLY_READY: 'Sebagian struktur siap',
  NOT_READY: 'Struktur data belum tersedia',
  INCOMPATIBLE: 'Struktur database tidak kompatibel',
  FORBIDDEN: 'Anda tidak memiliki akses',
  DATASET_NOT_READY: 'Dataset belum siap',
  TRAINING_NOT_READY: 'Training belum dapat dijalankan',
  EVALUATION_NOT_READY: 'Evaluasi belum tersedia',
  MODEL_NOT_ACTIVE: 'Belum ada model aktif',
  INFERENCE_NOT_READY: 'Prediksi belum tersedia',
  NOT_PUBLISHABLE: 'Belum dapat dipublikasikan',
  INTERNAL_ONLY: 'Hanya untuk penggunaan internal',
  PUBLISHED: 'Telah dipublikasikan',
  APPROVED_PENDING_PUBLICATION: 'Disetujui, menunggu rilis publik',
  SUPPRESSED: 'Disembunyikan dari publik',

  // Readiness & Eligibility
  DEGRADED: 'Perlu pemeriksaan tata kelola',
  INSUFFICIENT_DATA: 'Data belum mencukupi',
  NO_DATA: 'Belum ada dataset',
  MODEL_NOT_AVAILABLE: 'Belum ada model aktif',
  MODEL_INACTIVE: 'Model belum diaktifkan',
  INVALID_DATA: 'Dataset tidak valid',
  INCOMPATIBLE_MODEL: 'Model tidak kompatibel',
  APPROVED_FOR_TRAINING: 'Disetujui untuk training',
  READY_FOR_REVIEW: 'Siap ditinjau',
  BLOCKED: 'Diblokir pemeriksaan keamanan',
  EXECUTABLE: 'Siap dijalankan',
  BLOCKED_BY_POLICY: 'Dibatasi kebijakan',

  // Dataset Status & Quality (Section 8D)
  NOT_ASSESSED: 'Belum diperiksa',
  PASS: 'Valid',
  WARNING: 'Valid dengan peringatan',
  FAIL: 'Tidak valid',
  draft: 'Belum diperiksa',
  uploaded: 'Belum diperiksa',
  UPLOADED: 'Belum diperiksa',
  validating: 'Sedang diperiksa',
  VALIDATING: 'Sedang diperiksa',
  validated: 'Valid (menunggu persetujuan)',
  VALID: 'Valid',
  invalid: 'Tidak valid',
  INVALID: 'Tidak valid',
  needs_review: 'Membutuhkan pemeriksaan manual',
  NEEDS_REVIEW: 'Membutuhkan pemeriksaan manual',
  approved: 'Valid dan disetujui',
  APPROVED: 'Valid dan disetujui',
  rejected: 'Ditolak',
  REJECTED: 'Ditolak',
  imported: 'Diimpor ke basis data',
  superseded: 'Digantikan versi baru',
  SUPERSEDED: 'Digantikan versi baru',
  passed: 'Valid',
  failed: 'Tidak valid',

  // Training & Prediction Jobs
  pending: 'Menunggu persetujuan',
  queued: 'Dalam antrean',
  QUEUED: 'Dalam antrean',
  PREPROCESSING: 'Menyiapkan data',
  running: 'Sedang berjalan',
  RUNNING: 'Sedang berjalan',
  evaluating: 'Sedang dievaluasi',
  EVALUATING: 'Sedang dievaluasi',
  retrying: 'Mencoba ulang',
  RETRYING: 'Mencoba ulang',
  completed: 'Selesai',
  COMPLETED: 'Selesai',
  FAILED: 'Gagal',
  cancel_requested: 'Pembatalan diminta',
  CANCEL_REQUESTED: 'Pembatalan diminta',
  cancelled: 'Dibatalkan',
  CANCELLED: 'Dibatalkan',

  // Model Registry Lifecycle
  training: 'Sedang dilatih',
  candidate: 'Kandidat (menunggu evaluasi)',
  evaluated: 'Lolos evaluasi (siap disetujui)',
  active: 'Aktif',
  retired: 'Dihentikan (Retired)',
  registered: 'Terdaftar',
  deprecated: 'Target lama (tidak dipakai)',

  // Approval Actions
  activate: 'Aktivasi Model',
  rollback: 'Rollback Model',
  candidate_approve: 'Persetujuan Kandidat',
  candidate_reject: 'Penolakan Kandidat',
  deactivate: 'Nonaktifkan Model',
  retire: 'Hentikan Versi',
};

export type StatusTone = 'success' | 'warning' | 'danger' | 'info' | 'neutral';

export function statusLabel(status: string | null | undefined): string {
  if (!status) return 'Belum tersedia';
  return STATUS_LABELS[status] ?? STATUS_LABELS[status.toUpperCase()] ?? status;
}

export function statusTone(status: string | null | undefined): StatusTone {
  if (!status) return 'neutral';
  const raw = status.trim();
  const upper = raw.toUpperCase();

  if (
    [
      'READY',
      'PASS',
      'PASSED',
      'VALID',
      'APPROVED',
      'APPROVED_FOR_TRAINING',
      'COMPLETED',
      'ACTIVE',
      'EVALUATED',
      'IMPORTED',
      'PUBLISHED',
      'EXECUTABLE',
    ].includes(upper)
  ) {
    return 'success';
  }

  if (
    [
      'FAIL',
      'FAILED',
      'REJECTED',
      'INVALID',
      'INVALID_DATA',
      'INCOMPATIBLE_MODEL',
      'INCOMPATIBLE',
      'BLOCKED',
      'BLOCKED_BY_POLICY',
      'CANCELLED',
      'SUPPRESSED',
      'NOT_PUBLISHABLE',
      'FORBIDDEN',
      'MIGRATION_REQUIRED',
      'SCHEMA_NOT_READY',
    ].includes(upper)
  ) {
    return 'danger';
  }

  if (
    [
      'QUEUED',
      'PREPROCESSING',
      'RUNNING',
      'EVALUATING',
      'RETRYING',
      'VALIDATING',
      'TRAINING',
      'CANCEL_REQUESTED',
    ].includes(upper)
  ) {
    return 'info';
  }

  if (
    [
      'WARNING',
      'NEEDS_REVIEW',
      'READY_FOR_REVIEW',
      'PENDING',
      'DEGRADED',
      'INSUFFICIENT_DATA',
      'NO_DATA',
      'MODEL_NOT_ACTIVE',
      'MODEL_NOT_AVAILABLE',
      'MODEL_INACTIVE',
      'DATASET_NOT_READY',
      'TRAINING_NOT_READY',
      'EVALUATION_NOT_READY',
      'INFERENCE_NOT_READY',
      'APPROVED_PENDING_PUBLICATION',
      'CANDIDATE',
      'PARTIALLY_READY',
    ].includes(upper)
  ) {
    return 'warning';
  }

  return 'neutral';
}

export function datasetQualityLabel(
  qualityStatus?: string | null,
  versionStatus?: string | null,
): { label: string; tone: StatusTone; code: string } {
  const qUpper = (qualityStatus ?? '').toUpperCase();
  const vLower = (versionStatus ?? '').toLowerCase();

  if (vLower === 'invalid' || vLower === 'rejected' || qUpper === 'FAIL') {
    return { label: 'Tidak valid', tone: 'danger', code: qUpper || vLower.toUpperCase() };
  }
  if (vLower === 'needs_review') {
    return { label: 'Membutuhkan pemeriksaan manual', tone: 'warning', code: 'NEEDS_REVIEW' };
  }
  if (qUpper === 'WARNING') {
    return { label: 'Valid dengan peringatan', tone: 'warning', code: 'WARNING' };
  }
  if (qUpper === 'PASS' || vLower === 'validated' || vLower === 'approved' || vLower === 'imported') {
    return { label: 'Valid', tone: 'success', code: qUpper || vLower.toUpperCase() };
  }
  return { label: 'Belum diperiksa', tone: 'neutral', code: qUpper || vLower.toUpperCase() || 'NOT_ASSESSED' };
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return 'Belum tersedia';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'short',
  });
}

export function formatFileSize(bytes: number | null | undefined): string {
  if (typeof bytes !== 'number' || !Number.isFinite(bytes) || bytes < 0) return 'Ukuran tidak diketahui';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

export function formatDuration(seconds: number | null | undefined): string {
  if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds < 0) return 'Belum tersedia';
  if (seconds < 60) return `${Math.round(seconds)} detik`;
  const mins = Math.floor(seconds / 60);
  const rem = Math.round(seconds % 60);
  return rem > 0 ? `${mins} menit ${rem} detik` : `${mins} menit`;
}

export function formatMetricValue(value: unknown): string {
  if (value === null || value === undefined) return 'Belum tersedia';
  if (typeof value === 'number' && Number.isFinite(value)) {
    return value.toLocaleString('id-ID', { maximumFractionDigits: 4 });
  }
  if (Array.isArray(value)) return `${value.length} item`;
  if (typeof value === 'object') return 'Tersedia di detail';
  return String(value);
}

export function summarizeScalarMetrics(metrics: Record<string, unknown> | null | undefined): Array<[string, string]> {
  if (!metrics) return [];
  return Object.entries(metrics)
    .filter(([, val]) => typeof val === 'number' || typeof val === 'string' || typeof val === 'boolean')
    .slice(0, 6)
    .map(([key, val]) => [key, formatMetricValue(val)]);
}

export type MlErrorKind =
  | 'unauthorized'
  | 'forbidden'
  | 'not_found'
  | 'conflict'
  | 'migration_required'
  | 'schema_not_ready'
  | 'network'
  | 'timeout'
  | 'rate_limited'
  | 'validation'
  | 'upstream'
  | 'server';

export function classifyMlError(error: unknown): {
  kind: MlErrorKind;
  title: string;
  message: string;
  code?: string;
} {
  if (typeof error !== 'object' || error === null) {
    return {
      kind: 'server',
      title: 'Terjadi gangguan saat memuat data',
      message: 'Permintaan gagal diproses. Coba muat ulang beberapa saat lagi.',
    };
  }
  const value = error as {
    code?: string;
    name?: string;
    response?: {
      status?: number;
      data?: {
        code?: string;
        status?: string;
        message?: string;
        errors?: Record<string, string[]>;
      };
    };
    message?: string;
  };

  if (value.code === 'ERR_CANCELED' || value.name === 'CanceledError') {
    return {
      kind: 'network',
      title: 'Permintaan dibatalkan',
      message: 'Operasi dibatalkan oleh pengguna.',
      code: 'CANCELED',
    };
  }

  if (value.code === 'ECONNABORTED' || (value.message && /timeout/i.test(value.message))) {
    return {
      kind: 'timeout',
      title: 'Batas waktu permintaan habis',
      message: 'Server membutuhkan waktu terlalu lama untuk merespons. Periksa layanan antrean atau coba lagi.',
      code: 'REQUEST_TIMEOUT',
    };
  }

  const response = value.response;
  if (!response) {
    return {
      kind: 'network',
      title: 'Koneksi ke server terputus',
      message: 'Layanan API tidak dapat dihubungi. Periksa jaringan Anda lalu coba lagi.',
      code: 'NETWORK_UNAVAILABLE',
    };
  }

  const status = response.status;
  const code = response.data?.code ?? response.data?.status;

  if (status === 401) {
    return {
      kind: 'unauthorized',
      title: 'Sesi berakhir',
      message: 'Sesi masuk Anda sudah berakhir. Masuk kembali untuk melanjutkan pekerjaan.',
      code: 'UNAUTHENTICATED',
    };
  }
  if (status === 403) {
    return {
      kind: 'forbidden',
      title: 'Anda tidak memiliki akses',
      message: 'Akun ini tidak memiliki kewenangan Admin ML untuk mengakses data atau tindakan ini.',
      code: 'FORBIDDEN',
    };
  }
  if (status === 404) {
    return {
      kind: 'not_found',
      title: 'Data tidak ditemukan',
      message: sanitizeErrorMessage(response.data?.message || 'Sumber daya atau entri yang diminta tidak ditemukan.'),
      code: code || 'NOT_FOUND',
    };
  }
  if (status === 409) {
    return {
      kind: 'conflict',
      title: 'Konflik status permintaan',
      message: sanitizeErrorMessage(response.data?.message || 'Permintaan bertentangan dengan status data saat ini. Segarkan halaman dan periksa ulang.'),
      code: code || 'CONFLICT',
    };
  }
  if (status === 503 && (code === 'MIGRATION_REQUIRED' || response.data?.status === 'MIGRATION_REQUIRED')) {
    return {
      kind: 'migration_required',
      title: 'Struktur database perlu diperbarui',
      message: 'Migrasi basis data ML belum selesai dijalankan di server. Hubungi tim backend untuk menjalankan migrasi.',
      code: 'MIGRATION_REQUIRED',
    };
  }
  if (status === 503 && code === 'SCHEMA_NOT_READY') {
    return {
      kind: 'schema_not_ready',
      title: 'Struktur data belum tersedia',
      message: 'Tabel atau kolom prasyarat ML belum lengkap pada basis data.',
      code: 'SCHEMA_NOT_READY',
    };
  }
  if (status === 502) {
    return {
      kind: 'upstream',
      title: 'Layanan analisis internal tidak merespons',
      message: 'Layanan pemrosesan ML internal sedang tidak tersedia atau mengembalikan kesalahan.',
      code: code || 'UPSTREAM_ERROR',
    };
  }
  if (status === 429) {
    return {
      kind: 'rate_limited',
      title: 'Permintaan terlalu cepat',
      message: 'Terlalu banyak permintaan dalam waktu singkat. Tunggu sebentar sebelum mencoba lagi.',
      code: 'TOO_MANY_REQUESTS',
    };
  }
  if (status === 422) {
    const errors = response.data?.errors;
    const firstFieldError = errors ? Object.values(errors).flat()[0] : undefined;
    return {
      kind: 'validation',
      title: 'Permintaan tidak memenuhi syarat',
      message: sanitizeErrorMessage(firstFieldError || response.data?.message || 'Periksa kembali isian formulir Anda.'),
      code: code || 'VALIDATION_ERROR',
    };
  }

  return {
    kind: 'server',
    title: 'Layanan ML mengalami kendala',
    message: sanitizeErrorMessage(response.data?.message || value.message || 'Permintaan gagal diproses oleh server.'),
    code: code || 'SERVER_ERROR',
  };
}

export function friendlyErrorMessage(error: unknown): string {
  return classifyMlError(error).message;
}

const SENSITIVE_KEY_PATTERN = /(token|secret|password|api_?key|authorization|cookie|session|private_?key|bearer)/i;
const SENSITIVE_VALUE_PATTERN = /(bearer\s+[a-z0-9._-]+|sk-[a-z0-9]{10,}|sqlstate|pdoexception|stack trace|vendor\/laravel)/i;

export function sanitizeChangesForDisplay(changes: Record<string, unknown> | null | undefined): Record<string, string> {
  if (!changes || typeof changes !== 'object') return {};
  const result: Record<string, string> = {};
  for (const [key, val] of Object.entries(changes)) {
    if (SENSITIVE_KEY_PATTERN.test(key)) {
      result[key] = '[Disembunyikan demi keamanan]';
      continue;
    }
    const rawStr = typeof val === 'string' ? val : JSON.stringify(val);
    if (rawStr && SENSITIVE_VALUE_PATTERN.test(rawStr)) {
      result[key] = '[Detail teknis internal disembunyikan]';
      continue;
    }
    result[key] = rawStr ?? 'null';
  }
  return result;
}
