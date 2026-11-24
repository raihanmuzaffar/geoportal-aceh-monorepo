# Fondasi ML Multi-Sektor

## Status Implementasi

Fondasi bersama sudah tersedia untuk:

- kependudukan;
- pendidikan;
- kesehatan;
- pertanian;
- kebencanaan.

Kependudukan mempertahankan cluster BPS sebagai implementasi yang sudah ada.
Pendidikan memiliki vertical slice K-Means untuk clustering distribusi jumlah
murid SD, SMP, dan SMA. Lifecycle Pendidikan telah memiliki endpoint, job,
registry, approval, dan hasil prediksi. Prediksi dropout tetap belum tersedia.

Kesehatan, pertanian, dan kebencanaan tercatat sebagai target `not_ready`.
Sektor tersebut tidak menampilkan prediksi buatan dan belum memiliki model aktif.

## Konteks Register

Registry database menggunakan:

- `ml_sectors` untuk sektor;
- `ml_targets` untuk target dan jenis tugas;
- `sector_id`, `target_id`, dan `task_type` pada dataset, model, training,
  prediction, dan approval.

Katalog dapat diambil melalui:

```text
GET /api/v1/ml/catalog
GET /api/v1/ml/catalog/{sector}
```

## Target Pendidikan

Target pertama adalah `student_distribution_cluster`.

Fitur:

- jumlah murid SD;
- jumlah murid SMP;
- jumlah murid SMA.

Periode:

- 2024 semester Ganjil.

Algoritma:

- K-Means dengan 3 cluster.

Metrik:

- silhouette score;
- Davies-Bouldin index;
- Calinski-Harabasz score.

Interpretasi yang aman:

- cluster adalah pola distribusi jumlah murid;
- cluster bukan peringkat kualitas pendidikan;
- cluster bukan prediksi prestasi atau kebutuhan sumber daya.

## Alur Lifecycle

1. Admin mengunggah atau memilih dataset.
2. Sistem menyimpan dataset dan versinya.
3. Sistem memvalidasi kolom, tipe, duplikasi, periode, dan kode wilayah.
4. Admin membuat training request.
5. Admin menyetujui atau menolak training.
6. Worker menjalankan training sebagai candidate model.
7. Admin meninjau metric candidate.
8. Admin meminta dan menyetujui aktivasi.
9. Prediction job memerlukan model aktif pada sektor dan target yang sama.
10. Hasil prediction menyimpan dataset, sector, target, task, dan model version.

Training tidak otomatis mengaktifkan model. Activation and rollback require
administrator approval or administrator action through the protected API.

## Batas Implementasi Saat Ini


- `predict-dropout` tetap mengembalikan `501 MODEL_NOT_AVAILABLE`.
- Kesehatan, Pertanian, dan Kebencanaan tetap `not_ready`.
- Dataset Pendidikan dari repository terdiri dari tiga file SD/SMP/SMA dan
  memerlukan penggabungan serta normalisasi kode wilayah sebelum upload produksi.
- Training Pendidikan saat ini menghitung metrik in-sample K-Means. Holdout,
  validasi silang, dan baseline per periode belum menjadi syarat evaluasi.
- Import Pendidikan belum menjadi import ke tabel domain sector spesifik.
  Hasilnya dicatat sebagai prediction dengan referensi dataset dan model.

## Menambah Sektor atau Target Baru

1. Tambahkan sektor dan target pada `backend/config/ml_sectors.php`.
2. Jalankan atau extend seeder `MlSectorSeeder`.
3. Tambahkan `dataset requirements` dan aturan validasi pada
   `backend/config/datasets.php`.
4. Tambahkan adapter FastAPI untuk task yang benar.
5. Tambahkan job Laravel training/prediction yang mengikuti sektor dan target.
6. Tambahkan model registry metadata dan metric yang sesuai.
7. Tambahkan route API bila belum tercakup oleh endpoint shared.
8. Tambahkan UI dengan status `ready` atau `not_ready`.
9. Tambahkan test validasi, training, approval, activation, prediction, rollback,
   dan regression Kependudukan.

Jangan menggunakan algoritma sebagai dugaan. Model hanya boleh bertambah
setelah data memenuhi kualitas minimum, proses evaluasi tersedia, dan
administrator menyetujui aktivasi.
