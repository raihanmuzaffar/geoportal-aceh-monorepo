import React, { useEffect, useRef, useState } from 'react';
import {
  AlertTriangle,
  BrainCircuit,
  Check,
  ChevronDown,
  ChevronUp,
  GraduationCap,
  HeartPulse,
  Info,
  Layers3,
  ShieldAlert,
  Sprout,
  Users,
  X,
} from 'lucide-react';
import type { LayerVisibilityState } from './types';
import type { PublicGisLayerItem } from '../../services/publicIntelligenceService';

interface LayerControlProps {
  visibility: LayerVisibilityState;
  onToggleLayer: (key: keyof LayerVisibilityState) => void;
  isLoading?: boolean;
  metadata?: Record<string, { isLive: boolean; source: string; count: number }>;
  publishedMlLayers?: PublicGisLayerItem[];
  activePublishedLayerIds?: string[];
  onTogglePublishedLayer?: (layerId: string) => void;
  mlTargetFilter?: string;
  mlPeriodFilter?: string;
  mlTargetOptions?: string[];
  mlPeriodOptions?: string[];
  onMlTargetFilterChange?: (value: string) => void;
  onMlPeriodFilterChange?: (value: string) => void;
}

type LayerKey = keyof LayerVisibilityState;

interface LayerItem {
  key: LayerKey;
  label: string;
  metaKey?: string;
  unit?: string;
  icon: React.ComponentType<{ className?: string }>;
}

const layerGroups: Array<{ title: string; items: LayerItem[] }> = [
  {
    title: 'Titik fasilitas dan kejadian',
    items: [
      { key: 'schools', label: 'Sekolah dan perguruan tinggi', metaKey: 'schools', unit: 'titik', icon: GraduationCap },
      { key: 'healthFacilities', label: 'Fasilitas kesehatan', metaKey: 'health', unit: 'faskes', icon: HeartPulse },
      { key: 'disasterPoints', label: 'Titik kejadian bencana', metaKey: 'disasterPoints', unit: 'kejadian', icon: AlertTriangle },
    ],
  },
  {
    title: 'Poligon tematik',
    items: [
      { key: 'populationChoropleth', label: 'Kepadatan penduduk', metaKey: 'population', unit: 'wilayah', icon: Users },
      { key: 'agricultureLands', label: 'Lahan pertanian', metaKey: 'agriculture', unit: 'area', icon: Sprout },
      { key: 'disasterZones', label: 'Zona kerawanan bencana', metaKey: 'disasterZones', unit: 'zona', icon: ShieldAlert },
    ],
  },
];

const populationLegend = [
  { color: '#800026', label: '> 1.000 jiwa/km²' },
  { color: '#BD0026', label: '500–1.000' },
  { color: '#E31A1C', label: '250–500' },
  { color: '#FC4E2A', label: '100–250' },
  { color: '#FD8D3C', label: '51–100' },
  { color: '#78c679', label: '≤ 50' },
];

const disasterLegend = [
  { color: '#dc2626', label: 'Sangat tinggi' },
  { color: '#ea580c', label: 'Tinggi' },
  { color: '#facc15', label: 'Sedang' },
  { color: '#84cc16', label: 'Rendah' },
  { color: '#22c55e', label: 'Sangat rendah' },
];

const agricultureLegend = [
  { color: '#10b981', label: 'Padi' },
  { color: '#047857', label: 'Kelapa sawit' },
  { color: '#854d0e', label: 'Kopi gayo' },
  { color: '#a16207', label: 'Kakao' },
  { color: '#eab308', label: 'Jagung' },
  { color: '#065f46', label: 'Karet' },
];

function LegendGroup({ title, items }: { title: string; items: Array<{ color: string; label: string }> }) {
  return (
    <div className="border-t border-geoline py-3 first:border-0 first:pt-0">
      <p className="text-xs font-semibold text-navy">{title}</p>
      <ul className="mt-2 grid grid-cols-2 gap-x-3 gap-y-2">
        {items.map((item) => (
          <li key={item.label} className="flex items-center gap-2 text-xs text-geoink-muted">
            <span
              aria-hidden="true"
              className="h-3 w-3 shrink-0 rounded-sm border border-geoline-strong"
              style={{ backgroundColor: item.color }}
            />
            {item.label}
          </li>
        ))}
      </ul>
    </div>
  );
}

