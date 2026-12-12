import { useCallback, useEffect, useMemo, useState } from 'react';
import { Plus, RefreshCw, ShieldCheck } from 'lucide-react';
import Modal from '../ui/Modal';
import {
  mlAdminService,
  type EvaluationGateReport,
  type MlModel,
  type MlPublicationRecord,
} from '../../services/mlAdminService';
import { sanitizeErrorMessage } from '../../utils/formatters';

import { statusLabel } from './workspace/mlWorkspaceConstants';

type GovernanceAction =
  | { type: 'submit'; pub: MlPublicationRecord; title: string; requiresReason: boolean }
  | { type: 'approve'; pub: MlPublicationRecord; title: string; requiresReason: boolean }
  | { type: 'publish'; pub: MlPublicationRecord; title: string; requiresReason: boolean }
  | { type: 'internal-only'; pub: MlPublicationRecord; title: string; requiresReason: true }
  | { type: 'suppress'; pub: MlPublicationRecord; title: string; requiresReason: true }
  | { type: 'reject'; pub: MlPublicationRecord; title: string; requiresReason: true };

const PUB_STATUS_TONE: Record<string, 'success' | 'warning' | 'danger' | 'neutral'> = {
  PUBLISHED: 'success',
  APPROVED_PENDING_PUBLICATION: 'warning',
  INTERNAL_ONLY: 'neutral',
  SUPPRESSED: 'danger',
  NOT_PUBLISHABLE: 'danger',
};

const PUB_PAGE_SIZE = 8;

function formatIso(value: string | null | undefined): string {
  if (!value) return 'Belum tersedia';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return value;
  return d.toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' });
}

