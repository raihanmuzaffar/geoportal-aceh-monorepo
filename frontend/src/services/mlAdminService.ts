import api from '../api/axios';

export type SectorTarget = {
  id: number;
  slug: string;
  name: string;
  task_type: string;
  target_type: string | null;
  unit: string | null;
  period_scope: string | null;
  region_scope: string | null;
  data_requirements: string[] | null;
  algorithms: string[] | null;
  metrics: string[] | null;
  limitations: string[] | null;
  status: 'ready' | 'not_ready' | string;
};

export type MlSector = {
  id: number;
  slug: string;
  name: string;
  description: string | null;
  status: 'ready' | 'not_ready' | string;
  targets: SectorTarget[];
};

export type DatasetVersion = {
  id: number;
  dataset_id: number;
  version_number: number;
  original_name: string;
  format: string;
  size_bytes: number;
  checksum: string;
  row_count: number | null;
  status: string;
  validations?: DatasetValidation[];
  imports?: DatasetImport[];
};

export type DatasetValidation = {
  id: number;
  dataset_version_id: number;
  status: 'passed' | 'failed' | string;
  checked_rows: number;
  valid_rows: number;
  invalid_rows: number;
  column_report: Record<string, unknown> | null;
  anomalies: unknown[] | null;
  recommendations: string[] | null;
  started_at: string | null;
  finished_at: string | null;
};

export type DatasetImport = {
  id: number;
  transaction_id: string;
  dataset_version_id: number;
  target_table: string;
  status: string;
  rows_read: number;
  rows_imported: number;
  rows_failed: number;
  error_summary: Record<string, unknown> | null;
  started_at: string | null;
  completed_at: string | null;
};

export type Dataset = {
  id: number;
  category: string;
  title: string;
  source: string | null;
  period_year: number | null;
  region_scope: string | null;
  status: string;
  checksum: string;
  size_bytes: number;
  format: string;
  versions?: DatasetVersion[];
};

export type ModelVersion = {
  id: number;
  ml_model_id: number;
  dataset_version_id: number | null;
  version: string;
  artifact_path: string;
  checksum: string;
  framework: string | null;
  parameters: Record<string, unknown> | null;
  metrics: Record<string, number> | null;
  status: string;
  is_active: boolean;
};

export type MlModel = {
  id: number;
  sector: string;
  name: string;
  target: string;
  status: string;
  sector_id: number | null;
  target_id: number | null;
  task_type: string | null;
  versions: ModelVersion[];
};

export type TrainingRequest = {
  id: number;
  ml_model_id: number;
  dataset_version_id: number;
  status: string;
  reason: string | null;
  parameters: Record<string, unknown> | null;
  sector_id: number | null;
  target_id: number | null;
  task_type: string | null;
  created_at: string;
  jobs?: TrainingJob[];
};

export type TrainingJob = {
  id: number;
  job_uuid: string;
  candidate_model_version_id: number | null;
  status: string;
  progress: number;
  result: Record<string, unknown> | null;
  error_message: string | null;
};

export type ModelApproval = {
  id: number;
  action: string;
  status: string;
  model_version_id: number;
  reason: string | null;
  snapshot: Record<string, unknown> | null;
  requested_at: string;
  model_version?: ModelVersion & { model?: MlModel };
};

export type PredictionJob = {
  id: number;
  job_uuid: string;
  dataset_version_id: number;
  model_version_id: number | null;
  sector: string;
  period: string | null;
  status: string;
  progress: number;
  result: Record<string, unknown> | null;
  error_message: string | null;
  predictions?: Array<{
    id: number;
    region_code: string | null;
    region_name: string | null;
    period: string | null;
    prediction_type: string;
    output: Record<string, unknown>;
  }>;
};

export type AuditLog = {
  id: number;
  actor_id: number | null;
  action: string;
  auditable_type: string;
  auditable_id: number | null;
  changes: Record<string, unknown> | null;
  ip_address: string | null;
  created_at: string;
  actor?: { id: number; name: string; email: string } | null;
};

type ApiList<T> = {
  data: T[];
  meta?: { current_page: number; per_page: number; total: number; last_page: number };
};

function unwrap<T>(payload: unknown): T {
  if (!payload || typeof payload !== 'object') return payload as T;
  const envelope = payload as { data?: T };
  return envelope.data ?? (payload as T);
}

