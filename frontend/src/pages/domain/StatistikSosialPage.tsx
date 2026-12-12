import { useCallback, useEffect, useState } from 'react';
import { ShieldCheck } from 'lucide-react';
import {
  socialProtectionService,
  type SocialAggregationSummaryPayload,
  type SocialMlReadinessPayload,
  type SuppressedMetric,
} from '../../services/socialProtectionService';
import type { RegionFilterSelection } from '../../services/regionService';
import { useRBAC } from '../../utils/rbac';
import { formatNullableNumber, sanitizeErrorMessage } from '../../utils/formatters';
import CascadingRegionFilter from '../../components/ui/CascadingRegionFilter';
import ErrorState from '../../components/ui/ErrorState';
import { DashboardStyles, Panel } from '../../components/ui/DashboardKit';

function MetricDisplay({ metric, suffix = '' }: { metric: SuppressedMetric | undefined; suffix?: string }) {
  if (!metric) return <span>Tidak tersedia</span>;
  if (metric.suppressed) {
    return (
      <span className="inline-flex rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800">
        Disembunyikan (N &lt; 5)
      </span>
    );
  }
  return (
    <span className="pd-m font-semibold text-[#12304A]">
      {formatNullableNumber(metric.count)}
      {suffix}
    </span>
  );
}

