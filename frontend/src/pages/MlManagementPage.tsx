import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { CheckCircle2, RefreshCw, Upload } from 'lucide-react';
import Modal from '../components/ui/Modal';
import {
  mlAdminService,
  type Dataset,
  type MlSector,
  type ModelApproval,
  type MlModel,
  type PredictionJob,
  type TrainingRequest,
  type AuditLog,
} from '../services/mlAdminService';

type Tab = 'ringkasan' | 'dataset' | 'training' | 'model' | 'prediksi' | 'audit';

type ConfirmAction =
  | { type: 'import'; datasetId: number; versionId: number; label: string }
  | { type: 'training-approve'; id: number; label: string }
  | { type: 'training-reject'; id: number; label: string }
  | { type: 'activation-request'; versionId: number; label: string }
  | { type: 'activation-approve'; id: number; label: string }
  | { type: 'activation-reject'; id: number; label: string }
  | { type: 'rollback'; modelId: number; label: string };

function StatusText({ status }: { status: string | undefined }) {
  const text = status || 'Belum tersedia';
  const tone = ['ready', 'passed', 'validated', 'completed', 'active', 'approved', 'imported'].includes(text)
    ? 'success'
    : ['failed', 'rejected', 'needs_review'].includes(text)
      ? 'danger'
      : 'neutral';
  return <span className="db-status" data-tone={tone}>{text}</span>;
}

function errorMessage(error: unknown): string {
  if (typeof error !== 'object' || error === null) return 'Permintaan gagal diproses.';
  const value = error as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const response = value.response;
  if (response?.status === 401) return 'Sesi berakhir. Masuk kembali untuk melanjutkan.';
  if (response?.status === 403) return 'Akun ini tidak memiliki akses Admin ML.';
  if (response?.status === 429) return 'Permintaan terlalu sering. Tunggu sebelum mencoba lagi.';
  if (response?.status === 422) {
    const errors = response.data?.errors;
    if (errors) {
      const first = Object.values(errors).flat()[0];
      if (first) return first;
    }
  }
  return response?.data?.message || value.message || 'Permintaan gagal diproses.';
}

