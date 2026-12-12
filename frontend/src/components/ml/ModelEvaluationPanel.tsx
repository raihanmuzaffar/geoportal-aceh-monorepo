import KMeansExperimentPanel from './KMeansExperimentPanel';
import type { TrainingJob } from '../../services/mlAdminService';

function fmtMetric(val: unknown): string {
  if (val === null || val === undefined || typeof val !== 'number' || !Number.isFinite(val)) {
    return 'Tidak tersedia';
  }
  return val.toLocaleString('id-ID', { maximumFractionDigits: 4 });
}

type ConfusionMatrixPayload = {
  labels?: string[];
  matrix?: number[][];
};

type FeatureImportanceItem = {
  feature: string;
  importance: number;
};

export default function ModelEvaluationPanel({ job }: { job: TrainingJob }) {
  const targetSlug = job.target?.slug ?? job.training_request?.model?.target ?? '';
  const taskType = job.task_type ?? job.target?.task_type ?? '';
  const result = (job.result ?? {}) as Record<string, unknown>;
  const metrics = (result.metrics ?? {}) as Record<string, unknown>;

  if (
    targetSlug === 'population_cluster'
    || targetSlug === 'agriculture_region_cluster'
    || targetSlug === 'health_region_cluster'
    || targetSlug === 'student_distribution_cluster'
    || Array.isArray(metrics.centroids_original)
    || Array.isArray(metrics.cluster_profiles)
  ) {
    return <KMeansExperimentPanel job={job} />;
  }

  const featureImportance = Array.isArray(metrics.feature_importance)
    ? (metrics.feature_importance as FeatureImportanceItem[]).filter(
        (item) => typeof item === 'object' && item !== null && 'feature' in item,
      )
    : [];

  const confusion = (metrics.confusion_matrix ?? null) as ConfusionMatrixPayload | number[][] | null;
  const cmLabels = confusion && !Array.isArray(confusion) && Array.isArray(confusion.labels)
    ? confusion.labels
    : (Array.isArray(metrics.class_labels) ? (metrics.class_labels as string[]) : null);
  const cmMatrix = Array.isArray(confusion)
    ? confusion
    : (confusion && Array.isArray(confusion.matrix) ? confusion.matrix : null);

  const rawForecastRows = Array.isArray(metrics.sample_forecasts)
    ? (metrics.sample_forecasts as Array<Record<string, unknown>>)
    : (Array.isArray(result.forecasts) ? (result.forecasts as Array<Record<string, unknown>>) : []);
  const forecastSeries = rawForecastRows.flatMap((entry) => {
    if (Array.isArray(entry.forecast)) {
      return (entry.forecast as Array<Record<string, unknown>>).map((point) => ({
        kode_wilayah: entry.kode_wilayah,
        nama_wilayah: entry.nama_wilayah,
        ...point,
      }));
    }
    return [entry];
  });
  const firstResidualDiag = Array.isArray(metrics.residual_diagnostics)
    ? (metrics.residual_diagnostics[0] as Record<string, unknown> | undefined)
    : undefined;
  const firstStationarity = firstResidualDiag?.stationarity_test as Record<string, unknown> | undefined;
  const adfPvalue = metrics.adf_pvalue ?? firstStationarity?.p_value;
  const periodRange = (metrics.period_range ?? null) as { start_year?: unknown; end_year?: unknown } | null;

  const precisionVal = metrics.precision ?? metrics.precision_weighted;
  const recallVal = metrics.recall ?? metrics.recall_weighted;
  const f1Val = metrics.f1_score ?? metrics.f1_weighted ?? metrics.macro_f1;
  const rocAucVal = metrics.roc_auc ?? metrics.roc_auc_ovr;
  const baselineComp = (metrics.baseline_comparison ?? null) as Record<string, unknown> | null;
  const overfittingCheck = (metrics.overfitting_check ?? null) as Record<string, unknown> | null;
  const perClassMetrics = (metrics.per_class_metrics ?? null) as Record<string, Record<string, unknown>> | null;
  const classImbalance = (metrics.class_imbalance_analysis ?? null) as Record<string, unknown> | null;
  const residualSummary = (metrics.residual_diagnostics_summary ?? metrics.residual_analysis ?? null) as Record<string, unknown> | null;
  const leakageAssessment = (metrics.leakage_assessment ?? null) as Record<string, unknown> | null;
  const labelProvenance = (metrics.label_provenance ?? null) as Record<string, unknown> | null;
  const diagnosticNote = typeof metrics.diagnostic_note === 'string' ? metrics.diagnostic_note : null;

  return (
    <article className="db-panel ml-admin-detail-wide" aria-label={`Evaluasi model job ${job.job_uuid}`}>
      <div className="db-panel-head">
        <div>
          <h2 className="db-panel-title">
            Hasil Evaluasi Model ({targetSlug || taskType}): Job #{job.id} ({job.job_uuid.slice(0, 8)})
          </h2>
          <p className="ml-admin-meta-line">
            Model candidate: {String(result.candidate_id ?? job.candidate_model_version?.version ?? 'Belum tersedia')} · Checksum SHA-256: {String(result.checksum ?? job.candidate_model_version?.checksum ?? 'Belum tersedia')}
          </p>
        </div>
      </div>

      <div className="db-panel-body ml-admin-stack">
        {taskType === 'time_series_forecast' || taskType === 'forecasting' || targetSlug === 'population_forecast' ? (
          <>
            <div className="ml-admin-kpi-grid" aria-label="Metrik evaluasi SARIMAX">
              <div className="ml-admin-subbox">
                <strong>MAE</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(metrics.mae)}</p>
              </div>
              <div className="ml-admin-subbox">
                <strong>RMSE</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(metrics.rmse)}</p>
              </div>
              <div className="ml-admin-subbox">
                <strong>MAPE (%)</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(metrics.mape)}</p>
              </div>
              <div className="ml-admin-subbox">
                <strong>AIC / ADF p-value</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(metrics.aic)} / {fmtMetric(adfPvalue)}</p>
              </div>
              {periodRange?.start_year !== undefined || metrics.forecast_horizon !== undefined ? (
                <div className="ml-admin-subbox">
                  <strong>Periode / Horizon</strong>
                  <p className="ml-admin-kpi-value">
                    {periodRange?.start_year !== undefined && periodRange?.end_year !== undefined
                      ? `${String(periodRange.start_year)}-${String(periodRange.end_year)}`
                      : '-'}
                    {metrics.forecast_horizon !== undefined ? ` (+${String(metrics.forecast_horizon)} th)` : ''}
                  </p>
                </div>
              ) : null}
            </div>

            {forecastSeries.length > 0 ? (
              <div className="ml-admin-subbox">
                <h3 className="ml-admin-subheading">Ringkasan Horizon & Confidence Interval Forecast</h3>
                <div className="ml-admin-table-wrap">
                  <table className="db-table">
                    <thead>
                      <tr>
                        <th>Wilayah</th>
                        <th>Tahun</th>
                        <th>Prediksi</th>
                        <th>Batas Bawah CI</th>
                        <th>Batas Atas CI</th>
                      </tr>
                    </thead>
                    <tbody>
                      {forecastSeries.slice(0, 12).map((row, idx) => (
                        <tr key={idx}>
                          <td>{String(row.nama_wilayah ?? row.kode_wilayah ?? '-')}</td>
                          <td className="ml-admin-num">{String(row.tahun ?? row.year ?? '-')}</td>
                          <td className="ml-admin-num">{fmtMetric(row.prediksi_penduduk ?? row.predicted_population ?? row.forecast ?? row.yhat)}</td>
                          <td className="ml-admin-num">{fmtMetric(row.batas_bawah_95 ?? row.lower_ci ?? row.ci_lower)}</td>
                          <td className="ml-admin-num">{fmtMetric(row.batas_atas_95 ?? row.upper_ci ?? row.ci_upper)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            ) : null}
          </>
        ) : (
          <div className="ml-admin-kpi-grid" aria-label="Metrik evaluasi Random Forest">
            {metrics.accuracy !== undefined ? (
              <div className="ml-admin-subbox">
                <strong>Accuracy</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(metrics.accuracy)}</p>
              </div>
            ) : null}
            {precisionVal !== undefined ? (
              <div className="ml-admin-subbox">
                <strong>Precision (Weighted)</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(precisionVal)}</p>
              </div>
            ) : null}
            {recallVal !== undefined ? (
              <div className="ml-admin-subbox">
                <strong>Recall (Weighted)</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(recallVal)}</p>
              </div>
            ) : null}
            {f1Val !== undefined ? (
              <div className="ml-admin-subbox">
                <strong>F1-Score (Weighted)</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(f1Val)}</p>
              </div>
            ) : null}
            {metrics.r2 !== undefined ? (
              <div className="ml-admin-subbox">
                <strong>R2 Score</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(metrics.r2)}</p>
              </div>
            ) : null}
            {metrics.mae !== undefined ? (
              <div className="ml-admin-subbox">
                <strong>MAE</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(metrics.mae)}</p>
              </div>
            ) : null}
            {metrics.rmse !== undefined ? (
              <div className="ml-admin-subbox">
                <strong>RMSE</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(metrics.rmse)}</p>
              </div>
            ) : null}
            {rocAucVal !== undefined ? (
              <div className="ml-admin-subbox">
                <strong>ROC-AUC (OvR)</strong>
                <p className="ml-admin-kpi-value">{fmtMetric(rocAucVal)}</p>
              </div>
            ) : null}
          </div>
        )}

        {cmMatrix && cmMatrix.length > 0 ? (
          <div className="ml-admin-subbox">
            <h3 className="ml-admin-subheading">Confusion Matrix</h3>
            <div className="ml-admin-table-wrap">
              <table className="db-table">
                <thead>
                  <tr>
                    <th>Aktual \\ Prediksi</th>
                    {cmMatrix[0].map((_, cIdx) => (
                      <th key={cIdx}>{cmLabels?.[cIdx] ?? `Kelas ${cIdx + 1}`}</th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {cmMatrix.map((row, rIdx) => (
                    <tr key={rIdx}>
                      <td><strong>{cmLabels?.[rIdx] ?? `Kelas ${rIdx + 1}`}</strong></td>
                      {row.map((val, cIdx) => (
                        <td key={cIdx} className="ml-admin-num">{val}</td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        ) : null}

        {featureImportance.length > 0 ? (
          <div className="ml-admin-subbox">
            <h3 className="ml-admin-subheading">Feature Importance</h3>
            <div className="ml-admin-stack">
              {featureImportance.slice(0, 12).map((item) => {
                const pct = Math.max(2, Math.min(100, Math.round(Number(item.importance) * 100)));
                return (
                  <div key={item.feature} className="ml-cluster-dist-row">
                    <div className="ml-cluster-dist-head">
                      <span className="ml-admin-code">{item.feature}</span>
                      <span className="ml-admin-num">{fmtMetric(item.importance)}</span>
                    </div>
                    <div className="ml-bar-track" aria-hidden="true">
                      <div className="ml-bar-fill" style={{ width: `${pct}%`, backgroundColor: '#1E4A3A' }} />
                    </div>
                  </div>
                );
              })}
            </div>
          </div>
        ) : null}

        {diagnosticNote ? (
          <div role="status" className="ml-admin-alert" data-tone="warning">
            <span>{diagnosticNote}</span>
          </div>
        ) : null}

        {baselineComp ? (
          <div className="ml-admin-subbox ml-admin-stack" aria-label="Perbandingan terhadap baseline akademik">
            <h3 className="ml-admin-subheading">Perbandingan Model vs Baseline</h3>
            {typeof baselineComp.summary === 'string' ? (
              <p className="ml-admin-meta-line">{baselineComp.summary}</p>
            ) : null}
            <dl className="ml-admin-metadata">
              {Object.entries(baselineComp)
                .filter(([k]) => k !== 'summary')
                .map(([k, v]) => (
                  <div key={k}>
                    <dt>{k}</dt>
                    <dd className="ml-admin-code">
                      {typeof v === 'object' && v !== null ? JSON.stringify(v) : String(v)}
                    </dd>
                  </div>
                ))}
            </dl>
          </div>
        ) : null}

        {(overfittingCheck || classImbalance || residualSummary || leakageAssessment || labelProvenance) ? (
          <div className="ml-admin-subbox ml-admin-stack" aria-label="Diagnostik kualitas akademik model">
            <h3 className="ml-admin-subheading">Diagnostik Overfitting, Imbalance, Residual &amp; Leakage</h3>
            <dl className="ml-admin-metadata">
              {overfittingCheck ? (
                <div>
                  <dt>Overfitting Check ({String(overfittingCheck.risk ?? 'N/A')})</dt>
                  <dd className="ml-admin-code">{JSON.stringify(overfittingCheck)}</dd>
                </div>
              ) : null}
              {classImbalance ? (
                <div>
                  <dt>Class Imbalance Analysis</dt>
                  <dd className="ml-admin-code">
                    Mayoritas: {String(classImbalance.majority_class ?? '-')} · Rasio: {String(classImbalance.imbalance_ratio ?? '-')}
                    {classImbalance.balanced_warning ? ' (Imbalance >= 3x)' : ''}
                  </dd>
                </div>
              ) : null}
              {residualSummary ? (
                <div>
                  <dt>Residual Diagnostics Summary</dt>
                  <dd className="ml-admin-code">{JSON.stringify(residualSummary)}</dd>
                </div>
              ) : null}
              {leakageAssessment ? (
                <div>
                  <dt>Leakage Assessment ({String(leakageAssessment.status ?? 'N/A')})</dt>
                  <dd>{String(leakageAssessment.note ?? '')}</dd>
                </div>
              ) : null}
              {labelProvenance ? (
                <div>
                  <dt>Asal Label Target</dt>
                  <dd>{String(labelProvenance.note ?? labelProvenance.target_column ?? 'N/A')}</dd>
                </div>
              ) : null}
            </dl>
          </div>
        ) : null}

        {perClassMetrics && Object.keys(perClassMetrics).length > 0 ? (
          <div className="ml-admin-subbox">
            <h3 className="ml-admin-subheading">Metrik Per Kelas (Macro Precision: {fmtMetric(metrics.macro_precision)}, Macro Recall: {fmtMetric(metrics.macro_recall)}, Macro F1: {fmtMetric(metrics.macro_f1)})</h3>
            <div className="ml-admin-table-wrap">
              <table className="db-table">
                <thead>
                  <tr>
                    <th>Kelas</th>
                    <th>Precision</th>
                    <th>Recall</th>
                    <th>F1-Score</th>
                    <th>Support</th>
                  </tr>
                </thead>
                <tbody>
                  {Object.entries(perClassMetrics).map(([clsName, clsStats]) => (
                    <tr key={clsName}>
                      <td><strong>{clsName}</strong></td>
                      <td className="ml-admin-num">{fmtMetric(clsStats.precision)}</td>
                      <td className="ml-admin-num">{fmtMetric(clsStats.recall)}</td>
                      <td className="ml-admin-num">{fmtMetric(clsStats.f1_score)}</td>
                      <td className="ml-admin-num">{fmtMetric(clsStats.support)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        ) : null}

        <p className="ml-admin-meta-line">
          Kebijakan eksekusi: kandidat hasil training berstatus candidate tidak aktif untuk inferensi sampai lolos 14-point evaluation gate dan diaktifkan secara eksplisit melalui Model Registry Governance.
        </p>
      </div>
    </article>
  );
}