export default function PublicationGovernancePanel() {
  const [items, setItems] = useState<MlPublicationRecord[]>([]);
  const [selectedDetail, setSelectedDetail] = useState<MlPublicationRecord | null>(null);
  const [eligibilityReport, setEligibilityReport] = useState<EvaluationGateReport | null>(null);

  const [sectorFilter, setSectorFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [searchQuery, setSearchQuery] = useState('');
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [modalError, setModalError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const [pendingAction, setPendingAction] = useState<GovernanceAction | null>(null);
  const [reason, setReason] = useState('');
  const [publishScope, setPublishScope] = useState('public_all');

  const [createOpen, setCreateOpen] = useState(false);
  const [activeVersions, setActiveVersions] = useState<Array<{ id: number; label: string; sector: string; target: string }>>([]);
  const [draftModelVersionId, setDraftModelVersionId] = useState('');
  const [draftTitle, setDraftTitle] = useState('');
  const [draftSummary, setDraftSummary] = useState('');
  const [draftPeriod, setDraftPeriod] = useState(String(new Date().getFullYear()));
  const [draftSource, setDraftSource] = useState('');
  const [draftLimitations, setDraftLimitations] = useState('');
  const [draftError, setDraftError] = useState<string | null>(null);

  const loadPublications = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [list, modelsList] = await Promise.all([
        mlAdminService.publications({
          sector: sectorFilter || undefined,
          status: statusFilter || undefined,
        }),
        mlAdminService.models().catch(() => [] as MlModel[]),
      ]);
      setItems(list);
      const versions: Array<{ id: number; label: string; sector: string; target: string }> = [];
      for (const m of modelsList) {
        for (const v of m.versions ?? []) {
          if (v.is_active || v.status === 'active') {
            versions.push({
              id: v.id,
              label: `${m.sector} / ${m.target} (${v.version})`,
              sector: m.sector,
              target: m.target,
            });
          }
        }
      }
      setActiveVersions(versions);
    } catch (caught) {
      setError(sanitizeErrorMessage(caught, 'Daftar tata kelola publikasi ML gagal dimuat.'));
    } finally {
      setLoading(false);
    }
  }, [sectorFilter, statusFilter]);

  async function handleCreateDraft() {
    if (!draftModelVersionId || !draftTitle.trim() || !draftSummary.trim() || !draftPeriod.trim() || !draftSource.trim()) {
      setDraftError('Model version aktif, judul, ringkasan, periode data, dan sumber data wajib diisi.');
      return;
    }
    setBusy(true);
    setDraftError(null);
    try {
      await mlAdminService.createPublication({
        model_version_id: Number(draftModelVersionId),
        title: draftTitle.trim(),
        summary: draftSummary.trim(),
        data_period: draftPeriod.trim(),
        data_source: draftSource.trim(),
        methodology: 'Sesuai metadata model aktif terverifikasi pada Model Registry.',
        limitations:
          draftLimitations.trim() ||
          'Hasil analisis bersifat agregat dan bukan peringatan resmi otoritas.',
      });
      setCreateOpen(false);
      setDraftTitle('');
      setDraftSummary('');
      setDraftSource('');
      setDraftLimitations('');
      setNotice('Draf publikasi berhasil dibuat. Lakukan pemeriksaan kelayakan sebelum mengajukan persetujuan.');
      await loadPublications();
    } catch (caught) {
      setDraftError(sanitizeErrorMessage(caught, 'Gagal membuat draf publikasi ML.'));
    } finally {
      setBusy(false);
    }
  }

  useEffect(() => {
    void loadPublications();
  }, [loadPublications]);

  const counts = useMemo(() => {
    const out = { total: items.length, published: 0, approvedPending: 0, internalOnly: 0, blocked: 0 };
    for (const item of items) {
      if (item.publication_status === 'PUBLISHED') out.published += 1;
      else if (item.publication_status === 'APPROVED_PENDING_PUBLICATION') out.approvedPending += 1;
      else if (item.publication_status === 'INTERNAL_ONLY') out.internalOnly += 1;
      else out.blocked += 1;
    }
    return out;
  }, [items]);

  const filteredItems = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return items;
    return items.filter((item) => {
      const hay = `${item.id} ${item.title} ${item.sector_name} ${item.target} ${item.publication_uuid} ${item.model_version ?? ''}`.toLowerCase();
      return hay.includes(q);
    });
  }, [items, searchQuery]);

  const totalPages = Math.max(1, Math.ceil(filteredItems.length / PUB_PAGE_SIZE));
  const safePage = Math.min(page, totalPages);
  const pagedItems = filteredItems.slice((safePage - 1) * PUB_PAGE_SIZE, safePage * PUB_PAGE_SIZE);

  function openActionModal(action: GovernanceAction) {
    setModalError(null);
    setReason('');
    setPendingAction(action);
  }

  async function inspectPublication(pub: MlPublicationRecord) {
    setBusy(true);
    setError(null);
    try {
      const [detail, elig] = await Promise.all([
        mlAdminService.publicationDetail(pub.id),
        mlAdminService.publicationEligibility(pub.id),
      ]);
      setSelectedDetail(detail);
      setEligibilityReport(elig.report);
      setNotice(`Evaluasi kelayakan #${pub.id}: ${elig.report.passed_checks}/${elig.report.total_checks} butir lolos.`);
    } catch (caught) {
      setError(sanitizeErrorMessage(caught, 'Gagal memeriksa kelayakan publikasi.'));
    } finally {
      setBusy(false);
    }
  }

  async function executeGovernanceAction() {
    if (!pendingAction || busy) return;
    const trimmed = reason.trim();
    if (pendingAction.requiresReason && trimmed.length < 3) {
      setModalError('Alasan tata kelola minimal 3 karakter wajib diisi.');
      return;
    }

    setBusy(true);
    setModalError(null);
    setError(null);
    setNotice(null);
    try {
      const id = pendingAction.pub.id;
      if (pendingAction.type === 'submit') {
        await mlAdminService.submitPublication(id, trimmed || undefined);
        setNotice(`Publikasi #${id} diajukan untuk persetujuan reviewer terpisah.`);
      } else if (pendingAction.type === 'approve') {
        await mlAdminService.approvePublication(id, trimmed || undefined);
        setNotice(`Publikasi #${id} disetujui (APPROVED_PENDING_PUBLICATION), siap rilis eksplisit.`);
      } else if (pendingAction.type === 'publish') {
        await mlAdminService.publishPublication(id, trimmed || undefined, publishScope);
        setNotice(`Publikasi #${id} berhasil dirilis ke publik (PUBLISHED, scope ${publishScope}).`);
      } else if (pendingAction.type === 'internal-only') {
        await mlAdminService.markPublicationInternalOnly(id, trimmed);
        setNotice(`Publikasi #${id} dikembalikan ke status INTERNAL_ONLY.`);
      } else if (pendingAction.type === 'suppress') {
        await mlAdminService.suppressPublication(id, trimmed);
        setNotice(`Publikasi #${id} disuppress dari tampilan publik.`);
      } else if (pendingAction.type === 'reject') {
        await mlAdminService.rejectPublication(id, trimmed);
        setNotice(`Pengajuan publikasi #${id} ditolak dan dicatat ke audit log.`);
      }

      setPendingAction(null);
      setModalError(null);
      setReason('');
      await loadPublications();
    } catch (caught) {
      setModalError(sanitizeErrorMessage(caught, 'Aksi tata kelola publikasi ditolak oleh server.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="ml-admin-section ml-admin-stack" aria-labelledby="pub-gov-heading">
      <div className="db-panel">
        <div className="db-panel-head">
          <div>
            <h2 id="pub-gov-heading" className="db-panel-title">
              Publication Governance (Terpisah dari Aktivasi Model)
            </h2>
            <p className="mt-1 text-xs text-ink-2">
              Model berstatus active pada Model Registry tidak otomatis dipublikasikan. Hanya status PUBLISHED yang tampil pada Public Home, Public Analytics, dan WebGIS.
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <button
              type="button"
              className="db-btn db-btn-primary"
              onClick={() => {
                setDraftError(null);
                if (!draftModelVersionId && activeVersions.length > 0) {
                  setDraftModelVersionId(String(activeVersions[0].id));
                }
                setCreateOpen(true);
              }}
              disabled={busy}
            >
              <Plus aria-hidden="true" />
              <span>Buat Draf Publikasi</span>
            </button>
            <button type="button" className="db-btn" onClick={() => void loadPublications()} disabled={loading || busy}>
              <RefreshCw aria-hidden="true" className={loading ? 'is-spinning' : ''} />
              <span>Segarkan</span>
            </button>
          </div>
        </div>

        <div className="db-panel-body ml-admin-stack">
          <div className="ml-admin-kpi-grid" aria-label="Ringkasan status publikasi ML">
            <article className="db-panel">
              <div className="db-panel-head"><h3 className="db-panel-title">Total Kandidat Publikasi</h3></div>
              <div className="db-panel-body ml-admin-kpi-body">
                <p className="ml-admin-kpi-value">{counts.total}</p>
                <p className="ml-admin-kpi-note">{counts.published} berstatus PUBLISHED</p>
              </div>
            </article>
            <article className="db-panel">
              <div className="db-panel-head"><h3 className="db-panel-title">Menunggu Rilis</h3></div>
              <div className="db-panel-body ml-admin-kpi-body">
                <p className="ml-admin-kpi-value">{counts.approvedPending}</p>
                <p className="ml-admin-kpi-note">Status APPROVED_PENDING_PUBLICATION</p>
              </div>
            </article>
            <article className="db-panel">
              <div className="db-panel-head"><h3 className="db-panel-title">Internal Only</h3></div>
              <div className="db-panel-body ml-admin-kpi-body">
                <p className="ml-admin-kpi-value">{counts.internalOnly}</p>
                <p className="ml-admin-kpi-note">Hanya akses internal otorisasi</p>
              </div>
            </article>
            <article className="db-panel">
              <div className="db-panel-head"><h3 className="db-panel-title">Suppressed / Blocked</h3></div>
              <div className="db-panel-body ml-admin-kpi-body">
                <p className="ml-admin-kpi-value">{counts.blocked}</p>
                <p className="ml-admin-kpi-note">SUPPRESSED atau NOT_PUBLISHABLE</p>
              </div>
            </article>
          </div>

          {error ? (
            <div role="alert" className="ml-admin-alert" data-tone="danger">
              <span>{error}</span>
            </div>
          ) : null}
          {notice ? (
            <div role="status" className="ml-admin-alert" data-tone="success">
              <ShieldCheck aria-hidden="true" />
              <span>{notice}</span>
            </div>
          ) : null}

          <div className="flex flex-wrap items-center gap-3">
            <label className="ml-admin-inline-filter">
              <span>Cari</span>
              <input
                type="search"
                value={searchQuery}
                onChange={(e) => {
                  setSearchQuery(e.target.value);
                  setPage(1);
                }}
                placeholder="Judul, UUID, target..."
              />
            </label>
            <label className="ml-admin-inline-filter">
              <span>Sektor</span>
              <select
                value={sectorFilter}
                onChange={(e) => {
                  setSectorFilter(e.target.value);
                  setPage(1);
                }}
              >
                <option value="">Semua sektor</option>
                <option value="kependudukan">Kependudukan</option>
                <option value="pendidikan">Pendidikan</option>
                <option value="pertanian">Pertanian</option>
                <option value="kesehatan">Kesehatan</option>
                <option value="kebencanaan">Kebencanaan</option>
              </select>
            </label>
            <label className="ml-admin-inline-filter">
              <span>Status Publikasi</span>
              <select
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setPage(1);
                }}
              >
                <option value="">Semua status</option>
                <option value="INTERNAL_ONLY">Hanya Internal (INTERNAL_ONLY)</option>
                <option value="APPROVED_PENDING_PUBLICATION">Menunggu Rilis (APPROVED_PENDING_PUBLICATION)</option>
                <option value="PUBLISHED">Telah Dipublikasikan (PUBLISHED)</option>
                <option value="SUPPRESSED">Disuppress (SUPPRESSED)</option>
                <option value="NOT_PUBLISHABLE">Belum Dapat Dipublikasikan (NOT_PUBLISHABLE)</option>
              </select>
            </label>
            {searchQuery || sectorFilter || statusFilter ? (
              <button
                type="button"
                className="db-btn"
                onClick={() => {
                  setSearchQuery('');
                  setSectorFilter('');
                  setStatusFilter('');
                  setPage(1);
                }}
              >
                Reset Filter
              </button>
            ) : null}
          </div>

          {loading ? (
            <p role="status" className="ml-admin-state">Memuat daftar tata kelola publikasi...</p>
          ) : pagedItems.length === 0 ? (
            <p className="ml-admin-state">
              {items.length === 0
                ? 'Belum ada kandidat atau rilis publikasi ML pada basis data saat ini. Halaman publik akan menampilkan empty state secara jujur sampai publikasi lolos 16 butir gate dan disetujui eksplisit.'
                : 'Tidak ada item publikasi yang cocok dengan filter pencarian.'}
            </p>
          ) : (
            <>
              <div className="ml-admin-list">
                {pagedItems.map((pub) => {
                  const gateFailed = pub.eligibility_report?.passed === false;
                  return (
                  <article key={pub.id} className="ml-admin-row">
                    <div>
                      <h3>{pub.title}</h3>
                      <p>
                        {pub.sector_name} ({pub.target}) - {pub.algorithm} - Periode {pub.data_period} - Scope {pub.publication_scope}
                      </p>
                      <p className="ml-admin-code">
                        UUID {pub.publication_uuid} - Model #{pub.model_version_id} ({pub.model_version ?? 'N/A'}) - {pub.has_geojson ? `${pub.geojson_feature_count} GeoJSON features` : 'Non-GeoJSON'} - Rilis {formatIso(pub.published_at)}
                      </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="db-status" data-tone={PUB_STATUS_TONE[pub.publication_status] ?? 'neutral'}>
                        {statusLabel(pub.publication_status)}
                      </span>
                      <button type="button" className="db-btn" disabled={busy} onClick={() => void inspectPublication(pub)}>
                        Cek 16-Point Gate
                      </button>
                      {pub.publication_status === 'INTERNAL_ONLY' ? (
                        <>
                          <button
                            type="button"
                            className="db-btn"
                            disabled={busy || gateFailed}
                            title={gateFailed ? '16-Point Gate belum terpenuhi.' : undefined}
                            onClick={() => openActionModal({ type: 'submit', pub, title: `Ajukan publikasi "${pub.title}" untuk persetujuan reviewer?`, requiresReason: false })}
                          >
                            Ajukan Approval
                          </button>
                          <button
                            type="button"
                            className="db-btn"
                            disabled={busy || gateFailed}
                            title={gateFailed ? '16-Point Gate belum terpenuhi.' : undefined}
                            onClick={() => openActionModal({ type: 'approve', pub, title: `Setujui "${pub.title}" menuju APPROVED_PENDING_PUBLICATION (masih non-publik)?`, requiresReason: false })}
                          >
                            Approve
                          </button>
                        </>
                      ) : null}
                      {pub.publication_status === 'APPROVED_PENDING_PUBLICATION' ? (
                        <button
                          type="button"
                          className="db-btn"
                          disabled={busy || gateFailed}
                          title={gateFailed ? '16-Point Gate belum terpenuhi.' : undefined}
                          onClick={() => openActionModal({ type: 'publish', pub, title: `Terbitkan "${pub.title}" ke status PUBLISHED untuk konsumen publik?`, requiresReason: false })}
                        >
                          Publish (PUBLISHED)
                        </button>
                      ) : null}
                      {pub.publication_status !== 'INTERNAL_ONLY' && pub.publication_status !== 'SUPPRESSED' ? (
                        <button
                          type="button"
                          className="db-btn"
                          disabled={busy}
                          onClick={() => openActionModal({ type: 'internal-only', pub, title: `Kembalikan "${pub.title}" ke INTERNAL_ONLY (sembunyikan dari publik)?`, requiresReason: true })}
                        >
                          Set Internal-Only
                        </button>
                      ) : null}
                      {pub.publication_status !== 'SUPPRESSED' ? (
                        <button
                          type="button"
                          className="db-btn"
                          disabled={busy}
                          onClick={() => openActionModal({ type: 'suppress', pub, title: `Suppress "${pub.title}" segera dari akses publik?`, requiresReason: true })}
                        >
                          Suppress
                        </button>
                      ) : null}
                      {pub.publication_status === 'INTERNAL_ONLY' ? (
                        <button
                          type="button"
                          className="db-btn"
                          disabled={busy}
                          onClick={() => openActionModal({ type: 'reject', pub, title: `Tolak pengajuan publikasi "${pub.title}"?`, requiresReason: true })}
                        >
                          Tolak
                        </button>
                      ) : null}
                    </div>
                  </article>
                  );
                })}
              </div>
              {totalPages > 1 ? (
                <div className="ml-ops-pagination">
                  <span className="ml-ops-muted">
                    Halaman {safePage} dari {totalPages} ({filteredItems.length} publikasi)
                  </span>
                  <div className="ml-ops-pagination-btns">
                    <button
                      type="button"
                      className="db-btn"
                      disabled={safePage <= 1}
                      onClick={() => setPage((p) => Math.max(1, p - 1))}
                    >
                      Sebelumnya
                    </button>
                    <button
                      type="button"
                      className="db-btn"
                      disabled={safePage >= totalPages}
                      onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                    >
                      Berikutnya
                    </button>
                  </div>
                </div>
              ) : null}
            </>
          )}
        </div>
      </div>

      {selectedDetail && eligibilityReport ? (
        <article className="db-panel">
          <div className="db-panel-head">
            <h3 className="db-panel-title">
              Hasil 16-Point Publication Eligibility Gate: {selectedDetail.title}
            </h3>
            <span className="db-status" data-tone={eligibilityReport.passed ? 'success' : 'danger'}>
              {eligibilityReport.passed_checks}/{eligibilityReport.total_checks} Lolos
            </span>
          </div>
          <div className="db-panel-body ml-admin-stack">
            <ul className="space-y-2 text-xs">
              {eligibilityReport.checks.map((chk) => (
                <li key={chk.key} className="flex items-start justify-between gap-3 border-b border-line pb-2">
                  <div>
                    <strong className="text-ink">{chk.label}</strong>
                    <p className="mt-0.5 text-ink-2">{chk.detail}</p>
                  </div>
                  <span className="db-status shrink-0" data-tone={chk.passed ? 'success' : 'danger'}>
                    {chk.passed ? 'LOLOS' : chk.error_code}
                  </span>
                </li>
              ))}
            </ul>
          </div>
        </article>
      ) : null}

      <Modal
        isOpen={createOpen}
        onClose={() => {
          setCreateOpen(false);
          setDraftError(null);
        }}
        title="Buat Draf Publikasi Hasil Analisis ML"
        confirmText="Simpan Draf Publikasi"
        confirmVariant="primary"
        isLoading={busy}
        onConfirm={() => void handleCreateDraft()}
        maxWidth="md"
      >
        <div className="ml-admin-stack">
          <p className="db-modal-text">
            Draf publikasi hanya dapat dibuat dari versi model berstatus active dan akan dinilai ulang oleh Publication Eligibility Gate sebelum dapat dirilis ke publik.
          </p>
          <label className="ml-admin-modal-field">
            <span>Versi Model Aktif</span>
            <select
              value={draftModelVersionId}
              onChange={(e) => setDraftModelVersionId(e.target.value)}
            >
              <option value="">Pilih versi model aktif...</option>
              {activeVersions.map((v) => (
                <option key={v.id} value={String(v.id)}>
                  #{v.id} {v.label}
                </option>
              ))}
            </select>
          </label>
          {activeVersions.length === 0 ? (
            <p className="text-xs text-amber-800">
              Belum ada versi model berstatus active di Model Registry. Latih, evaluasi, dan aktifkan model terlebih dahulu.
            </p>
          ) : null}
          <label className="ml-admin-modal-field">
            <span>Judul Publikasi</span>
            <input
              type="text"
              value={draftTitle}
              onChange={(e) => setDraftTitle(e.target.value)}
              placeholder="Contoh: Analisis Clustering Kependudukan Aceh 2024"
            />
          </label>
          <label className="ml-admin-modal-field">
            <span>Ringkasan Metodologi & Temuan</span>
            <textarea
              rows={3}
              value={draftSummary}
              onChange={(e) => setDraftSummary(e.target.value)}
              placeholder="Ringkasan hasil analisis agregat tanpa data personal"
            />
          </label>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label className="ml-admin-modal-field">
              <span>Periode Data</span>
              <input
                type="text"
                value={draftPeriod}
                onChange={(e) => setDraftPeriod(e.target.value)}
                placeholder="Contoh: 2024"
              />
            </label>
            <label className="ml-admin-modal-field">
              <span>Sumber Data Resmi</span>
              <input
                type="text"
                value={draftSource}
                onChange={(e) => setDraftSource(e.target.value)}
                placeholder="Contoh: BPS Provinsi Aceh"
              />
            </label>
          </div>
          <label className="ml-admin-modal-field">
            <span>Catatan Keterbatasan (Opsional)</span>
            <textarea
              rows={2}
              value={draftLimitations}
              onChange={(e) => setDraftLimitations(e.target.value)}
              placeholder="Batasan cakupan data atau disclaimer interpretasi"
            />
          </label>
          {draftError ? (
            <div role="alert" className="ml-admin-alert" data-tone="danger">
              <span>{draftError}</span>
            </div>
          ) : null}
        </div>
      </Modal>

      <Modal
        isOpen={pendingAction !== null}
        onClose={() => {
          setPendingAction(null);
          setModalError(null);
          setReason('');
        }}
        title="Konfirmasi Publication Governance"
        confirmText="Jalankan Aksi"
        confirmVariant={pendingAction && (pendingAction.type === 'suppress' || pendingAction.type === 'reject') ? 'danger' : 'primary'}
        isLoading={busy}
        onConfirm={() => void executeGovernanceAction()}
        maxWidth="sm"
      >
        <div className="ml-admin-stack">
          <p className="db-modal-text">{pendingAction?.title}</p>
          {pendingAction?.type === 'publish' ? (
            <label className="ml-admin-modal-field">
              <span>Scope rilis publik</span>
              <select value={publishScope} onChange={(e) => setPublishScope(e.target.value)}>
                <option value="public_all">Semua kanal publik (public_all)</option>
                <option value="home_only">Hanya Public Home (home_only)</option>
                <option value="analytics_only">Hanya Public Analytics (analytics_only)</option>
                <option value="webgis_only">Hanya WebGIS (webgis_only)</option>
              </select>
            </label>
          ) : null}
          <label className="ml-admin-modal-field">
            <span>Catatan / alasan governance {pendingAction?.requiresReason ? '(wajib)' : '(opsional)'}</span>
            <textarea
              rows={3}
              value={reason}
              onChange={(e) => {
                setReason(e.target.value);
                if (modalError) setModalError(null);
              }}
              placeholder="Tuliskan alasan untuk tercatat dalam audit log publikasi"
              required={pendingAction?.requiresReason}
            />
          </label>
          {modalError ? (
            <div role="alert" className="ml-admin-alert" data-tone="danger">
              <span>{modalError}</span>
            </div>
          ) : null}
        </div>
      </Modal>
    </section>
  );
}
