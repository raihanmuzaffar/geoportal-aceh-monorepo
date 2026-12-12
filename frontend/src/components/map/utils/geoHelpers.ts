import type { SusceptibilityLevel, AgricultureCommodity } from '../types';

/**
 * Aturan emas PostGIS vs Leaflet:
 * - GeoJSON / PostGIS: [longitude, latitude]
 * - Leaflet: [latitude, longitude]
 */

// Pusat koordinat Provinsi Aceh dan zoom default
export const ACEH_CENTER: [number, number] = [4.695135, 96.749399];
export const DEFAULT_ZOOM = 8;

/**
 * Konversi [lng, lat] GeoJSON ke [lat, lng] Leaflet
 */
export function toLatLng(coordinates: [number, number]): [number, number] {
  if (!coordinates || coordinates.length < 2) return [0, 0];
  return [coordinates[1], coordinates[0]];
}

// Alias untuk kompatibilitas
export const toLeafletLatLng = toLatLng;

/**
 * Skala warna untuk Choropleth Kepadatan Penduduk (jiwa/km2).
 * Standar visualisasi demografi bertingkat:
 * - > 1000 : Merah Tua (#800026) - Sangat Padat
 * - 500 - 1000 : Merah Oranye (#BD0026) - Padat
 * - 250 - 500 : Oranye (#E31A1C) - Sedang
 * - 100 - 250 : Kuning Keemasan (#FC4E2A) - Agak Jarang
 * - <= 100 : Hijau Muda / Kuning Cerah (#FEB24C / #78c679) - Jarang
 */
export function getPopulationDensityColor(density: number): string {
  return density > 1000
    ? '#800026'
    : density > 500
    ? '#BD0026'
    : density > 250
    ? '#E31A1C'
    : density > 100
    ? '#FC4E2A'
    : density > 50
    ? '#FD8D3C'
    : '#78c679';
}

/**
 * Skala warna untuk Zona Kerawanan Bencana (Susceptibility)
 */
export function getDisasterSusceptibilityColor(level: SusceptibilityLevel): string {
  switch (level) {
    case 'Sangat Tinggi':
      return '#dc2626'; // Red-600
    case 'Tinggi':
      return '#ea580c'; // Orange-600
    case 'Sedang':
      return '#facc15'; // Yellow-400
    case 'Rendah':
      return '#84cc16'; // Lime-500
    case 'Sangat Rendah':
      return '#22c55e'; // Green-500
    default:
      return '#94a3b8'; // Slate-400
  }
}

/**
 * Skala warna untuk Poligon Komoditas Pertanian
 */
export function getAgricultureCommodityColor(commodity: AgricultureCommodity): string {
  switch (commodity) {
    case 'Padi':
      return '#10b981'; // Emerald-500
    case 'Kelapa Sawit':
      return '#047857'; // Emerald-700
    case 'Kopi Gayo':
      return '#854d0e'; // Amber-800
    case 'Kakao':
      return '#a16207'; // Yellow-700
    case 'Jagung':
      return '#eab308'; // Yellow-500
    case 'Karet':
      return '#065f46'; // Teal-800
    default:
      return '#64748b'; // Slate-500
  }
}

/**
 * Format angka ribuan dengan pemisah titik (standar Indonesia)
 */
export function formatNumberId(value?: number): string {
  if (value === undefined || value === null || !Number.isFinite(value)) return '-';
  return new Intl.NumberFormat('id-ID').format(value);
}

/**
 * Validasi koordinat Point GeoJSON [lng, lat] sebelum dikonversi ke Leaflet.
 */
export function isValidLngLat(coordinates: unknown): coordinates is [number, number] {
  return (
    Array.isArray(coordinates) &&
    coordinates.length >= 2 &&
    typeof coordinates[0] === 'number' &&
    typeof coordinates[1] === 'number' &&
    Number.isFinite(coordinates[0]) &&
    Number.isFinite(coordinates[1])
  );
}

/**
 * Buat signature key stabil agar React-Leaflet <GeoJSON> me-remount saat fitur berubah.
 */
export function computeGeoJsonKey(
  prefix: string,
  features: ReadonlyArray<{ id?: string | number }> | undefined,
  ...suffixes: Array<string | boolean | undefined>
): string {
  const count = features?.length ?? 0;
  const firstId = count > 0 ? String(features![0]?.id ?? '0') : 'empty';
  const lastId = count > 0 ? String(features![count - 1]?.id ?? '0') : 'empty';
  const extra = suffixes.map((s) => String(s ?? 'all')).join('-');
  return `${prefix}-${extra}-${count}-${firstId}-${lastId}`;
}

