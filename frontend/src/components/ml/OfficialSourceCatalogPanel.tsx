import { useMemo, useState } from 'react';
import type {
  OfficialDataSourceEntry,
  OfficialDataSourceSummary,
} from '../../services/mlAdminService';

const VERIFICATION_STATUS_LABELS: Record<string, string> = {
  DISCOVERED: 'Discovered',
  URL_VERIFIED: 'URL Terverifikasi',
  METADATA_VERIFIED: 'Metadata Terverifikasi',
  DOWNLOAD_AVAILABLE: 'Unduhan Tersedia',
  LICENSE_VERIFIED: 'Lisensi Terverifikasi',
  DATA_ACQUIRED: 'Data Diakuisisi',
  DATA_VALIDATED: 'Data Tervalidasi',
  UNAVAILABLE: 'Tidak Tersedia',
  REQUIRES_MANUAL_ACCESS: 'Akses Manual Diperlukan',
};

function verificationTone(status: string): 'success' | 'warning' | 'danger' | 'neutral' {
  const s = status.toUpperCase();
  if (s === 'LICENSE_VERIFIED' || s === 'DATA_ACQUIRED' || s === 'DATA_VALIDATED') {
    return 'success';
  }
  if (s === 'UNAVAILABLE') {
    return 'danger';
  }
  if (s === 'DOWNLOAD_AVAILABLE' || s === 'METADATA_VERIFIED' || s === 'URL_VERIFIED' || s === 'REQUIRES_MANUAL_ACCESS') {
    return 'warning';
  }
  return 'neutral';
}

