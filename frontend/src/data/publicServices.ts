import { getPublicDomain } from './publicDomains';

export type ServiceCategory = 'peta' | 'analitik' | 'katalog';
export type ServiceAvailability = 'available' | 'partial' | 'unavailable';

export type PublicService = {
  id: string;
  name: string;
  description: string;
  category: ServiceCategory;
  categoryLabel: string;
  availability: ServiceAvailability;
  availabilityLabel: string;
  href: string;
  keywords: string[];
  featured?: boolean;
};

const categoryLabels: Record<ServiceCategory, string> = {
  peta: 'Peta Geospasial',
  analitik: 'Analitik Sektoral',
  katalog: 'Katalog Data',
};

export const serviceCategories: {
  id: ServiceCategory | 'semua';
  label: string;
}[] = [
  { id: 'semua', label: 'Semua Layanan' },
  { id: 'peta', label: 'Peta Geospasial' },
  { id: 'analitik', label: 'Analitik Sektoral' },
  { id: 'katalog', label: 'Katalog Data' },
];

function analyticsService(
  slug: string,
  description: string,
  keywords: string[],
): PublicService {
  const domain = getPublicDomain(slug);

  return {
    id: `analitik-${slug}`,
    name: domain?.name ?? slug,
    description,
    category: 'analitik',
    categoryLabel: categoryLabels.analitik,
    availability: domain?.status ?? 'unavailable',
    availabilityLabel: domain?.statusLabel ?? 'Data dan model belum tersedia',
    href: domain?.href ?? `/analitik/${slug}`,
    keywords,
  };
}

export const publicServices: PublicService[] = [
  {
    id: 'webgis',
    name: 'WebGIS Aceh',
    description:
      'Peta interaktif Provinsi Aceh berbasis Leaflet dan PostgreSQL/PostGIS untuk enam lapisan spasial infrastruktur serta layer analisis ML berstatus PUBLISHED.',
    category: 'peta',
    categoryLabel: categoryLabels.peta,
    availability: 'partial',
    availabilityLabel: 'Status mengikuti sinkronisasi PostgreSQL/PostGIS',
    href: '/webgis',
    keywords: ['peta', 'webgis', 'leaflet', 'openstreetmap', 'esri', 'basemap', 'geojson'],
    featured: true,
  },
  analyticsService(
    'kependudukan',
    'Statistik kependudukan per wilayah dan hasil analisis K-Means clustering serta SARIMAX forecasting yang telah disetujui publikasi.',
    ['penduduk', 'cluster', 'kmeans', 'sarimax', 'demografi', 'kepadatan'],
  ),
  analyticsService(
    'kesehatan',
    'Sebaran fasilitas kesehatan serta pengelompokan klaster kapasitas layanan kesehatan wilayah berbasis K-Means berstatus PUBLISHED.',
    ['rumah sakit', 'tenaga kesehatan', 'faskes', 'klinik', 'kmeans'],
  ),
  analyticsService(
    'pendidikan',
    'Sebaran satuan pendidikan serta pemodelan indikator pendidikan antarwilayah berbasis Random Forest berstatus PUBLISHED.',
    ['sekolah', 'siswa', 'pendidikan', 'random forest'],
  ),
  analyticsService(
    'pertanian',
    'Peta poligon lahan pertanian (tanpa PII pemilik) serta tipologi klaster wilayah pertanian berbasis K-Means berstatus PUBLISHED.',
    ['padi', 'produksi', 'lahan', 'pertanian', 'kmeans'],
  ),
  analyticsService(
    'kebencanaan',
    'Rekaman kejadian, zona kerawanan, dan klasifikasi risiko historis berbasis Random Forest Classifier (bukan peringatan resmi bencana).',
    ['bencana', 'risiko', 'banjir', 'longsor', 'random forest'],
  ),
  {
    id: 'katalog-data',
    name: 'Katalog Data Geospasial',
    description:
      'Metadata skema dataset geospasial beserta sumber, periode, cakupan wilayah, dan status publikasi resmi.',
    category: 'katalog',
    categoryLabel: categoryLabels.katalog,
    availability: 'partial',
    availabilityLabel: 'Daftar dataset menunggu verifikasi dan rilis publik',
    href: '/data',
    keywords: ['katalog', 'dataset', 'metadata', 'unduh', 'data'],
  },
];
