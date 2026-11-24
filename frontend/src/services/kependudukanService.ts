import api from '../api/axios';
import { IS_DEMO_MODE } from '../config/appMode';
import type { PendudukItem, CreatePendudukInput } from './types';
import { loadStoredData, saveStoredData } from './mockStorage';
import { kependudukanCluster2024 } from '../data/kependudukan';

const STORAGE_KEY = 'geoportal_data_kependudukan';

// Sesuaikan dengan route backend yang sebenarnya.
const POPULATION_ENDPOINT = '/kependudukan/populations';
const POPULATION_CLUSTER_ENDPOINT = '/kependudukan/population-clusters';

// Sesuaikan dengan route ML yang sebenarnya.
const ML_PREDICTION_ENDPOINT = '/v1/ml/predictions';

export const initialKependudukanData: PendudukItem[] =
  kependudukanCluster2024.map((row, index) => ({
    id: index + 1,
    wilayah: row.kabupatenKota,
    kecamatan: row.kabupatenKota,
    total_penduduk: row.jumlahPenduduk,
    laki_laki: null,
    perempuan: null,
    luas_km2: 0,
    kepadatan: row.kepadatanPerKm2,
    tahun: 2024,
  }));

/**
 * Mengambil payload dari beberapa bentuk response API:
 * - { data: [...] }
 * - { data: { data: [...] } } (Laravel pagination)
 * - object langsung
 */
function unwrapResponse<T>(responseData: unknown): T {
  if (
    responseData &&
    typeof responseData === 'object' &&
    'data' in responseData
  ) {
    const outerData = (responseData as { data?: unknown }).data;

    if (
      outerData &&
      typeof outerData === 'object' &&
      'data' in outerData
    ) {
      return (outerData as { data: T }).data;
    }

    return outerData as T;
  }

  return responseData as T;
}

function getLocalData(): PendudukItem[] {
  return loadStoredData<PendudukItem>(
    STORAGE_KEY,
    initialKependudukanData
  );
}

function saveLocalData(items: PendudukItem[]): void {
  saveStoredData(STORAGE_KEY, items);
}

function calculatePopulation(input: {
  laki_laki: number | null;
  perempuan: number | null;
  luas_km2: number;
}) {
  const total = Number(input.laki_laki ?? 0) + Number(input.perempuan ?? 0);
  const luas = Number(input.luas_km2);

  if (!Number.isFinite(total) || total < 0) {
    throw new Error('Jumlah penduduk tidak valid.');
  }

  if (!Number.isFinite(luas) || luas <= 0) {
    throw new Error('Luas wilayah harus lebih besar dari 0.');
  }

  return {
    total_penduduk: total,
    kepadatan: Math.round(total / luas),
  };
}

function normalizePopulationItem(item: PendudukItem | Record<string, unknown>): PendudukItem {
  const raw = item as Record<string, unknown>;
  const total = Number(raw.total_penduduk ?? raw.jumlah_penduduk ?? 0);
  const lakiLaki = raw.laki_laki == null ? null : Number(raw.laki_laki);
  const perempuan = raw.perempuan == null ? null : Number(raw.perempuan);
  const luas = Number(raw.luas_km2 ?? 0);

  return {
    id: Number(raw.id),
    wilayah: String(raw.wilayah ?? 'Aceh'),
    kecamatan: String(raw.kecamatan ?? 'Tidak diketahui'),
    total_penduduk: total,
    laki_laki: lakiLaki,
    perempuan: perempuan,
    luas_km2: luas,
    kepadatan: Number(raw.kepadatan ?? (luas > 0 ? Math.round(total / luas) : 0)),
    tahun: Number(raw.tahun ?? 2024),
  };
}

function defaultPopulationArea() {
  return {
    type: 'MultiPolygon',
    coordinates: [[[
      [95.20, 5.20],
      [95.28, 5.20],
      [95.28, 5.26],
      [95.20, 5.26],
      [95.20, 5.20],
    ]]],
  };
}