export const mlAdminService = {
  async sectors(): Promise<MlSector[]> {
    const response = await api.get('/v1/ml/catalog');
    return unwrap<MlSector[]>(response.data) ?? [];
  },

  async datasets(params: { category?: string; status?: string; period_year?: number; per_page?: number } = {}): Promise<ApiList<Dataset>> {
    const response = await api.get('/v1/datasets', { params });
    const data = unwrap<Dataset[]>(response.data) ?? [];
    return { data, meta: response.data?.meta };
  },

  async dataset(id: number): Promise<Dataset> {
    const response = await api.get(`/v1/datasets/${id}`);
    return unwrap<Dataset>(response.data);
  },

  async upload(form: FormData): Promise<{ dataset: Dataset; version: DatasetVersion }> {
    const response = await api.post('/v1/datasets/upload', form, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    return unwrap<{ dataset: Dataset; version: DatasetVersion }>(response.data);
  },

  async preview(versionId: number): Promise<{ headers: string[]; rows: Array<Record<string, unknown>> }> {
    const response = await api.get(`/v1/datasets/versions/${versionId}/preview`);
    return unwrap(response.data);
  },

  async validateVersion(versionId: number): Promise<DatasetValidation> {
    const response = await api.post(`/v1/datasets/versions/${versionId}/validate`);
    return unwrap<DatasetValidation>(response.data);
  },

  async validation(versionId: number): Promise<DatasetValidation | null> {
    const response = await api.get(`/v1/datasets/versions/${versionId}/validation`);
    return unwrap<DatasetValidation | null>(response.data);
  },

  async importVersion(datasetId: number, versionId: number): Promise<DatasetImport> {
    const response = await api.post(`/v1/datasets/${datasetId}/versions/${versionId}/import`);
    return unwrap<DatasetImport>(response.data);
  },

  async trainingRequests(): Promise<TrainingRequest[]> {
    const response = await api.get('/v1/ml/training-requests');
    return unwrap<TrainingRequest[]>(response.data) ?? [];
  },

  async createTraining(datasetVersionId: number, reason: string, parameters?: Record<string, unknown>): Promise<TrainingRequest> {
    const response = await api.post('/v1/ml/training-requests', {
      dataset_version_id: datasetVersionId,
      reason: reason.trim() || null,
      parameters: parameters ?? null,
    });
    return unwrap<TrainingRequest>(response.data);
  },

  async approveTraining(id: number): Promise<unknown> {
    const response = await api.post(`/v1/ml/training-requests/${id}/approve`);
    return unwrap(response.data);
  },

  async rejectTraining(id: number, reason: string): Promise<unknown> {
    const response = await api.post(`/v1/ml/training-requests/${id}/reject`, { reason });
    return unwrap(response.data);
  },

  async trainingJob(id: number): Promise<TrainingJob> {
    const response = await api.get(`/v1/ml/training-jobs/${id}`);
    return unwrap<TrainingJob>(response.data);
  },

  async models(sector?: string): Promise<MlModel[]> {
    const response = await api.get('/v1/ml/models', { params: sector ? { sector } : undefined });
    return unwrap<MlModel[]>(response.data) ?? [];
  },

  async approvals(status?: string): Promise<ModelApproval[]> {
    const response = await api.get('/v1/ml/model-approvals', { params: status ? { status } : undefined });
    return unwrap<ModelApproval[]>(response.data) ?? [];
  },

  async requestActivation(versionId: number): Promise<ModelApproval> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/activate`);
    return unwrap<ModelApproval>(response.data);
  },

  async approveActivation(id: number): Promise<unknown> {
    const response = await api.post(`/v1/ml/model-approvals/${id}/approve`);
    return unwrap(response.data);
  },

  async rejectActivation(id: number, reason: string): Promise<unknown> {
    const response = await api.post(`/v1/ml/model-approvals/${id}/reject`, { reason });
    return unwrap(response.data);
  },

  async rollback(modelId: number): Promise<ModelVersion> {
    const response = await api.post(`/v1/ml/models/${modelId}/rollback`);
    return unwrap<ModelVersion>(response.data);
  },

  async predictions(sector?: string, status?: string): Promise<PredictionJob[]> {
    const response = await api.get('/v1/ml/predictions', {
      params: { ...(sector ? { sector } : {}), ...(status ? { status } : {}) },
    });
    return unwrap<PredictionJob[]>(response.data) ?? [];
  },

  async prediction(id: number): Promise<PredictionJob> {
    const response = await api.get(`/v1/ml/predictions/${id}`);
    return unwrap<PredictionJob>(response.data);
  },

  async createPrediction(datasetVersionId: number, period: string, rows: unknown[]): Promise<PredictionJob> {
    const response = await api.post('/v1/ml/predictions', {
      dataset_version_id: datasetVersionId,
      period,
      rows,
    });
    return unwrap<PredictionJob>(response.data);
  },

  async audit(action?: string, actorId?: number): Promise<ApiList<AuditLog>> {
    const response = await api.get('/v1/audit-logs', {
      params: { ...(action ? { action } : {}), ...(actorId ? { actor_id: actorId } : {}) },
    });
    const data = unwrap<AuditLog[]>(response.data) ?? [];
    return { data, meta: response.data?.meta };
  },
};
