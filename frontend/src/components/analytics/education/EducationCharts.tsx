import { useState } from 'react';
import type {
  EducationModelAssessment,
  JenjangStatRow,
  RegencyStatRow,
  YearlyRatioPoint,
} from './educationAnalyticsUtils';

function fmtCompact(val: number | null): string {
  if (val === null || !Number.isFinite(val)) return 'n/a';
  if (val >= 1_000_000) return `${(val / 1_000_000).toFixed(1)}jt`;
  if (val >= 1_000) return `${(val / 1_000).toFixed(1)}rb`;
  return val.toLocaleString('id-ID', { maximumFractionDigits: 1 });
}

export function EducationStatsBarCard({
  regencyStats,
  jenjangStats,
  selectedRegencyCode,
  isLoading,
}: {
  regencyStats: RegencyStatRow[];
  jenjangStats: JenjangStatRow[];
  selectedRegencyCode: string;
  isLoading: boolean;
}) {
  const [mode, setMode] = useState<'regency' | 'jenjang'>('regency');

  const items =
    mode === 'regency'
      ? (() => {
          const sorted = [...regencyStats]
            .filter((r) => r.schools !== null || r.teachers !== null || r.students !== null)
            .sort((a, b) => (b.students ?? b.schools ?? 0) - (a.students ?? a.schools ?? 0));
          const top = sorted.slice(0, 6);
          if (selectedRegencyCode && !top.some((r) => r.code === selectedRegencyCode)) {
            const match = regencyStats.find((r) => r.code === selectedRegencyCode);
            if (match) {
              if (top.length >= 6) top[5] = match;
              else top.push(match);
            }
          }
          return top.map((r) => ({
            key: r.code,
            label: r.shortName,
            schools: r.schools,
            teachers: r.teachers,
            students: r.students,
            highlighted: selectedRegencyCode === r.code,
          }));
        })()
      : jenjangStats.map((j) => ({
          key: j.level,
          label: j.label,
          schools: j.schools,
          teachers: j.teachers,
          students: j.students,
          highlighted: false,
        }));

  const maxVal = Math.max(
    1,
    ...items.flatMap((it) => [it.schools ?? 0, it.teachers ?? 0, it.students ?? 0]),
  );
  const hasAnyValue = items.some(
    (it) => it.schools !== null || it.teachers !== null || it.students !== null,
  );
  const groupWidth = items.length > 0 ? 560 / items.length : 90;

  return (
    <section className="edu-card edu-col-7" aria-label="Grafik jumlah sekolah, guru, dan murid">
      <div className="edu-card-head">
        <div>
          <h2 className="edu-card-title">Jumlah Sekolah, Guru, dan Murid</h2>
          <p className="edu-card-sub">
            {mode === 'regency'
              ? 'Perbandingan kabupaten/kota berdasarkan data aktual API'
              : 'Perbandingan per jenjang pendidikan (SD, SMP, SMA, SMK)'}
          </p>
        </div>
        <div className="edu-toggle-group" role="group" aria-label="Mode tampilan statistik">
          <button
            type="button"
            className="edu-toggle-btn"
            aria-pressed={mode === 'regency'}
            onClick={() => setMode('regency')}
          >
            Per kabupaten/kota
          </button>
          <button
            type="button"
            className="edu-toggle-btn"
            aria-pressed={mode === 'jenjang'}
            onClick={() => setMode('jenjang')}
          >
            Per jenjang
          </button>
        </div>
      </div>

      {isLoading ? (
        <div className="edu-state-box" role="status">
          Memuat statistik sekolah, guru, dan murid...
        </div>
      ) : !hasAnyValue ? (
        <div className="edu-state-box">
          Belum ada data statistik sekolah, guru, atau murid untuk kombinasi filter saat ini.
        </div>
      ) : (
        <>
          <svg viewBox="0 0 560 280" className="w-full h-auto block" role="img" aria-label="Diagram batang sekolah, guru, dan murid">
            <line x1="20" y1="236" x2="540" y2="236" stroke="#d6e2f2" strokeWidth="1" />
            {items.map((it, idx) => {
              const cx = idx * groupWidth + groupWidth / 2;
              const x0 = cx - 42;
              const dimmed = mode === 'regency' && Boolean(selectedRegencyCode) && !it.highlighted;
              const series: Array<{ name: string; val: number | null; color: string }> = [
                { name: 'Sekolah', val: it.schools, color: '#1f4e9c' },
                { name: 'Guru', val: it.teachers, color: '#2a9d6f' },
                { name: 'Murid', val: it.students, color: '#f28c28' },
              ];
              return (
                <g key={it.key} opacity={dimmed ? 0.35 : 1}>
                  {series.map((s, sIdx) => {
                    const x = x0 + sIdx * 29;
                    const h = s.val !== null && s.val > 0 ? Math.max(4, (s.val / maxVal) * 196) : 0;
                    const y = 236 - h;
                    return (
                      <g key={sIdx}>
                        {s.val !== null && (
                          <rect x={x} y={y} width={24} height={h} rx={3} fill={s.color}>
                            <title>{`${it.label} - ${s.name}: ${s.val.toLocaleString('id-ID')}`}</title>
                          </rect>
                        )}
                        <text
                          x={x + 12}
                          y={s.val !== null ? y - 4 : 230}
                          textAnchor="middle"
                          fontSize="8.5"
                          fill="#12284c"
                        >
                          {fmtCompact(s.val)}
                        </text>
                      </g>
                    );
                  })}
                  <text
                    x={cx}
                    y={256}
                    textAnchor="middle"
                    fontSize="10"
                    fill="#5a6b86"
                    fontWeight={it.highlighted ? '700' : '500'}
                  >
                    {it.label.length > 13 ? `${it.label.slice(0, 12)}…` : it.label}
                  </text>
                </g>
              );
            })}
          </svg>
          <div className="edu-legend">
            <span className="edu-legend-item">
              <i className="edu-legend-swatch" style={{ backgroundColor: '#1f4e9c' }} />
              Sekolah
            </span>
            <span className="edu-legend-item">
              <i className="edu-legend-swatch" style={{ backgroundColor: '#2a9d6f' }} />
              Guru
            </span>
            <span className="edu-legend-item">
              <i className="edu-legend-swatch" style={{ backgroundColor: '#f28c28' }} />
              Murid
            </span>
          </div>
        </>
      )}
    </section>
  );
}

