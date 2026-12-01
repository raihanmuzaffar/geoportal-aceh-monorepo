/**
- Standard API and Domain Service Types
- Geoportal Aceh Frontend Architecture
 */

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
// 1. Kependudukan Domain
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
}

export type CreatePendudukInput = Omit<PendudukItem, 'id' | 'kepadatan' | 'total_penduduk' | 'laki_laki' | 'perempuan'> & {
  laki_laki: number;
  perempuan: number;
  total_penduduk?: number;
  kepadatan?: number;
};

// ==========================================
// 2. Kesehatan Domain
// ==========================================
export interface FaskesItem {
  id: number;
  nama_faskes: string;
  jenis: 'Rumah Sakit' | 'Puskesmas' | 'Klinik Pratama' | 'RSIA';
  wilayah: string;
  alamat: string;
  kapasitas_bed: number;
  jumlah_dokter: number;
  status: 'Aktif' | 'Renovasi' | 'Siaga';
  kontak: string;
}

export type CreateFaskesInput = Omit<FaskesItem, 'id'>;

// ==========================================
// 3. Pendidikan Domain
// ==========================================
export interface SekolahItem {
  id: number;
  nama_sekolah: string;
  jenjang: 'SD/MI' | 'SMP/MTs' | 'SMA/MA' | 'SMK' | 'Perguruan Tinggi';
  status: 'Negeri' | 'Swasta';
  wilayah: string;
  jumlah_siswa: number;
  jumlah_guru: number;
  akreditasi: 'A' | 'B' | 'C' | 'Belum Terakreditasi';
}

export type CreateSekolahInput = Omit<SekolahItem, 'id'>;

// ==========================================
// 4. Pertanian Domain
// ==========================================
export interface PertanianItem {
  id: number;
  komoditas: string;
  jenis_lahan: 'Sawah Irigasi' | 'Perkebunan Rakyat' | 'Tegal / Ladang' | 'Hortikultura';
  wilayah: string;
  luas_ha: number;
  produksi_ton: number;
  produktivitas: number; // Ton/Ha
  musim_tanam: string;
}

export type CreatePertanianInput = Omit<PertanianItem, 'id' | 'produktivitas'> & {
  produktivitas?: number;
};

// ==========================================
// 5. Kebencanaan Domain
// ==========================================
export interface BencanaItem {
  id: number | string;

  jenis_bencana:
    | 'Banjir'
    | 'Gempa'
    | 'Longsor'
    | 'Banjir Luapan'
    | 'Tanah Longsor'
    | 'Gempa Bumi'
    | 'Angin Puting Beliung'
    | 'Kebakaran Hutan';

  wilayah: string;
  lokasi_detail: string;
  tanggal_kejadian: string;

  tingkat_dampak: 'Tinggi' | 'Sedang' | 'Rendah';

  warga_terdampak: number; // Jumlah warga terdampak

  korban_jiwa?: number; // Longsor: korban jiwa
  kerugian_harta?: string; // Longsor: kerugian harta benda
  jumlah_posko?: number; // Banjir & Longsor: posko pengungsian
  jalur_evakuasi?: string; // Gempa & Longsor: jalur evakuasi

  status_penanganan: 'Tanggap Darurat' | 'Pemulihan' | 'Selesai';
}

export type CreateBencanaInput = Omit<BencanaItem, 'id'>;

export interface BmkgWeatherSlot {
  waktu_lokal: string;
  suhu_c: number | null;
  kelembapan_persen: number | null;
  kondisi: string;
  ikon_cuaca?: string | null;
  kecepatan_angin_kmh?: number | null;
  arah_angin?: string | null;
}

export interface BmkgForecastData {
  lokasi: {
    adm4: string;
    provinsi?: string;
    kotkab?: string;
    kecamatan?: string;
    desa?: string;
    lat?: number;
    lon?: number;
  };
  cuaca_saat_ini: BmkgWeatherSlot | null;
  prakiraan_berikutnya: BmkgWeatherSlot[];
}

export interface BmkgEarlyWarningItem {
  cap_code: string;
  judul: string;
  deskripsi: string;
  wilayah_terdampak?: string;
  berlaku_mulai?: string | null;
  berakhir_pada?: string | null;
  tautan_detail?: string | null;
}

export interface EvacuationFeatureItem {
  id: number | string;
  name: string;
  disaster_type: 'Banjir' | 'Gempa' | 'Longsor';
  feature_type: 'posko_pengungsian' | 'jalur_evakuasi';
  capacity?: number | null;
  status: string;
  geometry: {
    type: 'Point' | 'LineString';
    coordinates: number[] | number[][];
  } | null;
  created_at?: string;
}

export type CreateEvacuationFeatureInput = Omit<EvacuationFeatureItem, 'id' | 'created_at'>;