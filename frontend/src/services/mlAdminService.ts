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
  metadata?: {
    pipeline_implemented?: boolean;
    can_train?: boolean;
    allowed_parameters?: Record<string, string>;
    optional_features?: string[];
    optional_exog_columns?: string[];
    requires_dataset_label?: string;
  } | null;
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

export type FeatureDictionaryEntry = {
  feature_name: string;
  sector: string;
  definition: string;
  unit: string;
  dtype: string;
  source: string;
  period: string;
  geographic_level: string;
  transform_formula: string;
  missing_value_policy: string;
  validation_bounds: { min: number; max: number } | null;
  verification_status: string;
};

export type TargetDictionaryEntry = {
  target_slug: string;
  sector: string;
  algorithm: string;
  definition: string;
  target_type: string;
  unit: string;
  label_source: string;
  calculation_methodology: string;
  period: string;
  validation_criteria: string;
  baseline_curation_status?: string;
};

export type TargetReadinessEntry = {
  sector: string;
  sector_name: string;
  target: string;
  target_name: string;
  task_type: string;
  algorithms: string[];
  algorithm?: string;
  completion_status?: string;
  implementation_ready?: boolean;
  dataset_status?: string;
  dataset_version?: {
    id: number;
    version_number: number;
    checksum: string;
    row_count: number;
    status: string;
    created_at: string | null;
  } | null;
  source_information?: {
    source_key: string | null;
    source_url: string | null;
    agency: string | null;
    dataset_name: string | null;
    classification: string | null;
    acquired_at: string | null;
    provenance_complete?: boolean;
  } | null;
  quality_status?: string;
  geographic_coverage?: { distinct_regencies: number; verified_distinct_regencies: number };
  temporal_coverage?: { years: number[]; verified_years: number[] };
  feature_summary?: Record<string, unknown>;
  label_status?: { required: boolean; column: string | null; verified_label_rows: number; available: boolean } | null;
  blocked_reasons?: string[];
  next_requirements?: string[];
  annual_metric_readiness?: { ready: boolean; status?: string; blocked_reasons?: string[] } | null;
  status: 'READY' | 'DEGRADED' | 'INSUFFICIENT_DATA' | 'NO_DATA' | 'MODEL_NOT_AVAILABLE' | 'MODEL_INACTIVE' | 'INVALID_DATA' | 'INCOMPATIBLE_MODEL' | string;
  eligibility_status?: 'READY_FOR_REVIEW' | 'APPROVED_FOR_TRAINING' | 'NEEDS_REVIEW' | 'INSUFFICIENT_DATA' | 'NO_DATA' | 'INVALID' | 'BLOCKED' | string;
  training_readiness: {
    ready: boolean;
    status: string;
    eligibility_status?: string;
    reasons: string[];
    min_rows_required: number;
    validated_rows_max: number;
  };
  inference_readiness: {
    ready: boolean;
    status: string;
    reasons: string[];
    fastapi_status: string;
  };
  deployment_readiness: {
    ready: boolean;
    has_active_db_model: boolean;
    checksum_verified: boolean;
    pending_approval: boolean;
    candidate_versions_count: number;
    evaluated_versions_count?: number;
    approved_versions_count?: number;
  };
  datasets: {
    total_datasets: number;
    matching_versions: number;
    validated_versions: number;
    approved_versions?: number;
  };
  active_model: {
    version: string;
    framework: string | null;
    checksum: string;
    activated_at: string | null;
    evaluation_status?: string | null;
    metrics: Record<string, unknown> | null;
  } | null;
  reasons: string[];
  data_requirements: string[];
  target_dictionary?: TargetDictionaryEntry | null;
  feature_dictionary?: FeatureDictionaryEntry[];
};

export type MlSummary = {
  sectors: {
    total: number;
    ready: number;
    not_ready: number;
    targets_total: number;
    targets_total_all?: number;
    targets_ready: number;
  };
  target_readiness?: TargetReadinessEntry[];
  datasets: {
    total: number;
    draft: number;
    validated: number;
    approved?: number;
    rejected?: number;
    imported: number;
    needs_review: number;
    total_versions: number;
    validated_versions: number;
    approved_versions?: number;
  };
  training: {
    total_requests: number;
    pending_requests: number;
    approved_requests: number;
    rejected_requests: number;
    total_jobs: number;
    queued_or_running_jobs: number;
    completed_jobs: number;
    failed_jobs: number;
  };
  models: {
    total_models: number;
    total_versions: number;
    draft_versions?: number;
    training_versions?: number;
    active_versions: number;
    candidate_versions: number;
    evaluated_versions?: number;
    approved_versions?: number;
    superseded_versions?: number;
    retired_versions?: number;
    rejected_versions?: number;
    pending_approvals: number;
  };
  predictions: {
    total_jobs: number;
    queued_or_running_jobs: number;
    completed_jobs: number;
    failed_jobs: number;
    total_predictions: number;
  };
  audit: {
    total_logs: number;
    latest_at: string | null;
  };
  sources?: OfficialDataSourceSummary;
  provenance?: {
    quality_breakdown?: Record<string, number>;
    classification_breakdown?: Record<string, number>;
  };
};

export type OfficialDataSourceIndicator = {
  name: string;
  unit: string;
  description: string;
};

export type OfficialDataSourceEntry = {
  id?: number | null;
  source_key: string;
  sector: string;
  target_slugs: string[];
  agency_name: string;
  dataset_name: string;
  official_url: string;
  download_url?: string | null;
  api_metadata_url?: string | null;
  source_type: string;
  available_indicators: OfficialDataSourceIndicator[];
  administrative_level: string;
  geographic_coverage?: string | null;
  data_period?: string | null;
  available_formats: string[];
  publication_date?: string | null;
  verified_at?: string | null;
  license_info?: string | null;
  acquisition_method: string;
  verification_status:
    | 'DISCOVERED'
    | 'URL_VERIFIED'
    | 'METADATA_VERIFIED'
    | 'DOWNLOAD_AVAILABLE'
    | 'LICENSE_VERIFIED'
    | 'DATA_ACQUIRED'
    | 'DATA_VALIDATED'
    | 'UNAVAILABLE'
    | 'REQUIRES_MANUAL_ACCESS'
    | string;
  access_limitations?: string | null;
  provenance_notes?: string | null;
  allowlisted_for_auto_acquisition?: boolean;
  acquisitions_count?: number;
  latest_acquisition?: {
    acquisition_uuid: string;
    dataset_id: number | null;
    dataset_version_id: number | null;
    file_checksum_sha256: string | null;
    dataset_classification: string | null;
    accessed_at: string | null;
  } | null;
};

