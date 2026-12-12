import { useEffect, useState, type FormEvent } from 'react';
import type {
  Dataset,
  DatasetProvenanceRecord,
  DatasetValidation,
  DatasetVersion,
} from '../../services/mlAdminService';

const CLASS_OPTIONS = [
  { value: 'OFFICIAL', label: 'OFFICIAL (Data Statistik Resmi)' },
  { value: 'PUBLIC_SECONDARY', label: 'PUBLIC_SECONDARY (Data Publik Terbuka Sekunder)' },
  { value: 'INTERNAL_AGGREGATE', label: 'INTERNAL_AGGREGATE (Agregat Internal Terstruktur)' },
  { value: 'TEST_FIXTURE', label: 'TEST_FIXTURE (Fixture Uji Teknis / Bukan Resmi)' },
  { value: 'SIMULATED', label: 'SIMULATED (Data Simulasi Akademik)' },
];

function classificationTone(cls: string | undefined): 'success' | 'warning' | 'danger' | 'neutral' {
  const upper = (cls || '').toUpperCase();
  if (upper === 'OFFICIAL') return 'success';
  if (upper === 'TEST_FIXTURE' || upper === 'SIMULATED') return 'danger';
  if (upper === 'PUBLIC_SECONDARY') return 'warning';
  return 'neutral';
}

function qualityDimensionTone(status: string | undefined): 'success' | 'warning' | 'danger' | 'neutral' {
  const upper = (status || '').toUpperCase();
  if (upper === 'PASS') return 'success';
  if (upper === 'FAIL') return 'danger';
  if (upper === 'WARNING') return 'warning';
  return 'neutral';
}

