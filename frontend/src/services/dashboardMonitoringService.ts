import axios from 'axios';
import api from '../api/axios';
import { sanitizeErrorMessage } from '../utils/formatters';

export type MonitoringSectorSlug =
  | 'kependudukan'
  | 'pendidikan'
  | 'pertanian'
  | 'kesehatan'
  | 'kebencanaan';

export interface DashboardSummaryOverview {
  sectors_total: number;
  sectors_ready: number;
  canonical_targets_total: number;
  all_targets_total: number;
  targets_ready: number;
  datasets_total: number;
  datasets_uploaded: number;
  datasets_validated: number;
  datasets_approved: number;
  official_sources_total?: number;
  official_sources_verified?: number;
  official_sources_downloadable?: number;
  official_sources_manual_access?: number;
  official_sources_unavailable?: number;
  datasets_official?: number;
  datasets_fixture_or_simulated?: number;
  datasets_quality_pass?: number;
  datasets_quality_warning?: number;
  datasets_quality_fail?: number;
  provenance_complete_versions?: number;
  provenance_incomplete_versions?: number;
  models_active_verified: number;
  models_candidate: number;
  models_evaluated: number;
  models_approved: number;
  models_retired: number;
  models_superseded: number;
  models_rejected: number;
  pending_approvals: number;
  training_jobs_running: number;
  training_jobs_completed: number;
  training_jobs_failed: number;
  training_jobs_total: number;
}

export interface MonitoringNotice {
  level: 'info' | 'warning' | 'danger' | string;
  code: string;
  message: string;
}

export interface SectorMonitoring {
  sector: MonitoringSectorSlug | string;
  name: string;
  canonical_targets_count: number;
  ready_targets_count: number;
  targets: string[];
  datasets_total: number;
  datasets_approved: number;
  active_models_count: number;
  readiness_status: string;
  last_training_status: string;
  last_training_at: string | null;
  last_updated_at: string | null;
}

export interface ActiveVerifiedModelSummary {
  version: string;
  status: 'active';
  is_executable: boolean;
  checksum_prefix: string;
  activated_at: string | null;
  evaluation_status: string;
}

export interface MlTargetMonitoring {
  target: string;
  target_name: string;
  sector: MonitoringSectorSlug | string;
  sector_name: string;
  algorithm: string;
  pipeline_version: string;
  dataset_readiness: string;
  training_readiness: string;
  evaluation_readiness: string;
  overall_status: string;
  execution_status: string;
  publication_status: string;
  publication_eligibility?: string;
  official_sources_verified?: number;
  candidate_quality?: {
    version: string;
    status: string;
    evaluation_status?: string | null;
    dataset_classification?: string | null;
    baseline_summary?: string | null;
  } | null;
  active_model: ActiveVerifiedModelSummary | null;
  reasons: string[];
}

export interface TrainingActivity {
  id: number;
  job_uuid: string;
  sector: string;
  target: string;
  algorithm: string;
  status: string;
  lifecycle_status: string;
  progress: number;
  started_at: string | null;
  completed_at: string | null;
  duration_seconds: number | null;
  requester_role: string | null;
  requester_label: string;
}

export interface TrainingActivityPaginationMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface GovernanceAuditEvent {
  id: number;
  action: string;
  sector: string | null;
  target: string | null;
  model_version: string | null;
  actor_role: string;
  result: string | null;
  reason: string | null;
  created_at: string | null;
}

export interface MlModelLifecycleSummary {
  read_only: boolean;
  awaiting_evaluation: number;
  awaiting_approval: number;
  approved_versions: number;
  active_versions: number;
  rejected_versions: number;
  superseded_versions: number;
  retired_versions: number;
  recent_events: GovernanceAuditEvent[];
  official_sources_summary?: {
    total_sources: number;
    verified_sources: number;
    download_or_license_verified: number;
    requires_manual_access: number;
    unavailable_sources: number;
  };
  dataset_quality_breakdown?: Record<string, number>;
  dataset_classification_breakdown?: Record<string, number>;
  provenance_completeness?: {
    official_complete: number;
    incomplete_or_non_official: number;
  };
  workspace_notice: string;
}

export interface GovernanceSummary {
  read_only: boolean;
  awaiting_evaluation: number;
  awaiting_approval: number;
  approved_versions: number;
  active_versions: number;
  rejected_versions: number;
  superseded_versions: number;
  retired_versions: number;
  recent_events: GovernanceAuditEvent[];
  official_sources_summary?: {
    total_sources: number;
    verified_sources: number;
    download_or_license_verified: number;
    requires_manual_access: number;
    unavailable_sources: number;
  };
  dataset_quality_breakdown?: Record<string, number>;
  dataset_classification_breakdown?: Record<string, number>;
  provenance_completeness?: {
    official_complete: number;
    incomplete_or_non_official: number;
  };
  workspace_notice: string;
}