export const kependudukanService = {
  async getAll(): Promise<PendudukItem[]> {
    if (IS_DEMO_MODE) {
      return getLocalData();
    }

    const response = await api.get(POPULATION_CLUSTER_ENDPOINT);
    const items = unwrapResponse<unknown>(response.data);

    if (!Array.isArray(items)) {
      throw new Error('Format response daftar kependudukan dari API tidak valid.');
    }

    const normalized = (items as Array<Record<string, unknown>>).map((item) => ({
      id: Number(item.id),
      wilayah: String(item.nama_wilayah ?? item.wilayah ?? 'Aceh'),
      kecamatan: String(item.nama_wilayah ?? item.kecamatan ?? 'Tidak diketahui'),
      total_penduduk: Number(item.jumlah_penduduk ?? item.total_penduduk ?? 0),
      laki_laki: null,
      perempuan: null,
      luas_km2: 0,
      kepadatan: Number(item.kepadatan_penduduk_per_km2 ?? item.kepadatan ?? 0),
      tahun: Number(item.tahun ?? 2024),
    }));

    saveLocalData(normalized);
    return normalized;
  },

  async getById(id: number): Promise<PendudukItem | null> {
    if (IS_DEMO_MODE) {
      return getLocalData().find((item) => item.id === id) ?? null;
    }

    const response = await api.get(`${POPULATION_ENDPOINT}/${id}`);
    const item = unwrapResponse<PendudukItem | null>(response.data);
    if (!item) return null;
    return normalizePopulationItem(item);
  },

  async create(input: CreatePendudukInput): Promise<PendudukItem> {
    const calculated = calculatePopulation(input);

    const payload = {
      ...input,
      ...calculated,
      area: defaultPopulationArea(),
    };

    if (IS_DEMO_MODE) {
      const list = getLocalData();

      const created: PendudukItem = {
        ...payload,
        id: Date.now(),
      };

      saveLocalData([created, ...list]);
      return created;
    }

    // Jangan fallback ke localStorage jika API gagal.
    // Error akan diteruskan ke halaman agar pengguna tahu penyimpanan gagal.
    const response = await api.post(POPULATION_ENDPOINT, payload);
    const created = unwrapResponse<PendudukItem | Record<string, unknown>>(response.data);

    if (!created || !('id' in created) || created.id == null) {
      throw new Error('API tidak mengembalikan data kependudukan yang valid.');
    }

    return normalizePopulationItem(created);
  },

  async update(
    id: number,
    input: Partial<PendudukItem>
  ): Promise<PendudukItem> {
    if (IS_DEMO_MODE) {
      const list = getLocalData();
      const existing = list.find((item) => item.id === id);

      if (!existing) {
        throw new Error('Data kependudukan tidak ditemukan.');
      }

      const merged = { ...existing, ...input };
      const calculated = calculatePopulation(merged);

      const updated: PendudukItem = {
        ...merged,
        ...calculated,
        id,
      };

      saveLocalData(list.map((item) => (item.id === id ? updated : item)));
      return updated;
    }

    const response = await api.put(
      `${POPULATION_ENDPOINT}/${id}`,
      input
    );

    const updated = unwrapResponse<PendudukItem | Record<string, unknown>>(response.data);

    if (!updated || !('id' in updated) || updated.id == null) {
      throw new Error('API tidak mengembalikan data kependudukan yang valid.');
    }

    return normalizePopulationItem(updated);
  },

  async delete(id: number): Promise<boolean> {
    if (IS_DEMO_MODE) {
      const list = getLocalData();
      saveLocalData(list.filter((item) => item.id !== id));
      return true;
    }

    // Hapus di backend terlebih dahulu.
    // Jika request gagal, data lokal tidak diubah.
    await api.delete(`${POPULATION_ENDPOINT}/${id}`);
    return true;
  },

  /**
   * Memanggil layanan ML untuk prediksi kependudukan.
   * Bentuk input dan response harus disesuaikan dengan API ML kamu.
   */
  async predict<TResponse = unknown>(
    input: Record<string, unknown>
  ): Promise<TResponse> {
    if (IS_DEMO_MODE) {
      throw new Error('Prediksi ML tidak tersedia saat mode demo aktif.');
    }

    const datasetVersionId = Number(input.dataset_version_id);
    if (!Number.isInteger(datasetVersionId) || datasetVersionId <= 0) {
      throw new Error('Dataset version wajib ditetapkan untuk prediksi kependudukan.');
    }

    const row = input.row;
    if (!row || typeof row !== 'object') {
      throw new Error('Payload wilayah kependudukan wajib disertakan.');
    }

    const response = await api.post(ML_PREDICTION_ENDPOINT, {
      dataset_version_id: datasetVersionId,
      period: input.period ?? '2024',
      rows: [row],
    });
    return unwrapResponse<TResponse>(response.data);
  },
};