export const LayerControl: React.FC<LayerControlProps> = ({
  visibility,
  onToggleLayer,
  isLoading = false,
  metadata = {},
  publishedMlLayers = [],
  activePublishedLayerIds = [],
  onTogglePublishedLayer,
  mlTargetFilter = '',
  mlPeriodFilter = '',
  mlTargetOptions = [],
  mlPeriodOptions = [],
  onMlTargetFilterChange,
  onMlPeriodFilterChange,
}) => {
  const [activePanel, setActivePanel] = useState<'layers' | 'legend' | null>(null);
  const containerRef = useRef<HTMLDivElement>(null);
  const layersButtonRef = useRef<HTMLButtonElement>(null);
  const legendButtonRef = useRef<HTMLButtonElement>(null);
  const mlFilterActive = Boolean(mlTargetFilter || mlPeriodFilter);
  const hiddenActiveCount = activePublishedLayerIds.filter(
    (id) => !publishedMlLayers.some((layer) => layer.id === id),
  ).length;

  useEffect(() => {
    if (!activePanel) return;

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setActivePanel(null);
        if (activePanel === 'layers') layersButtonRef.current?.focus();
        else legendButtonRef.current?.focus();
      }
    };

    const handlePointerDown = (event: MouseEvent) => {
      if (!containerRef.current?.contains(event.target as Node)) {
        setActivePanel(null);
      }
    };

    document.addEventListener('keydown', handleKeyDown);
    document.addEventListener('mousedown', handlePointerDown);
    return () => {
      document.removeEventListener('keydown', handleKeyDown);
      document.removeEventListener('mousedown', handlePointerDown);
    };
  }, [activePanel]);

  const close = (focus: 'layers' | 'legend') => {
    setActivePanel(null);
    if (focus === 'layers') layersButtonRef.current?.focus();
    else legendButtonRef.current?.focus();
  };

  return (
    <div ref={containerRef} className="relative z-[1000]">
      <div className="flex items-center gap-2">
        <button
          ref={layersButtonRef}
          type="button"
          onClick={() => setActivePanel((previous) => (previous === 'layers' ? null : 'layers'))}
          aria-expanded={activePanel === 'layers'}
          aria-controls="layer-panel"
          title="Atur lapisan spasial"
          className={`flex min-h-11 items-center gap-2 rounded-geo border px-3 text-xs font-medium shadow-sm sm:text-sm ${
            activePanel === 'layers'
              ? 'border-azure bg-azure text-white'
              : 'border-geoline bg-white text-navy hover:bg-shell'
          }`}
        >
          <Layers3 className="h-4 w-4" aria-hidden="true" />
          <span>Lapisan</span>
          {activePanel === 'layers' ? (
            <ChevronUp className="h-4 w-4" aria-hidden="true" />
          ) : (
            <ChevronDown className="h-4 w-4" aria-hidden="true" />
          )}
        </button>

        <button
          ref={legendButtonRef}
          type="button"
          onClick={() => setActivePanel((previous) => (previous === 'legend' ? null : 'legend'))}
          aria-expanded={activePanel === 'legend'}
          aria-controls="legend-panel"
          title="Lihat legenda peta"
          className={`flex min-h-11 items-center gap-2 rounded-geo border px-3 text-xs font-medium shadow-sm sm:text-sm ${
            activePanel === 'legend'
              ? 'border-azure bg-azure text-white'
              : 'border-geoline bg-white text-navy hover:bg-shell'
          }`}
        >
          <Info className="h-4 w-4" aria-hidden="true" />
          <span className="hidden sm:inline">Legenda</span>
        </button>
      </div>

      {activePanel === 'layers' ? (
        <div
          id="layer-panel"
          className="absolute right-0 top-[calc(100%+8px)] max-h-[min(440px,62vh)] w-[min(340px,calc(100vw-32px))] overflow-y-auto rounded-geo border border-geoline bg-white shadow-geo"
        >
          <div className="sticky top-0 z-10 flex items-start justify-between gap-3 border-b border-geoline bg-white px-4 py-3">
            <div>
              <p className="text-sm font-semibold text-navy">Kontrol lapisan spasial</p>
              <p className="mt-0.5 text-xs text-geoink-muted">
                {isLoading ? 'Memuat data dari layanan.' : 'Pilih data yang ditampilkan.'}
              </p>
            </div>
            <button
              type="button"
              onClick={() => close('layers')}
              aria-label="Tutup panel lapisan"
              className="flex h-11 w-11 shrink-0 items-center justify-center rounded-geo text-geoink-muted hover:bg-shell"
            >
              <X className="h-4 w-4" aria-hidden="true" />
            </button>
          </div>

          <div className="space-y-4 p-4">
            {layerGroups.map((group) => (
              <fieldset key={group.title}>
                <legend className="mb-2 text-xs font-semibold uppercase tracking-wide text-geoink-muted">
                  {group.title}
                </legend>
                <div className="space-y-1">
                  {group.items.map((item) => {
                    const Icon = item.icon;
                    const info = item.metaKey ? metadata[item.metaKey] : undefined;
                    return (
                      <label
                        key={item.key}
                        className="flex min-h-11 cursor-pointer items-center justify-between gap-3 rounded-geo px-2 py-2 hover:bg-shell"
                      >
                        <span className="flex min-w-0 items-start gap-2.5">
                          <Icon className="mt-0.5 h-4 w-4 shrink-0 text-azure" aria-hidden="true" />
                          <span className="min-w-0">
                            <span className="block text-sm text-geoink">{item.label}</span>
                            {info ? (
                              <span className="mt-0.5 flex items-center gap-1.5 text-xs text-geoink-muted">
                                <span
                                  aria-hidden="true"
                                  className={`h-1.5 w-1.5 rounded-full ${info.isLive ? 'bg-geoteal' : 'bg-geoline-strong'}`}
                                />
                                {info.count} {item.unit ?? 'objek'} · {info.isLive ? 'layanan API' : 'katalog lokal'}
                              </span>
                            ) : null}
                          </span>
                        </span>
                        <input
                          type="checkbox"
                          checked={visibility[item.key]}
                          onChange={() => onToggleLayer(item.key)}
                          className="h-4 w-4 shrink-0 cursor-pointer rounded border-geoline-strong accent-azure"
                        />
                      </label>
                    );
                  })}
                </div>
              </fieldset>
            ))}

            <fieldset>
              <legend className="mb-2 text-xs font-semibold uppercase tracking-wide text-geoink-muted">
                Layer analisis ML (PUBLISHED)
              </legend>
              {mlTargetOptions.length > 0 || mlPeriodOptions.length > 1 ? (
                <div className="mb-2 grid grid-cols-2 gap-2">
                  <label className="block">
                    <span className="mb-1 block text-[11px] font-medium text-geoink-muted">Target ML</span>
                    <select
                      aria-label="Filter target ML"
                      value={mlTargetFilter}
                      onChange={(event) => onMlTargetFilterChange?.(event.target.value)}
                      className="min-h-9 w-full rounded-geo border border-geoline-strong bg-white px-2 text-xs text-geoink"
                    >
                      <option value="">Semua target</option>
                      {mlTargetOptions.map((target) => (
                        <option key={target} value={target}>{target}</option>
                      ))}
                    </select>
                  </label>
                  <label className="block">
                    <span className="mb-1 block text-[11px] font-medium text-geoink-muted">Periode</span>
                    <select
                      aria-label="Filter periode ML"
                      value={mlPeriodFilter}
                      onChange={(event) => onMlPeriodFilterChange?.(event.target.value)}
                      className="min-h-9 w-full rounded-geo border border-geoline-strong bg-white px-2 text-xs text-geoink"
                    >
                      <option value="">Semua periode</option>
                      {mlPeriodOptions.map((period) => (
                        <option key={period} value={period}>{period}</option>
                      ))}
                    </select>
                  </label>
                </div>
              ) : null}
              {publishedMlLayers.length === 0 ? (
                <p className="rounded-geo border border-geoline bg-shell px-3 py-2 text-xs text-geoink-muted">
                  {mlFilterActive
                    ? 'Tidak ada layer yang cocok dengan filter target/periode.'
                    : 'Belum ada layer analisis yang dipublikasikan.'}
                </p>
              ) : (
                <div className="space-y-1">
                  {publishedMlLayers.map((item) => {
                    const checked = activePublishedLayerIds.includes(item.id);
                    return (
                      <label
                        key={item.id}
                        className="flex min-h-11 cursor-pointer items-center justify-between gap-3 rounded-geo px-2 py-2 hover:bg-shell"
                      >
                        <span className="flex min-w-0 items-start gap-2.5">
                          <BrainCircuit className="mt-0.5 h-4 w-4 shrink-0 text-azure" aria-hidden="true" />
                          <span className="min-w-0">
                            <span className="block text-sm text-geoink">{item.title}</span>
                            <span className="mt-0.5 block text-xs text-geoink-muted">
                              {item.sector_name ?? item.sector} · {item.algorithm ?? 'ML'} · {item.data_period ?? '-'} ({item.features_count} fitur)
                            </span>
                          </span>
                        </span>
                        <input
                          type="checkbox"
                          checked={checked}
                          onChange={() => onTogglePublishedLayer?.(item.id)}
                          className="h-4 w-4 shrink-0 cursor-pointer rounded border-geoline-strong accent-azure"
                        />
                      </label>
                    );
                  })}
                </div>
              )}
              {hiddenActiveCount > 0 ? (
                <p role="status" className="mt-2 text-[11px] text-geoink-muted">
                  {hiddenActiveCount} layer aktif sedang disembunyikan oleh filter.
                </p>
              ) : null}
            </fieldset>

            <div className="rounded-geo border border-geoline bg-shell p-3">
              <label className="flex cursor-pointer items-start justify-between gap-3">
                <span className="flex items-start gap-2.5">
                  <BrainCircuit className="mt-0.5 h-4 w-4 shrink-0 text-geofocus" aria-hidden="true" />
                  <span>
                    <span className="block text-sm font-medium text-navy">Hanya zona hasil model</span>
                    <span className="mt-1 block text-xs leading-relaxed text-geoink-muted">
                      Menyaring zona bertanda prediksi model. Nilai keyakinan tidak selalu tersedia.
                    </span>
                  </span>
                </span>
                <input
                  type="checkbox"
                  checked={visibility.showMlPredictionsOnly}
                  onChange={() => onToggleLayer('showMlPredictionsOnly')}
                  className="mt-0.5 h-4 w-4 shrink-0 cursor-pointer rounded border-geoline-strong accent-azure"
                />
              </label>
              {visibility.showMlPredictionsOnly ? (
                <p className="mt-2 flex items-center gap-1.5 border-t border-geoline pt-2 text-xs font-medium text-geofocus">
                  <Check className="h-3.5 w-3.5" aria-hidden="true" />
                  Filter prediksi aktif
                </p>
              ) : null}
            </div>
          </div>
        </div>
      ) : null}

      {activePanel === 'legend' ? (
        <div
          id="legend-panel"
          className="absolute right-0 top-[calc(100%+8px)] w-[min(320px,calc(100vw-32px))] rounded-geo border border-geoline bg-white p-4 shadow-geo"
        >
          <div className="flex items-start justify-between gap-3">
            <div>
              <p className="text-sm font-semibold text-navy">Legenda peta</p>
              <p className="mt-0.5 text-xs text-geoink-muted">Warna mengikuti lapisan yang aktif.</p>
            </div>
            <button
              type="button"
              onClick={() => close('legend')}
              aria-label="Tutup legenda"
              className="flex h-11 w-11 shrink-0 items-center justify-center rounded-geo text-geoink-muted hover:bg-shell"
            >
              <X className="h-4 w-4" aria-hidden="true" />
            </button>
          </div>

          <div className="mt-3">
            {visibility.populationChoropleth ? <LegendGroup title="Kepadatan penduduk" items={populationLegend} /> : null}
            {visibility.disasterZones ? <LegendGroup title="Tingkat kerawanan bencana" items={disasterLegend} /> : null}
            {visibility.agricultureLands ? <LegendGroup title="Komoditas pertanian" items={agricultureLegend} /> : null}
            {activePublishedLayerIds.length > 0 ? (
              <LegendGroup
                title="Layer analisis ML terpublikasi"
                items={[
                  { color: '#1E4A3A', label: 'Cluster 0 / Kependudukan' },
                  { color: '#1677A8', label: 'Cluster 1 / Pendidikan' },
                  { color: '#8A4A20', label: 'Cluster 2 / Kebencanaan' },
                  { color: '#159A9C', label: 'Cluster 3 / Pertanian' },
                ]}
              />
            ) : null}
            {!visibility.populationChoropleth && !visibility.disasterZones && !visibility.agricultureLands && activePublishedLayerIds.length === 0 ? (
              <p className="rounded-geo bg-shell px-3 py-2 text-xs text-geoink-muted">
                Aktifkan lapisan poligon untuk melihat legenda warna.
              </p>
            ) : null}
          </div>
        </div>
      ) : null}
    </div>
  );
};

export default LayerControl;
