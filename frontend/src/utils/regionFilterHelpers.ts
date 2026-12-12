export interface RegionFilterSelection {
  province_code?: string;
  regency_code?: string;
  district_code?: string;
  village_code?: string;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
}

export interface RegionMetadataPayload {
  province?: {
    id: number;
    kode_provinsi: string;
    nama_provinsi: string;
  } | null;
  regency?: {
    id: number;
    kode_kabupaten_kota: string;
    kode_kemendagri?: string | null;
    nama_kabupaten_kota: string;
    tipe_wilayah: 'Kabupaten' | 'Kota';
  } | null;
  district?: {
    id: number;
    kode_kecamatan: string;
    kode_bps?: string | null;
    nama_kecamatan: string;
  } | null;
  village?: {
    id: number;
    kode_kelurahan_desa: string;
    nama_kelurahan_desa: string;
    tipe?: 'Desa' | 'Kelurahan' | 'Gampong' | null;
  } | null;
}

/**
 * Pure cascading selection update: changing a parent level resets all descendant selections.
 */
export function applyParentRegionChange(
  previous: RegionFilterSelection,
  level: 'province' | 'regency' | 'district' | 'village',
  code: string,
  id?: number | null,
): RegionFilterSelection {
  const cleanCode = code.trim();
  if (level === 'province') {
    return {
      province_code: cleanCode || undefined,
      regency_code: undefined,
      regency_id: null,
      district_code: undefined,
      district_id: null,
      village_code: undefined,
      village_id: null,
    };
  }
  if (level === 'regency') {
    return {
      ...previous,
      regency_code: cleanCode || undefined,
      regency_id: cleanCode ? (id ?? null) : null,
      district_code: undefined,
      district_id: null,
      village_code: undefined,
      village_id: null,
    };
  }
  if (level === 'district') {
    return {
      ...previous,
      district_code: cleanCode || undefined,
      district_id: cleanCode ? (id ?? null) : null,
      village_code: undefined,
      village_id: null,
    };
  }
  return {
    ...previous,
    village_code: cleanCode || undefined,
    village_id: cleanCode ? (id ?? null) : null,
  };
}

export function buildRegionQueryParams(
  selection?: RegionFilterSelection | null,
  extra?: Record<string, string | number | boolean | null | undefined>,
): Record<string, string | number | boolean> {
  const params: Record<string, string | number | boolean> = {};

  if (selection?.province_code) params.province_code = selection.province_code;
  if (selection?.regency_code) params.regency_code = selection.regency_code;
  if (selection?.district_code) params.district_code = selection.district_code;
  if (selection?.village_code) params.village_code = selection.village_code;

  if (extra) {
    for (const [key, value] of Object.entries(extra)) {
      if (value !== undefined && value !== null && String(value).trim() !== '') {
        params[key] = value;
      }
    }
  }

  return params;
}

export function formatRegionBadge(region?: RegionMetadataPayload | null, fallback = '-'): string {
  if (!region) return fallback;
  const parts = [
    region.village?.nama_kelurahan_desa,
    region.district?.nama_kecamatan,
    region.regency?.nama_kabupaten_kota,
  ].filter(Boolean);
  return parts.length > 0 ? parts.join(', ') : fallback;
}