export type OfficialDataSourceSummary = {
  total_sources: number;
  verified_sources: number;
  download_or_license_verified: number;
  requires_manual_access: number;
  unavailable_sources: number;
  data_acquired_sources: number;
  data_validated_sources: number;
  by_status: Record<string, number>;
  by_sector: Array<{
    sector: string;
    total: number;
    verified: number;
    download_available: number;
    manual_access: number;
    unavailable: number;
    acquired: number;
    validated: number;
  }>;
  allowed_acquisition_hosts: string[];
};

export type OfficialDataSourceCatalogPayload = {
  sources: OfficialDataSourceEntry[];
  summary: OfficialDataSourceSummary;
  verification_statuses: string[];
  dataset_classifications: string[];
};

export type DatasetProvenanceRecord = {
  source_catalog_key?: string | null;
  source_agency?: string | null;
  source_dataset_name?: string | null;
  source_url?: string | null;
  source_download_url?: string | null;
  source_publication_date?: string | null;
  source_accessed_at?: string | null;
  source_license?: string | null;
  source_document_reference?: string | null;
  data_owner?: string | null;
  geographic_coverage?: string | null;
  administrative_level?: string | null;
  reference_period?: string | null;
  indicator_definitions?: unknown[];
  original_filename?: string | null;
  file_format?: string | null;
  file_checksum_sha256?: string | null;
  record_count?: number | null;
  column_schema?: unknown[];
  acquisition_method?: string | null;
  verification_status?: string | null;
  validation_status?: string | null;
  dataset_classification?: 'OFFICIAL' | 'PUBLIC_SECONDARY' | 'INTERNAL_AGGREGATE' | 'TEST_FIXTURE' | 'SIMULATED' | string;
  provenance_missing_fields?: string[];
  is_official_provenance_complete?: boolean;
  simulation_warning?: string | null;
};

export type DataQualityDimension = {
  key: string;
  label: string;
  status: 'PASS' | 'WARNING' | 'FAIL' | 'NOT_ASSESSED' | string;
  reason: string;
  evidence?: Record<string, unknown>;
};

export type DatasetTemplateColumnSpec = {
  name: string;
  role: string;
  required: boolean;
  dtype: string;
  unit: string | null;
  validation_rule: string;
  description: string;
};

export type DatasetTemplateSpec = {
  sector: string;
  sector_name: string;
  target_slug: string;
  target_name: string;
  task_type: string;
  algorithms: string[];
  supported_formats: string[];
  max_upload_bytes: number;
  min_rows: number;
  min_complete_numeric: number;
  min_rows_per_region: number;
  required_columns: string[];
  target_columns_any_of: string[];
  at_least_one_feature_column: string[];
  optional_columns: string[];
  forbidden_pii_columns: string[];
  forbidden_leakage_columns: string[];
  source_reference: string;
  validation_rules: string[];
  template_headers: string[];
  column_specs: DatasetTemplateColumnSpec[];
  format_example_rows: Array<Record<string, unknown>>;
  format_example_is_synthetic: boolean;
  format_example_notice: string;
  download_urls: {
    csv: string;
    xlsx: string;
  };
};

export type DatasetProfileColumn = {
  name: string;
  inferred_type: 'numeric' | 'date' | 'string' | string;
  non_null_count: number;
  missing_count: number;
  missing_pct: number;
  unique_count: number;
  pii_flagged: boolean;
  leakage_flagged: boolean;
  numeric_stats: {
    min: number;
    max: number;
    mean: number;
    median: number;
    std_dev: number;
    iqr_outlier_count: number;
  } | null;
  top_values: Array<{ value: string; count: number }>;
};

export type DatasetProfile = {
  dataset_version_id: number;
  sector: string;
  target_slug: string | null;
  format: string;
  total_rows: number;
  column_count: number;
  duplicate_rows: number;
  pii_detected: boolean;
  flagged_pii_columns: string[];
  leakage_columns: string[];
  columns: DatasetProfileColumn[];
};

export type DatasetPreprocessReport = {
  dataset_version_id: number;
  sector: string;
  target_slug: string | null;
  dataset_checksum: string;
  rows_input: number;
  rows_ready: number;
  dropped_incomplete_rows: number;
  selected_features: string[];
  complete_numeric_features: string[];
  excluded_optional_columns: string[];
  excluded_leakage_columns: string[];
  region_codes_normalized_count: number;
  excel_truncated_regions_count: number;
  missing_value_policy: string;
  scaling_policy: string;
  split_feasibility: {
    ready_for_training: boolean;
    minimum_rows_required: number;
    estimated_train_rows: number;
    estimated_eval_rows: number;
  };
  processed_at: string;
};

export type DataQualityReport = {
  overall_status?: 'PASS' | 'WARNING' | 'FAIL' | string;
  dimensions?: Record<string, DataQualityDimension>;
  total_rows: number;
  valid_rows: number;
  invalid_rows: number;
  duplicate_rows: number;
  missing_values_per_column?: Record<string, number>;
  missing_percentage_per_column?: Record<string, number>;
  numeric_ranges?: Record<string, { min: number; max: number; mean: number }>;
  outliers?: Record<string, { count: number; lower_fence: number; upper_fence: number }>;
  invalid_region_codes?: Array<{ row: number; raw_code: string; reason: string | null }>;
  region_code_summary?: {
    scheme_detected?: string;
    unique_canonical_regions?: number;
    excel_truncated_codes?: Record<string, string>;
  };
  master_region_cross_check?: {
    checked?: boolean;
    observed_count?: number;
    master_count?: number;
    aceh_coverage_ratio?: number;
    unmatched_in_master?: string[];
  };
  region_name_mismatches?: Array<{ row: number; code: string; given_name?: string | null; canonical_name?: string | null }>;
  name_prefix_variants?: string[];
  category_casing_variants?: Record<string, string[]>;
  period_gaps?: Array<{ region: string; observed_years: number; missing_years: number[] }>;
  stale_year_pairs?: Array<{ region: string; years: number[] }>;
  scale_jump_warnings?: Array<{ region: string; column: string; years: number[]; ratio: number }>;
  feature_completeness?: Record<string, number>;
  pii_detection?: { detected: boolean; flagged_columns: string[] };
  leakage_detection?: { detected: boolean; flagged_columns: string[] };
  schema_compatibility?: {
    compatible: boolean;
    sector: string;
    target_slug: string | null;
    missing_required_columns?: string[];
    complete_numeric_features?: string[];
  };
  source_metadata_completeness?: {
    source_present: boolean;
    source_organization: string | null;
    source_verified: boolean;
    source_catalog_key?: string | null;
    dataset_classification?: string | null;
    license_basis_present: boolean;
    period_present: boolean;
    region_scope_present: boolean;
  };
};

