import { useMemo } from 'react';
import { ArrowRight, CheckCircle2, Database, Info } from 'lucide-react';
import type {
  Dataset,
  MlModel,
  MlSector,
  MlSummary,
  TargetReadinessEntry,
  TrainingCenterOverview,
  TrainingJob,
} from '../../../services/mlAdminService';
import StatusBadge from './StatusBadge';
import { WorkspaceEmptyState } from './WorkspaceStateNotice';
import EducationAnalyticsDashboard from '../../analytics/education/EducationAnalyticsDashboard';
import {
  CANONICAL_SECTORS,
  CANONICAL_TARGETS,
  formatDateTime,
  isCanonicalTarget,
  statusLabel,
  type SectorSlug,
  type WorkspaceSectionId,
} from './mlWorkspaceConstants';

type Props = {
  selectedSector: SectorSlug;
  onSelectSector: (sector: SectorSlug) => void;
  sectors: MlSector[];
  summary: MlSummary | null;
  trainingOverview: TrainingCenterOverview | null;
  datasets: Dataset[];
  models: MlModel[];
  trainingJobs: TrainingJob[];
  onNavigate: (section: WorkspaceSectionId, opts?: { sector?: SectorSlug; target?: string }) => void;
};

export default function SectorsModelsSection({
  selectedSector,
  onSelectSector,
  sectors,
  summary,
  trainingOverview,
  datasets,
  models,
  trainingJobs,
  onNavigate,
}: Props) {
  const sectorMeta = useMemo(
    () => CANONICAL_SECTORS.find((s) => s.slug === selectedSector) ?? CANONICAL_SECTORS[0],
    [selectedSector],
  );

  const apiSector = useMemo(
    () => sectors.find((s) => s.slug === sectorMeta.slug) ?? null,
    [sectors, sectorMeta.slug],
  );

  const canonicalTargetsForSector = useMemo(
    () => CANONICAL_TARGETS.filter((t) => t.sector === sectorMeta.slug),
    [sectorMeta.slug],
  );

  const readinessEntries: TargetReadinessEntry[] = useMemo(() => {
    const all = trainingOverview?.catalog ?? summary?.target_readiness ?? [];
    return all.filter((item) => item.sector === sectorMeta.slug && isCanonicalTarget(item.target));
  }, [trainingOverview, summary, sectorMeta.slug]);

  const sectorDatasets = useMemo(
    () => datasets.filter((d) => d.category === sectorMeta.slug),
    [datasets, sectorMeta.slug],
  );

  return (
    <div className="ml-ops-stack">
      <section className="ml-ops-panel" aria-label="Pilih sektor Geoportal Aceh">
        <div className="ml-ops-panel-head">
          <div>
            <h2 className="ml-ops-panel-title">Ruang Kerja Sektor dan Target Model Kanonik</h2>
            <p className="ml-ops-panel-sub">
              Pilih salah satu dari lima sektor untuk melihat target ML resmi, persyaratan dataset, status kesiapan, dan prasyarat yang masih kurang.
            </p>
          </div>
        </div>
        <div className="ml-ops-panel-body">
          <div className="ml-ops-sector-tabs" role="tablist" aria-label="Lima sektor ML">
            {CANONICAL_SECTORS.map((sec) => {
              const active = sec.slug === sectorMeta.slug;
              return (
                <button
                  key={sec.slug}
                  type="button"
                  role="tab"
                  aria-selected={active}
                  className="ml-ops-sector-tab"
                  data-active={active ? 'true' : undefined}
                  onClick={() => onSelectSector(sec.slug)}
                >
                  <span>{sec.name}</span>
                  <span className="ml-ops-sector-tab-count">{sec.targetSlugs.length} target</span>
                </button>
              );
            })}
          </div>
        </div>
      </section>

      <section className="ml-ops-panel" aria-labelledby="sector-detail-title">
        <div className="ml-ops-panel-head">
          <div>
            <h2 id="sector-detail-title" className="ml-ops-panel-title">
              Sektor {sectorMeta.name}
            </h2>
            <p className="ml-ops-panel-sub">
              {apiSector?.description || sectorMeta.shortDesc}
            </p>
          </div>
          <div className="ml-ops-inline-actions">
            <button
              type="button"
              className="ml-ops-btn ml-ops-btn-secondary"
              onClick={() => onNavigate('datasets', { sector: sectorMeta.slug })}
            >
              <Database aria-hidden="true" />
              <span>Kelola Dataset {sectorMeta.name}</span>
            </button>
            <button
              type="button"
              className="ml-ops-btn ml-ops-btn-primary"
              onClick={() =>
                onNavigate('training', {
                  sector: sectorMeta.slug,
                  target: canonicalTargetsForSector[0]?.slug,
                })
              }
            >
              <span>Mulai Training Sektor Ini</span>
              <ArrowRight aria-hidden="true" />
            </button>
          </div>
        </div>

        <div className="ml-ops-panel-body ml-ops-stack">
          {canonicalTargetsForSector.length === 0 ? (
            <WorkspaceEmptyState
              title="Belum ada target kanonik terdaftar"
              description="Target untuk sektor ini belum tersedia pada katalog."
            />
          ) : (
            canonicalTargetsForSector.map((canon) => {
              const apiTarget = apiSector?.targets?.find((t) => t.slug === canon.slug);
              const readiness = readinessEntries.find((r) => r.target === canon.slug);
              const targetModel = models.find((m) => m.sector === sectorMeta.slug && m.target === canon.slug);
              const activeVersion = targetModel?.versions.find((v) => v.is_active && v.status === 'active') ?? null;
              const latestJob = trainingJobs.find(
                (j) => (j.target?.slug ?? j.training_request?.model?.target) === canon.slug,
              );

              const datasetStatusCode =
                readiness?.dataset_status ??
                (sectorDatasets.some((d) => d.status === 'approved')
                  ? 'APPROVED'
                  : sectorDatasets.some((d) => d.status === 'validated')
                    ? 'VALIDATED'
                    : sectorDatasets.length > 0
                      ? 'DATASET_NOT_READY'
                      : 'NO_DATA');
              const trainingStatusCode = readiness?.training_readiness?.status ?? 'TRAINING_NOT_READY';
              const evalStatusCode =
                readiness?.active_model?.evaluation_status ??
                ((readiness?.deployment_readiness?.evaluated_versions_count ?? 0) > 0
                  ? 'EVALUATED'
                  : 'EVALUATION_NOT_READY');
              const inferenceStatusCode = readiness?.inference_readiness?.status ?? 'INFERENCE_NOT_READY';

              const missingPrerequisites = [
                ...(readiness?.blocked_reasons ?? []),
                ...(readiness?.next_requirements ?? []),
                ...(readiness?.reasons ?? []),
              ].filter((v, idx, arr) => typeof v === 'string' && v.trim() !== '' && arr.indexOf(v) === idx);

              const requirementsList =
                apiTarget?.data_requirements && apiTarget.data_requirements.length > 0
                  ? apiTarget.data_requirements
                  : [canon.requirementsSummary];

              return (
                <article key={canon.slug} className="ml-ops-target-detail">
                  <header className="ml-ops-target-detail-head">
                    <div>
                      <div className="ml-ops-target-kicker">
                        Target Kanonik: <code>{canon.slug}</code> - Algoritma: <strong>{canon.algorithm}</strong>
                      </div>
                      <h3 className="ml-ops-target-title">{apiTarget?.name || canon.name}</h3>
                      <p className="ml-ops-muted">{canon.purpose}</p>
                    </div>
                    <StatusBadge status={readiness?.status ?? (activeVersion ? 'READY' : 'MODEL_NOT_ACTIVE')} />
                  </header>

                  {/* 5 Pipeline Stage Statuses */}
                  <div className="ml-ops-stage-grid">
                    <div className="ml-ops-stage-box">
                      <span className="ml-ops-stage-label">Status Dataset</span>
                      <StatusBadge status={datasetStatusCode} />
                      <span className="ml-ops-stage-note">
                        {readiness?.datasets
                          ? `${readiness.datasets.approved_versions ?? 0} disetujui dari ${readiness.datasets.matching_versions} versi`
                          : `${sectorDatasets.length} dataset di sektor`}
                      </span>
                    </div>

                    <div className="ml-ops-stage-box">
                      <span className="ml-ops-stage-label">Status Training</span>
                      <StatusBadge status={trainingStatusCode} />
                      <span className="ml-ops-stage-note">
                        {latestJob
                          ? `Job #${latestJob.id}: ${statusLabel(latestJob.lifecycle_status || latestJob.status)}`
                          : 'Belum ada riwayat training'}
                      </span>
                    </div>

                    <div className="ml-ops-stage-box">
                      <span className="ml-ops-stage-label">Status Evaluasi</span>
                      <StatusBadge status={evalStatusCode} />
                      <span className="ml-ops-stage-note">
                        {readiness?.deployment_readiness
                          ? `${readiness.deployment_readiness.evaluated_versions_count ?? 0} versi lolos evaluasi`
                          : 'Memerlukan evaluasi 14 poin'}
                      </span>
                    </div>

                    <div className="ml-ops-stage-box">
                      <span className="ml-ops-stage-label">Model Registry</span>
                      <StatusBadge status={activeVersion ? 'active' : 'MODEL_NOT_ACTIVE'} />
                      <span className="ml-ops-stage-note">
                        {activeVersion
                          ? `Aktif: ${activeVersion.version} (${formatDateTime(activeVersion.activated_at)})`
                          : `${targetModel?.versions.length ?? 0} versi tersimpan`}
                      </span>
                    </div>

                    <div className="ml-ops-stage-box">
                      <span className="ml-ops-stage-label">Status Inferensi</span>
                      <StatusBadge status={inferenceStatusCode} />
                      <span className="ml-ops-stage-note">
                        {readiness?.inference_readiness?.ready
                          ? 'Layanan prediksi siap digunakan'
                          : 'Aktifkan model untuk membuka inferensi'}
                      </span>
                    </div>
                  </div>

                  {/* Dataset Requirements & Missing Prerequisites */}
                  <div className="ml-ops-two-col">
                    <div className="ml-ops-subpanel">
                      <h4 className="ml-ops-subpanel-title">Persyaratan Dataset & Kolom</h4>
                      <ul className="ml-ops-bullet-list">
                        {requirementsList.map((req) => (
                          <li key={req}>{req}</li>
                        ))}
                      </ul>
                      {apiTarget?.limitations && apiTarget.limitations.length > 0 ? (
                        <p className="ml-ops-muted ml-ops-mt-sm">
                          <strong>Batasan ilmiah:</strong> {apiTarget.limitations.join(' ')}
                        </p>
                      ) : null}
                    </div>

                    <div className="ml-ops-subpanel">
                      <h4 className="ml-ops-subpanel-title">Prasyarat yang Perlu Dilengkapi</h4>
                      {missingPrerequisites.length === 0 ? (
                        <p className="ml-ops-ok-note">
                          <CheckCircle2 aria-hidden="true" />
                          <span>Seluruh prasyarat dasar untuk target ini telah terpenuhi.</span>
                        </p>
                      ) : (
                        <ul className="ml-ops-bullet-list">
                          {missingPrerequisites.map((reason) => (
                            <li key={reason}>{reason}</li>
                          ))}
                        </ul>
                      )}
                    </div>
                  </div>

                  <div className="ml-ops-target-footer">
                    <button
                      type="button"
                      className="ml-ops-btn ml-ops-btn-secondary"
                      onClick={() => onNavigate('datasets', { sector: sectorMeta.slug, target: canon.slug })}
                    >
                      Siapkan Dataset Target Ini
                    </button>
                    <button
                      type="button"
                      className="ml-ops-btn ml-ops-btn-primary"
                      onClick={() => onNavigate('training', { sector: sectorMeta.slug, target: canon.slug })}
                    >
                      <span>Konfigurasi Training ({canon.algorithm})</span>
                      <ArrowRight aria-hidden="true" />
                    </button>
                  </div>

                  {/* Expandable Technical Feature Dictionary */}
                  {readiness && (readiness.target_dictionary || (readiness.feature_dictionary?.length ?? 0) > 0) ? (
                    <details className="ml-ops-details">
                      <summary>
                        <Info aria-hidden="true" />
                        <span>
                          Detail Teknis: Kamus Target & Fitur ({readiness.feature_dictionary?.length ?? 0} fitur)
                        </span>
                      </summary>
                      <div className="ml-ops-details-body">
                        {readiness.target_dictionary ? (
                          <p className="ml-ops-muted">
                            <strong>Definisi Target:</strong> {readiness.target_dictionary.definition} (Satuan:{' '}
                            {readiness.target_dictionary.unit}; Kriteria:{' '}
                            {readiness.target_dictionary.validation_criteria})
                          </p>
                        ) : null}
                        {readiness.feature_dictionary && readiness.feature_dictionary.length > 0 ? (
                          <div className="ml-ops-table-wrap">
                            <table className="db-table">
                              <thead>
                                <tr>
                                  <th>Fitur</th>
                                  <th>Satuan</th>
                                  <th>Sumber & Periode</th>
                                  <th>Kebijakan Missing</th>
                                  <th>Verifikasi</th>
                                </tr>
                              </thead>
                              <tbody>
                                {readiness.feature_dictionary.map((feat) => (
                                  <tr key={feat.feature_name}>
                                    <td className="ml-admin-code">{feat.feature_name}</td>
                                    <td>{feat.unit}</td>
                                    <td>{feat.source} ({feat.period})</td>
                                    <td className="ml-admin-code">{feat.missing_value_policy}</td>
                                    <td>{feat.verification_status}</td>
                                  </tr>
                                ))}
                              </tbody>
                            </table>
                          </div>
                        ) : null}
                      </div>
                    </details>
                  ) : null}
                </article>
              );
            })
          )}
        </div>
      </section>

      {sectorMeta.slug === 'pendidikan' ? (
        <EducationAnalyticsDashboard
          area="admin_ml"
          breadcrumbItems={[
            { label: 'Admin ML', to: '/admin/ml' },
            { label: 'Sektor & Model', to: '/admin/ml/sectors' },
            { label: 'Pendidikan' },
          ]}
        />
      ) : null}
    </div>
  );
}
