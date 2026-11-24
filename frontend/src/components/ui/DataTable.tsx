import { useEffect, useMemo, useState, type ReactNode } from 'react';
import {
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  ChevronUp,
  ChevronsUpDown,
  Database,
  Eye,
  Info,
  Pencil,
  Search,
  Trash2,
} from 'lucide-react';

export type Column<T> = {
  key: string;
  header: string;
  sortable?: boolean;
  render?: (item: T) => ReactNode;
};

type DataTableProps<T> = {
  data: T[];
  columns: Column<T>[];
  isLoading?: boolean;
  title?: string;
  searchPlaceholder?: string;
  pageSize?: number;
  emptyTitle?: string;
  emptyDescription?: string;
  onView?: (item: T) => void;
  onEdit?: (item: T) => void;
  onDelete?: (item: T) => void;
};

const read = (item: object, key: string) => (item as Record<string, unknown>)[key];

function compare(a: unknown, b: unknown) {
  if (typeof a === 'number' && typeof b === 'number') return a - b;
  return String(a ?? '').localeCompare(String(b ?? ''), 'id', { numeric: true });
}

export default function DataTable<T extends object>({
  data,
  columns,
  isLoading = false,
  title = 'Daftar data',
  searchPlaceholder = 'Cari data...',
  pageSize = 10,
  emptyTitle = 'Belum ada data tercatat',
  emptyDescription = 'Belum ada data geospasial yang tersimpan di sistem untuk kategori ini.',
  onView,
  onEdit,
  onDelete,
}: DataTableProps<T>) {
  const [query, setQuery] = useState('');
  const [sort, setSort] = useState<{ key: string; dir: 'asc' | 'desc' } | null>(null);
  const [page, setPage] = useState(1);

  const hasActions = Boolean(onView || onEdit || onDelete);

  const rows = useMemo(() => {
    const needle = query.trim().toLowerCase();
    const filtered = needle
      ? data.filter((item) => columns.some((column) => String(read(item, column.key) ?? '').toLowerCase().includes(needle)))
      : data;
    if (!sort) return filtered;
    const dir = sort.dir === 'asc' ? 1 : -1;
    return [...filtered].sort((a, b) => compare(read(a, sort.key), read(b, sort.key)) * dir);
  }, [data, columns, query, sort]);

  useEffect(() => {
    setPage(1);
  }, [query, sort, data.length]);

  const pageCount = Math.max(1, Math.ceil(rows.length / pageSize));
  const current = Math.min(page, pageCount);
  const start = (current - 1) * pageSize;
  const visible = rows.slice(start, start + pageSize);
  const colSpan = columns.length + 1 + (hasActions ? 1 : 0);
  const firstLoad = isLoading && data.length === 0;

  const toggleSort = (key: string) =>
    setSort((previous) => (previous?.key === key ? { key, dir: previous.dir === 'asc' ? 'desc' : 'asc' } : { key, dir: 'asc' }));

  return (
    <section className="db-panel" aria-label={title}>
      <div className="db-panel-head">
        <h2 className="db-panel-title">
          {title}
          <span className="db-info" title="Klik judul kolom untuk mengurutkan." aria-label="Klik judul kolom untuk mengurutkan." role="img">
            <Info aria-hidden="true" />
          </span>
        </h2>
        <div className="db-tools">
          <label className="db-search">
            <Search aria-hidden="true" />
            <input type="search" value={query} onChange={(event) => setQuery(event.target.value)} placeholder={searchPlaceholder} aria-label={searchPlaceholder} />
          </label>
          <span className="db-count">Total: <strong>{rows.length}</strong> data</span>
        </div>
      </div>

      <div className="db-table-card">
        <div className="db-scroll">
          <table className="db-table">
            <thead>
              <tr>
                <th scope="col">No</th>
                {columns.map((column) => {
                  const active = sort?.key === column.key;
                  const Icon = !active ? ChevronsUpDown : sort?.dir === 'asc' ? ChevronUp : ChevronDown;
                  return (
                    <th key={column.key} scope="col" aria-sort={active ? (sort?.dir === 'asc' ? 'ascending' : 'descending') : undefined}>
                      {column.sortable ? (
                        <button type="button" onClick={() => toggleSort(column.key)}>
                          {column.header}
                          <Icon aria-hidden="true" />
                        </button>
                      ) : (
                        column.header
                      )}
                    </th>
                  );
                })}
                {hasActions ? <th scope="col">Aksi</th> : null}
              </tr>
            </thead>
            <tbody>
              {firstLoad
                ? Array.from({ length: Math.min(pageSize, 5) }, (_, row) => (
                    <tr key={row} aria-hidden="true">
                      <td colSpan={colSpan}><span className="db-skel" style={{ width: `${70 - row * 6}%` }} /></td>
                    </tr>
                  ))
                : visible.map((item, index) => (
                    <tr key={start + index}>
                      <td className="db-muted">#{String(start + index + 1).padStart(2, '0')}</td>
                      {columns.map((column) => (
                        <td key={column.key}>{column.render ? column.render(item) : String(read(item, column.key) ?? '')}</td>
                      ))}
                      {hasActions ? (
                        <td>
                          <div className="db-actions">
                            {onView ? (
                              <button type="button" className="db-icon-btn" onClick={() => onView(item)} aria-label="Lihat rincian"><Eye aria-hidden="true" /></button>
                            ) : null}
                            {onEdit ? (
                              <button type="button" className="db-icon-btn" onClick={() => onEdit(item)} aria-label="Ubah data"><Pencil aria-hidden="true" /></button>
                            ) : null}
                            {onDelete ? (
                              <button type="button" className="db-icon-btn" data-tone="danger" onClick={() => onDelete(item)} aria-label="Hapus data"><Trash2 aria-hidden="true" /></button>
                            ) : null}
                          </div>
                        </td>
                      ) : null}
                    </tr>
                  ))}
            </tbody>
          </table>

          {!firstLoad && rows.length === 0 ? (
            <div className="db-empty-state">
              <span className="db-empty-icon" aria-hidden="true"><Database /></span>
              <p className="db-empty-title">{data.length === 0 ? emptyTitle : 'Tidak ada data yang cocok'}</p>
              <p className="db-empty-text">{data.length === 0 ? emptyDescription : 'Coba kata kunci lain pada kolom pencarian.'}</p>
            </div>
          ) : null}
        </div>

        {rows.length > 0 ? (
          <div className="db-pager">
            <p>Menampilkan {start + 1}–{Math.min(start + pageSize, rows.length)} dari {rows.length}</p>
            <div>
              <button type="button" className="db-icon-btn" onClick={() => setPage(current - 1)} disabled={current === 1} aria-label="Halaman sebelumnya"><ChevronLeft aria-hidden="true" /></button>
              <span>{current} / {pageCount}</span>
              <button type="button" className="db-icon-btn" onClick={() => setPage(current + 1)} disabled={current === pageCount} aria-label="Halaman berikutnya"><ChevronRight aria-hidden="true" /></button>
            </div>
          </div>
        ) : null}
      </div>
    </section>
  );
}