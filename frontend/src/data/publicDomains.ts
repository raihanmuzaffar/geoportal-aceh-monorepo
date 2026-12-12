export type DomainStatus = 'available' | 'partial' | 'unavailable';

export type DomainDetail = {
  label: string;
  value: string;
  featured?: boolean;
};

export type DatasetEntry = {
  name: string;
  period?: string;
};

export type PublicDomain = {
  slug: 'kependudukan' | 'kesehatan' | 'pendidikan' | 'pertanian' | 'kebencanaan';
  name: string;
  status: DomainStatus;
  statusLabel: string;
  summary: string;
  dataLabel: string;
  modelLabel: string;
  datasets: DatasetEntry[];
  sourceNote: string;
  limitation?: string;
  details?: DomainDetail[];
  href: string;
};

/**
 * Structural domain definitions without static statistical claims or fake ML results.
 * Live counts, status, and model provenance must come from /api/public/home-summary.
 */
export const publicDomains: PublicDomain[] = [
  {
    slug: 'kependudukan',
    name: 'Kependudukan',
    status: 'unavailable',
    statusLabel: 'Menunggu sinkronisasi data',
    summary:
      'Data populasi wilayah kecamatan/kabupaten serta analisis clustering dan forecasting kependudukan Aceh.',
    dataLabel: 'Dari database PostgreSQL',
    modelLabel: 'Belum ada model aktif',
    datasets: [],
    sourceNote:
      'Sumber data berasal langsung dari tabel populations, population_cluster_results, dan model ML aktif tervalidasi.',
    limitation:
      'Metrik dan hasil clustering hanya ditampilkan apabila model aktif dan hasil prediksi tersimpan di database.',
    href: '/analitik/kependudukan',
  },
  {
    slug: 'kesehatan',
    name: 'Kesehatan',
    status: 'unavailable',
    statusLabel: 'Menunggu sinkronisasi data',
    summary:
      'Sebaran fasilitas kesehatan (RS, Puskesmas, Klinik) beserta pengelompokan klaster kapasitas layanan kesehatan wilayah berbasis K-Means tanpa PII.',
    dataLabel: 'Dari database PostgreSQL',
    modelLabel: 'Belum ada model aktif',
    datasets: [],
    sourceNote:
      'Sumber data berasal langsung dari agregat tabel health_facilities, layanan kesehatan wilayah, dan model ML aktif tervalidasi.',
    limitation:
      'Analisis klaster wilayah kesehatan bersifat eksploratif non-klinis dan hanya ditampilkan apabila model aktif terlatih tersedia di database.',
    href: '/analitik/kesehatan',
  },
  {
    slug: 'pendidikan',
    name: 'Pendidikan',
    status: 'unavailable',
    statusLabel: 'Menunggu sinkronisasi data',
    summary:
      'Sebaran satuan pendidikan (SD, SMP, SMA, SMK) serta analisis indikator pendidikan antarwilayah berbasis Random Forest.',
    dataLabel: 'Dari database PostgreSQL',
    modelLabel: 'Belum ada model aktif',
    datasets: [],
    sourceNote:
      'Sumber data berasal langsung dari tabel schools, jenjang pendidikan, dan model Random Forest aktif tervalidasi.',
    limitation:
      'Prediksi indikator pendidikan hanya ditampilkan apabila model aktif dan dataset tervalidasi tersedia di database.',
    href: '/analitik/pendidikan',
  },
  {
    slug: 'pertanian',
    name: 'Pertanian',
    status: 'unavailable',
    statusLabel: 'Menunggu sinkronisasi data',
    summary:
      'Peta poligon lahan pertanian komoditas unggulan serta klasterisasi tipologi wilayah pertanian berbasis K-Means multi-indikator.',
    dataLabel: 'Dari database PostgreSQL',
    modelLabel: 'Belum ada model aktif',
    datasets: [],
    sourceNote:
      'Sumber data berasal langsung dari tabel agricultural_lands (tanpa data pemilik) dan model K-Means aktif tervalidasi.',
    limitation:
      'Klasterisasi wilayah pertanian memerlukan minimal dua indikator numerik lengkap dan hanya ditampilkan apabila model aktif tersedia.',
    href: '/analitik/pertanian',
  },
  {
    slug: 'kebencanaan',
    name: 'Kebencanaan',
    status: 'unavailable',
    statusLabel: 'Menunggu sinkronisasi data',
    summary:
      'Pencatatan kejadian bencana, zona kerawanan, dan klasifikasi risiko kebencanaan historis berbasis Random Forest Classifier.',
    dataLabel: 'Dari database PostgreSQL',
    modelLabel: 'Belum ada model aktif',
    datasets: [],
    sourceNote:
      'Sumber data berasal langsung dari tabel disaster_incidents, disaster_zones, dan model klasifikasi risiko historis aktif.',
    limitation:
      'Klasifikasi risiko hanya merupakan indikasi historis tanpa fitur dampak pascakejadian dan hanya ditampilkan dari rekaman tervalidasi.',
    href: '/analitik/kebencanaan',
  },
];

export function getPublicDomain(slug: string) {
  return publicDomains.find((domain) => domain.slug === slug);
}