export default function OfficialSourceCatalogPanel({
  sources,
  summary,
  verificationStatuses,
  busy,
  onPrefillUpload,
  onAcquireSource,
}: {
  sources: OfficialDataSourceEntry[];
  summary: OfficialDataSourceSummary | null;
  verificationStatuses: string[];
  busy: boolean;
  onPrefillUpload: (source: OfficialDataSourceEntry) => void;
  onAcquireSource: (source: OfficialDataSourceEntry) => void;
}) {
  const [sectorFilter, setSectorFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [searchQuery, setSearchQuery] = useState('');

  const filteredSources = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return sources.filter((src) => {
      if (sectorFilter && src.sector !== sectorFilter) return false;
      if (statusFilter && src.verification_status !== statusFilter) return false;
      if (q) {
        const hay = `${src.agency_name} ${src.dataset_name} ${src.source_key} ${src.official_url}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }, [sources, sectorFilter, statusFilter, searchQuery]);

  return (
    <article className="db-panel ml-admin-detail-wide" aria-label="Katalog Sumber Data Resmi Lima Sektor">
      <div className="db-panel-head">
        <div>
          <h2 className="db-panel-title">Katalog Sumber Data Resmi Lima Sektor &amp; Akuisisi Terkendali</h2>
          <p className="ml-admin-meta-line">
            Daftar instansi resmi yang diverifikasi langsung. Hanya domain allowlist ({summary?.allowed_acquisition_hosts?.join(', ') || 'data.acehprov.go.id'}) berstatus unduhan &amp; lisensi terverifikasi yang dapat diakuisisi otomatis; portal manual ditandai terpisah.
          </p>
        </div>
        <div className="ml-admin-filter-bar">
          <label className="ml-admin-inline-filter">
            <span>Sektor</span>
            <select
              aria-label="Filter sektor sumber data resmi"
              value={sectorFilter}
              onChange={(event) => setSectorFilter(event.target.value)}
            >
              <option value="">Semua sektor</option>
              {['kependudukan', 'pendidikan', 'pertanian', 'kesehatan', 'kebencanaan'].map((item) => (
                <option key={item} value={item}>{item}</option>
              ))}
            </select>
          </label>
          <label className="ml-admin-inline-filter">
            <span>Status Verifikasi</span>
            <select
              aria-label="Filter status verifikasi sumber"
              value={statusFilter}
              onChange={(event) => setStatusFilter(event.target.value)}
            >
              <option value="">Semua status</option>
              {(verificationStatuses.length > 0
                ? verificationStatuses
                : Object.keys(VERIFICATION_STATUS_LABELS)
              ).map((st) => (
                <option key={st} value={st}>{VERIFICATION_STATUS_LABELS[st] ?? st}</option>
              ))}
            </select>
          </label>
          <label className="ml-admin-inline-filter">
            <span>Cari</span>
            <input
              type="search"
              aria-label="Cari instansi atau judul dataset resmi"
              value={searchQuery}
              onChange={(event) => setSearchQuery(event.target.value)}
              placeholder="BPS, BPBA, Disdik..."
            />
          </label>
        </div>
      </div>

      <div className="db-panel-body ml-admin-stack">
        {summary ? (
          <div className="ml-admin-kpi-grid" aria-label="Ringkasan status katalog sumber resmi">
            <div className="ml-admin-subbox">
              <strong>Total Katalog</strong>
              <p className="ml-admin-kpi-value">{summary.total_sources}</p>
            </div>
            <div className="ml-admin-subbox">
              <strong>Terverifikasi URL/Meta</strong>
              <p className="ml-admin-kpi-value">{summary.verified_sources}</p>
            </div>
            <div className="ml-admin-subbox">
              <strong>Siap Unduh &amp; Lisensi Jelas</strong>
              <p className="ml-admin-kpi-value">{summary.download_or_license_verified}</p>
            </div>
            <div className="ml-admin-subbox">
              <strong>Akses Manual / Terbatas</strong>
              <p className="ml-admin-kpi-value">{summary.requires_manual_access}</p>
            </div>
            <div className="ml-admin-subbox">
              <strong>Sudah Diakuisisi / Valid</strong>
              <p className="ml-admin-kpi-value">{summary.data_acquired_sources} / {summary.data_validated_sources}</p>
            </div>
          </div>
        ) : null}

        {filteredSources.length === 0 ? (
          <p className="ml-admin-state">
            {sources.length === 0
              ? 'Katalog sumber data resmi belum berhasil dimuat dari backend.'
              : 'Tidak ada sumber data resmi yang cocok dengan filter saat ini.'}
          </p>
        ) : (
          <div className="ml-admin-table-wrap">
            <table className="db-table">
              <thead>
                <tr>
                  <th scope="col">Instansi &amp; Dataset / Publikasi Resmi</th>
                  <th scope="col">Sektor &amp; Target</th>
                  <th scope="col">Periode / Wilayah / Format</th>
                  <th scope="col">Lisensi &amp; Keterbatasan</th>
                  <th scope="col">Status Verifikasi</th>
                  <th scope="col">Tindakan</th>
                </tr>
              </thead>
              <tbody>
                {filteredSources.map((src) => (
                  <tr key={src.source_key}>
                    <td>
                      <strong>{src.dataset_name}</strong>
                      <div className="ml-admin-meta-line">{src.agency_name}</div>
                      <div className="ml-admin-code">
                        <a href={src.official_url} target="_blank" rel="noopener noreferrer">
                          {src.official_url}
                        </a>
                      </div>
                      {src.provenance_notes ? (
                        <div className="ml-admin-meta-line">{src.provenance_notes}</div>
                      ) : null}
                    </td>
                    <td>
                      <div><strong>{src.sector}</strong></div>
                      <div className="ml-admin-code">{src.target_slugs.join(', ') || 'umum'}</div>
                      <div className="ml-admin-meta-line">{src.source_type}</div>
                    </td>
                    <td>
                      <div>{src.data_period || 'Belum tercatat'}</div>
                      <div className="ml-admin-meta-line">{src.geographic_coverage || src.administrative_level}</div>
                      <div className="ml-admin-code">{src.available_formats.join(', ') || '-'}</div>
                    </td>
                    <td>
                      <div>{src.license_info || 'Belum terverifikasi eksplisit'}</div>
                      {src.access_limitations ? (
                        <div className="ml-admin-meta-line">{src.access_limitations}</div>
                      ) : null}
                    </td>
                    <td>
                      <span className="db-status" data-tone={verificationTone(src.verification_status)}>
                        {VERIFICATION_STATUS_LABELS[src.verification_status] ?? src.verification_status}
                      </span>
                      {src.acquisitions_count ? (
                        <div className="ml-admin-meta-line">{src.acquisitions_count} kali diakuisisi</div>
                      ) : null}
                    </td>
                    <td>
                      <div className="ml-admin-actions">
                        <button
                          type="button"
                          className="db-btn"
                          onClick={() => onPrefillUpload(src)}
                          disabled={busy}
                        >
                          Pakai di Form Upload
                        </button>
                        {src.allowlisted_for_auto_acquisition ? (
                          <button
                            type="button"
                            className="db-btn"
                            data-variant="dark"
                            onClick={() => onAcquireSource(src)}
                            disabled={busy}
                          >
                            Akuisisi HTTPS Allowlist
                          </button>
                        ) : null}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </article>
  );
}
