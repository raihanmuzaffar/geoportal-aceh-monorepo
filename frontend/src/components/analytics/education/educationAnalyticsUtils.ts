import type { AnnualMetricRecord } from '../../../services/annualMetricService';
import type { LatestSectorMlResult, PredictionRow } from '../../../services/mlAdminService';
import type { RegencyOption } from '../../../services/regionService';
import type { SekolahItem, SekolahLevel } from '../../../services/types';

export type EducationJenjangFilter = 'ALL' | SekolahLevel;

export interface EducationKpiMetric {
  value: number | null;
  delta: number | null;
  deltaUnit: 'percent' | 'point' | null;
  sourceLabel: string;
  labelSuffix?: string;
}

export interface RegencyStatRow {
  code: string;
  name: string;
  shortName: string;
  schools: number | null;
  teachers: number | null;
  students: number | null;
  ratio: number | null;
  rlsActual: number | null;
  rlsPredicted: number | null;
  mlCategory: string | null;
  mlConfidence: number | null;
}

export interface JenjangStatRow {
  level: SekolahLevel;
  label: string;
  schools: number | null;
  teachers: number | null;
  students: number | null;
}

export interface YearlyRatioPoint {
  year: number;
  ratio: number | null;
  students: number | null;
  teachers: number | null;
}

export interface FeatureImportanceRow {
  feature: string;
  label: string;
  importance: number;
}

export interface ActualVsPredictedPoint {
  label: string;
  actual: number | null;
  predicted: number | null;
}

export interface ClassificationSummaryRow {
  category: string;
  count: number;
  avgConfidence: number | null;
}

export type EducationModelKind = 'regression' | 'classification' | 'unavailable';

export interface EducationModelAssessment {
  kind: EducationModelKind;
  targetColumn: string | null;
  modelVersion: string | null;
  framework: string | null;
  period: string | null;
  jobId: number | null;
  featureImportance: FeatureImportanceRow[];
  regressionMetrics: {
    r2: number | null;
    mae: number | null;
    rmse: number | null;
  };
  classificationMetrics: {
    accuracy: number | null;
    f1: number | null;
  };
  actualVsPredicted: ActualVsPredictedPoint[];
  classificationSummary: ClassificationSummaryRow[];
}

export interface EducationDashboardSummary {
  years: number[];
  activeYear: number | null;
  kpis: {
    totalSekolah: EducationKpiMetric;
    totalGuru: EducationKpiMetric;
    totalMurid: EducationKpiMetric;
    rataRataRls: EducationKpiMetric;
  };
  regencyStats: RegencyStatRow[];
  jenjangStats: JenjangStatRow[];
  ratioTrend: YearlyRatioPoint[];
  modelAssessment: EducationModelAssessment;
  insights: string[];
  dataSources: string[];
}

const FEATURE_LABELS: Record<string, string> = {
  jumlah_sekolah: 'Jumlah Sekolah',
  jumlah_sekolah_sd: 'Jumlah Sekolah SD',
  jumlah_sekolah_smp: 'Jumlah Sekolah SMP',
  jumlah_sekolah_sma: 'Jumlah Sekolah SMA',
  jumlah_guru: 'Jumlah Guru',
  jumlah_murid: 'Jumlah Murid',
  jumlah_murid_sd: 'Jumlah Murid SD',
  jumlah_murid_smp: 'Jumlah Murid SMP',
  jumlah_murid_sma: 'Jumlah Murid SMA',
  rasio_murid_guru: 'Rasio Murid-Guru',
  persen_ruang_baik: 'Persentase Ruang Baik (%)',
  rata_rata_lama_sekolah: 'RLS Tahun Sebelumnya / Historis',
  rls_lag: 'RLS Tahun Sebelumnya',
  tahun: 'Tahun Observasi',
  jenjang: 'Jenjang Pendidikan',
};

export function formatShortRegencyName(name: string): string {
  return name
    .replace(/^Kabupaten\s+/i, 'Kab. ')
    .replace(/^Kota\s+/i, 'Kota ')
    .trim();
}

export function formatFeatureLabel(rawFeature: string): string {
  const key = rawFeature.trim().toLowerCase();
  if (FEATURE_LABELS[key]) return FEATURE_LABELS[key];
  return rawFeature
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (ch) => ch.toUpperCase());
}