export function EducationRatioTrendCard({
  ratioTrend,
  isLoading,
}: {
  ratioTrend: YearlyRatioPoint[];
  isLoading: boolean;
}) {
  const validPoints = ratioTrend.filter((pt) => pt.ratio !== null && Number.isFinite(pt.ratio));

  return (
    <section className="edu-card edu-col-4" aria-label="Tren rasio murid per guru">
      <div className="edu-card-head">
        <div>
          <h2 className="edu-card-title">Rasio Murid per Guru</h2>
          <p className="edu-card-sub">Tren tahunan berdasarkan data aktual</p>
        </div>
      </div>

      {isLoading ? (
        <div className="edu-state-box" role="status">
          Memuat tren rasio murid-guru...
        </div>
      ) : validPoints.length === 0 ? (
        <div className="edu-state-box">
          Rasio murid per guru tidak tersedia untuk filter jenjang/wilayah ini.
        </div>
      ) : (
        (() => {
          const vals = validPoints.map((p) => p.ratio as number);
          const minV = Math.min(...vals) - 1;
          const maxV = Math.max(...vals) + 1;
          const span = Math.max(1, maxV - minV);
          const xStep = validPoints.length > 1 ? 260 / (validPoints.length - 1) : 0;
          const getX = (i: number) => (validPoints.length === 1 ? 160 : 30 + i * xStep);
          const getY = (v: number) => 176 - ((v - minV) / span) * 136;

          const polylinePoints = validPoints
            .map((p, i) => `${getX(i)},${getY(p.ratio as number)}`)
            .join(' ');

          return (
            <svg viewBox="0 0 320 215" className="w-full h-auto block" role="img" aria-label="Grafik garis rasio murid per guru">
              <line x1="24" y1="176" x2="296" y2="176" stroke="#d6e2f2" strokeWidth="1" />
              {validPoints.length > 1 && (
                <polyline
                  points={polylinePoints}
                  fill="none"
                  stroke="#1f4e9c"
                  strokeWidth="2.5"
                  strokeLinejoin="round"
                />
              )}
              {validPoints.map((p, i) => {
                const cx = getX(i);
                const cy = getY(p.ratio as number);
                return (
                  <g key={p.year}>
                    <circle cx={cx} cy={cy} r={4.5} fill="#1f4e9c">
                      <title>{`Tahun ${p.year}: ${(p.ratio as number).toFixed(2)} murid/guru`}</title>
                    </circle>
                    <text x={cx} y={cy - 10} textAnchor="middle" fontSize="10" fontWeight="600" fill="#12284c">
                      {(p.ratio as number).toFixed(1)}
                    </text>
                    <text x={cx} y={198} textAnchor="middle" fontSize="10" fill="#5a6b86">
                      {p.year}
                    </text>
                  </g>
                );
              })}
            </svg>
          );
        })()
      )}
    </section>
  );
}

