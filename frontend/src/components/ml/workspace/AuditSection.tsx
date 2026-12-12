import { useMemo, useState } from 'react';
import { ChevronLeft, ChevronRight, Search } from 'lucide-react';
import type { AuditLog } from '../../../services/mlAdminService';
import StatusBadge from './StatusBadge';
import { WorkspaceEmptyState } from './WorkspaceStateNotice';
import {
  CANONICAL_SECTORS,
  CANONICAL_TARGETS,
  formatDateTime,
  sanitizeChangesForDisplay,
} from './mlWorkspaceConstants';

type Props = {
  auditLogs: AuditLog[];
  currentPage: number;
  totalPages: number;
  totalItems: number;
  onChangePage: (page: number) => void;
  actionFilter: string;
  onChangeActionFilter: (action: string) => void;
  onResetFilters: () => void;
};

const EVENT_LABELS: Array<{ prefix: string; label: string }> = [
  { prefix: '', label: 'Semua jenis aktivitas' },
  { prefix: 'dataset.', label: 'Dataset (unggah, validasi, approval, impor)' },
  { prefix: 'training.', label: 'Training (permintaan, eksekusi, retry, batal)' },
  { prefix: 'model.', label: 'Model & persetujuan (evaluasi, aktivasi, rollback)' },
  { prefix: 'prediction.', label: 'Prediksi terkelola' },
];

