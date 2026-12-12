import { useCallback, useEffect, useState } from 'react';
import { RefreshCw } from 'lucide-react';
import { IS_DEMO_MODE } from '../../config/appMode';
import { mlAdminService, type TargetReadinessEntry } from '../../services/mlAdminService';
import { classifyApiError } from '../../services/serviceHelpers';
import { useRBAC } from '../../utils/rbac';
import ErrorBoundary from '../ui/ErrorBoundary';

type SectorSlug = 'kependudukan' | 'pendidikan' | 'kesehatan' | 'pertanian' | 'kebencanaan';

type Tone = 'success' | 'neutral' | 'danger';

function statusTone(status: string): Tone {
  if (status === 'READY') return 'success';
  if (
    status === 'DEGRADED' ||
    status === 'INSUFFICIENT_DATA' ||
    status === 'MODEL_INACTIVE' ||
    status === 'NEEDS_REVIEW'
  ) {
    return 'neutral';
  }
  return 'danger';
}

function summarize(entries: TargetReadinessEntry[]): { tone: Tone; label: string } {
  if (entries.length === 0) return { tone: 'neutral', label: 'Target tidak terdaftar' };
  const readyCount = entries.filter((entry) => entry.status === 'READY').length;
  if (readyCount === entries.length) return { tone: 'success', label: 'Siap' };
  if (readyCount === 0) return { tone: 'danger', label: 'Belum siap' };
  return { tone: 'neutral', label: `Sebagian siap (${readyCount}/${entries.length})` };
}

function uniqueReasons(entries: TargetReadinessEntry[]): string[] {
  const set = new Set<string>();
  for (const entry of entries) {
    for (const reason of [...(entry.blocked_reasons ?? []), ...(entry.reasons ?? [])]) {
      if (typeof reason === 'string' && reason.trim() !== '') set.add(reason.trim());
    }
  }
  return Array.from(set).slice(0, 6);
}

function coverageLabel(entry: TargetReadinessEntry): string {
  const regencies = entry.geographic_coverage?.verified_distinct_regencies ?? entry.geographic_coverage?.distinct_regencies;
  const years = entry.temporal_coverage?.verified_years ?? entry.temporal_coverage?.years ?? [];
  const parts: string[] = [];
  if (typeof regencies === 'number' && regencies > 0) parts.push(`${regencies} kab/kota`);
  if (years.length > 0) parts.push(`${years.length} tahun`);
  return parts.length > 0 ? parts.join(' · ') : 'Cakupan belum tersedia';
}

function schemaLabel(entry: TargetReadinessEntry): string {
  const annual = entry.annual_metric_readiness;
  if (!annual) return 'Belum dievaluasi';
  if (annual.status === 'MIGRATION_REQUIRED') return 'MIGRATION_REQUIRED';
  if (annual.ready) return 'READY';
  return annual.status ?? 'BELUM SIAP';
}

const NEGATIVE_STAGES = new Set([
  'NO_DATA',
  'MODEL_NOT_ACTIVE',
  'MIGRATION_REQUIRED',
  'TIDAK SIAP',
  'TIDAK TERSEDIA',
  'BELUM SIAP',
  'BELUM',
]);

function stage(value: string | null | undefined, fallback = 'TIDAK DIKETAHUI'): string {
  if (!value || value.trim() === '') return fallback;
  return value;
}

function evaluationLabel(entry: TargetReadinessEntry): string {
  if (entry.active_model?.evaluation_status) return entry.active_model.evaluation_status;
  const evaluated = entry.deployment_readiness?.evaluated_versions_count;
  if (typeof evaluated === 'number' && evaluated > 0) return 'EVALUATED';
  if (entry.deployment_readiness?.candidate_versions_count) return 'KANDIDAT';
  return 'BELUM';
}

function stageTone(value: string): Tone {
  const upper = value.toUpperCase();
  if (upper === 'READY' || upper === 'SIAP' || upper === 'ACTIVE' || upper === 'EVALUATED' || upper === 'AKTIF') {
    return 'success';
  }
  if (NEGATIVE_STAGES.has(upper)) return 'danger';
  return 'neutral';
}

function toneTextClass(tone: Tone): string {
  if (tone === 'success') return 'text-emerald-700';
  if (tone === 'danger') return 'text-rose-700';
  return 'text-neutral-600';
}