export function EducationModelPredictionCard({
  assessment,
  isLoading,
}: {
  assessment: EducationModelAssessment;
  isLoading: boolean;
}) {
  return (
    <section className="edu-card edu-col-4" aria-label="Aktual vs Prediksi Indikator Pendidikan">
      <div className="edu-card-head">
        <div>
          <h2 className="edu-card-title">
            {assessment.kind === 'classification'
              ? 'Distribusi Prediksi Kategori Pendidikan'
              : 'Nilai Aktual vs Prediksi Model'}
          </h2>
          <p className="edu-card-sub">
            {assessment.modelVersion
              ? `Model v${assessment.modelVersion} (${assessment.framework || 'Random Forest'})`
              : 'Target education_indicator_rf'}
          </p>
        </div>
      </div>

      {isLoading ? (
        <div className="edu-state-box" role="status">
          Memeriksa hasil prediksi model ML...
        </div>
      ) : assessment.kind === 'unavailable' ? (
        <div className="edu-state-box">
          Model belum tersedia atau belum memiliki hasil prediksi aktif di backend.
        </div>
      ) : assessment.kind === 'classification' ? (
        assessment.classificationSummary.length === 0 ? (
          <div className="edu-state-box">
            Model klasifikasi aktif, namun belum ada baris prediksi wilayah.
          </div>
        ) : (
          <div className="space-y-2.5">
            {assessment.classificationSummary.map((row) => (
              <div key={row.category} className="rounded-lg border border-[#d6e2f2] bg-[#f8fafc] px-3 py-2">
                <div className="flex items-center justify-between text-xs">
                  <span className="font-semibold text-[#0e2f66]">{row.category}</span>
                  <span className="font-semibold text-[#1f4e9c]">{row.count} wilayah</span>
                </div>
                {row.avgConfidence !== null && (
                  <p className="m-0 mt-1 text-[11px] text-[#5a6b86]">
                    Rata-rata kepercayaan: {(row.avgConfidence * 100).toFixed(1)}%
                  </p>
                )}
              </div>
            ))}
          </div>
        )
      ) : assessment.actualVsPredicted.length === 0 ? (
        <div className="edu-state-box">
          Data pembanding aktual dan prediksi numerik belum tersedia pada job prediksi aktif.
        </div>
      ) : (
        (() => {
          const pts = assessment.actualVsPredicted.slice(0, 5);
          const allVals = pts.flatMap((p) => [p.actual, p.predicted]).filter((v): v is number => v !== null);
          const minV = Math.min(...allVals) * 0.9;
          const maxV = Math.max(...allVals) * 1.05;
          const span = Math.max(0.1, maxV - minV);
          const gw = 320 / pts.length;
          const toY = (v: number) => 176 - ((v - minV) / span) * 136;

          return (
            <>
              <svg viewBox="0 0 320 215" className="w-full h-auto block" role="img" aria-label="Perbandingan aktual dan prediksi">
                <line x1="16" y1="176" x2="304" y2="176" stroke="#d6e2f2" strokeWidth="1" />
                {pts.map((pt, idx) => {
                  const cx = idx * gw + gw / 2;
                  const bars: Array<{ name: string; val: number | null; color: string; offset: number }> = [
                    { name: 'Aktual', val: pt.actual, color: '#1f4e9c', offset: -22 },
                    { name: 'Prediksi', val: pt.predicted, color: '#f28c28', offset: 2 },
                  ];
                  return (
                    <g key={`${pt.label}-${idx}`}>
                      {bars.map((b, bIdx) => {
                        if (b.val === null) {
                          return (
                            <text key={bIdx} x={cx + b.offset + 9} y={170} textAnchor="middle" fontSize="8" fill="#5a6b86">
                              n/a
                            </text>
                          );
                        }
                        const y = toY(b.val);
                        const h = Math.max(4, 176 - y);
                        return (
                          <g key={bIdx}>
                            <rect x={cx + b.offset} y={y} width={18} height={h} rx={2} fill={b.color}>
                              <title>{`${pt.label} (${b.name}): ${b.val.toFixed(2)}`}</title>
                            </rect>
                            <text x={cx + b.offset + 9} y={y - 3} textAnchor="middle" fontSize="8" fill="#12284c">
                              {b.val.toFixed(1)}
                            </text>
                          </g>
                        );
                      })}
                      <text x={cx} y={198} textAnchor="middle" fontSize="9" fill="#5a6b86">
                        {pt.label.length > 9 ? `${pt.label.slice(0, 8)}…` : pt.label}
                      </text>
                    </g>
                  );
                })}
              </svg>
              <div className="edu-legend">
                <span className="edu-legend-item">
                  <i className="edu-legend-swatch" style={{ backgroundColor: '#1f4e9c' }} />
                  Aktual
                </span>
                <span className="edu-legend-item">
                  <i className="edu-legend-swatch" style={{ backgroundColor: '#f28c28' }} />
                  Prediksi
                </span>
              </div>
            </>
          );
        })()
      )}
    </section>
  );
}