export type DatasetValidation = {
  id: number;
  dataset_version_id: number;
  validator?: string;
  status: 'passed' | 'failed' | string;
  governance_status?: string;
  trainable?: boolean;
  checked_rows: number;
  valid_rows: number;
  invalid_rows: number;
  column_report: Record<string, { empty?: number; invalid_type?: number; duplicates?: number }> | null;
  column_schema?: Array<{
    name: string;
    type: string;
    empty_count: number;
    invalid_count: number;
  }> | null;
  data_quality_report?: DataQualityReport | null;
  quality_summary?: {
    row_count: number;
    column_count: number;
    valid_rows: number;
    invalid_rows: number;
    duplicate_rows?: number;
    trainable: boolean;
    warnings?: string[];
  } | null;
  warnings?: string[] | null;
  anomalies: Array<{
    type: string;
    message?: string;
    columns?: string[];
    count?: number;
    examples?: Array<{ row: number; problems: string[] }>;
  }> | null;
  recommendations: string[] | null;
  started_at: string | null;
  finished_at: string | null;
};

export type DatasetImport = {
  id: number;
  transaction_id: string;
  dataset_version_id: number;
  target_table: string;
  import_type?: string;
  status: string;
  rows_read: number;
  rows_imported: number;
  rows_skipped?: number;
  rows_failed: number;
  error_summary: Record<string, unknown> | null;
  started_at: string | null;
  completed_at: string | null;
};

export type DatasetVersion = {
  id: number;
  dataset_id: number;
  sector_id?: number | null;
  target_id?: number | null;
  task_type?: string | null;
  version_number: number;
  original_name: string;
  format: string;
  size_bytes: number;
  checksum: string;
  row_count: number | null;
  status: string;
  metadata?: {
    description?: string;
    target_slug?: string;
    source_catalog_key?: string | null;
    governance_status?: string;
    rejection_reason?: string;
    provenance?: DatasetProvenanceRecord;
    data_quality_report?: DataQualityReport;
    dataset_contract?: {
      source_organization?: string | null;
      source_verified?: boolean;
      source_catalog_key?: string | null;
      dataset_classification?: string;
      license_basis?: string | null;
      region_code_scheme?: string | null;
      approval_status?: string;
      provenance?: DatasetProvenanceRecord;
    };
    column_schema?: Array<{
      name: string;
      type: string;
      empty_count: number;
      invalid_count: number;
    }>;
    quality_summary?: {
      row_count: number;
      column_count: number;
      valid_rows: number;
      invalid_rows: number;
      trainable: boolean;
      warnings?: string[];
    };
    [key: string]: unknown;
  } | null;
  created_at?: string;
  validations?: DatasetValidation[];
  imports?: DatasetImport[];
};

export type Dataset = {
  id: number;
  category: string;
  sector_id?: number | null;
  target_id?: number | null;
  task_type?: string | null;
  title: string;
  source: string | null;
  period_year: number | null;
  region_scope: string | null;
  status: string;
  original_name?: string;
  checksum: string;
  size_bytes: number;
  format: string;
  metadata?: {
    description?: string;
    target_slug?: string;
    [key: string]: unknown;
  } | null;
  created_at?: string;
  uploader?: { id: number; name: string; email: string } | null;
  versions?: DatasetVersion[];
};

export type EvaluationCheckItem = {
  key: string;
  label: string;
  passed: boolean;
  detail: string;
  error_code: string;
};

export type AcademicEvaluationReport = {
  target_slug: string;
  task_type: string;
  algorithm: string;
  model_version_id: number;
  version: string;
  artifact_checksum: string;
  dataset_provenance?: {
    dataset_id?: number | null;
    dataset_version_id?: number | null;
    dataset_checksum?: string | null;
    dataset_classification?: string;
    source_catalog_key?: string | null;
    source_agency?: string | null;
    source_dataset_name?: string | null;
    source_url?: string | null;
    source_license?: string | null;
    reference_period?: string | null;
    is_fixture_or_simulated?: boolean;
    is_official_provenance_complete?: boolean;
  };
  data_quality_summary?: {
    overall_status?: string;
    dimension_statuses?: Record<string, string>;
    total_rows?: number | null;
    valid_rows?: number | null;
    invalid_rows?: number | null;
  };
  training_validation_strategy?: {
    split_strategy?: string | null;
    train_samples?: number | null;
    test_samples?: number | null;
    random_seed?: number | null;
    training_job_id?: number | null;
  };
  baseline_comparison?: Record<string, unknown> | null;
  diagnostics?: Record<string, unknown>;
  eligibility?: {
    gate_passed: boolean;
    eligible_for_activation: boolean;
    eligible_for_official_publication: boolean;
    ineligibility_reasons: string[];
  };
};

export type EvaluationGateReport = {
  passed: boolean;
  total_checks: number;
  passed_checks: number;
  failed_checks: number;
  primary_error_code: string | null;
  blocking_reasons: Array<{ key: string; code: string; message: string }>;
  checks: EvaluationCheckItem[];
  evaluated_target?: string | null;
  evaluated_algorithm?: string | null;
  academic_evaluation_report?: AcademicEvaluationReport | null;
  assessed_at?: string;
};

export type ModelProvenance = {
  dataset_id?: number;
  dataset_version_id?: number;
  dataset_checksum?: string;
  dataset_source?: string | null;
  source_verification_status?: string | null;
  dataset_approval_actor_id?: number | null;
  dataset_approved_at?: string | null;
  training_job_id?: number;
  training_job_uuid?: string;
  training_actor_id?: number | null;
  training_approval_actor_id?: number | null;
  pipeline_version?: string;
  algorithm?: string;
  hyperparameters?: Record<string, unknown>;
  feature_schema?: unknown;
  target_schema?: unknown;
  evaluation_metrics?: Record<string, unknown>;
  artifact_checksum?: string | null;
  library_versions?: Record<string, string>;
  trained_at?: string;
};