function SectorReadinessPanelContent({ sector, title }: { sector: SectorSlug; title: string }) {
  const { isUser } = useRBAC();
  const [loading, setLoading] = useState(!IS_DEMO_MODE);
  const [entries, setEntries] = useState<TargetReadinessEntry[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [errorKind, setErrorKind] = useState<string | null>(null);
  const [reloadSeq, setReloadSeq] = useState(0);

  const load = useCallback(() => {
    setReloadSeq((prev) => prev + 1);
  }, []);

  useEffect(() => {
    if (IS_DEMO_MODE || isUser) return;
    let cancelled = false;
    setLoading(true);
    setError(null);
    setErrorKind(null);

    mlAdminService
      .readiness()
      .then((data) => {
        if (cancelled) return;
        setEntries(Array.isArray(data) ? data.filter((entry) => entry.sector === sector) : []);
        setError(null);
        setErrorKind(null);
      })
      .catch((caught: unknown) => {
        if (cancelled) return;
        const classified = classifyApiError(caught);
        setEntries([]);
        setError(classified.message);
        setErrorKind(classified.kind);
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
  }, [sector, isUser, reloadSeq]);

  if (IS_DEMO_MODE || isUser) return null;

  const summary = summarize(entries);
  const reasons = uniqueReasons(entries);

  return (
    <section className="db-panel mt-4" aria-label={title}>
      <div className="db-panel-head">
        <h2 className="db-panel-title">{title}</h2>
        <span
          className="db-status"
          data-tone={loading ? 'neutral' : error ? 'danger' : summary.tone}
        >
          {loading
            ? 'Memuat status'
            : error
              ? errorKind === 'schema'
                ? 'Schema belum siap'
                : errorKind === 'forbidden'
                  ? 'Akses ditolak'
                  : 'Gagal memuat'
              : summary.label}
        </span>
      </div>
      <div className="db-panel-body">
        {loading ? (
          <div role="status" className="space-y-2.5">
            <p className="m-0 text-sm text-neutral-600">
              Memeriksa ketersediaan dataset dan status model sektor {sector}...
            </p>
            <span className="db-skel" style={{ width: '60%' }} aria-hidden="true" />
            <span className="db-skel" style={{ width: '85%' }} aria-hidden="true" />
          </div>
        ) : error ? (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 text-sm">
            <div>
              <p className="m-0 font-semibold text-neutral-800">
                {errorKind === 'schema'
                  ? 'Schema basis data ML belum siap'
                  : errorKind === 'forbidden'
                    ? 'Akses ke status kesiapan ditolak'
                    : 'Status kesiapan tidak dapat dimuat'}
              </p>
              <p className="m-0 text-rose-700">{error}</p>
            </div>
            {errorKind !== 'forbidden' ? (
              <button type="button" className="db-btn" onClick={load}>
                <RefreshCw aria-hidden="true" />
                Coba lagi
              </button>
            ) : null}
          </div>
        ) : entries.length === 0 ? (
          <p className="m-0 text-sm text-neutral-600">
            Belum ada target ML yang terdaftar untuk sektor {sector}. Status dataset dan model tidak dapat
            ditampilkan sampai target kanonik sektor ini tersedia pada katalog ML.
          </p>
        ) : (
          <div className="space-y-3 text-sm">
            {entries.some((entry) => entry.annual_metric_readiness?.status === 'MIGRATION_REQUIRED') ? (
              <div role="status" className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-amber-900">
                <p className="m-0 font-semibold">Metrik tahunan sektor belum tersedia (schema migrasi diperlukan)</p>
                <p className="m-0">
                  Kesiapan dataset/model di bawah berasal dari registry ML. Status metrik tahunan tidak diisi dengan
                  angka nol atau data simulasi.
                </p>
              </div>
            ) : null}
            <div className="overflow-x-auto rounded-lg border border-neutral-200">
              <table className="db-table">
                <thead>
                  <tr>
                    <th>Target</th>
                    <th>Algoritma</th>
                    <th>Status</th>
                    <th>Dataset</th>
                    <th>Model aktif</th>
                  </tr>
                </thead>
                <tbody>
                  {entries.map((entry) => (
                    <tr key={entry.target}>
                      <td>
                        <span className="font-semibold text-neutral-800">{entry.target_name}</span>
                        <span className="block text-xs text-neutral-500">{entry.task_type}</span>
                      </td>
                      <td>
                        {entry.algorithm ?? (Array.isArray(entry.algorithms) && entry.algorithms.length > 0 ? entry.algorithms.join(', ') : 'Belum ditetapkan')}
                        <span className="block text-xs text-neutral-500">{coverageLabel(entry)}</span>
                      </td>
                      <td>
                        <span className="db-status" data-tone={statusTone(entry.status)}>
                          {entry.completion_status ?? entry.status}
                        </span>
                        <dl className="mt-1 grid grid-cols-1 gap-x-3 gap-y-0.5 text-xs text-neutral-500 sm:grid-cols-2">
                          <div className="flex items-center gap-1">
                            <dt>Schema</dt>
                            <dd className={`m-0 font-medium ${toneTextClass(stageTone(schemaLabel(entry)))}`}>
                              {schemaLabel(entry)}
                            </dd>
                          </div>
                          <div className="flex items-center gap-1">
                            <dt>Dataset</dt>
                            <dd className={`m-0 font-medium ${toneTextClass(stageTone(entry.dataset_status ?? 'NO_DATA'))}`}>
                              {entry.dataset_status ?? 'NO_DATA'}
                            </dd>
                          </div>
                          <div className="flex items-center gap-1">
                            <dt>Latih</dt>
                            <dd className={`m-0 font-medium ${toneTextClass(stageTone(stage(entry.training_readiness?.status)))}`}>
                              {stage(entry.training_readiness?.status)}
                            </dd>
                          </div>
                          <div className="flex items-center gap-1">
                            <dt>Evaluasi</dt>
                            <dd className={`m-0 font-medium ${toneTextClass(stageTone(evaluationLabel(entry)))}`}>
                              {evaluationLabel(entry)}
                            </dd>
                          </div>
                          <div className="flex items-center gap-1">
                            <dt>Model</dt>
                            <dd className={`m-0 font-medium ${entry.active_model ? 'text-emerald-700' : 'text-rose-700'}`}>
                              {entry.active_model ? 'AKTIF' : 'MODEL_NOT_ACTIVE'}
                            </dd>
                          </div>
                          <div className="flex items-center gap-1">
                            <dt>Inferensi</dt>
                            <dd className={`m-0 font-medium ${toneTextClass(stageTone(stage(entry.inference_readiness?.status)))}`}>
                              {stage(entry.inference_readiness?.status)}
                            </dd>
                          </div>
                        </dl>
                      </td>
                      <td>
                        {entry.dataset_status ?? `${entry.datasets?.matching_versions ?? 0} versi`}
                        <span className="block text-xs text-neutral-500">
                          {entry.dataset_version
                            ? `v${entry.dataset_version.version_number} · ${entry.dataset_version.row_count} baris`
                            : `${entry.datasets?.validated_versions ?? 0} tervalidasi · ${entry.datasets?.approved_versions ?? 0} disetujui`}
                        </span>
                        <span className="block text-xs text-neutral-500">
                          Mutu: {entry.quality_status ?? 'NOT_ASSESSED'}
                        </span>
                        {entry.dataset_version?.checksum ? (
                          <span className="block text-xs text-neutral-500">
                            SHA-256 {entry.dataset_version.checksum.slice(0, 12)}…
                          </span>
                        ) : null}
                        {entry.source_information ? (
                          <span className="block text-xs text-neutral-500">
                            {entry.source_information.agency ?? entry.source_information.source_key ?? 'Sumber belum tercatat'}
                            {entry.source_information.source_url ? (
                              <>
                                {' · '}
                                <a
                                  href={entry.source_information.source_url}
                                  target="_blank"
                                  rel="noreferrer"
                                  className="text-blue-700 underline"
                                >
                                  Sumber resmi
                                </a>
                              </>
                            ) : null}
                          </span>
                        ) : null}
                        {entry.label_status?.required ? (
                          <span className="block text-xs text-neutral-500">
                            Label: {entry.label_status.column ?? 'belum ditetapkan'} ·{' '}
                            {entry.label_status.verified_label_rows} baris terverifikasi
                          </span>
                        ) : null}
                      </td>
                      <td>
                        {entry.active_model
                          ? `v${entry.active_model.version}`
                          : 'Belum ada model aktif'}
                        {entry.active_model ? (
                          <span className="block text-xs text-neutral-500">
                            {entry.active_model.framework ?? 'framework tidak tercatat'}
                          </span>
                        ) : null}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {reasons.length > 0 ? (
              <div>
                <p className="m-0 mb-1 font-semibold text-neutral-700">Catatan kesiapan</p>
                <ul className="m-0 list-disc space-y-1 pl-5 text-neutral-600">
                  {reasons.map((reason) => (
                    <li key={reason}>{reason}</li>
                  ))}
                </ul>
              </div>
            ) : null}
            <p className="m-0 text-xs text-neutral-500">
              Status ini berasal langsung dari registry ML dan pemeriksaan runtime. Ketiadaan data resmi
              ditampilkan apa adanya dan tidak diisi dengan data simulasi.
            </p>
          </div>
        )}
      </div>
    </section>
  );
}

export default function SectorReadinessPanel({
  sector,
  title = 'Kesiapan Data dan Model',
}: {
  sector: SectorSlug;
  title?: string;
}) {
  return (
    <ErrorBoundary
      resetKey={`readiness:${sector}`}
      title={title}
      description={`Panel kesiapan ML sektor ${sector} mengalami kendala tampilan.`}
    >
      <SectorReadinessPanelContent sector={sector} title={title} />
    </ErrorBoundary>
  );
}