function toFinite(val: unknown): number | null {
  return typeof val === 'number' && Number.isFinite(val) ? val : null;
}

export function normalizeFeatureImportance(metrics: Record<string, unknown> | null | undefined): FeatureImportanceRow[] {
  if (!metrics || typeof metrics !== 'object') return [];
  const raw = metrics.feature_importance ?? metrics.feature_importances;

  const rows: FeatureImportanceRow[] = [];
  if (Array.isArray(raw)) {
    for (const item of raw) {
      if (item && typeof item === 'object') {
        const rec = item as Record<string, unknown>;
        const feature = typeof rec.feature === 'string' ? rec.feature : typeof rec.name === 'string' ? rec.name : '';
        const importance = toFinite(rec.importance ?? rec.weight ?? rec.value);
        if (feature && importance !== null && importance >= 0) {
          rows.push({ feature, label: formatFeatureLabel(feature), importance });
        }
      }
    }
  } else if (raw && typeof raw === 'object') {
    for (const [feature, val] of Object.entries(raw as Record<string, unknown>)) {
      const importance = toFinite(val);
      if (feature && importance !== null && importance >= 0) {
        rows.push({ feature, label: formatFeatureLabel(feature), importance });
      }
    }
  }

  return rows.sort((a, b) => b.importance - a.importance).slice(0, 8);
}

function extractNumericPrediction(row: PredictionRow): number | null {
  const out = row.output;
  if (!out || typeof out !== 'object' || Array.isArray(out)) return null;
  return (
    toFinite(out.predicted_value) ??
    toFinite(out.predicted_rls) ??
    toFinite(out.rata_rata_lama_sekolah) ??
    toFinite(out.yhat)
  );
}

function extractActualFromPrediction(row: PredictionRow): number | null {
  const out = row.output;
  if (!out || typeof out !== 'object' || Array.isArray(out)) return null;
  return toFinite(out.actual_value) ?? toFinite(out.actual_rls) ?? toFinite(out.actual);
}

function extractCategoryPrediction(row: PredictionRow): { category: string; confidence: number | null } | null {
  const out = row.output;
  if (!out || typeof out !== 'object' || Array.isArray(out)) return null;
  const rawCat = out.predicted_category ?? out.risk_category ?? out.category ?? out.label;
  if (typeof rawCat !== 'string' || rawCat.trim() === '') return null;
  return {
    category: rawCat.trim(),
    confidence: toFinite(out.confidence ?? out.probability),
  };
}

function isRlsTarget(result: LatestSectorMlResult | null): boolean {
  if (!result) return false;
  const targetCol = String(
    result.result?.target_column ??
      result.model_version?.metrics?.target_column ??
      '',
  ).toLowerCase();
  if (targetCol.includes('lama_sekolah') || targetCol === 'rls') return true;
  return result.predictions.some((p) => {
    const out = p.output;
    return out && typeof out === 'object' && ('predicted_rls' in out || 'rata_rata_lama_sekolah' in out);
  });
}

