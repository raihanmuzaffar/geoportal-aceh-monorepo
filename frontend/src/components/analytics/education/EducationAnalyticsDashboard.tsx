import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { Download, RefreshCw, RotateCcw } from 'lucide-react';
import { IS_DEMO_MODE } from '../../../config/appMode';
import { annualMetricService, type AnnualMetricRecord } from '../../../services/annualMetricService';
import { mlAdminService, type LatestSectorMlResult } from '../../../services/mlAdminService';
import { pendidikanService } from '../../../services/pendidikanService';
import { regionService, type RegencyOption, type RegionFilterSelection } from '../../../services/regionService';
import { classifyApiError } from '../../../services/serviceHelpers';
import type { SekolahItem, SekolahLevel } from '../../../services/types';
import { useRBAC } from '../../../utils/rbac';
import EducationChoroplethMap, { type RegencyGeoCollection } from './EducationChoroplethMap';
import {
  EducationFeatureImportanceCard,
  EducationModelPredictionCard,
  EducationRatioTrendCard,
  EducationStatsBarCard,
} from './EducationCharts';
import {
  buildEducationDashboardSummary,
  type EducationJenjangFilter,
} from './educationAnalyticsUtils';
import './educationDashboard.css';

export interface EducationAnalyticsDashboardProps {
  area: 'admin' | 'admin_ml';
  breadcrumbItems: Array<{ label: string; to?: string }>;
  schools?: SekolahItem[];
  regionFilter?: RegionFilterSelection;
  onRegionFilterChange?: (next: RegionFilterSelection) => void;
  onExportCsv?: () => void;
}

const JENJANG_OPTIONS: Array<{ value: EducationJenjangFilter; label: string }> = [
  { value: 'ALL', label: 'Semua jenjang' },
  { value: 'SD', label: 'SD' },
  { value: 'SMP', label: 'SMP' },
  { value: 'SMA', label: 'SMA' },
  { value: 'SMK', label: 'SMK' },
];