export interface SafePopupRow {
  label: string;
  value: string;
  valueColor?: string;
}

export interface SafePopupOptions {
  badgeText: string;
  badgeBg?: string;
  badgeColor?: string;
  badgeBorder?: string;
  subtitle?: string;
  title: string;
  boxBg?: string;
  boxBorder?: string;
  rows: SafePopupRow[];
  footerLine1?: string;
  footerLine2?: string;
}

/**
 * Bangun elemen DOM popup Leaflet dengan `textContent` murni (bebas HTML/XSS injection).
 */
export function buildSafePopupElement(options: SafePopupOptions): HTMLElement {
  const root = document.createElement('div');
  root.style.fontFamily = 'inherit';
  root.style.fontSize = '12px';
  root.style.color = '#1e293b';
  root.style.minWidth = '230px';
  root.style.maxHeight = '260px';
  root.style.overflowY = 'auto';

  const badgeWrap = document.createElement('div');
  badgeWrap.style.marginBottom = '6px';
  const badge = document.createElement('span');
  badge.textContent = options.badgeText;
  badge.style.display = 'inline-block';
  badge.style.fontSize = '10px';
  badge.style.fontWeight = '700';
  badge.style.textTransform = 'uppercase';
  badge.style.padding = '2px 6px';
  badge.style.borderRadius = '4px';
  badge.style.backgroundColor = options.badgeBg ?? '#f1f5f9';
  badge.style.color = options.badgeColor ?? '#0f172a';
  if (options.badgeBorder) {
    badge.style.border = `1px solid ${options.badgeBorder}`;
  }
  badgeWrap.appendChild(badge);
  root.appendChild(badgeWrap);

  if (options.subtitle) {
    const sub = document.createElement('div');
    sub.textContent = options.subtitle;
    sub.style.fontSize = '10px';
    sub.style.color = '#64748b';
    sub.style.marginBottom = '4px';
    root.appendChild(sub);
  }

  const titleEl = document.createElement('div');
  titleEl.textContent = options.title;
  titleEl.style.fontSize = '13px';
  titleEl.style.fontWeight = '800';
  titleEl.style.color = '#0f172a';
  titleEl.style.marginBottom = '6px';
  titleEl.style.lineHeight = '1.3';
  root.appendChild(titleEl);

  const box = document.createElement('div');
  box.style.background = options.boxBg ?? '#f8fafc';
  box.style.border = `1px solid ${options.boxBorder ?? '#e2e8f0'}`;
  box.style.borderRadius = '8px';
  box.style.padding = '8px';
  box.style.marginBottom = '8px';

  options.rows.forEach((row, index) => {
    const rowEl = document.createElement('div');
    rowEl.style.display = 'flex';
    rowEl.style.justifyContent = 'space-between';
    rowEl.style.gap = '8px';
    if (index < options.rows.length - 1) {
      rowEl.style.marginBottom = '4px';
    }

    const labelEl = document.createElement('span');
    labelEl.textContent = row.label;
    labelEl.style.color = '#64748b';

    const valEl = document.createElement('strong');
    valEl.textContent = row.value;
    if (row.valueColor) {
      valEl.style.color = row.valueColor;
    }

    rowEl.appendChild(labelEl);
    rowEl.appendChild(valEl);
    box.appendChild(rowEl);
  });
  root.appendChild(box);

  if (options.footerLine1) {
    const f1 = document.createElement('div');
    f1.textContent = options.footerLine1;
    f1.style.fontSize = '11px';
    f1.style.color = '#64748b';
    f1.style.marginBottom = '4px';
    root.appendChild(f1);
  }

  if (options.footerLine2) {
    const f2 = document.createElement('div');
    f2.textContent = options.footerLine2;
    f2.style.fontSize = '10px';
    f2.style.color = '#94a3b8';
    f2.style.textAlign = 'center';
    f2.style.borderTop = '1px dashed #cbd5e1';
    f2.style.paddingTop = '4px';
    root.appendChild(f2);
  }

  return root;
}

/**
 * Bangun elemen DOM tooltip Leaflet dengan `textContent` murni (bebas HTML/XSS injection).
 */
export function buildSafeTooltipElement(heading: string, detail: string): HTMLElement {
  const root = document.createElement('div');
  const titleEl = document.createElement('strong');
  titleEl.textContent = heading;
  const br = document.createElement('br');
  const detailEl = document.createElement('span');
  detailEl.textContent = detail;

  root.appendChild(titleEl);
  root.appendChild(br);
  root.appendChild(detailEl);
  return root;
}