export function assessEducationMlResult(
  mlResult: LatestSectorMlResult | null,
  selectedRegencyCode: string,
): EducationModelAssessment {
  if (!mlResult) {
    return {
      kind: 'unavailable',
      targetColumn: null,
      modelVersion: null,
      framework: null,
      period: null,
      jobId: null,
      featureImportance: [],
      regressionMetrics: { r2: null, mae: null, rmse: null },
      classificationMetrics: { accuracy: null, f1: null },
      actualVsPredicted: [],
      classificationSummary: [],
    };
  }

  const metrics = (mlResult.model_version?.metrics ?? mlResult.result?.metrics ?? {}) as Record<string, unknown>;
  const targetColumn =
    typeof mlResult.result?.target_column === 'string'
      ? mlResult.result.target_column
      : typeof metrics.target_column === 'string'
        ? metrics.target_column
        : null;

  const filteredPreds = selectedRegencyCode
    ? mlResult.predictions.filter((p) => p.region_code === selectedRegencyCode)
    : mlResult.predictions;
  const predsForSummary = filteredPreds.length > 0 ? filteredPreds : mlResult.predictions;

  const hasNumericPreds = predsForSummary.some((p) => extractNumericPrediction(p) !== null);
  const hasCategoryPreds = predsForSummary.some((p) => extractCategoryPrediction(p) !== null);
  const taskTypeLower = (mlResult.task_type ?? '').toLowerCase();

  let kind: EducationModelKind = 'unavailable';
  if (hasCategoryPreds && !hasNumericPreds) {
    kind = 'classification';
  } else if (hasNumericPreds) {
    kind = 'regression';
  } else if (taskTypeLower.includes('classification') && !taskTypeLower.includes('regression')) {
    kind = 'classification';
  } else if (taskTypeLower.includes('regression')) {
    kind = 'regression';
  } else if (toFinite(metrics.accuracy) !== null || toFinite(metrics.f1_score ?? metrics.f1_weighted) !== null) {
    kind = 'classification';
  } else if (toFinite(metrics.r2) !== null || toFinite(metrics.mae) !== null || toFinite(metrics.rmse) !== null) {
    kind = 'regression';
  }

  const actualVsPredicted: ActualVsPredictedPoint[] = [];
  if (kind === 'regression') {
    for (const row of predsForSummary.slice(0, 12)) {
      const predicted = extractNumericPrediction(row);
      const actual = extractActualFromPrediction(row);
      if (predicted !== null || actual !== null) {
        actualVsPredicted.push({
          label: formatShortRegencyName(row.region_name || row.region_code || row.period || `#${row.id}`),
          actual,
          predicted,
        });
      }
    }
  }

  const categoryBuckets = new Map<string, { count: number; confSum: number; confCount: number }>();
  if (kind === 'classification') {
    for (const row of predsForSummary) {
      const cat = extractCategoryPrediction(row);
      if (!cat) continue;
      const entry = categoryBuckets.get(cat.category) ?? { count: 0, confSum: 0, confCount: 0 };
      entry.count += 1;
      if (cat.confidence !== null) {
        entry.confSum += cat.confidence;
        entry.confCount += 1;
      }
      categoryBuckets.set(cat.category, entry);
    }
  }

  const classificationSummary: ClassificationSummaryRow[] = Array.from(categoryBuckets.entries()).map(
    ([category, bucket]) => ({
      category,
      count: bucket.count,
      avgConfidence: bucket.confCount > 0 ? bucket.confSum / bucket.confCount : null,
    }),
  );

  return {
    kind,
    targetColumn,
    modelVersion: mlResult.model_version?.version ?? null,
    framework: mlResult.model_version?.framework ?? null,
    period: mlResult.period ?? null,
    jobId: mlResult.job_id,
    featureImportance: normalizeFeatureImportance(metrics),
    regressionMetrics: {
      r2: toFinite(metrics.r2 ?? metrics.r2_score),
      mae: toFinite(metrics.mae),
      rmse: toFinite(metrics.rmse),
    },
    classificationMetrics: {
      accuracy: toFinite(metrics.accuracy),
      f1: toFinite(metrics.f1_score ?? metrics.f1_weighted ?? metrics.macro_f1),
    },
    actualVsPredicted,
    classificationSummary,
  };
}

function sumDefined(values: Array<number | null | undefined>): number | null {
  let hasAny = false;
  let total = 0;
  for (const v of values) {
    if (typeof v === 'number' && Number.isFinite(v)) {
      total += v;
      hasAny = true;
    }
  }
  return hasAny ? total : null;
}

function getRecordSchoolsForJenjang(rec: AnnualMetricRecord, jenjang: EducationJenjangFilter): number | null {
  if (jenjang === 'SD') return toFinite(rec.jumlah_sekolah_sd);
  if (jenjang === 'SMP') return toFinite(rec.jumlah_sekolah_smp);
  if (jenjang === 'SMA') return toFinite(rec.jumlah_sekolah_sma);
  if (jenjang === 'SMK') return null;
  return sumDefined([rec.jumlah_sekolah_sd, rec.jumlah_sekolah_smp, rec.jumlah_sekolah_sma]);
}