export default function EducationAnalyticsDashboard({
  area,
  breadcrumbItems,
  schools: externalSchools,
  regionFilter,
  onRegionFilterChange,
  onExportCsv,
}: EducationAnalyticsDashboardProps) {
  const { can, isUser } = useRBAC();
  const [internalRegencyCode, setInternalRegencyCode] = useState('');
  const [selectedJenjang, setSelectedJenjang] = useState<EducationJenjangFilter>('ALL');
  const [selectedYear, setSelectedYear] = useState<number | null>(null);

  const selectedRegencyCode = regionFilter?.regency_code ?? internalRegencyCode;

  const [regencies, setRegencies] = useState<RegencyOption[]>([]);
  const [geoJson, setGeoJson] = useState<RegencyGeoCollection | null>(null);
  const [annualRecords, setAnnualRecords] = useState<AnnualMetricRecord[]>([]);
  const [internalSchools, setInternalSchools] = useState<SekolahItem[]>([]);
  const [mlResult, setMlResult] = useState<LatestSectorMlResult | null>(null);

  const [isLoading, setIsLoading] = useState(true);
  const [mapLoading, setMapLoading] = useState(true);
  const [dataError, setDataError] = useState<string | null>(null);
  const [mapError, setMapError] = useState<string | null>(null);
  const [mlError, setMlError] = useState<string | null>(null);

  const hasExternalSchools = externalSchools !== undefined;
  const schools = externalSchools ?? internalSchools;
  const analyticsSeqRef = useRef(0);
  const mapSeqRef = useRef(0);

  const handleRegencyChange = useCallback(
    (code: string) => {
      if (onRegionFilterChange) {
        const matched = regencies.find((r) => r.kode_kabupaten_kota === code);
        onRegionFilterChange({
          province_code: code ? '11' : regionFilter?.province_code,
          regency_code: code || undefined,
          regency_id: matched?.id ?? null,
        });
      } else {
        setInternalRegencyCode(code);
      }
    },
    [onRegionFilterChange, regencies, regionFilter?.province_code],
  );

  const loadGeoMap = useCallback(async () => {
    const seq = ++mapSeqRef.current;
    setMapLoading(true);
    setMapError(null);
    try {
      const collection = await regionService.getRegenciesGeoJSON('11');
      if (seq !== mapSeqRef.current) return;
      setGeoJson(collection);
    } catch (caught: unknown) {
      if (seq !== mapSeqRef.current) return;
      setMapError(classifyApiError(caught).message);
      setGeoJson(null);
    } finally {
      if (seq === mapSeqRef.current) {
        setMapLoading(false);
      }
    }
  }, []);

  const loadAllAnnualEducationMetrics = useCallback(async () => {
    const collected: AnnualMetricRecord[] = [];
    let page = 1;
    let lastPage: number;
    do {
      const res = await annualMetricService.list('pendidikan', { page, per_page: 100 });
      if (res.schemaNotReady) {
        return { items: [], schemaNotReady: true };
      }
      collected.push(...res.items);
      lastPage = Math.min(res.meta.last_page ?? 1, 10);
      page += 1;
    } while (page <= lastPage);
    return { items: collected, schemaNotReady: false };
  }, []);

  const loadAnalytics = useCallback(async () => {
    const seq = ++analyticsSeqRef.current;
    setIsLoading(true);
    setDataError(null);
    setMlError(null);

    const [regRes, annualRes, schoolsRes, mlRes] = await Promise.allSettled([
      regionService.getRegencies('11'),
      loadAllAnnualEducationMetrics(),
      hasExternalSchools ? Promise.resolve(null) : pendidikanService.getAll(),
      IS_DEMO_MODE || isUser
        ? Promise.resolve(null)
        : mlAdminService.latestResults('pendidikan', 'education_indicator_rf'),
    ]);

    if (seq !== analyticsSeqRef.current) return;

    if (regRes.status === 'fulfilled') {
      setRegencies(regRes.value);
    }

    if (annualRes.status === 'fulfilled') {
      if (annualRes.value.schemaNotReady) {
        setDataError('Schema metrik tahunan pendidikan belum tersedia di basis data.');
        setAnnualRecords([]);
      } else {
        setAnnualRecords(annualRes.value.items);
      }
    } else {
      setDataError(classifyApiError(annualRes.reason).message);
      setAnnualRecords([]);
    }

    if (schoolsRes.status === 'fulfilled' && schoolsRes.value) {
      setInternalSchools(schoolsRes.value.items);
    }

    if (mlRes.status === 'fulfilled') {
      setMlResult(mlRes.value);
    } else {
      setMlError(classifyApiError(mlRes.reason).message);
      setMlResult(null);
    }

    setIsLoading(false);
  }, [hasExternalSchools, isUser, loadAllAnnualEducationMetrics]);

  useEffect(() => {
    void loadAnalytics();
    void loadGeoMap();
  }, [loadAnalytics, loadGeoMap]);

  const summary = useMemo(
    () =>
      buildEducationDashboardSummary({
        annualRecords,
        schools,
        regencies,
        mlResult,
        selectedRegencyCode,
        selectedJenjang,
        selectedYear,
      }),
    [annualRecords, schools, regencies, mlResult, selectedRegencyCode, selectedJenjang, selectedYear],
  );

  const handleResetFilters = () => {
    handleRegencyChange('');
    setSelectedJenjang('ALL');
    setSelectedYear(summary.years.length > 0 ? summary.years[summary.years.length - 1] : null);
  };

  const renderDelta = (delta: number | null, unit: 'percent' | 'point' | null) => {
    if (delta === null || unit === null) {
      return <p className="edu-kpi-meta">Pembanding tahun sebelumnya belum tersedia</p>;
    }
    const isUp = delta >= 0;
    const suffix = unit === 'point' ? ' poin dari tahun lalu' : '% dari tahun lalu';
    return (
      <p className="edu-kpi-delta" data-trend={isUp ? 'up' : 'down'}>
        {isUp ? '▲' : '▼'} {Math.abs(delta).toFixed(1)}
        {suffix}
      </p>
    );
  };

  const formatKpiNum = (val: number | null, decimals = 0, suffix = '') => {
    if (val === null || !Number.isFinite(val)) return 'Belum tersedia';
    return `${val.toLocaleString('id-ID', { maximumFractionDigits: decimals })}${suffix}`;
  };

  const periodRangeLabel =
    summary.years.length >= 2
      ? `Data ${summary.years[0]} - ${summary.years[summary.years.length - 1]}`
      : summary.years.length === 1
        ? `Data ${summary.years[0]}`
        : 'Periode belum tersedia';

  return (
    <div className="edu-dash space-y-3" data-area={area}>
      {/* A. Header */}
      <header className="edu-header">
        <div>
          <nav aria-label="Breadcrumb" className="edu-breadcrumb">
            {breadcrumbItems.map((item, idx) => (
              <span key={item.label} className="inline-flex items-center gap-1.5">
                {idx > 0 && <span aria-hidden="true">/</span>}
                {item.to ? <Link to={item.to}>{item.label}</Link> : <span>{item.label}</span>}
              </span>
            ))}
          </nav>
          <h1 className="edu-title">Dashboard Analitik dan Prediksi Pendidikan</h1>
          <p className="edu-subtitle">
            Pemantauan indikator satuan pendidikan, guru, murid, rasio murid-guru, dan keluaran model
            Random Forest (<code>education_indicator_rf</code>) Provinsi Aceh.
          </p>
        </div>
        <div className="edu-header-meta">
          <span className="edu-badge">{periodRangeLabel}</span>
          <span className="edu-badge">
            {area === 'admin_ml' ? 'Konteks Admin ML' : 'Konteks Admin Layanan'}
          </span>
        </div>
      </header>

      {/* B. Global Filters */}
      <section className="edu-filter-bar" aria-label="Filter global analitik pendidikan">
        <div className="edu-filter-field">
          <label htmlFor={`edu-filter-regency-${area}`}>Kabupaten / Kota</label>
          <select
            id={`edu-filter-regency-${area}`}
            className="edu-select"
            value={selectedRegencyCode}
            onChange={(e) => handleRegencyChange(e.target.value)}
          >
            <option value="">Seluruh Aceh ({regencies.length || 23} Kab/Kota)</option>
            {regencies.map((reg) => (
              <option key={reg.kode_kabupaten_kota} value={reg.kode_kabupaten_kota}>
                {reg.nama_kabupaten_kota}
              </option>
            ))}
          </select>
        </div>

        <div className="edu-filter-field">
          <label htmlFor={`edu-filter-jenjang-${area}`}>Jenjang Pendidikan</label>
          <select
            id={`edu-filter-jenjang-${area}`}
            className="edu-select"
            value={selectedJenjang}
            onChange={(e) => setSelectedJenjang(e.target.value as 'ALL' | SekolahLevel)}
          >
            {JENJANG_OPTIONS.map((opt) => (
              <option key={opt.value} value={opt.value}>
                {opt.label}
              </option>
            ))}
          </select>
        </div>

        <div className="edu-filter-field">
          <label htmlFor={`edu-filter-year-${area}`}>Tahun</label>
          <select
            id={`edu-filter-year-${area}`}
            className="edu-select"
            value={summary.activeYear ?? ''}
            onChange={(e) => setSelectedYear(e.target.value ? Number(e.target.value) : null)}
            disabled={summary.years.length === 0}
          >
            {summary.years.length === 0 ? (
              <option value="">Belum ada data tahun</option>
            ) : (
              summary.years.map((yr) => (
                <option key={yr} value={yr}>
                  {yr}
                </option>
              ))
            )}
          </select>
        </div>

        <div className="edu-filter-actions">
          <button type="button" className="edu-btn" onClick={handleResetFilters}>
            <RotateCcw className="h-3.5 w-3.5" aria-hidden="true" />
            Reset Filter
          </button>
          <button
            type="button"
            className="edu-btn"
            onClick={() => {
              void loadAnalytics();
              void loadGeoMap();
            }}
            disabled={isLoading}
          >
            <RefreshCw className={`h-3.5 w-3.5 ${isLoading ? 'animate-spin' : ''}`} aria-hidden="true" />
            Muat Ulang
          </button>
          {onExportCsv && can('export', 'pendidikan') && (
            <button type="button" className="edu-btn edu-btn-primary" onClick={onExportCsv}>
              <Download className="h-3.5 w-3.5" aria-hidden="true" />
              Unduh CSV
            </button>
          )}
        </div>
      </section>

      {dataError && (
        <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800">
          <strong>Gagal memuat metrik tahunan pendidikan:</strong> {dataError}
        </div>
      )}

      {mlError && (
        <div role="alert" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800">
          <strong>Status hasil ML:</strong> {mlError}
        </div>
      )}

      {/* C. 4 KPI Cards */}
      <section className="edu-kpi-grid" aria-label="Ringkasan indikator utama pendidikan">
        <article className="edu-kpi-card">
          <p className="edu-kpi-label">Total Sekolah</p>
          <p className="edu-kpi-value" data-empty={summary.kpis.totalSekolah.value === null}>
            {formatKpiNum(summary.kpis.totalSekolah.value)}
          </p>
          {renderDelta(summary.kpis.totalSekolah.delta, summary.kpis.totalSekolah.deltaUnit)}
          <p className="edu-kpi-meta">{summary.kpis.totalSekolah.sourceLabel}</p>
        </article>

        <article className="edu-kpi-card">
          <p className="edu-kpi-label">Total Guru</p>
          <p className="edu-kpi-value" data-empty={summary.kpis.totalGuru.value === null}>
            {formatKpiNum(summary.kpis.totalGuru.value)}
          </p>
          {renderDelta(summary.kpis.totalGuru.delta, summary.kpis.totalGuru.deltaUnit)}
          <p className="edu-kpi-meta">{summary.kpis.totalGuru.sourceLabel}</p>
        </article>

        <article className="edu-kpi-card">
          <p className="edu-kpi-label">Total Murid</p>
          <p className="edu-kpi-value" data-empty={summary.kpis.totalMurid.value === null}>
            {formatKpiNum(summary.kpis.totalMurid.value)}
          </p>
          {renderDelta(summary.kpis.totalMurid.delta, summary.kpis.totalMurid.deltaUnit)}
          <p className="edu-kpi-meta">{summary.kpis.totalMurid.sourceLabel}</p>
        </article>

        <article className="edu-kpi-card">
          <p className="edu-kpi-label">Rata-rata RLS{summary.kpis.rataRataRls.labelSuffix ?? ''}</p>
          <p className="edu-kpi-value" data-empty={summary.kpis.rataRataRls.value === null}>
            {formatKpiNum(summary.kpis.rataRataRls.value, 2, ' th')}
          </p>
          {renderDelta(summary.kpis.rataRataRls.delta, summary.kpis.rataRataRls.deltaUnit)}
          <p className="edu-kpi-meta">{summary.kpis.rataRataRls.sourceLabel}</p>
        </article>
      </section>

      {/* D & E. Map (5 col) + Bar Chart (7 col) */}
      <div className="edu-grid-12">
        <EducationChoroplethMap
          geoJson={geoJson}
          regencyStats={summary.regencyStats}
          selectedRegencyCode={selectedRegencyCode}
          onSelectRegency={handleRegencyChange}
          isLoading={mapLoading}
          error={mapError}
          onRetry={() => void loadGeoMap()}
        />

        <EducationStatsBarCard
          regencyStats={summary.regencyStats}
          jenjangStats={summary.jenjangStats}
          selectedRegencyCode={selectedRegencyCode}
          isLoading={isLoading}
        />
      </div>

      {/* F, G, H. Ratio Trend (4 col) + Actual vs Predicted (4 col) + Feature Importance (4 col) */}
      <div className="edu-grid-12">
        <EducationRatioTrendCard ratioTrend={summary.ratioTrend} isLoading={isLoading} />
        <EducationModelPredictionCard assessment={summary.modelAssessment} isLoading={isLoading} />
        <EducationFeatureImportanceCard assessment={summary.modelAssessment} isLoading={isLoading} />
      </div>

      {/* I. Insights & Data Sources */}
      <section className="edu-card" aria-label="Temuan dan ringkasan data aktual">
        <div className="edu-card-head">
          <h2 className="edu-card-title">Temuan Berbasis Data Aktual</h2>
        </div>
        {summary.insights.length === 0 ? (
          <p className="m-0 text-xs text-[#5a6b86]">
            Belum ada ringkasan analitik karena data metrik pendidikan belum tersedia.
          </p>
        ) : (
          <ul className="m-0 list-disc space-y-1.5 pl-5 text-xs leading-relaxed text-[#12284c]">
            {summary.insights.map((line, idx) => (
              <li key={idx}>{line}</li>
            ))}
          </ul>
        )}
      </section>

      <p className="edu-footer-note">
        Sumber data:{' '}
        {summary.dataSources.length > 0
          ? summary.dataSources.join(', ')
          : 'API Pendidikan & Metrik Tahunan Geoportal Aceh'}
        . Target ML: <code>education_indicator_rf</code> (Random Forest). Seluruh angka dihitung dari data
        aktual backend tanpa angka contoh atau simulasi.
      </p>
    </div>
  );
}