export default function MlManagementPage() {
  const [tab, setTab] = useState<Tab>('ringkasan');
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const [sectors, setSectors] = useState<MlSector[]>([]);
  const [datasets, setDatasets] = useState<Dataset[]>([]);
  const [models, setModels] = useState<MlModel[]>([]);
  const [training, setTraining] = useState<TrainingRequest[]>([]);
  const [approvals, setApprovals] = useState<ModelApproval[]>([]);
  const [predictions, setPredictions] = useState<PredictionJob[]>([]);
  const [auditLogs, setAuditLogs] = useState<AuditLog[]>([]);

  const [selectedDataset, setSelectedDataset] = useState<Dataset | null>(null);
  const [preview, setPreview] = useState<{ headers: string[]; rows: Array<Record<string, unknown>> } | null>(null);
  const [previewVersionId, setPreviewVersionId] = useState<number | null>(null);

  const [category, setCategory] = useState('kependudukan');
  const [title, setTitle] = useState('');
  const [source, setSource] = useState('');
  const [periodYear, setPeriodYear] = useState('');
  const [regionScope, setRegionScope] = useState('');
  const [metadataText, setMetadataText] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [dragging, setDragging] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);

  const [trainingVersionId, setTrainingVersionId] = useState('');
  const [trainingReason, setTrainingReason] = useState('');
  const [predictionVersionId, setPredictionVersionId] = useState('');
  const [predictionPeriod, setPredictionPeriod] = useState('2024');
  const [predictionRows, setPredictionRows] = useState('');
  const [confirm, setConfirm] = useState<ConfirmAction | null>(null);

  const loadAll = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [sectorData, datasetData, modelData, trainingData, approvalData, predictionData, auditData] =
        await Promise.all([
          mlAdminService.sectors(),
          mlAdminService.datasets({ per_page: 100 }),
          mlAdminService.models(),
          mlAdminService.trainingRequests(),
          mlAdminService.approvals(),
          mlAdminService.predictions(),
          mlAdminService.audit(),
        ]);
      setSectors(sectorData);
      setDatasets(datasetData.data);
      setModels(modelData);
      setTraining(trainingData);
      setApprovals(approvalData);
      setPredictions(predictionData);
      setAuditLogs(auditData.data);
    } catch (caught) {
      setError(errorMessage(caught));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadAll();
  }, [loadAll]);

  const validatedVersions = useMemo(
    () => datasets.flatMap((dataset) =>
      (dataset.versions ?? []).map((version) => ({ dataset, version })),
    ).filter(({ version }) =>
      version.status === 'validated'
      || version.validations?.some((validation) => validation.status === 'passed'),
    ),
    [datasets],
  );

  function chooseFile(selected: File | undefined) {
    if (!selected) return;
    setFile(selected);
  }

  async function handleUpload(event: FormEvent) {
    event.preventDefault();
    if (busy) return;
    if (!file) {
      setError('Pilih satu berkas dataset.');
      return;
    }
    if (!title.trim()) {
      setError('Judul dataset wajib diisi.');
      return;
    }
    const extension = file.name.split('.').pop()?.toLowerCase();
    if (!extension || !['csv', 'json', 'geojson'].includes(extension)) {
      setError('Format file harus CSV, JSON, atau GeoJSON.');
      return;
    }
    if (file.size > 20 * 1024 * 1024) {
      setError('Ukuran file melebihi batas 20 MB.');
      return;
    }

    let metadata: unknown = undefined;
    if (metadataText.trim()) {
      try {
        metadata = JSON.parse(metadataText);
      } catch {
        setError('Metadata harus berupa JSON yang valid.');
        return;
      }
    }

    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      const form = new FormData();
      form.append('file', file);
      form.append('category', category);
      form.append('title', title.trim());
      if (source.trim()) form.append('source', source.trim());
      if (periodYear) form.append('period_year', periodYear);
      if (regionScope.trim()) form.append('region_scope', regionScope.trim());
      if (metadata && typeof metadata === 'object') {
        Object.entries(metadata).forEach(([key, value]) => {
          form.append(
            `metadata[${key}]`,
            typeof value === 'string'
              ? value
              : JSON.stringify(value),
          );
        });
      }

      const result = await mlAdminService.upload(form);
      setNotice(`Upload berhasil. Dataset #${result.dataset.id}, versi #${result.version.id}.`);
      setTitle('');
      setSource('');
      setPeriodYear('');
      setRegionScope('');
      setMetadataText('');
      setFile(null);
      if (fileRef.current) fileRef.current.value = '';
      await loadAll();
    } catch (caught) {
      setError(errorMessage(caught));
    } finally {
      setBusy(false);
    }
  }

  async function openDataset(dataset: Dataset) {
    setError(null);
    try {
      setSelectedDataset(await mlAdminService.dataset(dataset.id));
    } catch (caught) {
      setError(errorMessage(caught));
    }
  }

  async function validateVersion(datasetId: number, versionId: number) {
    if (busy) return;
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      const result = await mlAdminService.validateVersion(versionId);
      setNotice(`Validasi versi #${versionId} selesai: ${result.status}.`);
      await openDataset({ id: datasetId } as Dataset);
      await loadAll();
    } catch (caught) {
      setError(errorMessage(caught));
    } finally {
      setBusy(false);
    }
  }

  async function openPreview(versionId: number) {
    setError(null);
    setPreview(null);
    setPreviewVersionId(versionId);
    try {
      setPreview(await mlAdminService.preview(versionId));
    } catch (caught) {
      setError(errorMessage(caught));
    }
  }

  async function confirmAction() {
    if (!confirm || busy) return;
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      if (confirm.type === 'import') {
        await mlAdminService.importVersion(confirm.datasetId, confirm.versionId);
        setNotice(`Import versi #${confirm.versionId} diproses.`);
      } else if (confirm.type === 'training-approve') {
        await mlAdminService.approveTraining(confirm.id);
        setNotice(`Training request #${confirm.id} disetujui.`);
      } else if (confirm.type === 'training-reject') {
        await mlAdminService.rejectTraining(confirm.id, 'Ditolak melalui dashboard Admin ML.');
        setNotice(`Training request #${confirm.id} ditolak.`);
      } else if (confirm.type === 'activation-request') {
        await mlAdminService.requestActivation(confirm.versionId);
        setNotice(`Permintaan aktivasi model versi #${confirm.versionId} dibuat.`);
      } else if (confirm.type === 'activation-approve') {
        await mlAdminService.approveActivation(confirm.id);
        setNotice(`Approval aktivasi #${confirm.id} disetujui.`);
      } else if (confirm.type === 'activation-reject') {
        await mlAdminService.rejectActivation(confirm.id, 'Ditolak melalui dashboard Admin ML.');
        setNotice(`Approval aktivasi #${confirm.id} ditolak.`);
      } else if (confirm.type === 'rollback') {
        await mlAdminService.rollback(confirm.modelId);
        setNotice(`Rollback model #${confirm.modelId} diproses.`);
      }
      setConfirm(null);
      await loadAll();
    } catch (caught) {
      setError(errorMessage(caught));
    } finally {
      setBusy(false);
    }
  }

  async function submitTraining(event: FormEvent) {
    event.preventDefault();
    if (busy) return;
    const id = Number(trainingVersionId);
    if (!Number.isInteger(id) || id <= 0) {
      setError('Pilih dataset version yang valid.');
      return;
    }
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      await mlAdminService.createTraining(id, trainingReason);
      setNotice('Training request dibuat dan menunggu persetujuan.');
      setTrainingVersionId('');
      setTrainingReason('');
      await loadAll();
    } catch (caught) {
      setError(errorMessage(caught));
    } finally {
      setBusy(false);
    }
  }

  async function submitPrediction(event: FormEvent) {
    event.preventDefault();
    if (busy) return;
    const id = Number(predictionVersionId);
    if (!Number.isInteger(id) || id <= 0) {
      setError('Pilih dataset version yang valid.');
      return;
    }
    let rows: unknown[];
    try {
      const parsed = JSON.parse(predictionRows);
      if (!Array.isArray(parsed)) throw new Error('Payload rows harus berupa array JSON.');
      rows = parsed;
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'Payload rows tidak valid.');
      return;
    }
    if (rows.length === 0) {
      setError('Payload rows tidak boleh kosong.');
      return;
    }

    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      await mlAdminService.createPrediction(id, predictionPeriod, rows);
      setNotice('Prediction job berhasil dibuat.');
      setPredictionVersionId('');
      setPredictionRows('');
      await loadAll();
    } catch (caught) {
      setError(errorMessage(caught));
    } finally {
      setBusy(false);
    }
  }

  const tabs: Array<{ id: Tab; label: string }> = [
    { id: 'ringkasan', label: 'Ringkasan' },
    { id: 'dataset', label: 'Dataset' },
    { id: 'training', label: 'Training' },
    { id: 'model', label: 'Model registry' },
    { id: 'prediksi', label: 'Prediksi' },
    { id: 'audit', label: 'Audit trail' },
  ];

  return (
    <div className="ml-admin">
      <header className="ml-admin-head">
        <div>
          <p className="ml-admin-kicker">Administrasi khusus</p>
          <h1>Admin ML</h1>
        </div>
        <button type="button" className="db-btn" onClick={() => void loadAll()} disabled={loading || busy}>
          <RefreshCw aria-hidden="true" className={loading ? 'is-spinning' : ''} />
          Muat ulang
        </button>
      </header>

      {error ? <div role="alert" className="ml-admin-alert" data-tone="danger">{error}</div> : null}
      {notice ? <div role="status" className="ml-admin-alert" data-tone="success"><CheckCircle2 aria-hidden="true" />{notice}</div> : null}

      <nav className="ml-admin-tabs" aria-label="Bagian Admin ML">
        {tabs.map((item) => (
          <button
            type="button"
            key={item.id}
            onClick={() => setTab(item.id)}
            aria-current={tab === item.id ? 'page' : undefined}
            className="ml-admin-tab"
          >
            {item.label}
          </button>
        ))}
      </nav>

      {loading ? (
        <p role="status" className="ml-admin-state">Memuat data Admin ML...</p>
      ) : (
        <>
          {tab === 'ringkasan' ? (
            <section className="ml-admin-section">
              <div className="ml-admin-list">
                {sectors.map((sector) => (
                  <article key={sector.id} className="ml-admin-row">
                    <div>
                      <h2>{sector.name}</h2>
                      <p>{sector.description || 'Keterangan sektor belum tersedia.'}</p>
                    </div>
                    <StatusText status={sector.status} />
                  </article>
                ))}
              </div>
              {sectors.length === 0 ? <p className="ml-admin-state">Katalog sektor belum tersedia dari API.</p> : null}
            </section>
          ) : null}

          {tab === 'dataset' ? (
            <section className="ml-admin-section ml-admin-grid">
              <article className="db-panel ml-admin-dataset-list">
                <div className="db-panel-head"><h2 className="db-panel-title">Dataset</h2></div>
                <div className="db-panel-body">
                  {datasets.length === 0 ? (
                    <p className="ml-admin-state">Belum ada dataset tercatat.</p>
                  ) : (
                    <div className="ml-admin-list">
                      {datasets.map((dataset) => (
                        <button type="button" key={dataset.id} className="ml-admin-row ml-admin-select" onClick={() => void openDataset(dataset)}>
                          <div>
                            <h2>{dataset.title}</h2>
                            <p>#{dataset.id} · {dataset.category} · {dataset.period_year || 'Periode belum tersedia'}</p>
                          </div>
                          <StatusText status={dataset.status} />
                        </button>
                      ))}
                    </div>
                  )}
                </div>
              </article>

              <article className="db-panel ml-admin-dataset-detail">
                <div className="db-panel-head"><h2 className="db-panel-title">Upload dataset</h2></div>
                <form className="db-panel-body ml-admin-form" onSubmit={handleUpload}>
                  <label>Sektor
                    <select value={category} onChange={(event) => setCategory(event.target.value)}>
                      {['kependudukan', 'pendidikan', 'kesehatan', 'pertanian', 'kebencanaan'].map((item) => (
                        <option key={item} value={item}>{item}</option>
                      ))}
                    </select>
                  </label>
                  <label>Judul dataset
                    <input value={title} onChange={(event) => setTitle(event.target.value)} placeholder="Judul dataset" required />
                  </label>
                  <label>Sumber
                    <input value={source} onChange={(event) => setSource(event.target.value)} placeholder="Instansi atau sumber data" />
                  </label>
                  <label>Tahun/periode
                    <input type="number" min="1" max="32767" value={periodYear} onChange={(event) => setPeriodYear(event.target.value)} />
                  </label>
                  <label>Cakupan wilayah
                    <input value={regionScope} onChange={(event) => setRegionScope(event.target.value)} placeholder="Kabupaten/kota Aceh" />
                  </label>
                  <label>Metadata JSON
                    <textarea value={metadataText} onChange={(event) => setMetadataText(event.target.value)} rows={3} placeholder='{"catatan":"opsional"}' />
                  </label>

                  <div
                    className="ml-admin-drop"
                    data-dragging={dragging}
                    onDragOver={(event) => { event.preventDefault(); setDragging(true); }}
                    onDragLeave={() => setDragging(false)}
                    onDrop={(event) => {
                      event.preventDefault();
                      setDragging(false);
                      chooseFile(event.dataTransfer.files[0]);
                    }}
                  >
                    <Upload aria-hidden="true" />
                    <label htmlFor="ml-dataset-file">Pilih berkas CSV, JSON, atau GeoJSON</label>
                    <input ref={fileRef} id="ml-dataset-file" type="file" accept=".csv,.json,.geojson" onChange={(event) => chooseFile(event.target.files?.[0])} />
                    {file ? (
                      <p>{file.name} · {file.size.toLocaleString('id-ID')} byte · {file.type || 'tipe belum tersedia'}</p>
                    ) : (
                      <p>Belum ada berkas dipilih. Ukuran maksimum 20 MB.</p>
                    )}
                  </div>
                  <button type="submit" className="db-btn" data-variant="dark" disabled={busy}>
                    {busy ? 'Memproses...' : 'Unggah dataset'}
                  </button>
                </form>
              </article>

              {selectedDataset ? (
                <article className="db-panel ml-admin-detail-wide">
                  <div className="db-panel-head"><h2 className="db-panel-title">Versi {selectedDataset.title}</h2></div>
                  <div className="db-panel-body">
                    <dl className="ml-admin-metadata">
                      <div><dt>Sumber</dt><dd>{selectedDataset.source || 'Belum tersedia'}</dd></div>
                      <div><dt>Periode</dt><dd>{selectedDataset.period_year ?? 'Belum tersedia'}</dd></div>
                      <div><dt>Cakupan</dt><dd>{selectedDataset.region_scope || 'Belum tersedia'}</dd></div>
                      <div><dt>Checksum</dt><dd className="ml-admin-code">{selectedDataset.checksum}</dd></div>
                    </dl>
                    <div className="ml-admin-list">
                      {(selectedDataset.versions ?? []).map((version) => (
                        <article key={version.id} className="ml-admin-row">
                          <div>
                            <h2>Versi {version.version_number}</h2>
                            <p>{version.original_name} · {version.format} · {version.row_count ?? 0} baris</p>
                          </div>
                          <StatusText status={version.status} />
                          <div className="ml-admin-actions">
                            <button type="button" className="db-btn" onClick={() => void openPreview(version.id)}>Preview</button>
                            <button type="button" className="db-btn" onClick={() => void validateVersion(selectedDataset.id, version.id)} disabled={busy}>Validasi</button>
                            {version.status === 'validated' ? (
                              <button
                                type="button"
                                className="db-btn"
                                data-variant="dark"
                                onClick={() => setConfirm({ type: 'import', datasetId: selectedDataset.id, versionId: version.id, label: `Import versi ${version.version_number} dari ${selectedDataset.title}?` })}
                              >
                                Import
                              </button>
                            ) : null}
                          </div>
                        </article>
                      ))}
                    </div>
                  </div>
                </article>
              ) : null}

              {previewVersionId ? (
                <article className="db-panel ml-admin-detail-wide">
                  <div className="db-panel-head"><h2 className="db-panel-title">Preview versi #{previewVersionId}</h2></div>
                  <div className="db-panel-body">
                    {preview ? (
                      <div className="ml-admin-table-wrap">
                        <table className="db-table">
                          <thead><tr>{preview.headers.map((header) => <th key={header}>{header}</th>)}</tr></thead>
                          <tbody>{preview.rows.map((row, index) => (
                            <tr key={index}>{preview.headers.map((header) => <td key={header}>{String(row[header] ?? '')}</td>)}</tr>
                          ))}</tbody>
                        </table>
                      </div>
                    ) : <p className="ml-admin-state">Preview belum berhasil dimuat.</p>}
                  </div>
                </article>
              ) : null}
            </section>
          ) : null}

          {tab === 'training' ? (
            <section className="ml-admin-section ml-admin-grid">
              <article className="db-panel">
                <div className="db-panel-head"><h2 className="db-panel-title">Ajukan training</h2></div>
                <form className="db-panel-body ml-admin-form" onSubmit={submitTraining}>
                  <label>Dataset version
                    <select value={trainingVersionId} onChange={(event) => setTrainingVersionId(event.target.value)} required>
                      <option value="">Pilih versi tervalidasi</option>
                      {validatedVersions.map(({ dataset, version }) => (
                        <option key={version.id} value={version.id}>{dataset.title} · versi {version.version_number}</option>
                      ))}
                    </select>
                  </label>
                  <label>Alasan
                    <textarea value={trainingReason} onChange={(event) => setTrainingReason(event.target.value)} rows={3} />
                  </label>
                  <button type="submit" className="db-btn" data-variant="dark" disabled={busy}>Ajukan training</button>
                </form>
              </article>
              <article className="db-panel">
                <div className="db-panel-head"><h2 className="db-panel-title">Training request</h2></div>
                <div className="db-panel-body ml-admin-list">
                  {training.map((item) => (
                    <article key={item.id} className="ml-admin-row">
                      <div>
                        <h2>Request #{item.id}</h2>
                        <p>Dataset version #{item.dataset_version_id}{item.reason ? ` · ${item.reason}` : ''}</p>
                      </div>
                      <StatusText status={item.status} />
                      {item.status === 'pending' ? (
                        <div className="ml-admin-actions">
                          <button type="button" className="db-btn" onClick={() => setConfirm({ type: 'training-approve', id: item.id, label: `Setujui training request #${item.id}?` })}>Setujui</button>
                          <button type="button" className="db-btn" data-variant="danger" onClick={() => setConfirm({ type: 'training-reject', id: item.id, label: `Tolak training request #${item.id}?` })}>Tolak</button>
                        </div>
                      ) : null}
                    </article>
                  ))}
                  {training.length === 0 ? <p className="ml-admin-state">Belum ada training request.</p> : null}
                </div>
              </article>
            </section>
          ) : null}

          {tab === 'model' ? (
            <section className="ml-admin-section ml-admin-grid">
              <article className="db-panel">
                <div className="db-panel-head"><h2 className="db-panel-title">Model registry</h2></div>
                <div className="db-panel-body ml-admin-list">
                  {models.map((model) => (
                    <article key={model.id} className="ml-admin-model">
                      <header>
                        <div><h2>{model.name || `${model.sector} · ${model.target}`}</h2><p>{model.sector} · {model.target}</p></div>
                        <StatusText status={model.status} />
                      </header>
                      {model.versions.map((version) => (
                        <div key={version.id} className="ml-admin-row">
                          <div>
                            <h2>Versi {version.version}</h2>
                            <p>{version.framework || 'Framework belum tersedia'}{version.metrics ? ` · ${Object.entries(version.metrics).map(([key, value]) => `${key}: ${value}`).join(', ')}` : ''}</p>
                          </div>
                          <StatusText status={version.status} />
                          {version.status === 'candidate' ? (
                            <button type="button" className="db-btn" onClick={() => setConfirm({ type: 'activation-request', versionId: version.id, label: `Minta aktivasi versi ${version.version}?` })}>Minta aktivasi</button>
                          ) : null}
                        </div>
                      ))}
                      <button type="button" className="db-btn" data-variant="danger" onClick={() => setConfirm({ type: 'rollback', modelId: model.id, label: `Lakukan rollback model ${model.name || model.target}?` })}>Rollback</button>
                    </article>
                  ))}
                  {models.length === 0 ? <p className="ml-admin-state">Belum ada model tercatat.</p> : null}
                </div>
              </article>

              <article className="db-panel">
                <div className="db-panel-head"><h2 className="db-panel-title">Approval aktivasi</h2></div>
                <div className="db-panel-body ml-admin-list">
                  {approvals.map((approval) => (
                    <article key={approval.id} className="ml-admin-row">
                      <div><h2>Approval #{approval.id}</h2><p>{approval.action} · model version #{approval.model_version_id}</p></div>
                      <StatusText status={approval.status} />
                      {approval.status === 'pending' ? (
                        <div className="ml-admin-actions">
                          <button type="button" className="db-btn" onClick={() => setConfirm({ type: 'activation-approve', id: approval.id, label: `Aktifkan model pada approval #${approval.id}?` })}>Setujui</button>
                          <button type="button" className="db-btn" data-variant="danger" onClick={() => setConfirm({ type: 'activation-reject', id: approval.id, label: `Tolak approval aktivasi #${approval.id}?` })}>Tolak</button>
                        </div>
                      ) : null}
                    </article>
                  ))}
                  {approvals.length === 0 ? <p className="ml-admin-state">Belum ada approval aktivasi.</p> : null}
                </div>
              </article>
            </section>
          ) : null}

          {tab === 'prediksi' ? (
            <section className="ml-admin-section ml-admin-grid">
              <article className="db-panel">
                <div className="db-panel-head"><h2 className="db-panel-title">Buat prediction job</h2></div>
                <form className="db-panel-body ml-admin-form" onSubmit={submitPrediction}>
                  <label>Dataset version
                    <select value={predictionVersionId} onChange={(event) => setPredictionVersionId(event.target.value)} required>
                      <option value="">Pilih versi tervalidasi</option>
                      {validatedVersions.map(({ dataset, version }) => (
                        <option key={version.id} value={version.id}>{dataset.title} · versi {version.version_number}</option>
                      ))}
                    </select>
                  </label>
                  <label>Periode
                    <input value={predictionPeriod} onChange={(event) => setPredictionPeriod(event.target.value)} />
                  </label>
                  <label>Payload rows JSON
                    <textarea value={predictionRows} onChange={(event) => setPredictionRows(event.target.value)} rows={5} required placeholder='[]' />
                  </label>
                  <button type="submit" className="db-btn" data-variant="dark" disabled={busy}>Buat job prediksi</button>
                </form>
              </article>

              <article className="db-panel">
                <div className="db-panel-head"><h2 className="db-panel-title">Prediction jobs</h2></div>
                <div className="db-panel-body ml-admin-list">
                  {predictions.map((item) => (
                    <article key={item.id} className="ml-admin-row">
                      <div>
                        <h2>Job #{item.id} · {item.sector}</h2>
                        <p>Dataset #{item.dataset_version_id} · Model #{item.model_version_id ?? 'belum tersedia'} · {item.progress}%</p>
                        {item.error_message ? <p className="ml-admin-error">{item.error_message}</p> : null}
                      </div>
                      <StatusText status={item.status} />
                    </article>
                  ))}
                  {predictions.length === 0 ? <p className="ml-admin-state">Belum ada prediction job.</p> : null}
                </div>
              </article>
            </section>
          ) : null}

          {tab === 'audit' ? (
            <section className="db-panel ml-admin-section">
              <div className="db-panel-head"><h2 className="db-panel-title">Audit trail</h2></div>
              <div className="db-panel-body ml-admin-list">
                {auditLogs.map((log) => (
                  <article key={log.id} className="ml-admin-row">
                    <div>
                      <h2>{log.action}</h2>
                      <p>{log.actor?.name || 'Aktor belum tersedia'} · {log.created_at}</p>
                    </div>
                    <StatusText status={String(log.auditable_id ?? 'Tercatat')} />
                  </article>
                ))}
                {auditLogs.length === 0 ? <p className="ml-admin-state">Belum ada aktivitas audit tercatat.</p> : null}
              </div>
            </section>
          ) : null}
        </>
      )}

      <Modal
        isOpen={confirm !== null}
        onClose={() => setConfirm(null)}
        title="Konfirmasi aksi"
        confirmText="Lanjutkan"
        confirmVariant="danger"
        isLoading={busy}
        onConfirm={confirmAction}
        maxWidth="sm"
      >
        <p className="db-modal-text">{confirm?.label}</p>
      </Modal>
    </div>
  );
}
