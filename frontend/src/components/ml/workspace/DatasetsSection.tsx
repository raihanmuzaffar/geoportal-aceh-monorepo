import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { CheckCircle2, ChevronLeft, ChevronRight, FileText, Search, Upload } from 'lucide-react';
import DatasetProfilePanel from '../DatasetProfilePanel';
import DatasetProvenanceQualityPanel from '../DatasetProvenanceQualityPanel';
import DatasetTemplateGuidePanel from '../DatasetTemplateGuidePanel';
import OfficialSourceCatalogPanel from '../OfficialSourceCatalogPanel';
import type {
  Dataset,
  DatasetImport,
  DatasetPreprocessReport,
  DatasetProfile,
  DatasetTemplateSpec,
  DatasetValidation,
  OfficialDataSourceEntry,
  OfficialDataSourceSummary,
} from '../../../services/mlAdminService';
import StatusBadge from './StatusBadge';
import { WorkspaceEmptyState } from './WorkspaceStateNotice';
import {
  CANONICAL_SECTORS,
  CANONICAL_TARGETS,
  datasetQualityLabel,
  formatDateTime,
  formatFileSize,
  type SectorSlug,
} from './mlWorkspaceConstants';

type ConfirmTrigger =
  | { type: 'dataset-approve'; datasetId: number; versionId: number; label: string }
  | { type: 'dataset-reject'; datasetId: number; versionId: number; label: string; requiresReason: true }
  | { type: 'import'; datasetId: number; versionId: number; label: string };

type Props = {
  datasets: Dataset[];
  datasetTemplates: DatasetTemplateSpec[];
  officialSources: OfficialDataSourceEntry[];
  officialSourceSummary: OfficialDataSourceSummary | null;
  verificationStatuses: string[];
  selectedDataset: Dataset | null;
  datasetImports: DatasetImport[];
  selectedValidation: DatasetValidation | null;
  selectedProfile: DatasetProfile | null;
  preprocessReport: DatasetPreprocessReport | null;
  preview: { headers: string[]; rows: Array<Record<string, unknown>>; total_rows?: number } | null;
  previewVersionId: number | null;
  busy: boolean;
  uploadProgress: number | null;
  initialSector?: SectorSlug;
  initialTarget?: string;
  onOpenDataset: (dataset: Dataset) => Promise<void>;
  onLoadValidation: (versionId: number) => Promise<void>;
  onValidateVersion: (datasetId: number, versionId: number) => Promise<void>;
  onOpenPreview: (versionId: number) => Promise<void>;
  onOpenProfile: (versionId: number) => Promise<void>;
  onRunPreprocess: (datasetId: number, versionId: number, targetSlug?: string | null) => Promise<void>;
  onUploadDataset: (form: FormData) => Promise<boolean>;
  onCancelUpload?: () => void;
  onUploadNewVersion: (dataset: Dataset, file: File) => Promise<void>;
  onAcquireOfficialSource: (source: OfficialDataSourceEntry) => Promise<void>;
  onSaveProvenance: (versionId: number, payload: Record<string, unknown>) => Promise<void>;
  onDownloadTemplate: (targetSlug: string, format: 'csv' | 'xlsx') => Promise<void>;
  onOpenConfirmation: (action: ConfirmTrigger) => void;
  onReportError: (msg: string) => void;
};

const CATALOG_PAGE_SIZE = 8;