export interface MonitoringChartsPayload {
  has_dataset_data: boolean;
  has_model_data: boolean;
  has_training_data: boolean;
  dataset_distribution_by_sector: Array<{
    sector: string;
    name: string;
    total: number;
    approved: number;
  }>;
  model_lifecycle_distribution: Array<{
    status: string;
    label: string;
    count: number;
  }>;
  training_status_distribution: Array<{
    status: string;
    label: string;
    count: number;
  }>;
}

export interface AdminMlMonitoringPayload {
  overview: DashboardSummaryOverview;
  notices: MonitoringNotice[];
  sectors: SectorMonitoring[];
  targets: MlTargetMonitoring[];
  charts: MonitoringChartsPayload;
  governance_summary: MlModelLifecycleSummary;
  training_activity: {
    items: TrainingActivity[];
    meta: TrainingActivityPaginationMeta;
  };
  generated_at: string;
}

export type MonitoringAuthErrorKind = 'unauthorized' | 'forbidden' | 'server' | 'unknown';

export interface MonitoringRequestError {
  kind: MonitoringAuthErrorKind;
  statusCode: number | null;
  message: string;
}

export interface MonitoringFilterParams {
  sector?: string;
  target?: string;
  status?: string;
  page?: number;
  per_page?: number;
}

export function classifyMonitoringError(caught: unknown): MonitoringRequestError {
  if (axios.isAxiosError(caught)) {
    const status = caught.response?.status ?? null;
    const rawMsg =
      typeof caught.response?.data === 'object' &&
      caught.response?.data !== null &&
      'message' in caught.response.data &&
      typeof (caught.response.data as { message?: unknown }).message === 'string'
        ? (caught.response.data as { message: string }).message
        : caught.message;

    if (status === 401) {
      return {
        kind: 'unauthorized',
        statusCode: 401,
        message: 'Sesi Anda telah berakhir. Silakan login kembali untuk memuat monitoring ML.',
      };
    }
    if (status === 403) {
      return {
        kind: 'forbidden',
        statusCode: 403,
        message: 'Akun ini tidak memiliki izin untuk melihat ringkasan monitoring ML.',
      };
    }
    return {
      kind: 'server',
      statusCode: status,
      message: sanitizeErrorMessage(rawMsg, 'Gagal mengambil data monitoring ML dari layanan backend.'),
    };
  }

  return {
    kind: 'unknown',
    statusCode: null,
    message: sanitizeErrorMessage(caught, 'Terjadi gangguan saat memuat ringkasan monitoring ML.'),
  };
}

export const dashboardMonitoringService = {
  async fetchOverview(filters: MonitoringFilterParams = {}): Promise<AdminMlMonitoringPayload> {
    const response = await api.get<{
      status: string;
      message: string;
      data?: AdminMlMonitoringPayload;
    }>('/v1/dashboard/ml-monitoring', {
      params: {
        ...(filters.sector ? { sector: filters.sector } : {}),
        ...(filters.target ? { target: filters.target } : {}),
        ...(filters.status ? { status: filters.status } : {}),
        ...(filters.page ? { page: filters.page } : {}),
        ...(filters.per_page ? { per_page: filters.per_page } : {}),
      },
      timeout: 12000,
    });

    const data = response.data?.data;
    if (response.data?.status !== 'success' || !data || !data.overview) {
      throw new Error(response.data?.message || 'Format respons monitoring ML dari server tidak valid.');
    }

    return data;
  },

  async fetchTrainingJobs(filters: MonitoringFilterParams = {}): Promise<{
    items: TrainingActivity[];
    meta: TrainingActivityPaginationMeta;
  }> {
    const response = await api.get<{
      status: string;
      message: string;
      data?: TrainingActivity[];
      meta?: TrainingActivityPaginationMeta;
    }>('/v1/dashboard/ml-monitoring/training-jobs', {
      params: {
        ...(filters.sector ? { sector: filters.sector } : {}),
        ...(filters.target ? { target: filters.target } : {}),
        ...(filters.status ? { status: filters.status } : {}),
        ...(filters.page ? { page: filters.page } : {}),
        ...(filters.per_page ? { per_page: filters.per_page } : {}),
      },
      timeout: 10000,
    });

    const items = response.data?.data;
    const meta = response.data?.meta;
    if (response.data?.status !== 'success' || !Array.isArray(items) || !meta) {
      throw new Error(response.data?.message || 'Format respons riwayat training ML tidak valid.');
    }

    return { items, meta };
  },
};