export function EducationFeatureImportanceCard({
  assessment,
  isLoading,
}: {
  assessment: EducationModelAssessment;
  isLoading: boolean;
}) {
  const maxImp = assessment.featureImportance[0]?.importance || 1;
  const { regressionMetrics, classificationMetrics } = assessment;

  return (
    <section className="edu-card edu-col-4" aria-label="Faktor yang memengaruhi prediksi">
      <div className="edu-card-head">
        <div>
          <h2 className="edu-card-title">Feature Importance</h2>
          <p className="edu-card-sub">Kontribusi fitur dari model Random Forest backend</p>
        </div>
      </div>

      {isLoading ? (
        <div className="edu-state-box" role="status">
          Memuat feature importance...
        </div>
      ) : assessment.featureImportance.length === 0 ? (
        <div className="edu-state-box">
          Feature importance belum tersedia karena model belum aktif atau metrik fitur belum tercatat di backend.
        </div>
      ) : (
        <div>
          {assessment.featureImportance.map((item) => {
            const pct = Math.max(4, Math.min(100, (item.importance / maxImp) * 100));
            return (
              <div key={item.feature} className="edu-fi-row">
                <span className="edu-fi-label" title={item.label}>
                  {item.label}
                </span>
                <div className="edu-fi-track">
                  <div className="edu-fi-fill" style={{ width: `${pct}%` }} />
                </div>
                <span className="edu-fi-val">{item.importance.toFixed(2)}</span>
              </div>
            );
          })}

          {(regressionMetrics.r2 !== null ||
            regressionMetrics.mae !== null ||
            regressionMetrics.rmse !== null ||
            classificationMetrics.accuracy !== null ||
            classificationMetrics.f1 !== null) && (
            <p className="m-0 mt-3 text-[11px] text-[#5a6b86]">
              Evaluasi model:{' '}
              {assessment.kind === 'classification'
                ? [
                    classificationMetrics.accuracy !== null ? `Accuracy ${(classificationMetrics.accuracy * 100).toFixed(1)}%` : null,
                    classificationMetrics.f1 !== null ? `F1 ${classificationMetrics.f1.toFixed(3)}` : null,
                  ]
                    .filter(Boolean)
                    .join(' · ')
                : [
                    regressionMetrics.r2 !== null ? `R² ${regressionMetrics.r2.toFixed(2)}` : null,
                    regressionMetrics.mae !== null ? `MAE ${regressionMetrics.mae.toFixed(2)}` : null,
                    regressionMetrics.rmse !== null ? `RMSE ${regressionMetrics.rmse.toFixed(2)}` : null,
                  ]
                    .filter(Boolean)
                    .join(' · ')}
            </p>
          )}
        </div>
      )}
    </section>
  );
}
