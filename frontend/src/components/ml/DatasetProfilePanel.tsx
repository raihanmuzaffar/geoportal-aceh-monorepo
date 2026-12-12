import type { DatasetProfile } from '../../services/mlAdminService';

function formatNum(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return '-';
  return value.toLocaleString('id-ID', { maximumFractionDigits: 4 });
}

export default function DatasetProfilePanel({ profile }: { profile: DatasetProfile }) {
  return (
    <div className="ml-admin-subbox ml-admin-stack" aria-label={`Profil statistik dataset versi #${profile.dataset_version_id}`}>
      <div className="ml-admin-subbox-head">
        <h3>Profil Statistik & Struktur Kolom (Versi #{profile.dataset_version_id})</h3>
        <span className="ml-admin-meta-line">
          {profile.total_rows} baris · {profile.column_count} kolom · duplikat {profile.duplicate_rows} · format {profile.format.toUpperCase()}
        </span>
      </div>

      {profile.pii_detected ? (
        <div className="ml-admin-alert" data-tone="danger">
          <span>
            PII terdeteksi pada kolom: {profile.flagged_pii_columns.join(', ')}. Sampel nilai disamarkan dan dataset ini tidak layak disetujui untuk training.
          </span>
        </div>
      ) : null}

      {profile.leakage_columns.length > 0 ? (
        <div className="ml-admin-alert" data-tone="danger">
          <span>
            Kolom data leakage terdeteksi: {profile.leakage_columns.join(', ')}. Hapus kolom dampak pasca-kejadian sebelum validasi target ini.
          </span>
        </div>
      ) : null}

      <div className="ml-admin-table-wrap">
        <table className="db-table">
          <thead>
            <tr>
              <th>Kolom</th>
              <th>Tipe</th>
              <th>Terisi / Missing</th>
              <th>Nilai Unik</th>
              <th>Statistik Deskriptif (Min / Median / Mean / Max / Std / Outlier IQR)</th>
              <th>Nilai Teratas (Tanpa PII)</th>
            </tr>
          </thead>
          <tbody>
            {profile.columns.map((col) => (
              <tr key={col.name}>
                <td className="ml-admin-code">
                  {col.name}
                  {col.pii_flagged ? ' [PII]' : ''}
                  {col.leakage_flagged ? ' [LEAKAGE]' : ''}
                </td>
                <td>{col.inferred_type}</td>
                <td className="ml-admin-num">
                  {col.non_null_count} / {col.missing_count} ({col.missing_pct}%)
                </td>
                <td className="ml-admin-num">{col.unique_count}</td>
                <td className="ml-admin-code">
                  {col.numeric_stats ? (
                    `${formatNum(col.numeric_stats.min)} / ${formatNum(col.numeric_stats.median)} / ${formatNum(col.numeric_stats.mean)} / ${formatNum(col.numeric_stats.max)} / ${formatNum(col.numeric_stats.std_dev)} / out=${col.numeric_stats.iqr_outlier_count}`
                  ) : '-'}
                </td>
                <td>
                  {col.top_values.map((item) => `${item.value} (${item.count})`).join(', ') || '-'}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}
