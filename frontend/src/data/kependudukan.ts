export type KependudukanClusterId = number;

export type KependudukanClusterRow = {
  kode: string;
  kabupatenKota: string;
  jumlahPenduduk: number;
  kepadatanPerKm2: number;
  lajuPertumbuhan: number;
  cluster: KependudukanClusterId;
};

export function summarizeClusters(rows: KependudukanClusterRow[]) {
  const counts = new Map<KependudukanClusterId, number>();

  for (const row of rows) {
    counts.set(row.cluster, (counts.get(row.cluster) ?? 0) + 1);
  }

  const keys = Array.from(counts.keys()).sort((a, b) => a - b);
  const clusterIds = keys.length > 0 ? keys : [0, 1, 2];

  return clusterIds.map((cluster) => ({
    cluster,
    count: counts.get(cluster) ?? 0,
  }));
}