export default function StatistikSosialPage() {
  const { isAdminMl } = useRBAC();
  const [regionFilter, setRegionFilter] = useState<RegionFilterSelection>({});
  const [summary, setSummary] = useState<SocialAggregationSummaryPayload | null>(null);
  const [mlReadiness, setMlReadiness] = useState<SocialMlReadinessPayload | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const loadAnalytics = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const mlPromise = socialProtectionService.getSocialMlReadiness(regionFilter);
      if (isAdminMl) {
        const mlResult = await mlPromise;
        if (mlResult.schemaNotReady) {
          setMlReadiness(null);
          setError('Schema basis data statistik sosial belum tersedia. Tabel proteksi sosial belum dibuat oleh migrasi.');
        } else {
          setMlReadiness(mlResult.data);
        }
        setSummary(null);
      } else {
        const [sumRes, mlRes] = await Promise.all([
          socialProtectionService.getSocialSummary(regionFilter),
          mlPromise,
        ]);
        if (sumRes.schemaNotReady) {
          setSummary(null);
          setError('Schema basis data statistik sosial belum tersedia. Tabel proteksi sosial belum dibuat oleh migrasi.');
        } else if (mlRes.schemaNotReady) {
          setSummary(sumRes.data);
          setMlReadiness(null);
          setError('Schema basis data kesiapan ML belum tersedia.');
        } else {
          setSummary(sumRes.data);
          setMlReadiness(mlRes.data);
        }
      }
    } catch (err: unknown) {
      setError(sanitizeErrorMessage(err, 'Gagal memuat statistik sosial teranonimasi'));
    } finally {
      setLoading(false);
    }
  }, [isAdminMl, regionFilter]);

  useEffect(() => {
    void loadAnalytics();
  }, [loadAnalytics]);

  return (
    <div className="pd mx-auto max-w-7xl space-y-6 bg-[#F5F8FA] p-1 pb-12 text-[#12304A]">
      <DashboardStyles />

      <div className="flex flex-col gap-3 rounded-2xl border border-[#D4E2EC] bg-white px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <p className="pd-m text-[11px] font-semibold uppercase tracking-wider text-[#0E6D6E]">
            Agregasi Anonim & Batas Privasi ML
          </p>
          <h1 className="text-2xl font-semibold tracking-tight text-[#12304A]">
            Statistik Kependudukan, Perumahan & Sosial
          </h1>
          <p className="mt-0.5 text-sm text-[#39556E]">
            Seluruh angka berasal dari agregasi bebas PII dengan suppression otomatis untuk kelompok berukuran 1 sampai 4 entitas.
          </p>
        </div>
        <span className="inline-flex items-center gap-1.5 rounded-xl border border-[#159A9C]/40 bg-[#E8F6F6] px-3 py-2 text-xs font-medium text-[#0B4F50]">
          <ShieldCheck className="h-4 w-4" /> Ambang Privasi K = 5 Aktif
        </span>
      </div>

      <Panel title="Filter Wilayah Agregasi">
        <div className="p-4">
          <CascadingRegionFilter value={regionFilter} onChange={setRegionFilter} variant="dashboard" />
        </div>
      </Panel>

      {error && <ErrorState title="Gagal Memuat Agregasi" message={error} onRetry={() => void loadAnalytics()} />}

      {loading ? (
        <div className="rounded-2xl border border-[#D4E2EC] bg-white p-10 text-center text-sm text-[#39556E]">
          Menghitung statistik agregasi teranonimasi...
        </div>
      ) : (
        <div className="space-y-6">
          {summary && (
            <>
              <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                <Panel title="Total Individu Aktif">
                  <div className="p-4 text-xl">
                    <MetricDisplay metric={summary.demography.total_individu} />
                  </div>
                </Panel>
                <Panel title="Total Keluarga Aktif">
                  <div className="p-4 text-xl">
                    <MetricDisplay metric={summary.families_and_housing.total_keluarga_aktif} />
                  </div>
                </Panel>
                <Panel title="Total Rumah Terdata">
                  <div className="p-4 text-xl">
                    <MetricDisplay metric={summary.families_and_housing.total_rumah} />
                  </div>
                </Panel>
                <Panel title="Indeks Sanitasi & Air Layak">
                  <div className="p-4 text-xl">
                    {summary.families_and_housing.indeks_sanitasi_persen !== null ? (
                      <span className="pd-m font-semibold">
                        {summary.families_and_housing.indeks_sanitasi_persen}%
                      </span>
                    ) : (
                      <span className="text-xs text-[#39556E]">Disupresi (rumah &lt; 5)</span>
                    )}
                  </div>
                </Panel>
              </div>

              <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <Panel title="Komposisi Demografi (Tanpa Tanggal Lahir Lengkap)">
                  <div className="divide-y divide-[#eef2f6] p-4 text-sm">
                    <div className="flex justify-between py-2">
                      <span>Laki-laki</span>
                      <MetricDisplay metric={summary.demography.laki_laki} />
                    </div>
                    <div className="flex justify-between py-2">
                      <span>Perempuan</span>
                      <MetricDisplay metric={summary.demography.perempuan} />
                    </div>
                    <div className="flex justify-between py-2">
                      <span>Usia di bawah 18 tahun</span>
                      <MetricDisplay metric={summary.demography.usia_dibawah_18} />
                    </div>
                    <div className="flex justify-between py-2">
                      <span>Usia 18 sampai 59 tahun</span>
                      <MetricDisplay metric={summary.demography.usia_18_59} />
                    </div>
                    <div className="flex justify-between py-2">
                      <span>Usia 60 tahun ke atas</span>
                      <MetricDisplay metric={summary.demography.usia_60_plus} />
                    </div>
                  </div>
                </Panel>

                <Panel title="Bantuan Sosial & Aset Agregat">
                  <div className="divide-y divide-[#eef2f6] p-4 text-sm">
                    <div className="flex justify-between py-2">
                      <span>Penerima Bantuan Terdaftar</span>
                      <MetricDisplay metric={summary.social_assistance.total_penerima_terdaftar} />
                    </div>
                    <div className="flex justify-between py-2">
                      <span>Transaksi Penyaluran Terealisasi</span>
                      <MetricDisplay metric={summary.social_assistance.penyaluran_terealisasi} />
                    </div>
                    <div className="flex justify-between py-2">
                      <span>Total Aset Produktif Aktif</span>
                      <MetricDisplay metric={summary.assets.total_aset_aktif} />
                    </div>
                    <p className="pt-3 text-xs text-[#39556E]">{summary.assets.catatan}</p>
                  </div>
                </Panel>
              </div>

              <Panel title="Sebaran Wilayah Kabupaten/Kota (Sel Kecil Disupresi)">
                {summary.regional_breakdown.length === 0 ? (
                  <div className="p-6 text-center text-sm text-[#39556E]">Belum ada data agregat per wilayah.</div>
                ) : (
                  <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                      <thead className="border-b border-[#e8e6e1] bg-[#F5F8FA] text-xs font-semibold text-[#12304A]">
                        <tr>
                          <th className="px-4 py-3">Kabupaten/Kota</th>
                          <th className="px-3 py-3">Individu</th>
                          <th className="px-3 py-3">Keluarga</th>
                          <th className="px-3 py-3">Rumah</th>
                          <th className="px-3 py-3">Penerima Bansos</th>
                          <th className="px-3 py-3">Indeks Sanitasi</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#eef2f6]">
                        {summary.regional_breakdown.map((row) => (
                          <tr key={row.regency_id}>
                            <td className="px-4 py-2.5 text-xs font-medium">
                              {row.kode_kabupaten_kota} : {row.nama_kabupaten_kota}
                            </td>
                            <td className="px-3 py-2.5 text-xs"><MetricDisplay metric={row.individu} /></td>
                            <td className="px-3 py-2.5 text-xs"><MetricDisplay metric={row.keluarga} /></td>
                            <td className="px-3 py-2.5 text-xs"><MetricDisplay metric={row.rumah} /></td>
                            <td className="px-3 py-2.5 text-xs"><MetricDisplay metric={row.penerima_bantuan} /></td>
                            <td className="px-3 py-2.5 text-xs">
                              {row.indeks_sanitasi_persen !== null ? `${row.indeks_sanitasi_persen}%` : 'Disupresi'}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </Panel>
            </>
          )}

          {mlReadiness && (
            <Panel title="Kesiapan Kontribusi Agregat untuk Pipeline ML (Tanpa PII & Tanpa Prediksi Otomatis Bansos)">
              <div className="space-y-3 p-4 text-xs text-[#12304A]">
                <div className="flex flex-wrap gap-3">
                  <span className="rounded-lg bg-[#E8F6F6] px-2.5 py-1 font-medium text-[#0B4F50]">
                    PII Dihapus: {mlReadiness.pii_stripped ? 'Ya' : 'Tidak'}
                  </span>
                  <span className="rounded-lg bg-[#F5F8FA] px-2.5 py-1 font-medium">
                    Wilayah Lolos Ambang K=5: {mlReadiness.total_regencies_eligible}
                  </span>
                  <span className="rounded-lg bg-[#F5F8FA] px-2.5 py-1 font-medium">
                    Wilayah Disupresi: {mlReadiness.total_regencies_suppressed}
                  </span>
                </div>
                <div className="grid grid-cols-1 gap-2 md:grid-cols-2">
                  {Object.entries(mlReadiness.target_contributions).map(([targetKey, info]) => (
                    <div key={targetKey} className="rounded-xl border border-[#D4E2EC] bg-[#F5F8FA] p-3">
                      <p className="pd-m font-semibold text-[#12304A]">{targetKey} ({info.ready_rows} baris wilayah)</p>
                      <p className="mt-1 text-[#39556E]">{info.note}</p>
                    </div>
                  ))}
                </div>
              </div>
            </Panel>
          )}
        </div>
      )}
    </div>
  );
}