export default function AuditSection({
  auditLogs,
  currentPage,
  totalPages,
  totalItems,
  onChangePage,
  actionFilter,
  onChangeActionFilter,
  onResetFilters,
}: Props) {
  const [searchQuery, setSearchQuery] = useState('');
  const [actorFilter, setActorFilter] = useState('');
  const [sectorFilter, setSectorFilter] = useState('');
  const [targetFilter, setTargetFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [expandedId, setExpandedId] = useState<number | null>(null);

  const actorOptions = useMemo(() => {
    const names = new Set<string>();
    for (const log of auditLogs) {
      if (log.actor?.name) names.add(log.actor.name);
    }
    return Array.from(names).sort();
  }, [auditLogs]);

  const filteredLogs = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return auditLogs.filter((log) => {
      if (actorFilter && log.actor?.name !== actorFilter) return false;
      const serializedChanges = log.changes ? JSON.stringify(log.changes).toLowerCase() : '';
      if (sectorFilter && !serializedChanges.includes(sectorFilter)) return false;
      if (targetFilter && !serializedChanges.includes(targetFilter)) return false;

      const isFailure =
        log.action.includes('reject') ||
        log.action.includes('fail') ||
        serializedChanges.includes('"failed"') ||
        serializedChanges.includes('"rejected"');
      const resultStatus = isFailure ? 'ditolak' : 'berhasil';
      if (statusFilter && resultStatus !== statusFilter) return false;

      if (dateFrom) {
        const ts = Date.parse(log.created_at);
        const fromTs = Date.parse(`${dateFrom}T00:00:00`);
        if (Number.isFinite(ts) && Number.isFinite(fromTs) && ts < fromTs) return false;
      }
      if (dateTo) {
        const ts = Date.parse(log.created_at);
        const toTs = Date.parse(`${dateTo}T23:59:59`);
        if (Number.isFinite(ts) && Number.isFinite(toTs) && ts > toTs) return false;
      }

      if (q) {
        const hay = `${log.action} ${log.actor?.name ?? ''} ${log.auditable_type ?? ''} ${log.auditable_id ?? ''} ${serializedChanges}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }, [auditLogs, actorFilter, sectorFilter, targetFilter, statusFilter, dateFrom, dateTo, searchQuery]);

  const hasActiveFilter = Boolean(
    searchQuery ||
      actorFilter ||
      sectorFilter ||
      targetFilter ||
      statusFilter ||
      dateFrom ||
      dateTo ||
      actionFilter,
  );

  function handleResetAllFilters() {
    setSearchQuery('');
    setActorFilter('');
    setSectorFilter('');
    setTargetFilter('');
    setStatusFilter('');
    setDateFrom('');
    setDateTo('');
    onResetFilters();
  }

  return (
    <section className="ml-ops-panel" aria-labelledby="ml-audit-heading">
      <div className="ml-ops-panel-head">
        <div>
          <h2 id="ml-audit-heading" className="ml-ops-panel-title">
            Riwayat Aktivitas & Audit Tata Kelola ML
          </h2>
          <p className="ml-ops-panel-sub">
            Jejak peristiwa dataset, pelatihan, evaluasi, persetujuan, dan publikasi. Token, rahasia, dan info sensitif disaring secara otomatis.
          </p>
        </div>
        <div className="ml-ops-inline-actions">
          {hasActiveFilter ? (
            <button type="button" className="ml-ops-btn ml-ops-btn-secondary" onClick={handleResetAllFilters}>
              Reset Filter
            </button>
          ) : null}
          <span className="ml-ops-count-pill">
            {filteredLogs.length} tampil (halaman {currentPage}, total {totalItems})
          </span>
        </div>
      </div>

      <div className="ml-ops-panel-body ml-ops-stack">
        {/* Filters */}
        <div className="ml-ops-filter-grid">
          <label className="ml-ops-field">
            <span>Cari peristiwa atau entitas</span>
            <div className="ml-ops-search-wrap">
              <Search aria-hidden="true" className="ml-ops-search-icon" />
              <input
                type="search"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Cari aksi, ID, atau deskripsi..."
              />
            </div>
          </label>

          <label className="ml-ops-field">
            <span>Jenis Aktivitas</span>
            <select value={actionFilter} onChange={(e) => onChangeActionFilter(e.target.value)}>
              {EVENT_LABELS.map((opt) => (
                <option key={opt.prefix} value={opt.prefix}>{opt.label}</option>
              ))}
            </select>
          </label>

          <label className="ml-ops-field">
            <span>Aktor</span>
            <select value={actorFilter} onChange={(e) => setActorFilter(e.target.value)}>
              <option value="">Semua aktor</option>
              {actorOptions.map((name) => (
                <option key={name} value={name}>{name}</option>
              ))}
            </select>
          </label>

          <label className="ml-ops-field">
            <span>Sektor</span>
            <select value={sectorFilter} onChange={(e) => setSectorFilter(e.target.value)}>
              <option value="">Semua sektor</option>
              {CANONICAL_SECTORS.map((sec) => (
                <option key={sec.slug} value={sec.slug}>{sec.name}</option>
              ))}
            </select>
          </label>

          <label className="ml-ops-field">
            <span>Target Kanonik</span>
            <select value={targetFilter} onChange={(e) => setTargetFilter(e.target.value)}>
              <option value="">Semua target</option>
              {CANONICAL_TARGETS.map((tgt) => (
                <option key={tgt.slug} value={tgt.slug}>{tgt.name}</option>
              ))}
            </select>
          </label>

          <label className="ml-ops-field">
            <span>Hasil</span>
            <select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)}>
              <option value="">Semua hasil</option>
              <option value="berhasil">Tercatat / Berhasil</option>
              <option value="ditolak">Ditolak / Gagal</option>
            </select>
          </label>

          <label className="ml-ops-field">
            <span>Dari Tanggal</span>
            <input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
          </label>

          <label className="ml-ops-field">
            <span>Sampai Tanggal</span>
            <input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
          </label>
        </div>

        {filteredLogs.length === 0 ? (
          <WorkspaceEmptyState
            title="Tidak ada catatan audit yang cocok"
            description="Ubah filter pencarian, rentang tanggal, atau jenis aktivitas untuk melihat catatan lainnya."
          />
        ) : (
          <div className="ml-ops-table-wrap">
            <table className="db-table">
              <thead>
                <tr>
                  <th scope="col">Waktu</th>
                  <th scope="col">Aktor</th>
                  <th scope="col">Peristiwa</th>
                  <th scope="col">Sumber Daya</th>
                  <th scope="col">Hasil</th>
                  <th scope="col">Detail</th>
                </tr>
              </thead>
              <tbody>
                {filteredLogs.map((log) => {
                  const resourceName = (log.auditable_type || 'Entitas').split('\\').pop() || 'Entitas';
                  const sanitized = sanitizeChangesForDisplay(log.changes);
                  const isOpen = expandedId === log.id;
                  const serialized = JSON.stringify(sanitized).toLowerCase();
                  const isRejected =
                    log.action.includes('reject') ||
                    log.action.includes('fail') ||
                    serialized.includes('"failed"');

                  return (
                    <tr key={log.id}>
                      <td>{formatDateTime(log.created_at)}</td>
                      <td>
                        <div>{log.actor?.name || 'Sistem'}</div>
                        <div className="ml-ops-cell-sub">{log.actor?.role || 'otomatis'}</div>
                      </td>
                      <td className="ml-admin-code">{log.action}</td>
                      <td>
                        {resourceName} #{log.auditable_id ?? '-'}
                      </td>
                      <td>
                        <StatusBadge
                          status={isRejected ? 'failed' : 'passed'}
                          customLabel={isRejected ? 'Gagal / Ditolak' : 'Tercatat'}
                        />
                      </td>
                      <td>
                        {Object.keys(sanitized).length > 0 ? (
                          <div className="ml-ops-stack-sm">
                            <button
                              type="button"
                              className="ml-ops-btn ml-ops-btn-secondary"
                              onClick={() => setExpandedId(isOpen ? null : log.id)}
                              aria-expanded={isOpen}
                            >
                              {isOpen ? 'Tutup Detail' : 'Lihat Detail'}
                            </button>
                            {isOpen ? (
                              <dl className="ml-ops-audit-detail">
                                {Object.entries(sanitized).map(([k, v]) => (
                                  <div key={k}>
                                    <dt>{k}</dt>
                                    <dd className="ml-admin-code">{v}</dd>
                                  </div>
                                ))}
                              </dl>
                            ) : null}
                          </div>
                        ) : (
                          <span className="ml-ops-muted">Tidak ada detail tambahan</span>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}

        {totalPages > 1 ? (
          <div className="ml-ops-pagination">
            <span className="ml-ops-muted">
              Halaman {currentPage} dari {totalPages} ({totalItems} total log)
            </span>
            <div className="ml-ops-pagination-btns">
              <button
                type="button"
                className="ml-ops-btn ml-ops-btn-secondary"
                disabled={currentPage <= 1}
                onClick={() => onChangePage(currentPage - 1)}
              >
                <ChevronLeft aria-hidden="true" />
                <span>Sebelumnya</span>
              </button>
              <button
                type="button"
                className="ml-ops-btn ml-ops-btn-secondary"
                disabled={currentPage >= totalPages}
                onClick={() => onChangePage(currentPage + 1)}
              >
                <span>Berikutnya</span>
                <ChevronRight aria-hidden="true" />
              </button>
            </div>
          </div>
        ) : null}
      </div>
    </section>
  );
}