function getRecordStudentsForJenjang(rec: AnnualMetricRecord, jenjang: EducationJenjangFilter): number | null {
  if (jenjang === 'SD') return toFinite(rec.jumlah_murid_sd);
  if (jenjang === 'SMP') return toFinite(rec.jumlah_murid_smp);
  if (jenjang === 'SMA') return toFinite(rec.jumlah_murid_sma);
  if (jenjang === 'SMK') return null;
  return sumDefined([rec.jumlah_murid_sd, rec.jumlah_murid_smp, rec.jumlah_murid_sma]);
}

function computeAggregateForRecords(
  records: AnnualMetricRecord[],
  schools: SekolahItem[],
  jenjang: EducationJenjangFilter,
  regencyCode: string,
): { schools: number | null; teachers: number | null; students: number | null; ratio: number | null } {
  const annualSchools = sumDefined(records.map((r) => getRecordSchoolsForJenjang(r, jenjang)));
  const filteredPostgisSchools = schools.filter((s) => {
    const matchJenjang = jenjang === 'ALL' || s.jenjang === jenjang;
    const matchRegency = !regencyCode || s.region?.regency?.kode_kabupaten_kota === regencyCode;
    return matchJenjang && matchRegency;
  });

  const totalSchools =
    annualSchools !== null
      ? annualSchools
      : filteredPostgisSchools.length > 0
        ? filteredPostgisSchools.length
        : null;

  const totalTeachers =
    jenjang === 'ALL' ? sumDefined(records.map((r) => toFinite(r.jumlah_guru))) : null;

  const totalStudents = sumDefined(records.map((r) => getRecordStudentsForJenjang(r, jenjang)));

  let ratio: number | null = null;
  if (totalStudents !== null && totalTeachers !== null && totalTeachers > 0) {
    ratio = totalStudents / totalTeachers;
  } else if (jenjang === 'ALL') {
    const directRatios = records
      .map((r) => toFinite(r.rasio_murid_guru))
      .filter((v): v is number => v !== null && v > 0);
    if (directRatios.length > 0) {
      ratio = directRatios.reduce((acc, v) => acc + v, 0) / directRatios.length;
    }
  }

  return { schools: totalSchools, teachers: totalTeachers, students: totalStudents, ratio };
}

function calcPercentDelta(current: number | null, previous: number | null): number | null {
  if (current === null || previous === null || previous <= 0) return null;
  return ((current - previous) / previous) * 100;
}

