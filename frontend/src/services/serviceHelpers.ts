/**
 * Shared boundary helpers for domain API services.
 * Functions to detect and handle schema-required and error states.
 */

export function toFiniteNumber(value: unknown, fallback = 0): number {
  if (value === null || value === undefined || value === '') return fallback;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : fallback;
}

/**
 * Unwraps standardized Laravel API envelopes:
 * - { data: T }
 * - { data: { data: T } } (paginated)
 * - direct payload
 */
export function unwrapApiData<T>(responseData: unknown): T {
  if (
    responseData &&
    typeof responseData === 'object' &&
    !Array.isArray(responseData) &&
    'data' in responseData
  ) {
    const outerData = (responseData as { data?: unknown }).data;
    if (
      outerData &&
      typeof outerData === 'object' &&
      !Array.isArray(outerData) &&
      'data' in outerData &&
      (outerData as { data?: unknown }).data !== undefined
    ) {
      return (outerData as { data: T }).data;
    }
    if (outerData !== undefined) {
      return outerData as T;
    }
  }
  return responseData as T;
}

export function checkApiStatus(response: unknown): {
  status: string;
  isSchemaNotReady: boolean;
  isError: boolean;
  message: string;
  missingResources?: string[];
} {
  if (!response || typeof response !== 'object') {
    return { status: 'unknown', isSchemaNotReady: false, isError: true, message: 'Response tidak valid' };
  }

  const payload = response as Record<string, unknown>;

  // Check for MIGRATION_REQUIRED schema status
  if (payload.status === 'MIGRATION_REQUIRED' && payload.code === 'SCHEMA_NOT_READY') {
    return {
      status: payload.status,
      isSchemaNotReady: true,
      isError: true,
      message: String(payload.message ?? 'Schema tidak ready'),
      missingResources: Array.isArray(payload.missing_resources) ? payload.missing_resources : undefined,
    };
  }

  // Check for 403 RBAC status
  if (payload.status === 'error' && payload.code === 'FORBIDDEN') {
    return {
      status: '403',
      isSchemaNotReady: false,
      isError: true,
      message: String(payload.message ?? 'Akses ditolak'),
      missingResources: undefined,
    };
  }

  // Check for other error statuses
  if (payload.status === 'error' || payload.status === 'failed') {
    return {
      status: payload.status,
      isSchemaNotReady: false,
      isError: true,
      message: String(payload.message ?? 'Terjadi kesalahan'),
      missingResources: undefined,
    };
  }

  return { status: 'success', isSchemaNotReady: false, isError: false, message: '' };
}

export type ApiErrorKind =
  | 'schema'
  | 'bad_request'
  | 'forbidden'
  | 'unauthorized'
  | 'not_found'
  | 'conflict'
  | 'gone'
  | 'payload_too_large'
  | 'validation'
  | 'rate_limited'
  | 'server'
  | 'network'
  | 'error';

const SENSITIVE_SERVER_LEAK_RE =
  /SQLSTATE|PDOException|Stack trace|Traceback \(most recent call last\)|vendor\/laravel|App\\|<html|<!doctype|APP_KEY|DB_PASSWORD|ML_SERVICE_API_KEY/i;

function safeServerText(raw: string | undefined, fallback: string): string {
  if (!raw || raw.trim() === '' || SENSITIVE_SERVER_LEAK_RE.test(raw)) {
    return fallback;
  }
  return raw.trim();
}

/**
 * Classifies a rejected Axios error into a UI-actionable kind so pages can
 * distinguish schema-not-ready (503), RBAC (403), legacy deprecated targets (410),
 * payload limits (413), validation (422), and gateway/server failures without leaking traces.
 * Never converts a 503 into empty success data.
 */
