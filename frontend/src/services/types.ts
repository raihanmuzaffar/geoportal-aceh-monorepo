/**
 * Standard API and Domain Service Types
 * Aligned cleanly with Laravel PostgreSQL/PostGIS backend schemas.
 */

import type { RegionMetadataPayload } from './regionService';

export interface ApiResponse<T> {
  success: boolean;
  message?: string;
  data: T;
  meta?: PaginationMeta;
}

export interface PaginationMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page?: number;
}

export interface PaginatedResponse<T> {
  data: T[];
  meta: PaginationMeta;
}

// ==========================================
// 1. Kependudukan Domain (/kependudukan/populations)
// ==========================================
export interface PendudukItem {
  id: number;
  wilayah: string;
  kecamatan: string;
  total_penduduk: number;
  laki_laki: number | null;
  perempuan: number | null;
  luas_km2: number;
  kepadatan: number; // jiwa/km2
  tahun: number;
  min_lng: number | null;
  min_lat: number | null;
  max_lng: number | null;
  max_lat: number | null;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  region?: RegionMetadataPayload | null;
}

export interface CreatePendudukInput {
  wilayah: string;
  kecamatan: string;
  total_penduduk?: number;
  jumlah_penduduk?: number;
  laki_laki: number;
  perempuan: number;
  luas_km2: number;
  tahun: number;
  min_lng: number;
  min_lat: number;
  max_lng: number;
  max_lat: number;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  province_code?: string;
  regency_code?: string;
  district_code?: string;
  village_code?: string;
}

// ==========================================
// 2. Kesehatan Domain (/kesehatan/facilities)
// ==========================================
export type FaskesApiType = 'RS' | 'Puskesmas' | 'Klinik';

export interface FaskesItem {
  id: number;
  nama_faskes: string;
  jenis: FaskesApiType;
  alamat: string;
  status_aktif?: boolean;
  services_count?: number | null;
  longitude: number | null;
  latitude: number | null;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  region?: RegionMetadataPayload | null;
}

export interface CreateFaskesInput {
  nama_faskes: string;
  jenis: FaskesApiType;
  alamat: string;
  status_aktif?: boolean;
  longitude: number;
  latitude: number;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  province_code?: string;
  regency_code?: string;
  district_code?: string;
  village_code?: string;
}

// ==========================================
// 3. Pendidikan Domain (/pendidikan/schools)
// ==========================================
export type SekolahLevel = 'SD' | 'SMP' | 'SMA' | 'SMK';

export interface SekolahItem {
  id: number;
  nama_sekolah: string;
  jenjang: SekolahLevel;
  jenjang_id?: number | null;
  jenjang_detail?: {
    id: number;
    kode_jenjang: string;
    nama_jenjang: string;
  } | null;
  status: 'Negeri' | 'Swasta';
  longitude: number | null;
  latitude: number | null;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  region?: RegionMetadataPayload | null;
}

export interface CreateSekolahInput {
  nama_sekolah: string;
  jenjang: SekolahLevel;
  jenjang_id?: number | null;
  status: 'Negeri' | 'Swasta';
  longitude: number;
  latitude: number;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  province_code?: string;
  regency_code?: string;
  district_code?: string;
  village_code?: string;
}

// ==========================================
// 4. Pertanian Domain (/pertanian/lands)
// ==========================================
export interface PertanianItem {
  id: number;
  farmer_id?: number | null;
  komoditas: string;
  luas_ha: number;
  min_lng: number | null;
  min_lat: number | null;
  max_lng: number | null;
  max_lat: number | null;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  region?: RegionMetadataPayload | null;
}

export interface CreatePertanianInput {
  owner_name: string;
  farmer_id?: number | null;
  komoditas: string;
  luas_ha: number;
  min_lng: number;
  min_lat: number;
  max_lng: number;
  max_lat: number;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  province_code?: string;
  regency_code?: string;
  district_code?: string;
  village_code?: string;
}

export type UpdatePertanianInput = Partial<CreatePertanianInput>;

// ==========================================
// 5. Kebencanaan Domain (/kebencanaan/incidents)
// ==========================================
export type ImpactLevel = 'Rendah' | 'Sedang' | 'Tinggi' | 'Kritis';
export type IncidentVerificationStatus = 'pending' | 'verified' | 'rejected';

export interface BencanaItem {
  id: number;
  jenis_bencana: string;
  wilayah: string;
  kecamatan: string;
  lokasi_detail: string;
  tanggal_kejadian: string;
  tingkat_dampak: ImpactLevel;
  warga_terdampak: number;
  korban_jiwa: number;
  pengungsi: number;
  ringkasan_kerusakan: string;
  sumber_data: string;
  referensi_sumber: string;
  verification_status: IncidentVerificationStatus;
  longitude: number | null;
  latitude: number | null;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  region?: RegionMetadataPayload | null;
}

export interface CreateBencanaInput {
  jenis_bencana: string;
  wilayah: string;
  kecamatan?: string;
  lokasi_detail: string;
  tanggal_kejadian: string;
  tingkat_dampak: ImpactLevel;
  warga_terdampak: number;
  korban_jiwa?: number;
  pengungsi?: number;
  ringkasan_kerusakan?: string;
  sumber_data: string;
  referensi_sumber?: string;
  longitude: number;
  latitude: number;
  regency_id?: number | null;
  district_id?: number | null;
  village_id?: number | null;
  province_code?: string;
  regency_code?: string;
  district_code?: string;
  village_code?: string;
}