export function buildEducationDashboardSummary(params: {
  annualRecords: AnnualMetricRecord[];
  schools: SekolahItem[];
  regencies: RegencyOption[];
  mlResult: LatestSectorMlResult | null;
  selectedRegencyCode: string;
  selectedJenjang: EducationJenjangFilter;
  selectedYear: number | null;
}): EducationDashboardSummary {
  const {
    annualRecords,
    schools,
    regencies,
    mlResult,
    selectedRegencyCode,
    selectedJenjang,
    selectedYear,
  } = params;

  const yearSet = new Set<number>();
  for (const r of annualRecords) {
    if (typeof r.tahun === 'number' && Number.isFinite(r.tahun)) {
      yearSet.add(r.tahun);
    }
  }
  const years = Array.from(yearSet).sort((a, b) => a - b);
  const activeYear =
    selectedYear !== null && years.includes(selectedYear)
      ? selectedYear
      : years.length > 0
        ? years[years.length - 1]
        : null;

  const prevYear =
    activeYear !== null
      ? years.filter((y) => y < activeYear).slice(-1)[0] ?? null
      : null;

  const recordsForActiveYear = annualRecords.filter((r) => {
    const matchYear = activeYear === null || r.tahun === activeYear;
    const matchRegency =
      !selectedRegencyCode ||
      r.kode_wilayah === selectedRegencyCode ||
      r.region?.regency?.kode_kabupaten_kota === selectedRegencyCode;
    return matchYear && matchRegency;
  });

  const recordsForPrevYear =
    prevYear !== null
      ? annualRecords.filter((r) => {
          const matchYear = r.tahun === prevYear;
          const matchRegency =
            !selectedRegencyCode ||
            r.kode_wilayah === selectedRegencyCode ||
            r.region?.regency?.kode_kabupaten_kota === selectedRegencyCode;
          return matchYear && matchRegency;
        })
      : [];

  const currAgg = computeAggregateForRecords(recordsForActiveYear, schools, selectedJenjang, selectedRegencyCode);
  const prevAgg =
    recordsForPrevYear.length > 0
      ? computeAggregateForRecords(recordsForPrevYear, schools, selectedJenjang, selectedRegencyCode)
      : { schools: null, teachers: null, students: null, ratio: null };

  const modelAssessment = assessEducationMlResult(mlResult, selectedRegencyCode);
  const rlsTargetActive = isRlsTarget(mlResult);

  // Build regency map from prediction rows
  const predByRegency = new Map<string, PredictionRow>();
  if (mlResult) {
    for (const p of mlResult.predictions) {
      if (p.region_code) predByRegency.set(p.region_code, p);
    }
  }

  const regencyStats: RegencyStatRow[] = regencies.map((reg) => {
    const code = reg.kode_kabupaten_kota;
    const regRecords = annualRecords.filter(
      (r) =>
        (activeYear === null || r.tahun === activeYear) &&
        (r.kode_wilayah === code ||
          r.region?.regency?.kode_kabupaten_kota === code ||
          r.regency_id === reg.id),
    );
    const agg = computeAggregateForRecords(regRecords, schools, selectedJenjang, code);
    const predRow = predByRegency.get(code);
    const rlsPred = rlsTargetActive && predRow ? extractNumericPrediction(predRow) : null;
    const rlsAct = rlsTargetActive && predRow ? extractActualFromPrediction(predRow) : null;
    const cat = predRow ? extractCategoryPrediction(predRow) : null;

    return {
      code,
      name: reg.nama_kabupaten_kota,
      shortName: formatShortRegencyName(reg.nama_kabupaten_kota),
      schools: agg.schools,
      teachers: agg.teachers,
      students: agg.students,
      ratio: agg.ratio,
      rlsActual: rlsAct,
      rlsPredicted: rlsPred,
      mlCategory: cat?.category ?? null,
      mlConfidence: cat?.confidence ?? null,
    };
  });

  const filteredRlsStats = regencyStats.filter(
    (r) => !selectedRegencyCode || r.code === selectedRegencyCode,
  );
  const actualRlsValues = filteredRlsStats
    .map((r) => r.rlsActual)
    .filter((v): v is number => v !== null);
  const predictedRlsValues = filteredRlsStats
    .map((r) => (r.rlsActual === null ? r.rlsPredicted : null))
    .filter((v): v is number => v !== null);
  const rlsValues = [...actualRlsValues, ...predictedRlsValues];
  const avgRls = rlsValues.length > 0 ? rlsValues.reduce((s, v) => s + v, 0) / rlsValues.length : null;
  const rlsIsPredictedOnly = actualRlsValues.length === 0 && predictedRlsValues.length > 0;
  const rlsIsMixed = actualRlsValues.length > 0 && predictedRlsValues.length > 0;

  const jenjangList: SekolahLevel[] = ['SD', 'SMP', 'SMA', 'SMK'];
  const jenjangStats: JenjangStatRow[] = jenjangList.map((lvl) => {
    const agg = computeAggregateForRecords(recordsForActiveYear, schools, lvl, selectedRegencyCode);
    return {
      level: lvl,
      label: lvl,
      schools: agg.schools,
      teachers: agg.teachers,
      students: agg.students,
    };
  });

  const ratioTrend: YearlyRatioPoint[] = years.map((yr) => {
    const recs = annualRecords.filter(
      (r) =>
        r.tahun === yr &&
        (!selectedRegencyCode ||
          r.kode_wilayah === selectedRegencyCode ||
          r.region?.regency?.kode_kabupaten_kota === selectedRegencyCode),
    );
    const agg = computeAggregateForRecords(recs, schools, selectedJenjang, selectedRegencyCode);
    return {
      year: yr,
      ratio: agg.ratio,
      students: agg.students,
      teachers: agg.teachers,
    };
  });

  const insights: string[] = [];
  if (currAgg.schools !== null) {
    const areaLabel = selectedRegencyCode
      ? regencies.find((r) => r.kode_kabupaten_kota === selectedRegencyCode)?.nama_kabupaten_kota ??
        selectedRegencyCode
      : 'Provinsi Aceh';
    const yearLabel = activeYear !== null ? ` pada tahun ${activeYear}` : '';
    const jenjangLabel = selectedJenjang === 'ALL' ? 'semua jenjang' : `jenjang ${selectedJenjang}`;
    insights.push(
      `Tercatat ${currAgg.schools.toLocaleString('id-ID')} satuan pendidikan (${jenjangLabel}) di ${areaLabel}${yearLabel}.`,
    );
  }
  if (currAgg.ratio !== null) {
    insights.push(
      `Rasio murid per guru aktual sebesar ${currAgg.ratio.toLocaleString('id-ID', { maximumFractionDigits: 1 })} murid/guru.`,
    );
  } else if (selectedJenjang !== 'ALL') {
    insights.push(
      `Rasio murid per guru untuk jenjang ${selectedJenjang} tidak dihitung terpisah karena metrik tahunan menyimpan jumlah guru secara agregat lintas jenjang.`,
    );
  }

  const withRatio = regencyStats.filter((r) => r.ratio !== null).sort((a, b) => (b.ratio ?? 0) - (a.ratio ?? 0));
  if (!selectedRegencyCode && withRatio.length >= 2) {
    const high = withRatio[0];
    const low = withRatio[withRatio.length - 1];
    insights.push(
      `Rasio murid-guru tertinggi tercatat di ${high.name} (${high.ratio!.toFixed(1)}) dan terendah di ${low.name} (${low.ratio!.toFixed(1)}).`,
    );
  }

  if (modelAssessment.kind === 'unavailable') {
    insights.push(
      'Model ML education_indicator_rf belum aktif atau belum memiliki hasil prediksi tersimpan di server.',
    );
  } else if (modelAssessment.kind === 'classification') {
    const topCat = modelAssessment.classificationSummary.sort((a, b) => b.count - a.count)[0];
    if (topCat) {
      insights.push(
        `Model Random Forest (klasifikasi) mengelompokkan mayoritas wilayah terprediksi ke kategori "${topCat.category}" (${topCat.count} wilayah).`,
      );
    }
  } else if (modelAssessment.kind === 'regression' && avgRls !== null) {
    insights.push(
      `Rata-rata RLS dari hasil model prediksi berada pada ${avgRls.toFixed(2)} tahun.`,
    );
  }

  const dataSources = Array.from(
    new Set(
      annualRecords
        .map((r) => r.sumber_data)
        .filter((s): s is string => typeof s === 'string' && s.trim() !== ''),
    ),
  );

  return {
    years,
    activeYear,
    kpis: {
      totalSekolah: {
        value: currAgg.schools,
        delta: calcPercentDelta(currAgg.schools, prevAgg.schools),
        deltaUnit: 'percent',
        sourceLabel: annualRecords.length > 0 ? 'Metrik Tahunan / PostGIS' : 'PostGIS Satuan Pendidikan',
      },
      totalGuru: {
        value: currAgg.teachers,
        delta: calcPercentDelta(currAgg.teachers, prevAgg.teachers),
        deltaUnit: 'percent',
        sourceLabel:
          selectedJenjang !== 'ALL'
            ? 'Hanya tersedia agregat semua jenjang'
            : 'Metrik Tahunan Pendidikan',
      },
      totalMurid: {
        value: currAgg.students,
        delta: calcPercentDelta(currAgg.students, prevAgg.students),
        deltaUnit: 'percent',
        sourceLabel:
          selectedJenjang === 'SMK'
            ? 'Data murid SMK belum tersedia di API'
            : 'Metrik Tahunan (SD, SMP, SMA)',
      },
      rataRataRls: {
        value: avgRls,
        delta: null,
        deltaUnit: avgRls !== null ? 'point' : null,
        labelSuffix: rlsIsPredictedOnly
          ? ' (Prediksi)'
          : rlsIsMixed
            ? ' (Aktual & Prediksi)'
            : actualRlsValues.length > 0
              ? ' (Aktual)'
              : '',
        sourceLabel: rlsIsPredictedOnly
          ? 'Prediksi Model ML (bukan nilai aktual)'
          : avgRls !== null
            ? 'Data Aktual & Model ML education_indicator_rf'
            : 'Belum tersedia di API',
      },
    },
    regencyStats,
    jenjangStats,
    ratioTrend,
    modelAssessment,
    insights,
    dataSources,
  };
}
