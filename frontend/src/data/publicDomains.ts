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
  slug: string;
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

export const publicDomains: PublicDomain[] = [
  {
    slug: 'kependudukan',
    name: 'Kependudukan',
    status: 'available',
    statusLabel: 'Hasil clustering tersimpan',
    summary:
      'K-Means membagi 23 kabupaten/kota dari data 2024 ke dalam 3 cluster. Hasil ini berasal dari eksperimen awal, bukan prediksi langsung.',
    dataLabel: 'Hasil clustering 2024',
    modelLabel: 'K-Means, 3 cluster',
    datasets: [
      { name: 'Hasil clustering kependudukan', period: '2024' },
      { name: 'Metadata model K-Means', period: '2024' },
    ],
    sourceNote:
      'Sumber: hasil clustering kependudukan 2024 dan metadata model K-Means.',
    limitation:
      'Laju pertumbuhan penduduk pada dataset belum diverifikasi terhadap sumber resmi. Hasil clustering berasal dari eksperimen awal.',
    details: [
      { label: 'Model', value: 'K-Means', featured: true },
      { label: 'Wilayah', value: '23 kabupaten/kota', featured: true },
      { label: 'Cluster', value: '3', featured: true },
      { label: 'Silhouette', value: '0.3366', featured: true },
      { label: 'Random state', value: '42' },
      { label: 'Tahun data', value: '2024' },
    ],
    href: '/analitik/kependudukan',
  },
  {
    slug: 'kesehatan',
    name: 'Kesehatan',
    status: 'partial',
    statusLabel: 'Data mentah tersedia, model belum tersedia',
    summary:
      'Dataset jumlah rumah sakit dan jumlah tenaga kesehatan tersedia. Model analisis belum dilatih.',
    dataLabel: 'Data mentah',
    modelLabel: 'Belum tersedia',
    datasets: [
      { name: 'Jumlah rumah sakit umum', period: '2018-2023' },
      { name: 'Jumlah tenaga kesehatan', period: '2015-2024' },
    ],
    sourceNote: 'Sumber: dataset mentah kesehatan pada repositori layanan analitik.',
    limitation:
      'Model belum tersedia. Halaman ini akan menampilkan analisis setelah model dilatih.',
    details: [
      { label: 'Cakupan', value: '23 kabupaten/kota' },
      { label: 'Variabel', value: 'Rumah sakit umum, tenaga kesehatan' },
      { label: 'Periode', value: '2018-2024' },
      { label: 'Model', value: 'Belum tersedia' },
    ],
    href: '/analitik/kesehatan',
  },
  {
    slug: 'pendidikan',
    name: 'Pendidikan',
    status: 'partial',
    statusLabel: 'Konfigurasi tersedia, status model perlu diverifikasi',
    summary:
      'Target clustering distribusi murid telah dikonfigurasi untuk SD, SMP, dan SMA pada semester Ganjil 2024.',
    dataLabel: 'Dataset murid 2024',
    modelLabel: 'K-Means, 3 cluster',
    datasets: [
      { name: 'Jumlah murid SD', period: '2024 Ganjil' },
      { name: 'Jumlah murid SMP', period: '2024 Ganjil' },
      { name: 'Jumlah murid SMA', period: '2024 Ganjil' },
    ],
    sourceNote:
      'Sumber: dataset murid SD, SMP, dan SMA pada repositori layanan analitik.',
    limitation:
      'Cluster menunjukkan pola distribusi jumlah murid, bukan kualitas pendidikan atau prestasi.',
    details: [
      { label: 'Cakupan', value: '23 kabupaten/kota' },
      { label: 'Variabel', value: 'SD, SMP, SMA' },
      { label: 'Cluster', value: '3' },
      { label: 'Model', value: 'K-Means' },
    ],
    href: '/analitik/pendidikan',
  },
  {
    slug: 'pertanian',
    name: 'Pertanian',
    status: 'partial',
    statusLabel: 'Data mentah tersedia, model belum tersedia',
    summary: 'Dataset produksi padi tersedia. Model analisis belum dilatih.',
    dataLabel: 'Data mentah',
    modelLabel: 'Belum tersedia',
    datasets: [
      { name: 'Produksi padi', period: '2018-2024' },
      { name: 'Rekap produksi padi provinsi', period: '2018-2023' },
    ],
    sourceNote: 'Sumber: dataset mentah pertanian pada repositori layanan analitik.',
    limitation:
      'Model belum tersedia. Halaman ini akan menampilkan analisis setelah model dilatih.',
    details: [
      { label: 'Cakupan', value: '23 kabupaten/kota' },
      { label: 'Variabel', value: 'Produksi padi (ton)' },
      { label: 'Periode', value: '2018-2024' },
      { label: 'Model', value: 'Belum tersedia' },
    ],
    href: '/analitik/pertanian',
  },
  {
    slug: 'kebencanaan',
    name: 'Kebencanaan',
    status: 'unavailable',
    statusLabel: 'Data dan model belum tersedia',
    summary:
      'Belum ada dataset kebencanaan dan model analisis. Tidak ada peta zona rawan, skor, atau prediksi yang ditampilkan.',
    dataLabel: 'Belum tersedia',
    modelLabel: 'Belum tersedia',
    datasets: [],
    sourceNote: 'Tidak ada dataset kebencanaan pada repositori saat ini.',
    limitation:
      'Halaman ini tidak menampilkan peta zona rawan, skor, atau prediksi sampai dataset tersedia.',
    href: '/analitik/kebencanaan',
  },
];

export function getPublicDomain(slug: string) {
  return publicDomains.find((domain) => domain.slug === slug);
}
