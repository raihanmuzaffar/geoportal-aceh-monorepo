import { Download } from 'lucide-react';
import type { DatasetTemplateSpec } from '../../services/mlAdminService';

type Props = {
  templates: DatasetTemplateSpec[];
  selectedTargetSlug: string;
  onSelectTarget: (targetSlug: string, sectorSlug: string) => void;
  onDownloadTemplate: (targetSlug: string, format: 'csv' | 'xlsx') => void;
  busy?: boolean;
};

export default function DatasetTemplateGuidePanel({
  templates,
  selectedTargetSlug,
  onSelectTarget,
  onDownloadTemplate,
  busy = false,
}: Props) {
  const active = templates.find((t) => t.target_slug === selectedTargetSlug) ?? templates[0] ?? null;

  if (!active) {
    return (
      <article className="db-panel ml-admin-detail-wide">
        <div className="db-panel-head">
          <h2 className="db-panel-title">Persyaratan Dataset & Unduh Template Target</h2>
        </div>
        <div className="db-panel-body">
          <p className="ml-admin-state">Katalog template dataset belum tersedia dari API Laravel.</p>
        </div>
      </article>
    );
  }

  return (
    <article className="db-panel ml-admin-detail-wide" aria-label="Persyaratan Dataset dan Template Target ML">
      <div className="db-panel-head">
        <div>
          <h2 className="db-panel-title">Persyaratan Skema & Template Dataset Resmi</h2>
          <p className="ml-admin-meta-line">
            Pilih target ML untuk melihat daftar kolom wajib, tipe data, satuan, larangan PII/leakage, dan mengunduh template CSV atau XLSX.
          </p>
        </div>
        <div className="ml-admin-actions">
          <label className="ml-admin-inline-filter">
            <span>Target ML</span>
            <select
              aria-label="Pilih target ML untuk template dataset"
              value={active.target_slug}
              onChange={(event) => {
                const chosen = templates.find((item) => item.target_slug === event.target.value);
                if (chosen) {
                  onSelectTarget(chosen.target_slug, chosen.sector);
                }
              }}
            >
              {templates.map((item) => (
                <option key={item.target_slug} value={item.target_slug}>
                  {item.sector} / {item.target_name} ({item.algorithms.join(', ')})
                </option>
              ))}
            </select>
          </label>
          <button
            type="button"
            className="db-btn"
            disabled={busy}
            onClick={() => onDownloadTemplate(active.target_slug, 'csv')}
          >
            <Download aria-hidden="true" size={14} /> Unduh Template CSV
          </button>
          <button
            type="button"
            className="db-btn"
            data-variant="dark"
            disabled={busy}
            onClick={() => onDownloadTemplate(active.target_slug, 'xlsx')}
          >
            <Download aria-hidden="true" size={14} /> Unduh Template XLSX
          </button>
        </div>
      </div>

      <div className="db-panel-body ml-admin-stack">
        <div className="ml-admin-alert" data-tone="warning">
          <span>{active.format_example_notice}</span>
        </div>

        <dl className="ml-admin-metadata">
          <div><dt>Sektor</dt><dd>{active.sector_name} ({active.sector})</dd></div>
          <div><dt>Target / Algoritma</dt><dd>{active.target_slug} · {active.algorithms.join(', ')}</dd></div>
          <div><dt>Minimum baris</dt><dd>{active.min_rows} observasi</dd></div>
          <div><dt>Format diizinkan</dt><dd>{active.supported_formats.join(', ').toUpperCase()} (maks {(active.max_upload_bytes / (1024 * 1024)).toFixed(0)} MB)</dd></div>
        </dl>

        <div className="ml-admin-grid">
          <div className="ml-admin-subbox">
            <h3 className="ml-admin-subheading">Aturan Validasi Otomatis Target</h3>
            <ul className="ml-admin-bullet-list">
              {active.validation_rules.map((rule, idx) => (
                <li key={idx}>{rule}</li>
              ))}
              {active.forbidden_leakage_columns.length > 0 ? (
                <li>Kolom leakage diblokir: {active.forbidden_leakage_columns.join(', ')}</li>
              ) : null}
            </ul>
          </div>
          <div className="ml-admin-subbox">
            <h3 className="ml-admin-subheading">Ringkasan Kolom Skema</h3>
            <ul className="ml-admin-bullet-list">
              <li><strong>Kolom wajib:</strong> {active.required_columns.join(', ')}</li>
              {active.target_columns_any_of.length > 0 ? (
                <li><strong>Kolom target (pilih minimal 1):</strong> {active.target_columns_any_of.join(', ')}</li>
              ) : null}
              {active.at_least_one_feature_column.length > 0 ? (
                <li><strong>Indikator fitur (minimal 1 lengkap):</strong> {active.at_least_one_feature_column.join(', ')}</li>
              ) : null}
              {active.optional_columns.length > 0 ? (
                <li><strong>Kolom opsional / fitur lanjutan:</strong> {active.optional_columns.join(', ')}</li>
              ) : null}
            </ul>
          </div>
        </div>

        <div className="ml-admin-table-wrap">
          <table className="db-table">
            <thead>
              <tr>
                <th>Nama Kolom</th>
                <th>Status</th>
                <th>Peran</th>
                <th>Tipe</th>
                <th>Satuan</th>
                <th>Aturan</th>
                <th>Contoh Format Template</th>
              </tr>
            </thead>
            <tbody>
              {active.column_specs.map((col) => {
                const sampleVal = active.format_example_rows[0]?.[col.name];
                return (
                  <tr key={col.name}>
                    <td className="ml-admin-code">{col.name}</td>
                    <td>{col.required ? 'Wajib' : 'Opsional'}</td>
                    <td>{col.role}</td>
                    <td className="ml-admin-code">{col.dtype}</td>
                    <td>{col.unit || '-'}</td>
                    <td>{col.validation_rule}</td>
                    <td className="ml-admin-code">{sampleVal !== undefined && sampleVal !== null ? String(sampleVal) : '-'}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      </div>
    </article>
  );
}
