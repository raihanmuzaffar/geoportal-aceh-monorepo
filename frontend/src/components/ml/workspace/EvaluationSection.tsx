import { useMemo, useState } from 'react';
import { BarChart3, CheckCircle2, PlayCircle, ShieldCheck } from 'lucide-react';
import KMeansExperimentPanel from '../KMeansExperimentPanel';
import ModelEvaluationPanel from '../ModelEvaluationPanel';
import type {
  ExperimentComparisonReport,
  MlModel,
  TrainingJob,
} from '../../../services/mlAdminService';
import StatusBadge from './StatusBadge';
import { WorkspaceEmptyState } from './WorkspaceStateNotice';
import {
  CANONICAL_TARGETS,
  formatDateTime,
  getCanonicalTargetMeta,
  isCanonicalTarget,
  summarizeScalarMetrics,
} from './mlWorkspaceConstants';

type Props = {
  models: MlModel[];
  trainingJobs: TrainingJob[];
  experimentComparison: ExperimentComparisonReport | null;
  busy: boolean;
  onEvaluateVersion: (versionId: number) => void;
  onLoadComparison: (targetSlug: string) => Promise<void>;
};

export default function EvaluationSection({
  models,
  trainingJobs,
  experimentComparison,
  busy,
  onEvaluateVersion,
  onLoadComparison,
}: Props) {
  const [selectedTarget, setSelectedTarget] = useState<string>(CANONICAL_TARGETS[0].slug);
  const [selectedJobId, setSelectedJobId] = useState<number | null>(null);
  const [selectedVersionId, setSelectedVersionId] = useState<number | null>(null);

  const targetMeta = getCanonicalTargetMeta(selectedTarget);

  const targetModels = useMemo(
    () => models.filter((m) => m.target === selectedTarget && isCanonicalTarget(m.target)),
    [models, selectedTarget],
  );

  const targetVersions = useMemo(
    () => targetModels.flatMap((m) => m.versions.map((v) => ({ model: m, version: v }))),
    [targetModels],
  );

  const completedJobsForTarget = useMemo(
    () =>
      trainingJobs.filter(
        (j) =>
          j.status === 'completed' &&
          j.result &&
          (j.target?.slug ?? j.training_request?.model?.target) === selectedTarget,
      ),
    [trainingJobs, selectedTarget],
  );

  const activeJob = useMemo(() => {
    if (completedJobsForTarget.length === 0) return null;
    return completedJobsForTarget.find((j) => j.id === selectedJobId) ?? completedJobsForTarget[0];
  }, [completedJobsForTarget, selectedJobId]);

  const inspectedVersion =
    targetVersions.find((item) => item.version.id === selectedVersionId)?.version ??
    targetVersions[0]?.version ??
    null;
  const evalReport = inspectedVersion?.evaluation_report ?? null;
  const evalDatasetClass =
    inspectedVersion?.dataset_version?.metadata?.provenance?.dataset_classification ??
    inspectedVersion?.dataset_version?.metadata?.dataset_contract?.dataset_classification ??
    '';
  const isEvalFixture =
    Boolean(evalReport?.academic_evaluation_report?.dataset_provenance?.is_fixture_or_simulated) ||
    evalDatasetClass === 'TEST_FIXTURE' ||
    evalDatasetClass === 'SIMULATED';

  return (
    <div className="ml-ops-stack">
      <section className="ml-ops-panel" aria-labelledby="ml-eval-heading">
        <div className="ml-ops-panel-head">
          <div>
            <h2 id="ml-eval-heading" className="ml-ops-panel-title">
              Evaluasi Ilmiah & Kelayakan Model (14-Point Gate)
            </h2>
            <p className="ml-ops-panel-sub">
              Periksa metrik evaluasi sesuai jenis tugas (K-Means, Forecasting SARIMAX, Klasifikasi/Regresi Random Forest). Metrik antar jenis tugas yang berbeda tidak dibandingkan langsung.
            </p>
          </div>
          <label className="ml-ops-inline-field">
            <span>Target Kanonik</span>
            <select
              value={selectedTarget}
              onChange={(e) => {
                setSelectedTarget(e.target.value);
                setSelectedJobId(null);
                setSelectedVersionId(null);
              }}
            >
              {CANONICAL_TARGETS.map((t) => (
                <option key={t.slug} value={t.slug}>
                  {t.name} ({t.algorithm})
                </option>
              ))}
            </select>
          </label>
        </div>

        <div className="ml-ops-panel-body ml-ops-stack">
          {targetMeta ? (
            <div className="ml-ops-callout">
              <p>
                <strong>Algoritma:</strong> {targetMeta.algorithm} ({targetMeta.taskGroup}) -{' '}
                <strong>Tujuan:</strong> {targetMeta.purpose}
              </p>
            </div>
          ) : null}

          {targetVersions.length === 0 && completedJobsForTarget.length === 0 ? (
            <WorkspaceEmptyState
              title="Evaluasi belum tersedia untuk target ini"
              description="Belum ada kandidat model atau job training selesai untuk target ini. Jalankan Training Center terlebih dahulu."
            />
          ) : (
            <>
              {/* Version Evaluation Gate Summary */}
              {targetVersions.length > 0 ? (
                <div className="ml-ops-subpanel">
                  <div className="ml-ops-subpanel-head">
                    <h3 className="ml-ops-subpanel-title">Daftar Versi Kandidat & Status Evaluation Gate</h3>
                    <button
                      type="button"
                      className="ml-ops-btn ml-ops-btn-secondary"
                      disabled={busy}
                      onClick={() => void onLoadComparison(selectedTarget)}
                    >
                      <BarChart3 aria-hidden="true" />
                      <span>Bandingkan Eksperimen Target Ini</span>
                    </button>
                  </div>

                  <div className="ml-ops-table-wrap">
                    <table className="db-table">
                      <thead>
                        <tr>
                          <th>Versi</th>
                          <th>Status Lifecycle</th>
                          <th>Metrik Utama</th>
                          <th>Gate 14-Poin</th>
                          <th>Dibuat</th>
                          <th>Tindakan</th>
                        </tr>
                      </thead>
                      <tbody>
                        {targetVersions.map(({ version }) => (
                          <tr key={version.id}>
                            <td className="ml-admin-code">{version.version}</td>
                            <td>
                              <StatusBadge status={version.is_active ? 'active' : version.status} />
                            </td>
                            <td>
                              {summarizeScalarMetrics(version.metrics)
                                .map(([k, val]) => `${k}: ${val}`)
                                .join(' - ') || 'Belum tersedia'}
                            </td>
                            <td>
                              {version.evaluation_report ? (
                                <StatusBadge
                                  status={version.evaluation_report.passed ? 'passed' : 'failed'}
                                  customLabel={`${version.evaluation_report.passed_checks}/${version.evaluation_report.total_checks} lolos`}
                                />
                              ) : (
                                <span className="ml-ops-muted">Belum dijalankan</span>
                              )}
                            </td>
                            <td>{formatDateTime(version.created_at)}</td>
                            <td>
                              <div className="ml-ops-inline-actions">
                                {version.evaluation_report ? (
                                  <button
                                    type="button"
                                    className="ml-ops-btn ml-ops-btn-secondary"
                                    aria-pressed={inspectedVersion?.id === version.id}
                                    onClick={() => setSelectedVersionId(version.id)}
                                  >
                                    Lihat Gate
                                  </button>
                                ) : null}
                                {version.status === 'candidate' ? (
                                  <button
                                    type="button"
                                    className="ml-ops-btn ml-ops-btn-primary"
                                    disabled={busy}
                                    onClick={() => {
                                      setSelectedVersionId(version.id);
                                      onEvaluateVersion(version.id);
                                    }}
                                  >
                                    <PlayCircle aria-hidden="true" />
                                    <span>Jalankan Evaluasi</span>
                                  </button>
                                ) : (
                                  <span className="ml-ops-inline-icon-text ml-ops-muted">
                                    <CheckCircle2 aria-hidden="true" />
                                    <span>Tercatat</span>
                                  </span>
                                )}
                              </div>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>
              ) : null}

              {/* Experiment Comparison Report */}
              {experimentComparison && experimentComparison.target_slug === selectedTarget ? (
                <div className="ml-ops-subpanel ml-ops-stack">
                  <div className="ml-ops-subpanel-head">
                    <h3 className="ml-ops-subpanel-title">
                      Perbandingan Eksperimen: {experimentComparison.target_name}
                    </h3>
                    <StatusBadge
                      status={experimentComparison.dataset_comparable ? 'passed' : 'warning'}
                      customLabel={
                        experimentComparison.dataset_comparable
                          ? 'Dataset Sebanding (Checksum Sama)'
                          : 'Dataset Berbeda Checksum'
                      }
                    />
                  </div>
                  <p className="ml-ops-muted">{experimentComparison.comparison_note}</p>
                  {experimentComparison.cross_task_policy ? (
                    <p className="ml-ops-muted">{experimentComparison.cross_task_policy}</p>
                  ) : null}
                </div>
              ) : null}

              {/* 14-Point Gate Checklist Detail */}
              {evalReport ? (
                <div className="ml-ops-subpanel ml-ops-stack">
                  <div className="ml-ops-subpanel-head">
                    <h3 className="ml-ops-subpanel-title">
                      Hasil Audit Kelayakan Ilmiah ({inspectedVersion?.version})
                    </h3>
                    <StatusBadge
                      status={evalReport.passed ? 'passed' : 'failed'}
                      customLabel={
                        evalReport.passed
                          ? `Diterima (${evalReport.passed_checks}/${evalReport.total_checks})`
                          : `Belum Layak (${evalReport.passed_checks}/${evalReport.total_checks})`
                      }
                    />
                  </div>

                  {isEvalFixture ? (
                    <div role="alert" className="ml-ops-alert" data-tone="warning">
                      <span>
                        Evaluasi ini berasal dari data fixture atau simulasi dan bukan jaminan kelayakan model produksi resmi.
                      </span>
                    </div>
                  ) : null}

                  {evalReport.academic_evaluation_report?.baseline_comparison &&
                  typeof evalReport.academic_evaluation_report.baseline_comparison.summary === 'string' ? (
                    <p className="ml-ops-callout">
                      <ShieldCheck aria-hidden="true" />{' '}
                      <strong>Perbandingan Baseline:</strong>{' '}
                      {evalReport.academic_evaluation_report.baseline_comparison.summary}
                    </p>
                  ) : null}

                  <details className="ml-ops-details" open={!evalReport.passed}>
                    <summary>
                      Rincian 14 Pemeriksaan Gate & Kebocoran Data ({evalReport.checks.length} item)
                    </summary>
                    <div className="ml-ops-details-body">
                      <ul className="ml-admin-bullet-list">
                        {evalReport.checks.map((chk) => (
                          <li key={chk.key}>
                            <strong>[{chk.passed ? 'LOLOS' : 'GAGAL'}] {chk.label}:</strong> {chk.detail}
                          </li>
                        ))}
                      </ul>
                    </div>
                  </details>
                </div>
              ) : null}

              {/* Detailed Metrics & Diagnostics Panel */}
              {activeJob ? (
                <div className="ml-ops-stack">
                  {completedJobsForTarget.length > 1 ? (
                    <div className="ml-ops-inline-actions">
                      <label className="ml-ops-inline-field">
                        <span>Pilih Job Eksperimen Selesai</span>
                        <select
                          value={activeJob.id}
                          onChange={(e) => setSelectedJobId(Number(e.target.value))}
                        >
                          {completedJobsForTarget.map((j) => (
                            <option key={j.id} value={j.id}>
                              Job #{j.id} ({j.job_uuid.slice(0, 8)}) - {formatDateTime(j.completed_at)}
                            </option>
                          ))}
                        </select>
                      </label>
                    </div>
                  ) : null}
                  {targetMeta?.taskGroup === 'clustering' ? (
                    <KMeansExperimentPanel job={activeJob} />
                  ) : (
                    <ModelEvaluationPanel job={activeJob} />
                  )}
                </div>
              ) : null}
            </>
          )}
        </div>
      </section>
    </div>
  );
}