export default function DatasetsSection({
  datasets,
  datasetTemplates,
  officialSources,
  officialSourceSummary,
  verificationStatuses,
  selectedDataset,
  datasetImports,
  selectedValidation,
  selectedProfile,
  preprocessReport,
  preview,
  previewVersionId,
  busy,
  uploadProgress,
  initialSector,
  initialTarget,
  onOpenDataset,
  onLoadValidation,
  onValidateVersion,
  onOpenPreview,
  onOpenProfile,
  onRunPreprocess,
  onUploadDataset,
  onCancelUpload,
  onUploadNewVersion,
  onAcquireOfficialSource,
  onSaveProvenance,
  onDownloadTemplate,
  onOpenConfirmation,
  onReportError,
}: Props) {
  const [subView, setSubView] = useState<'catalog' | 'upload' | 'sources' | 'templates'>('catalog');

  // Catalog filters + pagination
  const [searchQuery, setSearchQuery] = useState('');
  const [sectorFilter, setSectorFilter] = useState<string>(initialSector ?? '');
  const [targetFilter, setTargetFilter] = useState<string>(initialTarget ?? '');
  const [provenanceFilter, setProvenanceFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [catalogPage, setCatalogPage] = useState(1);

  // Guided Upload Wizard (8-step flow)
  const [uploadStep, setUploadStep] = useState<1 | 2 | 3 | 4>(1);
  const [category, setCategory] = useState<SectorSlug>(initialSector ?? 'kependudukan');
  const [uploadTargetSlug, setUploadTargetSlug] = useState<string>(initialTarget ?? 'population_cluster');
  const [title, setTitle] = useState('');
  const [description, setDescription] = useState('');
  const [source, setSource] = useState('');
  const [sourceReference, setSourceReference] = useState('');
  const [periodYear, setPeriodYear] = useState('');
  const [regionScope, setRegionScope] = useState('');
  const [geographicLevel, setGeographicLevel] = useState('regency');
  const [regionCodeScheme, setRegionCodeScheme] = useState('bps');
  const [licenseBasis, setLicenseBasis] = useState('');
  const [sourceCatalogKey, setSourceCatalogKey] = useState('');
  const [sourceUrlInput, setSourceUrlInput] = useState('');
  const [datasetClassificationInput, setDatasetClassificationInput] = useState('PUBLIC_SECONDARY');
  const [referencePeriodInput, setReferencePeriodInput] = useState('');
  const [metadataText, setMetadataText] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [dragging, setDragging] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);

  const [versionFile, setVersionFile] = useState<File | null>(null);
  const versionFileRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    setSectorFilter(initialSector ?? '');
    if (initialSector) setCategory(initialSector);
    setCatalogPage(1);
  }, [initialSector]);

  useEffect(() => {
    setTargetFilter(initialTarget ?? '');
    if (initialTarget) setUploadTargetSlug(initialTarget);
    setCatalogPage(1);
  }, [initialTarget]);

  const uploadSectorTargets = useMemo(
    () => CANONICAL_TARGETS.filter((t) => t.sector === category),
    [category],
  );

  const activeUploadTarget = useMemo(
    () => uploadSectorTargets.find((t) => t.slug === uploadTargetSlug) ?? uploadSectorTargets[0],
    [uploadSectorTargets, uploadTargetSlug],
  );

  const filteredDatasets = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return datasets.filter((dataset) => {
      if (sectorFilter && dataset.category !== sectorFilter) return false;
      const dsTarget = dataset.metadata?.target_slug ?? dataset.versions?.[0]?.metadata?.target_slug ?? '';
      if (targetFilter && dsTarget !== targetFilter) return false;
      const latestVersion = dataset.versions?.[0];
      const classification =
        latestVersion?.metadata?.provenance?.dataset_classification ??
        latestVersion?.metadata?.dataset_contract?.dataset_classification ??
        '';
      if (provenanceFilter && classification !== provenanceFilter) return false;
      if (statusFilter && dataset.status !== statusFilter) return false;
      if (q) {
        const hay = `${dataset.id} ${dataset.title} ${dataset.source ?? ''} ${dataset.checksum ?? ''}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }, [datasets, searchQuery, sectorFilter, targetFilter, provenanceFilter, statusFilter]);

  const totalCatalogPages = Math.max(1, Math.ceil(filteredDatasets.length / CATALOG_PAGE_SIZE));
  const safeCatalogPage = Math.min(catalogPage, totalCatalogPages);
  const pagedDatasets = filteredDatasets.slice(
    (safeCatalogPage - 1) * CATALOG_PAGE_SIZE,
    safeCatalogPage * CATALOG_PAGE_SIZE,
  );

  function handleSectorChange(nextSector: SectorSlug) {
    setCategory(nextSector);
    const firstTarget = CANONICAL_TARGETS.find((t) => t.sector === nextSector);
    if (firstTarget) setUploadTargetSlug(firstTarget.slug);
  }

  function handlePrefillFromSource(src: OfficialDataSourceEntry) {
    const nextSec = (CANONICAL_SECTORS.some((s) => s.slug === src.sector) ? src.sector : 'kependudukan') as SectorSlug;
    setCategory(nextSec);
    if (src.target_slugs.length > 0) {
      setUploadTargetSlug(src.target_slugs[0]);
    }
    setTitle(src.dataset_name);
    setSource(src.agency_name);
    setSourceReference(src.official_url);
    setSourceUrlInput(src.official_url);
    setSourceCatalogKey(src.source_key);
    setLicenseBasis(src.license_info ?? '');
    setRegionScope(src.geographic_coverage ?? '23 Kabupaten/Kota Provinsi Aceh');
    setReferencePeriodInput(src.data_period ?? '');
    setDatasetClassificationInput(
      ['LICENSE_VERIFIED', 'DATA_ACQUIRED', 'DATA_VALIDATED'].includes(src.verification_status)
        ? 'OFFICIAL'
        : 'PUBLIC_SECONDARY',
    );
    setSubView('upload');
    setUploadStep(3);
  }

  async function handleSubmitUpload(event: FormEvent) {
    event.preventDefault();
    if (busy) return;
    if (!file) {
      onReportError('Pilih berkas dataset (CSV, XLSX, JSON, atau GeoJSON) terlebih dahulu.');
      return;
    }
    if (file.size <= 0) {
      onReportError('Berkas dataset kosong dan tidak dapat diunggah.');
      return;
    }
    if (file.size > 20 * 1024 * 1024) {
      onReportError('Ukuran berkas melebihi batas maksimum 20 MB.');
      return;
    }
    const extension = file.name.split('.').pop()?.toLowerCase();
    if (!extension || !['csv', 'xlsx', 'json', 'geojson'].includes(extension)) {
      onReportError('Format berkas harus CSV, XLSX, JSON, atau GeoJSON.');
      return;
    }
    if (!title.trim()) {
      onReportError('Judul dataset wajib diisi.');
      return;
    }

    let metadata: unknown = undefined;
    if (metadataText.trim()) {
      try {
        metadata = JSON.parse(metadataText);
      } catch {
        onReportError('Metadata tambahan harus berupa format JSON yang valid.');
        return;
      }
    }

    const form = new FormData();
    form.append('file', file);
    form.append('category', category);
    if (activeUploadTarget) form.append('target_slug', activeUploadTarget.slug);
    form.append('title', title.trim());
    if (description.trim()) form.append('description', description.trim());
    if (source.trim()) form.append('source', source.trim());
    if (sourceReference.trim()) form.append('source_reference', sourceReference.trim());
    if (periodYear) form.append('period_year', periodYear);
    if (regionScope.trim()) form.append('region_scope', regionScope.trim());
    if (geographicLevel) form.append('geographic_level', geographicLevel);
    if (regionCodeScheme) form.append('region_code_scheme', regionCodeScheme);
    if (licenseBasis.trim()) form.append('license_basis', licenseBasis.trim());
    if (sourceCatalogKey.trim()) form.append('source_catalog_key', sourceCatalogKey.trim());
    if (sourceUrlInput.trim()) form.append('source_url', sourceUrlInput.trim());
    if (datasetClassificationInput) form.append('dataset_classification', datasetClassificationInput);
    if (referencePeriodInput.trim()) form.append('reference_period', referencePeriodInput.trim());
    if (metadata && typeof metadata === 'object') {
      Object.entries(metadata).forEach(([key, value]) => {
        form.append(`metadata[${key}]`, typeof value === 'string' ? value : JSON.stringify(value));
      });
    }

    const uploaded = await onUploadDataset(form);
    if (!uploaded) {
      return;
    }
    setTitle('');
    setDescription('');
    setSource('');
    setSourceReference('');
    setPeriodYear('');
    setRegionScope('');
    setLicenseBasis('');
    setSourceCatalogKey('');
    setSourceUrlInput('');
    setReferencePeriodInput('');
    setMetadataText('');
    setFile(null);
    if (fileRef.current) fileRef.current.value = '';
    setUploadStep(1);
    setSubView('catalog');
  }

  const activeVersion = useMemo(() => {
    if (!selectedDataset) return undefined;
    return (
      selectedDataset.versions?.find((v) => v.id === selectedValidation?.dataset_version_id) ??
      selectedDataset.versions?.[0]
    );
  }, [selectedDataset, selectedValidation]);

  const activeQualityReport =
    selectedValidation?.data_quality_report ?? activeVersion?.metadata?.data_quality_report ?? null;

  const canImportCategory = (cat: string) => cat === 'kependudukan' || cat === 'pendidikan';

  return (
    <div className="ml-ops-stack">
      {/* Sub-navigation inside Datasets */}
      <div className="ml-ops-subnav" role="tablist" aria-label="Tampilan pengelolaan dataset">
        <button
          type="button"
          role="tab"
          aria-selected={subView === 'catalog'}
          className="ml-ops-subnav-btn"
          data-active={subView === 'catalog' ? 'true' : undefined}
          onClick={() => setSubView('catalog')}
        >
          Katalog & Validasi Dataset ({datasets.length})
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={subView === 'upload'}
          className="ml-ops-subnav-btn"
          data-active={subView === 'upload' ? 'true' : undefined}
          onClick={() => setSubView('upload')}
        >
          Unggah Dataset Terpandu
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={subView === 'sources'}
          className="ml-ops-subnav-btn"
          data-active={subView === 'sources' ? 'true' : undefined}
          onClick={() => setSubView('sources')}
        >
          Katalog Sumber Resmi ({officialSources.length})
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={subView === 'templates'}
          className="ml-ops-subnav-btn"
          data-active={subView === 'templates' ? 'true' : undefined}
          onClick={() => setSubView('templates')}
        >
          Persyaratan & Template Skema
        </button>
      </div>

      {subView === 'sources' ? (
        <OfficialSourceCatalogPanel
          sources={officialSources}
          summary={officialSourceSummary}
          verificationStatuses={verificationStatuses}
          busy={busy}
          onPrefillUpload={handlePrefillFromSource}
          onAcquireSource={(src) => void onAcquireOfficialSource(src)}
        />
      ) : null}

      {subView === 'templates' ? (
        <DatasetTemplateGuidePanel
          templates={datasetTemplates}
          selectedTargetSlug={uploadTargetSlug}
          onSelectTarget={(nextTarget, nextSector) => {
            if (CANONICAL_SECTORS.some((s) => s.slug === nextSector)) {
              setCategory(nextSector as SectorSlug);
            }
            setUploadTargetSlug(nextTarget);
          }}
          onDownloadTemplate={(tgt, fmt) => void onDownloadTemplate(tgt, fmt)}
          busy={busy}
        />
      ) : null}

      {subView === 'upload' ? (
        <section className="ml-ops-panel" aria-labelledby="upload-wizard-title">
          <div className="ml-ops-panel-head">
            <div>
              <h2 id="upload-wizard-title" className="ml-ops-panel-title">
                Unggah Dataset Baru Secara Terpandu
              </h2>
              <p className="ml-ops-panel-sub">
                Ikuti empat langkah unggah, lalu lanjutkan validasi, peninjauan profil, dan persetujuan pada katalog.
              </p>
            </div>
            <div className="ml-ops-stepper-pills" aria-label="Tahap unggah">
              {[
                { n: 1 as const, label: '1. Sektor & Target' },
                { n: 2 as const, label: '2. Berkas CSV/XLSX' },
                { n: 3 as const, label: '3. Provenance' },
                { n: 4 as const, label: '4. Kirim' },
              ].map((st) => (
                <button
                  key={st.n}
                  type="button"
                  className="ml-ops-step-pill"
                  data-active={uploadStep === st.n ? 'true' : undefined}
                  onClick={() => setUploadStep(st.n)}
                >
                  {st.label}
                </button>
              ))}
            </div>
          </div>

          <form className="ml-ops-panel-body ml-ops-stack" onSubmit={(e) => void handleSubmitUpload(e)}>
            {uploadStep === 1 ? (
              <div className="ml-ops-stack">
                <div className="ml-admin-form">
                  <label>
                    Sektor
                    <select
                      value={category}
                      onChange={(e) => handleSectorChange(e.target.value as SectorSlug)}
                    >
                      {CANONICAL_SECTORS.map((sec) => (
                        <option key={sec.slug} value={sec.slug}>{sec.name}</option>
                      ))}
                    </select>
                  </label>
                  <label>
                    Target Kanonik
                    <select
                      value={activeUploadTarget?.slug ?? ''}
                      onChange={(e) => setUploadTargetSlug(e.target.value)}
                    >
                      {uploadSectorTargets.map((tgt) => (
                        <option key={tgt.slug} value={tgt.slug}>
                          {tgt.name} ({tgt.algorithm})
                        </option>
                      ))}
                    </select>
                  </label>
                </div>
                {activeUploadTarget ? (
                  <div className="ml-ops-callout">
                    <p>
                      <strong>Tujuan target:</strong> {activeUploadTarget.purpose}
                    </p>
                    <p>
                      <strong>Prasyarat skema:</strong> {activeUploadTarget.requirementsSummary}
                    </p>
                  </div>
                ) : null}
                <div className="ml-ops-step-nav">
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-secondary"
                    onClick={() => setSubView('templates')}
                  >
                    Lihat & Unduh Template
                  </button>
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-primary"
                    onClick={() => setUploadStep(2)}
                  >
                    Lanjut ke Pilihan Berkas
                  </button>
                </div>
              </div>
            ) : null}

            {uploadStep === 2 ? (
              <div className="ml-ops-stack">
                <div
                  className="ml-admin-drop"
                  data-dragging={dragging}
                  onDragOver={(event) => { event.preventDefault(); setDragging(true); }}
                  onDragLeave={() => setDragging(false)}
                  onDrop={(event) => {
                    event.preventDefault();
                    setDragging(false);
                    const dropped = event.dataTransfer.files[0];
                    if (dropped) setFile(dropped);
                  }}
                >
                  <Upload aria-hidden="true" />
                  <label htmlFor="ml-ops-dataset-file">Pilih atau letakkan berkas CSV, XLSX, JSON, atau GeoJSON</label>
                  <input
                    ref={fileRef}
                    id="ml-ops-dataset-file"
                    type="file"
                    accept=".csv,.xlsx,.json,.geojson"
                    onChange={(event) => setFile(event.target.files?.[0] ?? null)}
                  />
                  <p>Ukuran maksimum 20 MB. Berkas tidak akan menimpa dataset yang sudah ada.</p>
                </div>

                {file ? (
                  <div className="ml-ops-callout">
                    <p className="ml-ops-inline-icon-text">
                      <FileText aria-hidden="true" />
                      <strong>Pratinjau metadata berkas:</strong> {file.name} ({formatFileSize(file.size)} - tipe {file.type || 'terdeteksi otomatis'})
                    </p>
                  </div>
                ) : null}

                <div className="ml-ops-step-nav">
                  <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setUploadStep(1)}>
                    Kembali
                  </button>
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-primary"
                    disabled={!file}
                    onClick={() => setUploadStep(3)}
                  >
                    Lanjut ke Provenance & Sumber
                  </button>
                </div>
              </div>
            ) : null}

            {uploadStep === 3 ? (
              <div className="ml-ops-stack">
                <div className="ml-admin-form">
                  <label>
                    Judul dataset (wajib)
                    <input
                      value={title}
                      onChange={(e) => setTitle(e.target.value)}
                      placeholder="Contoh: Data Kependudukan Aceh 2024"
                      required
                    />
                  </label>
                  <label>
                    Instansi sumber
                    <input
                      value={source}
                      onChange={(e) => setSource(e.target.value)}
                      placeholder="Contoh: BPS Provinsi Aceh"
                    />
                  </label>
                  <label>
                    Tahun / periode data
                    <input
                      type="number"
                      min="1"
                      max="32767"
                      value={periodYear}
                      onChange={(e) => setPeriodYear(e.target.value)}
                      placeholder="2024"
                    />
                  </label>
                  <label>
                    Periode referensi lengkap
                    <input
                      value={referencePeriodInput}
                      onChange={(e) => setReferencePeriodInput(e.target.value)}
                      placeholder="Contoh: 2018-2024"
                    />
                  </label>
                  <label>
                    Cakupan wilayah
                    <input
                      value={regionScope}
                      onChange={(e) => setRegionScope(e.target.value)}
                      placeholder="23 Kabupaten/Kota Provinsi Aceh"
                    />
                  </label>
                  <label>
                    Klasifikasi dataset
                    <select
                      value={datasetClassificationInput}
                      onChange={(e) => setDatasetClassificationInput(e.target.value)}
                    >
                      <option value="OFFICIAL">OFFICIAL (Resmi Terverifikasi)</option>
                      <option value="PUBLIC_SECONDARY">PUBLIC_SECONDARY (Publik Terbuka)</option>
                      <option value="INTERNAL_AGGREGATE">INTERNAL_AGGREGATE (Agregat Internal)</option>
                      <option value="TEST_FIXTURE">TEST_FIXTURE (Uji Teknis)</option>
                      <option value="SIMULATED">SIMULATED (Simulasi)</option>
                    </select>
                  </label>
                  <label>
                    Tingkat geografis
                    <select value={geographicLevel} onChange={(e) => setGeographicLevel(e.target.value)}>
                      <option value="regency">Kabupaten/Kota</option>
                      <option value="province">Provinsi</option>
                      <option value="district">Kecamatan</option>
                      <option value="village">Desa/Gampong</option>
                    </select>
                  </label>
                  <label>
                    Skema kode wilayah
                    <select value={regionCodeScheme} onChange={(e) => setRegionCodeScheme(e.target.value)}>
                      <option value="bps">BPS (4/7/10 digit)</option>
                      <option value="kemendagri">Kemendagri (11.XX)</option>
                      <option value="mixed">Campuran / Perlu crosswalk</option>
                    </select>
                  </label>
                  <label>
                    Dasar lisensi / penggunaan
                    <input
                      value={licenseBasis}
                      onChange={(e) => setLicenseBasis(e.target.value)}
                      placeholder="Contoh: CC-BY / Publikasi Resmi BPS"
                    />
                  </label>
                  <label>
                    URL sumber resmi (opsional)
                    <input
                      type="url"
                      value={sourceUrlInput}
                      onChange={(e) => setSourceUrlInput(e.target.value)}
                      placeholder="https://data.acehprov.go.id/..."
                    />
                  </label>
                  <label className="ml-admin-form-wide">
                    Deskripsi & catatan kualitas
                    <textarea
                      value={description}
                      onChange={(e) => setDescription(e.target.value)}
                      rows={2}
                      placeholder="Ringkasan cakupan indikator, satuan, dan catatan verifikasi"
                    />
                  </label>
                </div>
                <details className="ml-ops-details">
                  <summary>Opsi Lanjutan Provenance (Referensi & JSON Metadata)</summary>
                  <div className="ml-ops-details-body ml-admin-form">
                    <label>
                      Referensi dokumen sumber
                      <input value={sourceReference} onChange={(e) => setSourceReference(e.target.value)} />
                    </label>
                    <label>
                      Kunci katalog resmi
                      <input value={sourceCatalogKey} onChange={(e) => setSourceCatalogKey(e.target.value)} />
                    </label>
                    <label className="ml-admin-form-wide">
                      Metadata JSON tambahan (opsional)
                      <textarea value={metadataText} onChange={(e) => setMetadataText(e.target.value)} rows={2} />
                    </label>
                  </div>
                </details>
                <div className="ml-ops-step-nav">
                  <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setUploadStep(2)}>
                    Kembali
                  </button>
                  <button
                    type="button"
                    className="ml-ops-btn ml-ops-btn-primary"
                    disabled={!title.trim()}
                    onClick={() => setUploadStep(4)}
                  >
                    Tinjau & Kirim
                  </button>
                </div>
              </div>
            ) : null}

            {uploadStep === 4 ? (
              <div className="ml-ops-stack">
                <dl className="ml-admin-metadata">
                  <div><dt>Sektor</dt><dd>{category}</dd></div>
                  <div><dt>Target Kanonik</dt><dd>{activeUploadTarget?.name} ({activeUploadTarget?.slug})</dd></div>
                  <div><dt>Judul Dataset</dt><dd>{title || '-'}</dd></div>
                  <div><dt>Berkas</dt><dd>{file ? `${file.name} (${formatFileSize(file.size)})` : 'Belum dipilih'}</dd></div>
                  <div><dt>Sumber</dt><dd>{source || 'Belum diisi'}</dd></div>
                  <div><dt>Klasifikasi</dt><dd>{datasetClassificationInput}</dd></div>
                  <div><dt>Periode</dt><dd>{periodYear || referencePeriodInput || 'Belum diisi'}</dd></div>
                  <div><dt>Cakupan</dt><dd>{regionScope || 'Belum diisi'}</dd></div>
                </dl>

                {uploadProgress !== null ? (
                  <div className="ml-ops-stack-sm" role="status">
                    <div className="ml-ops-progress-head">
                      <span>Mengunggah berkas ke server...</span>
                      <span>{uploadProgress}%</span>
                    </div>
                    <div className="ml-bar-track" aria-hidden="true">
                      <div className="ml-bar-fill" style={{ width: `${uploadProgress}%`, backgroundColor: '#1677A8' }} />
                    </div>
                  </div>
                ) : null}

                <div className="ml-ops-step-nav">
                  <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => setUploadStep(3)} disabled={busy}>
                    Kembali
                  </button>
                  {uploadProgress !== null && onCancelUpload ? (
                    <button type="button" className="ml-ops-btn ml-ops-btn-danger" onClick={onCancelUpload}>
                      Batalkan Unggahan
                    </button>
                  ) : null}
                  <button type="submit" className="ml-ops-btn ml-ops-btn-primary" disabled={busy || !file || !title.trim()}>
                    {busy ? 'Mengunggah...' : 'Unggah & Simpan Dataset'}
                  </button>
                </div>
              </div>
            ) : null}
          </form>
        </section>
      ) : null}

      {subView === 'catalog' ? (
        <div className="ml-ops-stack">
          <section className="ml-ops-panel" aria-labelledby="ml-dataset-catalog-heading">
            <div className="ml-ops-panel-head">
              <div>
                <h2 id="ml-dataset-catalog-heading" className="ml-ops-panel-title">
                  Katalog Dataset Lima Sektor
                </h2>
                <p className="ml-ops-panel-sub">
                  Pilih dataset untuk memeriksa validasi skema, profil statistik, peringatan kebocoran data/PII, dan persetujuan training.
                </p>
              </div>
              <button type="button" className="ml-ops-btn ml-ops-btn-primary" onClick={() => setSubView('upload')}>
                <Upload aria-hidden="true" />
                <span>Unggah Dataset Baru</span>
              </button>
            </div>

            <div className="ml-ops-panel-body ml-ops-stack">
              <div className="ml-ops-filter-grid">
                <label className="ml-ops-field">
                  <span>Cari dataset</span>
                  <div className="ml-ops-search-wrap">
                    <Search aria-hidden="true" className="ml-ops-search-icon" />
                    <input
                      type="search"
                      value={searchQuery}
                      onChange={(e) => { setSearchQuery(e.target.value); setCatalogPage(1); }}
                      placeholder="Judul, sumber, atau checksum..."
                    />
                  </div>
                </label>

                <label className="ml-ops-field">
                  <span>Sektor</span>
                  <select value={sectorFilter} onChange={(e) => { setSectorFilter(e.target.value); setCatalogPage(1); }}>
                    <option value="">Semua sektor</option>
                    {CANONICAL_SECTORS.map((sec) => (
                      <option key={sec.slug} value={sec.slug}>{sec.name}</option>
                    ))}
                  </select>
                </label>

                <label className="ml-ops-field">
                  <span>Target Kanonik</span>
                  <select value={targetFilter} onChange={(e) => { setTargetFilter(e.target.value); setCatalogPage(1); }}>
                    <option value="">Semua target</option>
                    {CANONICAL_TARGETS.map((tgt) => (
                      <option key={tgt.slug} value={tgt.slug}>{tgt.name}</option>
                    ))}
                  </select>
                </label>

                <label className="ml-ops-field">
                  <span>Klasifikasi Sumber</span>
                  <select value={provenanceFilter} onChange={(e) => { setProvenanceFilter(e.target.value); setCatalogPage(1); }}>
                    <option value="">Semua sumber</option>
                    <option value="OFFICIAL">OFFICIAL (Resmi)</option>
                    <option value="PUBLIC_SECONDARY">PUBLIC_SECONDARY</option>
                    <option value="INTERNAL_AGGREGATE">INTERNAL_AGGREGATE</option>
                    <option value="TEST_FIXTURE">TEST_FIXTURE</option>
                    <option value="SIMULATED">SIMULATED</option>
                  </select>
                </label>

                <label className="ml-ops-field">
                  <span>Status Validasi</span>
                  <select value={statusFilter} onChange={(e) => { setStatusFilter(e.target.value); setCatalogPage(1); }}>
                    <option value="">Semua status</option>
                    <option value="uploaded">Belum diperiksa</option>
                    <option value="validated">Valid (menunggu persetujuan)</option>
                    <option value="approved">Valid dan disetujui</option>
                    <option value="needs_review">Membutuhkan pemeriksaan manual</option>
                    <option value="invalid">Tidak valid</option>
                    <option value="rejected">Ditolak</option>
                  </select>
                </label>

                {searchQuery || sectorFilter || targetFilter || provenanceFilter || statusFilter ? (
                  <div className="ml-ops-field">
                    <span>&nbsp;</span>
                    <button
                      type="button"
                      className="ml-ops-btn ml-ops-btn-secondary"
                      onClick={() => {
                        setSearchQuery('');
                        setSectorFilter('');
                        setTargetFilter('');
                        setProvenanceFilter('');
                        setStatusFilter('');
                        setCatalogPage(1);
                      }}
                    >
                      Reset Filter
                    </button>
                  </div>
                ) : null}
              </div>

              {pagedDatasets.length === 0 ? (
                <WorkspaceEmptyState
                  title={datasets.length === 0 ? 'Belum ada dataset yang tersedia' : 'Tidak ada dataset yang cocok dengan filter'}
                  description={
                    datasets.length === 0
                      ? 'Belum ada dataset tersimpan di server. Unggah berkas CSV atau XLSX melalui alur unggah terpandu.'
                      : 'Coba bersihkan kata kunci pencarian atau pilih filter sektor lainnya.'
                  }
                  action={
                    <div className="ml-ops-inline-actions">
                      {datasets.length > 0 ? (
                        <button
                          type="button"
                          className="ml-ops-btn ml-ops-btn-secondary"
                          onClick={() => {
                            setSearchQuery('');
                            setSectorFilter('');
                            setTargetFilter('');
                            setProvenanceFilter('');
                            setStatusFilter('');
                            setCatalogPage(1);
                          }}
                        >
                          Bersihkan Filter
                        </button>
                      ) : null}
                      <button type="button" className="ml-ops-btn ml-ops-btn-primary" onClick={() => setSubView('upload')}>
                        Tambahkan dataset
                      </button>
                    </div>
                  }
                />
              ) : (
                <>
                  <div className="ml-ops-list">
                    {pagedDatasets.map((dataset) => {
                      const latestVer = dataset.versions?.[0];
                      const quality = datasetQualityLabel(
                        latestVer?.metadata?.data_quality_report?.overall_status,
                        latestVer?.status ?? dataset.status,
                      );
                      const classification =
                        latestVer?.metadata?.provenance?.dataset_classification ??
                        latestVer?.metadata?.dataset_contract?.dataset_classification ??
                        '';
                      const isFixture = classification === 'TEST_FIXTURE' || classification === 'SIMULATED';
                      const isSelected = selectedDataset?.id === dataset.id;
                      return (
                        <button
                          key={dataset.id}
                          type="button"
                          className="ml-ops-list-item"
                          data-selected={isSelected ? 'true' : undefined}
                          aria-pressed={isSelected}
                          onClick={() => void onOpenDataset(dataset)}
                        >
                          <div>
                            <h3 className="ml-ops-list-title">{dataset.title}</h3>
                            <p className="ml-ops-list-meta">
                              #{dataset.id} - {dataset.category}
                              {dataset.metadata?.target_slug ? ` (${dataset.metadata.target_slug})` : ''} - Versi{' '}
                              {latestVer?.version_number ?? 1} - Diunggah {formatDateTime(dataset.created_at)}
                            </p>
                            <p className="ml-ops-list-sub">
                              Sumber: {dataset.source || 'Belum diisi'} - Format {dataset.format.toUpperCase()} ({formatFileSize(dataset.size_bytes)})
                              {classification ? ` - Klasifikasi: ${classification}` : ''}
                            </p>
                          </div>
                          <div className="ml-ops-inline-badges">
                            {isFixture ? (
                              <StatusBadge
                                status={classification}
                                customLabel={classification === 'TEST_FIXTURE' ? 'Fixture Uji' : 'Data Simulasi'}
                                toneOverride="warning"
                                showCode={false}
                              />
                            ) : null}
                            <StatusBadge status={quality.code} customLabel={quality.label} toneOverride={quality.tone} />
                          </div>
                        </button>
                      );
                    })}
                  </div>

                  {totalCatalogPages > 1 ? (
                    <div className="ml-ops-pagination">
                      <span className="ml-ops-muted">
                        Halaman {safeCatalogPage} dari {totalCatalogPages} ({filteredDatasets.length} dataset)
                      </span>
                      <div className="ml-ops-pagination-btns">
                        <button
                          type="button"
                          className="ml-ops-btn ml-ops-btn-secondary"
                          disabled={safeCatalogPage <= 1}
                          onClick={() => setCatalogPage((p) => Math.max(1, p - 1))}
                        >
                          <ChevronLeft aria-hidden="true" />
                          <span>Sebelumnya</span>
                        </button>
                        <button
                          type="button"
                          className="ml-ops-btn ml-ops-btn-secondary"
                          disabled={safeCatalogPage >= totalCatalogPages}
                          onClick={() => setCatalogPage((p) => Math.min(totalCatalogPages, p + 1))}
                        >
                          <span>Berikutnya</span>
                          <ChevronRight aria-hidden="true" />
                        </button>
                      </div>
                    </div>
                  ) : null}
                </>
              )}
            </div>
          </section>

          {/* Selected Dataset Profile, Provenance, Quality & Versions */}
          {selectedDataset ? (
            <section className="ml-ops-panel" aria-labelledby="ml-selected-ds-title">
              <div className="ml-ops-panel-head">
                <div>
                  <h2 id="ml-selected-ds-title" className="ml-ops-panel-title">
                    Detail & Profil Dataset: {selectedDataset.title}
                  </h2>
                  <p className="ml-ops-panel-sub">
                    Sektor {selectedDataset.category} - Target {selectedDataset.metadata?.target_slug || 'default'} - SHA-256:{' '}
                    <code>{(selectedDataset.checksum ?? '').slice(0, 16)}...</code>
                  </p>
                </div>
                <StatusBadge
                  status={selectedDataset.status}
                  customLabel={
                    datasetQualityLabel(
                      activeQualityReport?.overall_status,
                      activeVersion?.status ?? selectedDataset.status,
                    ).label
                  }
                  toneOverride={
                    datasetQualityLabel(
                      activeQualityReport?.overall_status,
                      activeVersion?.status ?? selectedDataset.status,
                    ).tone
                  }
                />
              </div>

              <div className="ml-ops-panel-body ml-ops-stack">
                <dl className="ml-admin-metadata">
                  <div><dt>Baris & Kolom</dt><dd>{activeVersion?.row_count ?? activeQualityReport?.total_rows ?? '-'} baris / {activeVersion?.metadata?.column_schema?.length ?? selectedProfile?.column_count ?? '-'} kolom</dd></div>
                  <div><dt>Nilai Hilang / Duplikat</dt><dd>{activeQualityReport?.duplicate_rows ?? selectedProfile?.duplicate_rows ?? 0} duplikat</dd></div>
                  <div><dt>Cakupan Geografis</dt><dd>{selectedDataset.region_scope || 'Belum tersedia'}</dd></div>
                  <div><dt>Periode</dt><dd>{selectedDataset.period_year ?? 'Belum tersedia'}</dd></div>
                  <div><dt>Ketersediaan Label</dt><dd>{activeQualityReport?.schema_compatibility?.compatible ? 'Memenuhi skema target' : 'Perlu pemeriksaan skema'}</dd></div>
                  <div><dt>Peringatan Leakage</dt><dd>{activeQualityReport?.leakage_detection?.detected ? `Terdeteksi (${activeQualityReport.leakage_detection.flagged_columns.join(', ')})` : 'Tidak terdeteksi'}</dd></div>
                  <div><dt>Peringatan PII</dt><dd>{activeQualityReport?.pii_detection?.detected ? `Terdeteksi (${activeQualityReport.pii_detection.flagged_columns.join(', ')})` : 'Bebas PII'}</dd></div>
                  <div><dt>Checksum SHA-256</dt><dd className="ml-admin-code">{selectedDataset.checksum || 'Belum tercatat'}</dd></div>
                </dl>

                {/* Version Management */}
                <div className="ml-ops-subpanel">
                  <div className="ml-ops-subpanel-head">
                    <h3 className="ml-ops-subpanel-title">Versi Dataset & Tindakan Validasi</h3>
                    <form
                      className="ml-ops-inline-actions"
                      onSubmit={(e) => {
                        e.preventDefault();
                        if (versionFile) {
                          void onUploadNewVersion(selectedDataset, versionFile);
                          setVersionFile(null);
                          if (versionFileRef.current) versionFileRef.current.value = '';
                        }
                      }}
                    >
                      <input
                        ref={versionFileRef}
                        type="file"
                        accept=".csv,.xlsx,.json,.geojson"
                        aria-label="Pilih berkas versi dataset baru"
                        onChange={(e) => setVersionFile(e.target.files?.[0] ?? null)}
                      />
                      <button type="submit" className="ml-ops-btn ml-ops-btn-secondary" disabled={busy || !versionFile}>
                        Tambah Versi Baru
                      </button>
                    </form>
                  </div>

                  <div className="ml-ops-list">
                    {(selectedDataset.versions ?? []).map((version) => {
                      const vQuality = datasetQualityLabel(
                        version.metadata?.data_quality_report?.overall_status,
                        version.status,
                      );
                      const hasPii = Boolean(version.metadata?.data_quality_report?.pii_detection?.detected);
                      return (
                        <article key={version.id} className="ml-ops-version-row">
                          <div>
                            <div className="ml-ops-inline-icon-text">
                              <strong>Versi {version.version_number} (#{version.id})</strong>
                              <StatusBadge status={version.status} customLabel={vQuality.label} toneOverride={vQuality.tone} />
                            </div>
                            <p className="ml-ops-list-meta">
                              {version.original_name} - {version.row_count ?? 0} baris - {formatDateTime(version.created_at)}
                            </p>
                          </div>

                          <div className="ml-ops-inline-actions">
                            <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => void onOpenPreview(version.id)}>
                              Preview
                            </button>
                            <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => void onOpenProfile(version.id)}>
                              Profil
                            </button>
                            <button type="button" className="ml-ops-btn ml-ops-btn-secondary" disabled={busy} onClick={() => void onValidateVersion(selectedDataset.id, version.id)}>
                              Validasi
                            </button>
                            <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={() => void onLoadValidation(version.id)}>
                              Laporan
                            </button>
                            {(version.status === 'validated' || version.status === 'approved') && !hasPii ? (
                              <button
                                type="button"
                                className="ml-ops-btn ml-ops-btn-secondary"
                                disabled={busy}
                                onClick={() =>
                                  void onRunPreprocess(
                                    selectedDataset.id,
                                    version.id,
                                    typeof selectedDataset.metadata?.target_slug === 'string'
                                      ? selectedDataset.metadata.target_slug
                                      : null,
                                  )
                                }
                              >
                                Preprocess
                              </button>
                            ) : null}
                            {version.status === 'validated' && !hasPii ? (
                              <button
                                type="button"
                                className="ml-ops-btn ml-ops-btn-primary"
                                disabled={busy}
                                onClick={() =>
                                  onOpenConfirmation({
                                    type: 'dataset-approve',
                                    datasetId: selectedDataset.id,
                                    versionId: version.id,
                                    label: `Setujui versi ${version.version_number} dari "${selectedDataset.title}" untuk training ML?`,
                                  })
                                }
                              >
                                <CheckCircle2 aria-hidden="true" />
                                <span>Setujui Dataset</span>
                              </button>
                            ) : null}
                            {version.status !== 'rejected' && version.status !== 'superseded' ? (
                              <button
                                type="button"
                                className="ml-ops-btn ml-ops-btn-danger"
                                disabled={busy}
                                onClick={() =>
                                  onOpenConfirmation({
                                    type: 'dataset-reject',
                                    datasetId: selectedDataset.id,
                                    versionId: version.id,
                                    label: `Tolak versi ${version.version_number} dari "${selectedDataset.title}" agar tidak dapat dipakai training?`,
                                    requiresReason: true,
                                  })
                                }
                              >
                                Tolak
                              </button>
                            ) : null}
                            {(version.status === 'validated' || version.status === 'approved') &&
                            canImportCategory(selectedDataset.category) &&
                            selectedDataset.metadata?.target_slug !== 'population_forecast' ? (
                              <button
                                type="button"
                                className="ml-ops-btn ml-ops-btn-secondary"
                                disabled={busy}
                                onClick={() =>
                                  onOpenConfirmation({
                                    type: 'import',
                                    datasetId: selectedDataset.id,
                                    versionId: version.id,
                                    label: `Impor versi ${version.version_number} dari "${selectedDataset.title}" ke tabel sektor?`,
                                  })
                                }
                              >
                                Import
                              </button>
                            ) : null}
                          </div>
                        </article>
                      );
                    })}
                  </div>
                </div>

                {/* Provenance & Quality Panel */}
                <DatasetProvenanceQualityPanel
                  dataset={selectedDataset}
                  version={activeVersion}
                  validation={selectedValidation}
                  busy={busy}
                  onSaveProvenance={onSaveProvenance}
                />

                {/* Selected Profile */}
                {selectedProfile ? <DatasetProfilePanel profile={selectedProfile} /> : null}

                {/* Preprocess Summary */}
                {preprocessReport ? (
                  <div className="ml-admin-subbox ml-admin-stack">
                    <div className="ml-admin-subbox-head">
                      <h3>Ringkasan Preprocessing Pra-Training (Versi #{preprocessReport.dataset_version_id})</h3>
                      <StatusBadge
                        status={preprocessReport.split_feasibility.ready_for_training ? 'passed' : 'failed'}
                        customLabel={preprocessReport.split_feasibility.ready_for_training ? 'Siap Training' : 'Baris Belum Mencukupi'}
                      />
                    </div>
                    <dl className="ml-admin-metadata">
                      <div><dt>Baris Input / Siap</dt><dd>{preprocessReport.rows_input} / {preprocessReport.rows_ready}</dd></div>
                      <div><dt>Estimasi Train / Eval</dt><dd>{preprocessReport.split_feasibility.estimated_train_rows} / {preprocessReport.split_feasibility.estimated_eval_rows}</dd></div>
                      <div><dt>Wilayah Ternormalisasi</dt><dd>{preprocessReport.region_codes_normalized_count}</dd></div>
                      <div><dt>Fitur Terpilih</dt><dd className="ml-admin-code">{preprocessReport.selected_features.join(', ') || 'Default'}</dd></div>
                    </dl>
                  </div>
                ) : null}

                {/* Expandable Technical Validation & Ranges */}
                {selectedValidation ? (
                  <details className="ml-ops-details" open={selectedValidation.status === 'failed'}>
                    <summary>
                      <span>
                        Detail Teknis Validasi (Versi #{selectedValidation.dataset_version_id}) -{' '}
                        {selectedValidation.status === 'passed' ? 'Lulus' : 'Ditolak Sistem'}
                      </span>
                    </summary>
                    <div className="ml-ops-details-body ml-ops-stack">
                      <dl className="ml-admin-metadata">
                        <div><dt>Baris Diperiksa</dt><dd>{selectedValidation.checked_rows}</dd></div>
                        <div><dt>Baris Valid</dt><dd>{selectedValidation.valid_rows}</dd></div>
                        <div><dt>Baris Bermasalah</dt><dd>{selectedValidation.invalid_rows}</dd></div>
                        <div><dt>Selesai Pada</dt><dd>{formatDateTime(selectedValidation.finished_at)}</dd></div>
                      </dl>
                      {selectedValidation.data_quality_report?.numeric_ranges &&
                      Object.keys(selectedValidation.data_quality_report.numeric_ranges).length > 0 ? (
                        <div>
                          <strong>Rentang Nilai Numerik:</strong>
                          <ul className="ml-admin-bullet-list">
                            {Object.entries(selectedValidation.data_quality_report.numeric_ranges).map(([col, stats]) => (
                              <li key={col}>
                                <code>{col}</code>: min {stats.min}, maks {stats.max}, rerata {stats.mean}
                              </li>
                            ))}
                          </ul>
                        </div>
                      ) : null}
                      {selectedValidation.warnings && selectedValidation.warnings.length > 0 ? (
                        <div>
                          <strong>Peringatan Kualitas:</strong>
                          <ul className="ml-admin-bullet-list">
                            {selectedValidation.warnings.map((w, idx) => <li key={idx}>{w}</li>)}
                          </ul>
                        </div>
                      ) : null}
                      {selectedValidation.anomalies && selectedValidation.anomalies.length > 0 ? (
                        <div>
                          <strong>Penyebab Penolakan / Anomali:</strong>
                          <ul className="ml-admin-bullet-list">
                            {selectedValidation.anomalies.map((anom, idx) => (
                              <li key={idx}>
                                {anom.type}: {anom.message || `${anom.count ?? 0} baris bermasalah`}
                              </li>
                            ))}
                          </ul>
                        </div>
                      ) : null}
                      {selectedValidation.recommendations && selectedValidation.recommendations.length > 0 ? (
                        <div>
                          <strong>Saran Perbaikan:</strong>
                          <ul className="ml-admin-bullet-list">
                            {selectedValidation.recommendations.map((rec, idx) => <li key={idx}>{rec}</li>)}
                          </ul>
                        </div>
                      ) : null}
                    </div>
                  </details>
                ) : null}

                {/* Preview Table */}
                {previewVersionId ? (
                  <div className="ml-ops-subpanel">
                    <h3 className="ml-ops-subpanel-title">Pratinjau Data Versi #{previewVersionId}</h3>
                    {preview && preview.rows.length > 0 ? (
                      <div className="ml-ops-table-wrap">
                        <table className="db-table">
                          <thead>
                            <tr>{preview.headers.map((h) => <th key={h}>{h}</th>)}</tr>
                          </thead>
                          <tbody>
                            {preview.rows.map((row, idx) => (
                              <tr key={idx}>
                                {preview.headers.map((h) => <td key={h}>{String(row[h] ?? '')}</td>)}
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    ) : (
                      <p className="ml-ops-muted">Tidak ada baris pratinjau yang tersedia untuk versi ini.</p>
                    )}
                  </div>
                ) : null}

                {/* Import History */}
                {datasetImports.length > 0 ? (
                  <details className="ml-ops-details">
                    <summary>Riwayat Impor ke Tabel Sektor ({datasetImports.length})</summary>
                    <div className="ml-ops-details-body">
                      <ul className="ml-admin-bullet-list">
                        {datasetImports.map((imp) => (
                          <li key={imp.id}>
                            Import #{imp.id} ({imp.target_table}): {imp.rows_imported} dari {imp.rows_read} baris berhasil ({imp.status})
                          </li>
                        ))}
                      </ul>
                    </div>
                  </details>
                ) : null}
              </div>
            </section>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}