export type ModelVersion = {
  id: number;
  ml_model_id: number;
  dataset_version_id: number | null;
  training_job_id?: number | null;
  sector_id?: number | null;
  target_id?: number | null;
  task_type?: string | null;
  version: string;
  artifact_path: string;
  checksum: string;
  framework: string | null;
  pipeline_version?: string | null;
  algorithm?: string | null;
  parameters: Record<string, unknown> | null;
  metrics: Record<string, unknown> | null;
  evaluation_status?: string | null;
  evaluation_report?: EvaluationGateReport | null;
  evaluated_at?: string | null;
  approved_at?: string | null;
  rejected_at?: string | null;
  rejection_reason?: string | null;
  status: string;
  is_active: boolean;
  activated_at?: string | null;
  retired_at?: string | null;
  deactivated_at?: string | null;
  deactivation_reason?: string | null;
  superseded_at?: string | null;
  superseded_by_version_id?: number | null;
  provenance?: ModelProvenance | null;
  created_at?: string;
  dataset_version?: DatasetVersion & { dataset?: Dataset };
  created_by_user?: { id: number; name: string; email: string; role: string } | null;
  evaluated_by_user?: { id: number; name: string; email: string; role: string } | null;
  approved_by_user?: { id: number; name: string; email: string; role: string } | null;
  rejected_by_user?: { id: number; name: string; email: string; role: string } | null;
  activated_by_user?: { id: number; name: string; email: string; role: string } | null;
  deactivated_by_user?: { id: number; name: string; email: string; role: string } | null;
  superseded_by_version?: { id: number; version: string; status: string } | null;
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

export type TrainingJobLogEntry = {
  timestamp: string;
  stage: string;
  level: 'info' | 'warning' | 'error' | string;
  message: string;
};

export type TrainingJob = {
  id: number;
  job_uuid: string;
  training_request_id?: number;
  candidate_model_version_id: number | null;
  status: string;
  lifecycle_status?: 'QUEUED' | 'VALIDATING' | 'PREPROCESSING' | 'RUNNING' | 'EVALUATING' | 'COMPLETED' | 'FAILED' | 'CANCEL_REQUESTED' | 'CANCELLED' | string;
  stage?: string;
  duration_seconds?: number | null;
  progress: number;
  attempt?: number;
  retryable?: boolean;
  logs?: TrainingJobLogEntry[];
  payload?: Record<string, unknown> | null;
  result: Record<string, unknown> | null;
  error_message: string | null;
  started_at?: string | null;
  completed_at?: string | null;
  candidate_model_version?: ModelVersion | null;
  training_request?: TrainingRequest | null;
  sector?: { id: number; slug: string; name: string } | null;
  target?: { id: number; slug: string; name: string; task_type: string } | null;
  task_type?: string | null;
};

export type TrainingCenterOverview = {
  targets_total: number;
  targets_eligible: number;
  targets_needs_review: number;
  targets_insufficient_or_missing: number;
  jobs_active: number;
  jobs_completed: number;
  jobs_failed: number;
  jobs_cancelled: number;
  models_pending_approval: number;
  models_active: number;
  max_concurrent_jobs: number;
  max_dataset_bytes: number;
  enforce_maker_checker: boolean;
  catalog: TargetReadinessEntry[];
};

export type EligibleDatasetOption = {
  id: number;
  dataset_id: number;
  dataset_title: string;
  sector: string;
  target_slug: string | null;
  version_number: number;
  checksum: string;
  row_count: number | null;
  size_bytes: number;
  period_year: number | null;
  source_organization: string | null;
  source_verified: boolean;
  governance_status: string;
  eligibility_status: string;
  approved_at: string | null;
  created_at: string | null;
};

export type ExperimentComparisonEntry = {
  model_version_id: number;
  model_id: number;
  version: string;
  status: string;
  is_active: boolean;
  algorithm?: string | null;
  task_type?: string | null;
  framework: string | null;
  artifact_checksum: string;
  artifact_path: string;
  dataset_version_id: number | null;
  dataset_title: string | null;
  dataset_checksum: string | null;
  dataset_classification?: string | null;
  source_agency?: string | null;
  parameters: Record<string, unknown>;
  metrics: Record<string, unknown>;
  baseline_comparison?: Record<string, unknown> | null;
  overfitting_check?: Record<string, unknown> | null;
  stability_summary?: Record<string, unknown> | null;
  evaluation_status?: string | null;
  academic_evaluation_report?: AcademicEvaluationReport | null;
  ineligibility_reasons?: string[];
  duration_seconds: number | null;
  training_job_uuid: string | null;
  created_at: string | null;
};

export type ExperimentComparisonReport = {
  target_slug: string;
  target_name: string;
  task_type?: string | null;
  dataset_comparable: boolean;
  distinct_dataset_checksums: string[];
  comparison_note: string;
  cross_task_policy?: string | null;
  experiments: ExperimentComparisonEntry[];
};

export type TrainingRequest = {
  id: number;
  ml_model_id: number;
  dataset_version_id: number;
  requested_by?: number | null;
  status: string;
  reason: string | null;
  parameters: Record<string, unknown> | null;
  sector_id: number | null;
  target_id: number | null;
  task_type: string | null;
  decided_at?: string | null;
  created_at: string;
  model?: MlModel | null;
  dataset_version?: DatasetVersion & { dataset?: Dataset } | null;
  jobs?: TrainingJob[];
};

export type ModelApproval = {
  id: number;
  action: string;
  status: string;
  model_version_id: number;
  requested_by?: number | null;
  decided_by?: number | null;
  reason: string | null;
  snapshot: {
    metrics?: Record<string, unknown>;
    parameters?: Record<string, unknown>;
    checksum?: string;
    artifact_path?: string;
    pipeline_version?: string;
    algorithm?: string;
    previous_state?: string;
    target_state?: string;
    evaluation_passed?: boolean;
    from_version_id?: number;
    to_version_id?: number;
  } | null;
  requested_at: string;
  decided_at?: string | null;
  model_version?: ModelVersion & { model?: MlModel };
  requester?: { id: number; name: string; email: string; role: string } | null;
  decider?: { id: number; name: string; email: string; role: string } | null;
};

export type PredictionRow = {
  id: number;
  region_code: string | null;
  region_name: string | null;
  period: string | null;
  prediction_type: string;
  output: Record<string, unknown>;
};

export type PredictionJob = {
  id: number;
  job_uuid: string;
  dataset_version_id: number;
  model_version_id: number | null;
  sector: string;
  task_type?: string | null;
  period: string | null;
  status: string;
  progress: number;
  attempt?: number;
  result: { rows_processed?: number; summary?: Record<string, unknown>; [key: string]: unknown } | null;
  error_message: string | null;
  started_at?: string | null;
  completed_at?: string | null;
  created_at?: string;
  model_version?: ModelVersion | null;
  predictions?: PredictionRow[];
};

export type LatestSectorMlResult = {
  job_id: number;
  job_uuid: string;
  sector: string;
  task_type: string | null;
  period: string | null;
  completed_at: string | null;
  model_version: {
    id: number;
    version: string;
    framework: string | null;
    metrics: Record<string, unknown> | null;
  } | null;
  dataset_version_id: number;
  result: Record<string, unknown> | null;
  predictions: PredictionRow[];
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
  actor?: { id: number; name: string; email: string; role?: string } | null;
};

export type SchemaReadinessReport = {
  status: 'READY' | 'PARTIALLY_READY' | 'NOT_READY' | 'MIGRATION_REQUIRED' | 'INCOMPATIBLE' | string;
  driver?: string;
  migrations?: {
    table_present?: boolean;
    applied?: number;
    total?: number;
    pending_count?: number;
  };
  postgis?: {
    required?: boolean;
    available?: boolean;
  };
  requirements?: {
    tables_total?: number;
    tables_ok?: number;
    missing_tables?: string[];
    missing_columns?: string[];
  };
  checked_at?: string;
};

export type ApiList<T> = {
  data: T[];
  meta?: { current_page: number; per_page: number; total: number; last_page: number };
};

function isPlainObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function unwrap<T>(payload: unknown): T {
  if (!isPlainObject(payload)) {
    return payload as T;
  }
  if ('data' in payload && payload.data !== undefined) {
    return payload.data as T;
  }
  return payload as T;
}

function asArray<T>(value: unknown, context: string): T[] {
  if (value === null || value === undefined) return [];
  if (!Array.isArray(value)) {
    throw new Error(`Format daftar ${context} dari API tidak sesuai kontrak.`);
  }
  return value as T[];
}

function normalizePredictionRow(raw: unknown, index: number): PredictionRow | null {
  if (!isPlainObject(raw)) return null;
  return {
    id: typeof raw.id === 'number' && Number.isFinite(raw.id) ? raw.id : index + 1,
    region_code: typeof raw.region_code === 'string' ? raw.region_code : null,
    region_name: typeof raw.region_name === 'string' ? raw.region_name : null,
    period: typeof raw.period === 'string' ? raw.period : null,
    prediction_type: typeof raw.prediction_type === 'string' && raw.prediction_type.trim() !== ''
      ? raw.prediction_type
      : 'unknown',
    output: isPlainObject(raw.output) ? raw.output : {},
  };
}

export function normalizeLatestSectorMlResult(raw: unknown): LatestSectorMlResult | null {
  if (raw === null || raw === undefined) {
    return null;
  }
  if (!isPlainObject(raw) || typeof raw.job_id !== 'number' || !Number.isFinite(raw.job_id)) {
    throw new Error('Format hasil model ML dari server tidak sesuai kontrak.');
  }
  if (raw.predictions !== undefined && raw.predictions !== null && !Array.isArray(raw.predictions)) {
    throw new Error('Daftar prediksi pada hasil model ML tidak sesuai kontrak.');
  }

  const rawPredictions = Array.isArray(raw.predictions) ? raw.predictions : [];
  const predictions = rawPredictions
    .map((item, idx) => normalizePredictionRow(item, idx))
    .filter((item): item is PredictionRow => item !== null);

  const rawModelVersion = raw.model_version;
  const modelVersion = isPlainObject(rawModelVersion) && typeof rawModelVersion.id === 'number'
    ? {
        id: rawModelVersion.id,
        version: typeof rawModelVersion.version === 'string' ? rawModelVersion.version : String(rawModelVersion.id),
        framework: typeof rawModelVersion.framework === 'string' ? rawModelVersion.framework : null,
        metrics: isPlainObject(rawModelVersion.metrics) ? rawModelVersion.metrics : null,
      }
    : null;

  return {
    job_id: raw.job_id,
    job_uuid: typeof raw.job_uuid === 'string' ? raw.job_uuid : '',
    sector: typeof raw.sector === 'string' ? raw.sector : '',
    task_type: typeof raw.task_type === 'string' ? raw.task_type : null,
    period: typeof raw.period === 'string' ? raw.period : null,
    completed_at: typeof raw.completed_at === 'string' ? raw.completed_at : null,
    model_version: modelVersion,
    dataset_version_id: typeof raw.dataset_version_id === 'number' ? raw.dataset_version_id : 0,
    result: isPlainObject(raw.result) ? raw.result : null,
    predictions,
  };
}

export type MlPublicationApprovalRecord = {
  id: number;
  action: string;
  status: string;
  reason?: string | null;
  requested_role?: string | null;
  decided_role?: string | null;
  requested_at?: string | null;
  decided_at?: string | null;
};

export type MlPublicationRecord = {
  id: number;
  publication_uuid: string;
  sector: string;
  sector_name: string;
  target: string;
  target_name: string;
  publication_status: 'APPROVED_PENDING_PUBLICATION' | 'PUBLISHED' | 'INTERNAL_ONLY' | 'SUPPRESSED' | 'NOT_PUBLISHABLE' | string;
  publication_scope: string;
  is_latest_for_target: boolean;
  title: string;
  summary: string;
  data_period: string;
  data_source: string;
  algorithm: string;
  pipeline_version: string;
  methodology: string;
  limitations: string;
  spatial_coverage?: string | null;
  has_geojson: boolean;
  geojson_feature_count: number;
  model_version_id: number;
  model_version?: string | null;
  model_status?: string | null;
  dataset_version_id: number;
  evaluation_summary?: Record<string, unknown> | null;
  eligibility_report?: EvaluationGateReport | null;
  suppression_reason?: string | null;
  analyzed_at?: string | null;
  submitted_at?: string | null;
  approved_at?: string | null;
  published_at?: string | null;
  suppressed_at?: string | null;
  approvals?: MlPublicationApprovalRecord[];
};

export const mlAdminService = {
  async summary(): Promise<MlSummary> {
    const response = await api.get('/v1/ml/summary');
    const raw = unwrap<unknown>(response.data);
    if (
      !isPlainObject(raw) ||
      !isPlainObject(raw.sectors) ||
      !isPlainObject(raw.datasets) ||
      !isPlainObject(raw.training) ||
      !isPlainObject(raw.models) ||
      !isPlainObject(raw.predictions) ||
      !isPlainObject(raw.audit)
    ) {
      throw new Error('Format ringkasan Admin ML dari server tidak sesuai kontrak.');
    }
    return raw as MlSummary;
  },

  async sectors(): Promise<MlSector[]> {
    const response = await api.get('/v1/ml/catalog');
    return asArray<MlSector>(unwrap<unknown>(response.data), 'sektor ML').map((sector) => ({
      ...sector,
      targets: Array.isArray(sector.targets) ? sector.targets : [],
    }));
  },

  async readiness(): Promise<TargetReadinessEntry[]> {
    const response = await api.get('/v1/ml/readiness');
    return asArray<TargetReadinessEntry>(unwrap<unknown>(response.data), 'readiness ML per target');
  },

  async schemaReadiness(): Promise<SchemaReadinessReport> {
    const response = await api.get('/v1/ml/schema-readiness');
    return unwrap<SchemaReadinessReport>(response.data);
  },

  async latestResults(sector?: string, target?: string): Promise<LatestSectorMlResult | null> {
    const response = await api.get('/v1/ml/results', {
      params: { ...(sector ? { sector } : {}), ...(target ? { target } : {}) },
    });
    return normalizeLatestSectorMlResult(unwrap<unknown>(response.data));
  },

  async datasets(params: { category?: string; status?: string; period_year?: number; per_page?: number; page?: number } = {}): Promise<ApiList<Dataset>> {
    const response = await api.get('/v1/datasets', { params });
    const data = asArray<Dataset>(unwrap<unknown>(response.data), 'dataset').map((dataset) => ({
      ...dataset,
      versions: Array.isArray(dataset.versions) ? dataset.versions : [],
    }));
    return { data, meta: response.data?.meta };
  },

  async dataset(id: number): Promise<Dataset> {
    const response = await api.get(`/v1/datasets/${id}`);
    const dataset = unwrap<Dataset | null>(response.data);
    if (!dataset || typeof dataset !== 'object') {
      throw new Error('Dataset tidak ditemukan.');
    }
    return {
      ...dataset,
      versions: Array.isArray(dataset.versions) ? dataset.versions : [],
    };
  },

  async datasetImports(datasetId: number): Promise<DatasetImport[]> {
    const response = await api.get(`/v1/datasets/${datasetId}/imports`);
    return asArray<DatasetImport>(unwrap<unknown>(response.data), 'riwayat import');
  },

  async datasetTemplates(params: { sector?: string; target_slug?: string } = {}): Promise<DatasetTemplateSpec[]> {
    const response = await api.get('/v1/datasets/templates', { params });
    return asArray<DatasetTemplateSpec>(unwrap<unknown>(response.data), 'template dataset');
  },

  async downloadTemplateBlob(targetSlug: string, format: 'csv' | 'xlsx'): Promise<{ blob: Blob; filename: string }> {
    const response = await api.get(`/v1/datasets/templates/${encodeURIComponent(targetSlug)}/download`, {
      params: { format },
      responseType: 'blob',
    });
    return {
      blob: response.data as Blob,
      filename: `template_${targetSlug}.${format}`,
    };
  },

  async upload(
    form: FormData,
    onUploadProgress?: (percent: number) => void,
    signal?: AbortSignal,
    idempotencyKey?: string,
  ): Promise<{ dataset: Dataset; version: DatasetVersion }> {
    const response = await api.post('/v1/datasets/upload', form, {
      headers: {
        'Content-Type': 'multipart/form-data',
        ...(idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {}),
      },
      timeout: 60000,
      signal,
      onUploadProgress: onUploadProgress
        ? (evt) => {
            if (typeof evt.total === 'number' && evt.total > 0) {
              onUploadProgress(Math.min(100, Math.round((evt.loaded / evt.total) * 100)));
            }
          }
        : undefined,
    });
    return unwrap<{ dataset: Dataset; version: DatasetVersion }>(response.data);
  },

  async uploadDatasetVersion(
    datasetId: number,
    form: FormData,
    onUploadProgress?: (percent: number) => void,
    signal?: AbortSignal,
    idempotencyKey?: string,
  ): Promise<{ dataset: Dataset; version: DatasetVersion }> {
    const response = await api.post(`/v1/datasets/${datasetId}/versions/upload`, form, {
      headers: {
        'Content-Type': 'multipart/form-data',
        ...(idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {}),
      },
      timeout: 60000,
      signal,
      onUploadProgress: onUploadProgress
        ? (evt) => {
            if (typeof evt.total === 'number' && evt.total > 0) {
              onUploadProgress(Math.min(100, Math.round((evt.loaded / evt.total) * 100)));
            }
          }
        : undefined,
    });
    return unwrap<{ dataset: Dataset; version: DatasetVersion }>(response.data);
  },

  async preview(versionId: number): Promise<{
    headers: string[];
    rows: Array<Record<string, unknown>>;
    total_rows?: number;
    column_count?: number;
    preview_limit?: number;
    profile?: DatasetProfile | null;
  }> {
    const response = await api.get(`/v1/datasets/versions/${versionId}/preview`);
    const raw = unwrap<unknown>(response.data);
    if (!isPlainObject(raw)) {
      throw new Error('Format preview dataset dari server tidak valid.');
    }
    return {
      headers: Array.isArray(raw.headers) ? raw.headers.map((item) => String(item)) : [],
      rows: Array.isArray(raw.rows) ? (raw.rows.filter(isPlainObject) as Array<Record<string, unknown>>) : [],
      total_rows: typeof raw.total_rows === 'number' ? raw.total_rows : undefined,
      column_count: typeof raw.column_count === 'number' ? raw.column_count : undefined,
      preview_limit: typeof raw.preview_limit === 'number' ? raw.preview_limit : undefined,
      profile: isPlainObject(raw.profile) ? (raw.profile as unknown as DatasetProfile) : null,
    };
  },

  async datasetProfile(versionId: number): Promise<DatasetProfile> {
    const response = await api.get(`/v1/datasets/versions/${versionId}/profile`);
    return unwrap<DatasetProfile>(response.data);
  },

  async preprocessDataset(
    versionId: number,
    payload: { target_slug?: string; parameters?: Record<string, unknown> } = {},
  ): Promise<DatasetPreprocessReport> {
    const response = await api.post(`/v1/datasets/versions/${versionId}/preprocess`, payload);
    return unwrap<DatasetPreprocessReport>(response.data);
  },

  async validateVersion(versionId: number): Promise<DatasetValidation> {
    const response = await api.post(`/v1/datasets/versions/${versionId}/validate`);
    return unwrap<DatasetValidation>(response.data);
  },

  async approveDatasetVersion(
    versionId: number,
    payload: { source_organization?: string; source_reference?: string; license_basis?: string; notes?: string } = {},
  ): Promise<DatasetVersion> {
    const response = await api.post(`/v1/datasets/versions/${versionId}/approve`, payload);
    return unwrap<DatasetVersion>(response.data);
  },

  async rejectDatasetVersion(versionId: number, reason: string): Promise<DatasetVersion> {
    const response = await api.post(`/v1/datasets/versions/${versionId}/reject`, { reason });
    return unwrap<DatasetVersion>(response.data);
  },

  async validation(versionId: number): Promise<DatasetValidation | null> {
    const response = await api.get(`/v1/datasets/versions/${versionId}/validation`);
    const raw = unwrap<unknown>(response.data);
    if (raw === null || raw === undefined) return null;
    if (!isPlainObject(raw) || typeof raw.id !== 'number') {
      throw new Error('Format laporan validasi dataset tidak sesuai kontrak.');
    }
    return raw as DatasetValidation;
  },

  async importVersion(datasetId: number, versionId: number): Promise<DatasetImport> {
    const response = await api.post(`/v1/datasets/${datasetId}/versions/${versionId}/import`);
    return unwrap<DatasetImport>(response.data);
  },

  async trainingOverview(): Promise<TrainingCenterOverview> {
    const response = await api.get('/v1/ml/training-center/overview');
    return unwrap<TrainingCenterOverview>(response.data);
  },

  async recoverStaleJobs(): Promise<{ recovered_count: number; recovered_job_ids: number[] }> {
    const response = await api.post('/v1/ml/training-center/jobs/recover-stale');
    return unwrap<{ recovered_count: number; recovered_job_ids: number[] }>(response.data);
  },

  async eligibleDatasets(sector?: string, targetSlug?: string): Promise<EligibleDatasetOption[]> {
    const response = await api.get('/v1/ml/datasets/eligible', {
      params: { ...(sector ? { sector } : {}), ...(targetSlug ? { target_slug: targetSlug } : {}) },
    });
    return asArray<EligibleDatasetOption>(unwrap<unknown>(response.data), 'dataset eligible');
  },

  async trainingJobs(status?: string, targetSlug?: string, perPage = 100): Promise<TrainingJob[]> {
    const response = await api.get('/v1/ml/training-jobs', {
      params: { per_page: perPage, ...(status ? { status } : {}), ...(targetSlug ? { target_slug: targetSlug } : {}) },
    });
    return asArray<TrainingJob>(unwrap<unknown>(response.data), 'training job');
  },

  async retryTrainingJob(jobId: number, idempotencyKey?: string): Promise<TrainingJob> {
    const response = await api.post(
      `/v1/ml/training-jobs/${jobId}/retry`,
      {},
      idempotencyKey ? { headers: { 'Idempotency-Key': idempotencyKey } } : undefined,
    );
    return unwrap<TrainingJob>(response.data);
  },

  async trainingRequests(status?: string, perPage = 100): Promise<TrainingRequest[]> {
    const response = await api.get('/v1/ml/training-requests', {
      params: { per_page: perPage, ...(status ? { status } : {}) },
    });
    return asArray<TrainingRequest>(unwrap<unknown>(response.data), 'permintaan training').map((req) => ({
      ...req,
      jobs: Array.isArray(req.jobs) ? req.jobs : [],
    }));
  },

  async createTraining(
    datasetVersionId: number,
    reason: string,
    options: {
      target_slug?: string;
      algorithm?: string;
      parameters?: Record<string, unknown>;
      auto_approve?: boolean;
      idempotency_key?: string;
    } = {},
  ): Promise<TrainingRequest> {
    const response = await api.post(
      '/v1/ml/training-requests',
      {
        dataset_version_id: datasetVersionId,
        target_slug: options.target_slug || null,
        algorithm: options.algorithm || null,
        reason: reason.trim() || null,
        parameters: options.parameters ?? null,
        ...(options.auto_approve !== undefined ? { auto_approve: options.auto_approve } : {}),
      },
      options.idempotency_key ? { headers: { 'Idempotency-Key': options.idempotency_key } } : undefined,
    );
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

  async cancelTrainingJob(id: number): Promise<TrainingJob> {
    const response = await api.post(`/v1/ml/training-jobs/${id}/cancel`);
    return unwrap<TrainingJob>(response.data);
  },

  async compareExperiments(targetSlug: string, versionIds?: number[]): Promise<ExperimentComparisonReport> {
    const response = await api.get('/v1/ml/experiments/compare', {
      params: {
        target_slug: targetSlug,
        ...(versionIds && versionIds.length > 0 ? { version_ids: versionIds } : {}),
      },
    });
    return unwrap<ExperimentComparisonReport>(response.data);
  },

  async models(sector?: string, target?: string, perPage = 100): Promise<MlModel[]> {
    const response = await api.get('/v1/ml/models', {
      params: {
        per_page: perPage,
        ...(sector ? { sector } : {}),
        ...(target ? { target } : {}),
      },
    });
    return asArray<MlModel>(unwrap<unknown>(response.data), 'model ML').map((model) => ({
      ...model,
      versions: Array.isArray(model.versions) ? model.versions : [],
    }));
  },

  async requestVersionRollback(versionId: number, reason: string): Promise<ModelApproval> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/rollback-request`, { reason });
    return unwrap<ModelApproval>(response.data);
  },

  async approvals(status?: string, perPage = 100): Promise<ModelApproval[]> {
    const response = await api.get('/v1/ml/model-approvals', {
      params: {
        per_page: perPage,
        ...(status ? { status } : {}),
      },
    });
    return asArray<ModelApproval>(unwrap<unknown>(response.data), 'approval model');
  },

  async evaluateVersion(versionId: number, verifyArtifactLive = false): Promise<{ version: ModelVersion; evaluation_report: EvaluationGateReport }> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/evaluate`, {
      verify_artifact_live: verifyArtifactLive,
    });
    return unwrap<{ version: ModelVersion; evaluation_report: EvaluationGateReport }>(response.data);
  },

  async approveCandidate(versionId: number, reason?: string): Promise<ModelVersion> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/approve`, reason ? { reason } : {});
    return unwrap<ModelVersion>(response.data);
  },

  async rejectCandidate(versionId: number, reason: string): Promise<ModelVersion> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/reject`, { reason });
    return unwrap<ModelVersion>(response.data);
  },

  async requestActivation(versionId: number, reason?: string): Promise<ModelApproval> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/activate`, reason ? { reason } : {});
    return unwrap<ModelApproval>(response.data);
  },

  async executeActivation(versionId: number, reason?: string): Promise<ModelVersion> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/execute-activate`, reason ? { reason } : {});
    return unwrap<ModelVersion>(response.data);
  },

  async deactivateVersion(versionId: number, reason: string): Promise<ModelVersion> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/deactivate`, { reason });
    return unwrap<ModelVersion>(response.data);
  },

  async retireVersion(versionId: number, reason: string): Promise<ModelVersion> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/retire`, { reason });
    return unwrap<ModelVersion>(response.data);
  },

  async verifyArtifact(versionId: number): Promise<Record<string, unknown>> {
    const response = await api.post(`/v1/ml/model-versions/${versionId}/verify-artifact`);
    return unwrap<Record<string, unknown>>(response.data);
  },

  async approveActivation(id: number, reason?: string): Promise<unknown> {
    const response = await api.post(`/v1/ml/model-approvals/${id}/approve`, reason ? { reason } : {});
    return unwrap(response.data);
  },

  async rejectActivation(id: number, reason: string): Promise<unknown> {
    const response = await api.post(`/v1/ml/model-approvals/${id}/reject`, { reason });
    return unwrap(response.data);
  },

  async rollback(modelId: number, reason: string, targetVersionId?: number): Promise<ModelApproval> {
    const response = await api.post(`/v1/ml/models/${modelId}/rollback`, {
      reason,
      ...(targetVersionId ? { model_version_id: targetVersionId } : {}),
    });
    return unwrap<ModelApproval>(response.data);
  },

  async predictions(sector?: string, status?: string, perPage = 100): Promise<PredictionJob[]> {
    const response = await api.get('/v1/ml/predictions', {
      params: { per_page: perPage, ...(sector ? { sector } : {}), ...(status ? { status } : {}) },
    });
    return asArray<PredictionJob>(unwrap<unknown>(response.data), 'prediction job').map((job) => ({
      ...job,
      predictions: Array.isArray(job.predictions)
        ? job.predictions
            .map((row, idx) => normalizePredictionRow(row, idx))
            .filter((row): row is PredictionRow => row !== null)
        : [],
    }));
  },

  async prediction(id: number): Promise<PredictionJob> {
    const response = await api.get(`/v1/ml/predictions/${id}`);
    const job = unwrap<PredictionJob>(response.data);
    return {
      ...job,
      predictions: Array.isArray(job?.predictions)
        ? job.predictions
            .map((row, idx) => normalizePredictionRow(row, idx))
            .filter((row): row is PredictionRow => row !== null)
        : [],
    };
  },

  async createPrediction(
    datasetVersionId: number,
    period: string,
    options: {
      target_slug?: string;
      rows?: Array<Record<string, unknown>>;
      horizon?: number;
      kode_wilayah?: string;
    },
  ): Promise<PredictionJob> {
    const response = await api.post('/v1/ml/predictions', {
      dataset_version_id: datasetVersionId,
      target_slug: options.target_slug || null,
      period,
      ...(options.rows ? { rows: options.rows } : {}),
      ...(options.horizon ? { horizon: options.horizon } : {}),
      ...(options.kode_wilayah ? { kode_wilayah: options.kode_wilayah } : {}),
    });
    return unwrap<PredictionJob>(response.data);
  },

  async audit(action?: string, actorId?: number, page = 1, perPage = 50): Promise<ApiList<AuditLog>> {
    const response = await api.get('/v1/audit-logs', {
      params: {
        page,
        per_page: perPage,
        ...(action ? { action } : {}),
        ...(actorId ? { actor_id: actorId } : {}),
      },
    });
    const data = asArray<AuditLog>(unwrap<unknown>(response.data), 'audit log');
    return { data, meta: response.data?.meta };
  },

  async publications(params?: { sector?: string; target?: string; status?: string; per_page?: number; page?: number }): Promise<MlPublicationRecord[]> {
    const response = await api.get('/v1/ml/publications', {
      params: { per_page: 50, ...params },
    });
    return asArray<MlPublicationRecord>(unwrap<unknown>(response.data), 'publikasi ML');
  },

  async createPublication(payload: {
    model_version_id: number;
    title: string;
    summary: string;
    data_period: string;
    data_source: string;
    methodology: string;
    limitations: string;
    publication_scope?: string;
    has_geojson?: boolean;
    spatial_coverage?: string;
  }): Promise<MlPublicationRecord> {
    const response = await api.post('/v1/ml/publications', payload);
    return unwrap<MlPublicationRecord>(response.data);
  },

  async publicationDetail(publicationId: number): Promise<MlPublicationRecord> {
    const response = await api.get(`/v1/ml/publications/${publicationId}`);
    return unwrap<MlPublicationRecord>(response.data);
  },

  async publicationEligibility(publicationId: number): Promise<{ publication_id: number; publication_status: string; passed: boolean; report: EvaluationGateReport }> {
    const response = await api.get(`/v1/ml/publications/${publicationId}/eligibility`);
    return unwrap<{ publication_id: number; publication_status: string; passed: boolean; report: EvaluationGateReport }>(response.data);
  },

  async evaluatePublicationEligibility(publicationId: number): Promise<{ publication_id: number; publication_status: string; passed: boolean; report: EvaluationGateReport }> {
    const response = await api.post(`/v1/ml/publications/${publicationId}/eligibility`);
    return unwrap<{ publication_id: number; publication_status: string; passed: boolean; report: EvaluationGateReport }>(response.data);
  },

  async submitPublication(publicationId: number, reason?: string): Promise<Record<string, unknown>> {
    const response = await api.post(`/v1/ml/publications/${publicationId}/submit`, reason ? { reason } : {});
    return unwrap<Record<string, unknown>>(response.data);
  },

  async approvePublication(publicationId: number, reason?: string): Promise<MlPublicationRecord> {
    const response = await api.post(`/v1/ml/publications/${publicationId}/approve`, reason ? { reason } : {});
    return unwrap<MlPublicationRecord>(response.data);
  },

  async publishPublication(publicationId: number, reason?: string, scope?: string): Promise<MlPublicationRecord> {
    const response = await api.post(`/v1/ml/publications/${publicationId}/publish`, {
      ...(reason ? { reason } : {}),
      ...(scope ? { scope } : {}),
    });
    return unwrap<MlPublicationRecord>(response.data);
  },

  async markPublicationInternalOnly(publicationId: number, reason: string): Promise<MlPublicationRecord> {
    const response = await api.post(`/v1/ml/publications/${publicationId}/internal-only`, { reason });
    return unwrap<MlPublicationRecord>(response.data);
  },

  async suppressPublication(publicationId: number, reason: string): Promise<MlPublicationRecord> {
    const response = await api.post(`/v1/ml/publications/${publicationId}/suppress`, { reason });
    return unwrap<MlPublicationRecord>(response.data);
  },

  async rejectPublication(publicationId: number, reason: string): Promise<MlPublicationRecord> {
    const response = await api.post(`/v1/ml/publications/${publicationId}/reject`, { reason });
    return unwrap<MlPublicationRecord>(response.data);
  },

  async sources(params: {
    sector?: string;
    verification_status?: string;
    target_slug?: string;
    search?: string;
  } = {}): Promise<OfficialDataSourceCatalogPayload> {
    const response = await api.get('/v1/ml/sources', { params });
    return unwrap<OfficialDataSourceCatalogPayload>(response.data);
  },

  async updateSource(sourceKey: string, payload: Record<string, unknown>): Promise<OfficialDataSourceEntry> {
    const response = await api.patch(`/v1/ml/sources/${encodeURIComponent(sourceKey)}`, payload);
    return unwrap<OfficialDataSourceEntry>(response.data);
  },

  async acquireSource(payload: {
    source_key: string;
    download_url?: string;
    sector?: string;
    target_slug?: string;
    title?: string;
    period_year?: number;
    dataset_id?: number;
  }): Promise<{ dataset: Dataset; version: DatasetVersion; source: OfficialDataSourceEntry | null }> {
    const response = await api.post('/v1/ml/sources/acquire', payload);
    return unwrap<{ dataset: Dataset; version: DatasetVersion; source: OfficialDataSourceEntry | null }>(response.data);
  },

  async updateDatasetProvenance(versionId: number, payload: Record<string, unknown>): Promise<DatasetVersion> {
    const response = await api.patch(`/v1/datasets/versions/${versionId}/provenance`, payload);
    return unwrap<DatasetVersion>(response.data);
  },
};