export function classifyApiError(error: unknown): {
  kind: ApiErrorKind;
  status?: number;
  message: string;
  missingResources?: string[];
} {
  const response = (
    error as { response?: { status?: number; data?: Record<string, unknown> } } | null
  )?.response;
  const status = response?.status;
  const data = response?.data && typeof response.data === 'object' ? response.data : undefined;
  const code = typeof data?.code === 'string' ? data.code : undefined;
  const serverMessage = typeof data?.message === 'string' ? data.message : undefined;

  if (status === 503 && (data?.status === 'MIGRATION_REQUIRED' || code === 'SCHEMA_NOT_READY')) {
    return {
      kind: 'schema',
      status,
      message: safeServerText(
        serverMessage,
        'Schema basis data belum tersedia. Migrasi diperlukan.'
      ),
      missingResources: Array.isArray(data?.missing_resources)
        ? (data?.missing_resources as string[])
        : undefined,
    };
  }
  if (status === 400) {
    return {
      kind: 'bad_request',
      status,
      message: safeServerText(
        serverMessage,
        'Permintaan tidak valid. Periksa kembali parameter atau format data yang dikirim.'
      ),
    };
  }
  if (status === 401) {
    return { kind: 'unauthorized', status, message: 'Sesi tidak valid. Silakan masuk kembali.' };
  }
  if (status === 403) {
    return {
      kind: 'forbidden',
      status,
      message: 'AKSES DITOLAK: Anda tidak memiliki izin untuk data ini. Hubungi administrator.',
    };
  }
  if (status === 404) {
    return {
      kind: 'not_found',
      status,
      message: safeServerText(serverMessage, 'Data tidak ditemukan.'),
    };
  }
  if (status === 409) {
    return {
      kind: 'conflict',
      status,
      message: safeServerText(
        serverMessage,
        'Permintaan bertentangan dengan status data saat ini.'
      ),
    };
  }
  if (status === 410) {
    return {
      kind: 'gone',
      status,
      message: safeServerText(
        serverMessage,
        'Target atau endpoint legacy ini telah dihentikan dan tidak lagi didukung (HTTP 410).'
      ),
    };
  }
  if (status === 413) {
    return {
      kind: 'payload_too_large',
      status,
      message: safeServerText(
        serverMessage,
        'Ukuran berkas atau data melebihi batas maksimum unggahan yang diizinkan (HTTP 413).'
      ),
    };
  }
  if (status === 422) {
    return {
      kind: 'validation',
      status,
      message: safeServerText(
        serverMessage,
        'Data yang dikirim belum memenuhi aturan validasi.'
      ),
    };
  }
  if (status === 429) {
    return {
      kind: 'rate_limited',
      status,
      message: safeServerText(
        serverMessage,
        'Terlalu banyak permintaan dalam waktu singkat. Coba lagi sebentar lagi.'
      ),
    };
  }
  if (status === 502) {
    return {
      kind: 'server',
      status,
      message: 'Layanan hulu sedang tidak dapat dijangkau sementara (HTTP 502). Silakan coba sesaat lagi.',
    };
  }
  if (status === 503) {
    return {
      kind: 'server',
      status,
      message: 'Layanan sedang tidak tersedia sementara (HTTP 503). Silakan coba sesaat lagi.',
    };
  }
  if (typeof status === 'number' && status >= 500) {
    return {
      kind: 'server',
      status,
      message: 'Layanan server sedang mengalami kendala internal. Silakan coba sesaat lagi.',
    };
  }
  if (!response) {
    return { kind: 'network', message: 'Tidak terhubung ke server. Periksa koneksi Anda.' };
  }
  return {
    kind: 'error',
    status,
    message: safeServerText(serverMessage, 'Terjadi kesalahan saat memuat data.'),
  };
}

export interface GeoJsonPointGeometry {
  type: 'Point';
  coordinates: [number, number];
}

export interface GeoJsonMultiPolygonGeometry {
  type: 'MultiPolygon';
  coordinates: number[][][][];
}

export function extractPaginationInfo(payload: unknown): {
  items: unknown[];
  lastPage: number;
} {
  if (Array.isArray(payload)) {
    return { items: payload, lastPage: 1 };
  }

  if (payload && typeof payload === 'object') {
    const root = payload as Record<string, unknown>;
    const meta = root.meta as Record<string, unknown> | undefined;
    const outerData = root.data;

    if (Array.isArray(outerData)) {
      const lastPage = Math.max(1, toFiniteNumber(meta?.last_page ?? root.last_page, 1));
      return { items: outerData, lastPage };
    }

    if (outerData && typeof outerData === 'object' && !Array.isArray(outerData)) {
      const nested = outerData as Record<string, unknown>;
      if (Array.isArray(nested.data)) {
        const nestedMeta = nested.meta as Record<string, unknown> | undefined;
        const lastPage = Math.max(
          1,
          toFiniteNumber(nested.last_page ?? nestedMeta?.last_page ?? meta?.last_page, 1)
        );
        return { items: nested.data, lastPage };
      }
    }
  }

  return { items: [], lastPage: 1 };
}