export default function DatasetProvenanceQualityPanel({
  dataset,
  version,
  validation,
  busy,
  onSaveProvenance,
}: {
  dataset: Dataset;
  version: DatasetVersion | undefined;
  validation: DatasetValidation | null;
  busy: boolean;
  onSaveProvenance: (versionId: number, payload: Record<string, unknown>) => Promise<void>;
}) {
  const provenance: DatasetProvenanceRecord =
    version?.metadata?.provenance
    ?? version?.metadata?.dataset_contract?.provenance
    ?? {};

  const classification = provenance.dataset_classification
    ?? version?.metadata?.dataset_contract?.dataset_classification
    ?? 'INTERNAL_AGGREGATE';

  const [editing, setEditing] = useState(false);
  const [sourceAgency, setSourceAgency] = useState(provenance.source_agency ?? dataset.source ?? '');
  const [sourceDatasetName, setSourceDatasetName] = useState(provenance.source_dataset_name ?? dataset.title);
  const [sourceUrl, setSourceUrl] = useState(provenance.source_url ?? '');
  const [sourceLicense, setSourceLicense] = useState(provenance.source_license ?? '');
  const [sourceDocRef, setSourceDocRef] = useState(provenance.source_document_reference ?? '');
  const [geoCoverage, setGeoCoverage] = useState(provenance.geographic_coverage ?? dataset.region_scope ?? '');
  const [referencePeriod, setReferencePeriod] = useState(
    provenance.reference_period ?? (dataset.period_year ? String(dataset.period_year) : ''),
  );
  const [selectedClass, setSelectedClass] = useState(classification);

  useEffect(() => {
    setSourceAgency(provenance.source_agency ?? dataset.source ?? '');
    setSourceDatasetName(provenance.source_dataset_name ?? dataset.title);
    setSourceUrl(provenance.source_url ?? '');
    setSourceLicense(provenance.source_license ?? '');
    setSourceDocRef(provenance.source_document_reference ?? '');
    setGeoCoverage(provenance.geographic_coverage ?? dataset.region_scope ?? '');
    setReferencePeriod(provenance.reference_period ?? (dataset.period_year ? String(dataset.period_year) : ''));
    setSelectedClass(classification);
    setEditing(false);
  }, [
    dataset.id,
    version?.id,
    provenance.source_agency,
    provenance.source_dataset_name,
    provenance.source_url,
    provenance.source_license,
    provenance.source_document_reference,
    provenance.geographic_coverage,
    provenance.reference_period,
    classification,
    dataset.source,
    dataset.title,
    dataset.region_scope,
    dataset.period_year,
  ]);

  const dqr = validation?.data_quality_report ?? version?.metadata?.data_quality_report ?? null;
  const dimensions = dqr?.dimensions ? Object.values(dqr.dimensions) : [];
  const missingPctEntries = dqr?.missing_percentage_per_column
    ? Object.entries(dqr.missing_percentage_per_column)
    : [];

  async function submitProvenance(event: FormEvent) {
    event.preventDefault();
    if (!version) return;
    await onSaveProvenance(version.id, {
      source_agency: sourceAgency.trim() || null,
      source_dataset_name: sourceDatasetName.trim() || null,
      source_url: sourceUrl.trim() || null,
      source_license: sourceLicense.trim() || null,
      source_document_reference: sourceDocRef.trim() || null,
      geographic_coverage: geoCoverage.trim() || null,
      reference_period: referencePeriod.trim() || null,
      dataset_classification: selectedClass,
    });
    setEditing(false);
  }

  return (
    <div className="ml-admin-stack">
      <div className="ml-admin-subbox ml-admin-stack" aria-label="Tata Kelola Provenance Dataset">
        <div className="ml-admin-subbox-head">
          <div>
            <h3>Provenance &amp; Klasifikasi Dataset {version ? `(Versi v${version.version_number})` : ''}</h3>
            <p className="ml-admin-meta-line">
              Penelusuran asal sumber resmi, lisensi, periode referensi, serta pembedaan tegas terhadap data uji/simulasi.
            </p>
          </div>
          <div className="ml-admin-actions">
            <span className="db-status" data-tone={classificationTone(classification)}>
              {classification}
            </span>
            {version ? (
              <button type="button" className="db-btn" onClick={() => setEditing((v) => !v)} disabled={busy}>
                {editing ? 'Batal Edit Provenance' : 'Edit Provenance'}
              </button>
            ) : null}
          </div>
        </div>

        {(classification === 'TEST_FIXTURE' || classification === 'SIMULATED' || provenance.simulation_warning) ? (
          <div role="status" className="ml-admin-alert" data-tone="danger">
            <span>
              {provenance.simulation_warning
                || `Dataset diklasifikasikan sebagai ${classification} dan dilarang dipakai untuk publikasi publik resmi atau diklaim sebagai data statistik resmi Aceh.`}
            </span>
          </div>
        ) : null}

        {Array.isArray(provenance.provenance_missing_fields)
          && provenance.provenance_missing_fields.length > 0
          && classification !== 'TEST_FIXTURE'
          && classification !== 'SIMULATED' ? (
          <p className="ml-admin-meta-line">
            <strong>Field provenance resmi yang belum terisi:</strong>{' '}
            <span className="ml-admin-code">{provenance.provenance_missing_fields.join(', ')}</span>
          </p>
        ) : null}

        <dl className="ml-admin-metadata">
          <div><dt>Instansi sumber</dt><dd>{provenance.source_agency || dataset.source || 'Belum diisi'}</dd></div>
          <div><dt>Judul sumber resmi</dt><dd>{provenance.source_dataset_name || dataset.title}</dd></div>
          <div>
            <dt>URL sumber</dt>
            <dd className="ml-admin-code">
              {provenance.source_url ? (
                <a href={provenance.source_url} target="_blank" rel="noopener noreferrer">{provenance.source_url}</a>
              ) : 'Belum diisi'}
            </dd>
          </div>
          <div><dt>Lisensi / Dasar Hukum</dt><dd>{provenance.source_license || version?.metadata?.dataset_contract?.license_basis || 'Belum diisi'}</dd></div>
          <div><dt>Periode referensi</dt><dd>{provenance.reference_period || dataset.period_year || 'Belum diisi'}</dd></div>
          <div><dt>Cakupan &amp; Level</dt><dd>{provenance.geographic_coverage || dataset.region_scope || 'Belum diisi'} ({provenance.administrative_level || 'kabupaten_kota'})</dd></div>
          <div><dt>Metode akuisisi</dt><dd className="ml-admin-code">{provenance.acquisition_method || 'manual_upload'}</dd></div>
          <div><dt>Status verifikasi sumber</dt><dd>{provenance.verification_status || 'UNVERIFIED'}</dd></div>
          <div><dt>Tanggal terbit / akses</dt><dd>{provenance.source_publication_date || '-'} / {provenance.source_accessed_at ? provenance.source_accessed_at.slice(0, 10) : '-'}</dd></div>
          <div><dt>SHA-256 &amp; Berkas Asli</dt><dd className="ml-admin-code">{provenance.original_filename || version?.original_name || '-'} ({(provenance.file_checksum_sha256 || version?.checksum || '').slice(0, 16)}...)</dd></div>
        </dl>

        {editing && version ? (
          <form className="ml-admin-form" onSubmit={(e) => void submitProvenance(e)}>
            <label>Klasifikasi dataset
              <select value={selectedClass} onChange={(e) => setSelectedClass(e.target.value)}>
                {CLASS_OPTIONS.map((opt) => (
                  <option key={opt.value} value={opt.value}>{opt.label}</option>
                ))}
              </select>
            </label>
            <label>Instansi sumber (source_agency)
              <input value={sourceAgency} onChange={(e) => setSourceAgency(e.target.value)} />
            </label>
            <label>Nama publikasi/dataset sumber
              <input value={sourceDatasetName} onChange={(e) => setSourceDatasetName(e.target.value)} />
            </label>
            <label>URL resmi sumber (https://...)
              <input type="url" value={sourceUrl} onChange={(e) => setSourceUrl(e.target.value)} placeholder="https://data.acehprov.go.id/..." />
            </label>
            <label>Lisensi sumber (source_license)
              <input value={sourceLicense} onChange={(e) => setSourceLicense(e.target.value)} />
            </label>
            <label>Dokumen / referensi sumber
              <input value={sourceDocRef} onChange={(e) => setSourceDocRef(e.target.value)} />
            </label>
            <label>Periode referensi
              <input value={referencePeriod} onChange={(e) => setReferencePeriod(e.target.value)} placeholder="2018-2024" />
            </label>
            <label>Cakupan geografis
              <input value={geoCoverage} onChange={(e) => setGeoCoverage(e.target.value)} placeholder="23 Kabupaten/Kota Provinsi Aceh" />
            </label>
            <div className="ml-admin-actions">
              <button type="submit" className="db-btn" data-variant="dark" disabled={busy}>
                {busy ? 'Menyimpan...' : 'Simpan Metadata Provenance'}
              </button>
            </div>
          </form>
        ) : null}
      </div>

      {dqr && dimensions.length > 0 ? (
        <div className="ml-admin-subbox ml-admin-stack" aria-label="Evaluasi Delapan Dimensi Kualitas Data">
          <div className="ml-admin-subbox-head">
            <div>
              <h3>Penilaian Delapan Dimensi Kualitas Data Akademik</h3>
              <p className="ml-admin-meta-line">
                Menilai aspek struktural, kelengkapan, validitas, konsistensi, duplikasi, privasi/leakage, kualitas geografis Aceh, dan temporal tanpa penghapusan atau pengisian otomatis diam-diam.
              </p>
            </div>
            <span className="db-status" data-tone={qualityDimensionTone(dqr.overall_status)}>
              Overall: {dqr.overall_status || 'ASSESSED'}
            </span>
          </div>

          <div className="ml-admin-table-wrap">
            <table className="db-table">
              <thead>
                <tr>
                  <th scope="col">Dimensi Kualitas</th>
                  <th scope="col">Status</th>
                  <th scope="col">Alasan &amp; Bukti Objektif</th>
                </tr>
              </thead>
              <tbody>
                {dimensions.map((dim) => (
                  <tr key={dim.key}>
                    <td><strong>{dim.label}</strong></td>
                    <td>
                      <span className="db-status" data-tone={qualityDimensionTone(dim.status)}>
                        {dim.status}
                      </span>
                    </td>
                    <td>
                      <div>{dim.reason}</div>
                      {dim.evidence ? (
                        <div className="ml-admin-code">{JSON.stringify(dim.evidence)}</div>
                      ) : null}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {missingPctEntries.length > 0 ? (
            <div className="ml-admin-meta-block">
              <strong>Persentase Nilai Kosong per Kolom:</strong>{' '}
              <span className="ml-admin-code">
                {missingPctEntries.map(([col, pct]) => `${col}: ${pct}%`).join(' | ')}
              </span>
            </div>
          ) : null}

          {dqr.master_region_cross_check ? (
            <p className="ml-admin-meta-line">
              <strong>Validasi Geografis Wilayah Aceh:</strong> {dqr.region_code_summary?.unique_canonical_regions ?? 0} dari 23 kabupaten/kota terdeteksi
              {dqr.master_region_cross_check.checked
                ? ` (master regencies: ${dqr.master_region_cross_check.master_count ?? 23}, unmatched: ${dqr.master_region_cross_check.unmatched_in_master?.length ?? 0})`
                : ' (crosswalk BPS/Kemendagri terverifikasi)'}
              .
            </p>
          ) : null}

          {(dqr.stale_year_pairs?.length || dqr.scale_jump_warnings?.length || dqr.name_prefix_variants?.length) ? (
            <div className="ml-admin-meta-block">
              <strong>Temuan Konsistensi &amp; Temporal Tambahan:</strong>
              <ul className="ml-admin-bullet-list">
                {dqr.stale_year_pairs && dqr.stale_year_pairs.length > 0 ? (
                  <li>Nilai identik lintas tahun berurutan pada {dqr.stale_year_pairs.length} pasangan wilayah-tahun.</li>
                ) : null}
                {dqr.scale_jump_warnings && dqr.scale_jump_warnings.length > 0 ? (
                  <li>Lonjakan skala &gt;= 8x antar tahun pada {dqr.scale_jump_warnings.length} titik observasi (periksa konsistensi satuan).</li>
                ) : null}
                {dqr.name_prefix_variants && dqr.name_prefix_variants.length > 0 ? (
                  <li>Variasi singkatan awalan wilayah ditemukan: {dqr.name_prefix_variants.slice(0, 5).join(', ')}.</li>
                ) : null}
              </ul>
            </div>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}