export async function fetchAllPaginated<T>(
  fetchPage: (page: number) => Promise<unknown>,
  maxPages = 50
): Promise<T[]> {
  const firstPayload = await fetchPage(1);
  const firstPage = extractPaginationInfo(firstPayload);
  const allItems = [...firstPage.items] as T[];
  const totalPages = Math.min(firstPage.lastPage, maxPages);

  for (let page = 2; page <= totalPages; page += 1) {
    const pagePayload = await fetchPage(page);
    const extracted = extractPaginationInfo(pagePayload);
    allItems.push(...(extracted.items as T[]));
  }

  return allItems;
}

export function isValidCoordinatePair(lng: number, lat: number): boolean {
  return (
    Number.isFinite(lng) &&
    Number.isFinite(lat) &&
    lng >= -180 &&
    lng <= 180 &&
    lat >= -90 &&
    lat <= 90
  );
}

export function buildGeoJsonPoint(lng: number, lat: number): GeoJsonPointGeometry {
  if (!isValidCoordinatePair(lng, lat)) {
    throw new Error('Koordinat Point tidak valid (longitude -180..180, latitude -90..90).');
  }
  return {
    type: 'Point',
    coordinates: [Number(lng), Number(lat)],
  };
}

export function buildGeoJsonMultiPolygonFromBbox(
  minLng: number,
  minLat: number,
  maxLng: number,
  maxLat: number
): GeoJsonMultiPolygonGeometry {
  if (!isValidCoordinatePair(minLng, minLat) || !isValidCoordinatePair(maxLng, maxLat)) {
    throw new Error('Batas koordinat poligon berada di luar rentang geografis yang valid.');
  }
  if (minLng >= maxLng || minLat >= maxLat) {
    throw new Error('Koordinat minimum poligon harus lebih kecil dari koordinat maksimum.');
  }
  return {
    type: 'MultiPolygon',
    coordinates: [[[
      [Number(minLng), Number(minLat)],
      [Number(maxLng), Number(minLat)],
      [Number(maxLng), Number(maxLat)],
      [Number(minLng), Number(maxLat)],
      [Number(minLng), Number(minLat)],
    ]]],
  };
}

export function extractPointCoordinates(
  geometry: unknown
): { longitude: number; latitude: number } | null {
  if (!geometry || typeof geometry !== 'object') return null;
  const g = geometry as { type?: unknown; coordinates?: unknown };
  if (g.type !== 'Point' || !Array.isArray(g.coordinates) || g.coordinates.length < 2) {
    return null;
  }
  const lng = Number(g.coordinates[0]);
  const lat = Number(g.coordinates[1]);
  if (!isValidCoordinatePair(lng, lat)) return null;
  return { longitude: lng, latitude: lat };
}

export function extractBboxCoordinates(
  geometry: unknown
): { min_lng: number; min_lat: number; max_lng: number; max_lat: number } | null {
  if (!geometry || typeof geometry !== 'object') return null;
  const coords: Array<[number, number]> = [];
  const walk = (node: unknown) => {
    if (!Array.isArray(node)) return;
    if (node.length >= 2 && typeof node[0] === 'number' && typeof node[1] === 'number') {
      if (isValidCoordinatePair(node[0], node[1])) {
        coords.push([node[0], node[1]]);
      }
      return;
    }
    for (const child of node) walk(child);
  };
  walk((geometry as { coordinates?: unknown }).coordinates);
  if (coords.length === 0) return null;

  let minLng = coords[0][0];
  let maxLng = coords[0][0];
  let minLat = coords[0][1];
  let maxLat = coords[0][1];
  for (const [lng, lat] of coords) {
    if (lng < minLng) minLng = lng;
    if (lng > maxLng) maxLng = lng;
    if (lat < minLat) minLat = lat;
    if (lat > maxLat) maxLat = lat;
  }
  return { min_lng: minLng, min_lat: minLat, max_lng: maxLng, max_lat: maxLat };
}
