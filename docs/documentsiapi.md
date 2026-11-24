# Dokumentasi API Geoportal Aceh

Tanggal verifikasi: **22 November 2026**

Dokumen ini mencakup kontrak API **Frontend**, **Backend Laravel**, dan **ML Service FastAPI** yang ada pada repository saat ini.

## 1. Ringkasan Arsitektur

| Lapisan | Teknologi | Base URL lokal |
|---|---|---|
| Frontend | React, Vite, Axios, Leaflet | `http://localhost:5173` |
| Backend | Laravel REST API | `http://localhost:8000/api` |
| ML Service | FastAPI | Internal Docker: `http://ml-service:8001` |

Alur request utama:

```text
Browser / React
  -> Laravel API (/api/*)
  -> FastAPI ML (/api/ml/*), hanya untuk integrasi model
  -> PostgreSQL / PostGIS
```

Format umum backend:

```json
{
  "status": "success",
  "message": "...",
  "data": {}
}
```

Error validasi Laravel umumnya menggunakan HTTP `422` dengan field `errors`.

---

## 2. Autentikasi API Backend

### `POST /api/register`

Registrasi akun baru.

### `POST /api/login`

Login dan penerimaan Sanctum token.

Contoh respons:

```json
{
  "status": "success",
  "token": "1|...",
  "user": {
    "id": 1,
    "role": "user"
  }
}
```

### `POST /api/logout`

Membutuhkan `Authorization: Bearer <token>`.

### `GET /api/user`

Mengembalikan data pengguna login.

Header yang digunakan untuk endpoint privat:

```http
Authorization: Bearer <token>
Accept: application/json
Content-Type: application/json
```

Alias v1 yang tersedia:

- `POST /api/v1/auth/register`
- `POST /api/v1/auth/login`
- `POST /api/v1/auth/logout`
- `GET /api/v1/auth/user`

---

## 3. API Backend Laravel

Semua endpoint di bawah ini berada di bawah prefix `/api`.

### 3.1 Dashboard

| Method | Endpoint | Autentikasi | Deskripsi |
|---|---|---|---|
| `GET` | `/dashboard` | Bearer | Statistik ringkas dashboard |
| `GET` | `/v1/dashboard` | Bearer | Alias versi v1 dashboard |

### 3.2 Lokasi

| Method | Endpoint | Hak akses | Deskripsi |
|---|---|---|---|
| `GET` | `/locations` | Bearer | Daftar lokasi |
| `POST` | `/locations` | Admin/Operator | Membuat lokasi |

### 3.3 Kependudukan

| Method | Endpoint | Hak akses | Deskripsi |
|---|---|---|---|
| `GET` | `/kependudukan/populations` | Bearer | Daftar populasi |
| `GET` | `/kependudukan/populations/{id}` | Bearer | Detail populasi |
| `POST` | `/kependudukan/populations` | Admin/Operator | Membuat data populasi |
| `PUT` atau `PATCH` | `/kependudukan/populations/{id}` | Admin/Operator | Memperbarui data populasi |
| `DELETE` | `/kependudukan/populations/{id}` | Admin | Menghapus data populasi |

Alias v1:

- `/api/v1/kependudukan/populations`
- `/api/v1/kependudukan/populations/{id}`

Contoh payload:

```json
{
  "kecamatan": "Kecamatan Uji",
  "jumlah_penduduk": 12500,
  "tahun": 2026,
  "area": {
    "type": "MultiPolygon",
    "coordinates": [
      [
        [
          [95, 5],
          [96, 5],
          [96, 6],
          [95, 6],
          [95, 5]
        ]
      ]
    ]
  }
}
```

### 3.4 Kesehatan

| Method | Endpoint | Hak akses | Deskripsi |
|---|---|---|---|
| `GET` | `/kesehatan/facilities` | Bearer | Daftar fasilitas kesehatan |
| `GET` | `/kesehatan/facilities/{id}` | Bearer | Detail fasilitas |
| `POST` | `/kesehatan/facilities` | Admin/Operator | Membuat fasilitas |
| `PUT` atau `PATCH` | `/kesehatan/facilities/{id}` | Admin/Operator | Memperbarui fasilitas |
| `DELETE` | `/kesehatan/facilities/{id}` | Admin | Menghapus fasilitas |

Contoh payload:

```json
{
  "name": "RS Uji",
  "type": "RS",
  "address": "Banda Aceh",
  "location": {
    "type": "Point",
    "coordinates": [95, 5]
  }
}
```

Alias v1:

- `/api/v1/kesehatan/facilities`
- `/api/v1/kesehatan/facilities/{id}`

### 3.5 Pendidikan

| Method | Endpoint | Hak akses | Deskripsi |
|---|---|---|---|
| `GET` | `/pendidikan/schools` | Publik | Daftar sekolah |
| `GET` | `/pendidikan/schools/{id}` | Publik | Detail sekolah |
| `POST` | `/pendidikan/schools` | Admin/Operator | Membuat sekolah |
| `PUT` atau `PATCH` | `/pendidikan/schools/{id}` | Admin/Operator | Memperbarui sekolah |
| `DELETE` | `/pendidikan/schools/{id}` | Admin | Menghapus sekolah |

### 3.6 Pertanian

| Method | Endpoint | Hak akses | Deskripsi |
|---|---|---|---|
| `GET` | `/pertanian/lands` | Publik | Daftar lahan pertanian |
| `GET` | `/pertanian/lands/{id}` | Publik | Detail lahan pertanian |
| `POST` | `/pertanian/lands` | Admin/Operator | Membuat lahan |
| `PUT` atau `PATCH` | `/pertanian/lands/{id}` | Admin/Operator | Memperbarui lahan |
| `DELETE` | `/pertanian/lands/{id}` | Admin | Menghapus lahan |

### 3.7 Kebencanaan

#### Insiden

| Method | Endpoint | Hak akses | Deskripsi |
|---|---|---|---|
| `GET` | `/kebencanaan/incidents` | Bearer | Daftar insiden |
| `GET` | `/kebencanaan/incidents/geojson` | Bearer | GeoJSON titik insiden |
| `GET` | `/kebencanaan/incidents/{id}` | Bearer | Detail insiden |
| `POST` | `/kebencanaan/incidents` | Admin/Operator | Membuat insiden |
| `PUT` atau `PATCH` | `/kebencanaan/incidents/{id}` | Admin/Operator | Memperbarui insiden |
| `PATCH` | `/kebencanaan/incidents/{id}/verification` | Admin | Memverifikasi insiden |
| `DELETE` | `/kebencanaan/incidents/{id}` | Admin | Menghapus insiden |

#### Zona

| Method | Endpoint | Hak akses | Deskripsi |
|---|---|---|---|
| `GET` | `/kebencanaan/zones` | Bearer | Daftar zona kerawanan |
| `GET` | `/kebencanaan/zones/geojson` | Bearer | GeoJSON polygon zona |
| `GET` | `/kebencanaan/zones/{id}` | Bearer | Detail zona |
| `POST` | `/kebencanaan/zones` | Admin/Operator | Membuat zona manual |
| `PUT` atau `PATCH` | `/kebencanaan/zones/{id}` | Admin/Operator | Memperbarui zona |
| `DELETE` | `/kebencanaan/zones/{id}` | Admin | Menghapus zona |

#### Statistik dan Prediksi

| Method | Endpoint | Hak akses | Deskripsi |
|---|---|---|---|
| `GET` | `/kebencanaan/statistics` | Bearer | Statistik kebencanaan |
| `POST` | `/kebencanaan/predict` | Admin/Operator | Memanggil ML prediksi kebencanaan |

Endpoint legacy `/kebencanaan/risks*` dipertahankan hanya sebagai respons HTTP `410 Gone`. Gunakan endpoint `incidents` atau `zones`.

---

## 4. API ML Service FastAPI

Endpoint ML membutuhkan header berikut, kecuali `/`, `/health`, dan `/ready`:

```http
X-ML-API-Key: <ML_SERVICE_API_KEY>
Content-Type: application/json
```

Tanpa key atau dengan key yang salah, respons adalah HTTP `401` dengan kode `INVALID_ML_API_KEY`. Bila konfigurasi server belum diset, respons adalah HTTP `503` dengan kode `ML_AUTH_NOT_CONFIGURED`.

### 4.1 Health

| Method | Endpoint | Auth | Deskripsi |
|---|---|---|---|
| `GET` | `/` | Tidak | Status aktif service |
| `GET` | `/health` | Tidak | Health check |
| `GET` | `/ready` | Tidak | Ketersediaan artifact model |

Contoh readiness:

```json
{
  "status": "degraded",
  "service": "geoportal-ml",
  "models": {
    "kependudukan": "available",
    "kesehatan": "unavailable",
    "pendidikan": "unavailable",
    "pertanian": "unavailable",
    "kebencanaan": "unavailable"
  }
}
```

### 4.2 Clustering Kependudukan

`POST /api/ml/kependudukan/cluster`

Contoh request:

```json
{
  "jumlah_penduduk": 200403,
  "kepadatan_penduduk_per_km2": 1107,
  "laju_pertumbuhan_penduduk_persen": 1.54
}
```

Respons berhasil:

```json
{
  "status": "success",
  "data": {
    "cluster_id": 0,
    "cluster_name": "Kelompok 1",
    "centroid_distance": 0.123456,
    "cluster_profile": {},
    "input": {},
    "model": {
      "name": "KMeans",
      "n_clusters": 3
    }
  }
}
```

Nilai aktual cluster dan profil berasal dari artifact model BPS, sehingga tidak boleh dianggap hasil statis.

### 4.2.1 Clustering Seluruh Wilayah Kependudukan

`POST /api/ml/kependudukan/cluster-all`

Endpoint ini menjalankan K-Means terhadap 23 kabupaten/kota Aceh berdasarkan dataset BPS 2024. Respons berisi:

- `tahun`
- `jumlah_wilayah`
- `jumlah_cluster`
- metadata model
- daftar `rows` beserta `cluster_id` untuk seluruh wilayah

Laravel memanggil endpoint ini melalui seeder `PopulationSeeder`, kemudian menyimpan hasilnya ke tabel `population_cluster_results`.

### 4.3 Prediksi Belum Tersedia

Endpoint berikut sudah memiliki kontrak HTTP, tetapi model/artifact belum tersedia:

| Endpoint | Payload utama | Status saat ini |
|---|---|---|
| `POST /api/ml/kesehatan/predict-risk` | `jumlah_penduduk`, `jumlah_faskes`, `rasio_dokter_per_1000` | `501 MODEL_NOT_AVAILABLE` |
| `POST /api/ml/pendidikan/predict-dropout` | `rasio_guru_siswa`, `jumlah_ruang_kelas`, `anggaran_sekolah` | `501 MODEL_NOT_AVAILABLE` |
| `POST /api/ml/pendidikan/cluster-students` | `kode_wilayah`, `nama_wilayah`, jumlah murid SD/SMP/SMA | K-Means distribusi murid |
| `POST /api/ml/pendidikan/train-students` | `job_uuid`, `tahun`, data 23 wilayah | Kandidat training pendidikan |
| `POST /api/ml/pertanian/recommend-crop` | `curah_hujan_mm`, `suhu_rata_rata`, `ph_tanah` | `501 MODEL_NOT_AVAILABLE` |
| `POST /api/ml/kebencanaan/predict-disaster` | `disaster_type`, `latitude`, `longitude`, input opsional | `501 MODEL_NOT_AVAILABLE` |

Respons tidak tersedianya model:

```json
{
  "status": "error",
  "code": "MODEL_NOT_AVAILABLE",
  "message": "Model prediksi ... belum tersedia.",
  "data": null
}
```

---

## 5. Kontrak API Frontend

Frontend menggunakan `src/api/axios.ts` sebagai Axios instance tunggal.

- Base URL default: `http://localhost:8000/api`
- `VITE_API_BASE_URL` dapat mengganti base URL
- Bearer token ditambahkan otomatis di mode non-demo
- Pada mode demo, token tidak dikirim dan data lokal/mock digunakan
- Respons `401` menghapus token lokal
- Respons `403` memformat pesan forbidden

### Service frontend

| Service | Endpoint CRUD utama |
|---|---|
| Kependudukan | `/kependudukan/populations` |
| Kesehatan | `/kesehatan/facilities` |
| Pendidikan | `/pendidikan/schools` |
| Pertanian | `/pertanian/lands` |
| Kebencanaan | `/kebencanaan/incidents` |

Service GIS:

| Layer | Endpoint frontend |
|---|---|
| Sekolah | `/pendidikan/schools/geojson` |
| Faskes | `/kesehatan/facilities/geojson` atau `/kesehatan/facilities?per_page=100` |
| Insiden | `/kebencanaan/incidents/geojson` |
| Zona | `/kebencanaan/zones/geojson` |
| Pertanian | `/pertanian/lands/geojson` |
| Kependudukan | `/kependudukan/populations/geojson` |

Semua fungsi GIS memiliki fallback lokal/data mock saat backend atau mode demo tidak tersedia.

---

## 6. Integrasi Backend ke ML

Backend hanya memiliki route integrasi ML kebencanaan:

`POST /api/kebencanaan/predict`

`MlService` mengirim payload ke:

`POST /api/ml/kebencanaan/predict-disaster`

Pemetaan hasil:

| Kondisi FastAPI | Kondisi Laravel |
|---|---|
| `501` | `501 MODEL_NOT_AVAILABLE` |
| Respons gagal atau tidak valid | `502 ML_SERVICE_ERROR` |
| ML tidak dapat dijangkau | `502 ML_SERVICE_ERROR` |
| Konfigurasi URL/key kosong | `502 ML_SERVICE_ERROR` |
| Berhasil dengan kontrak valid | `200` dan `status: success` |

---

## 7. Matriks RBAC

| Role | Baca | Buat | Ubah | Hapus | Verifikasi |
|---|---|---|---|---|---|
| Admin | Ya | Ya | Ya | Ya | Ya |
| Operator | Ya | Ya | Ya | Tidak | Tidak |
| Analis | Ya | Tidak | Tidak | Tidak | Tidak |
| User | Ya | Tidak | Tidak | Tidak | Tidak |

Endpoint register tidak menerima role dari payload pengguna; user baru secara default berstatus `user`.

---

## 8. Hasil Testing

### 8.1 Frontend

Perintah:

```bash
cd frontend
npm test
npm run build
```

Hasil:

- `npm test`: **58 test lulus, 0 gagal**
- `npm run build`: **berhasil**
- Output produksi Vite berhasil dibuat
- Hanya ada peringatan bundle JavaScript lebih besar dari 500 kB

Area yang tercakup test frontend:

- HTTP status `200`, `401`, `403`, `422`, `500`, `503`
- Bearer header dan mode demo
- Auth state dan route guard
- RBAC
- Normalisasi dan validasi GeoJSON
- Choropleth dan simbolisasi
- Cache GIS
- Pemformatan nilai nullable
- Sanitasi pesan error
- Parsing error validasi Laravel

### 8.2 Backend Laravel

Perintah:

```bash
cd backend
php artisan route:list --path=api
php artisan test
```

Hasil:

- Daftar route berhasil dibaca: **67 route API terdaftar**
- Suite PHPUnit dijalankan: **33 test, 9 test berhasil**
- **24 test error** pada environment saat ini
- Penyebab utama: `Class "PDO" not found`
- Ini menunjukkan ekstensi PDO/database PHP belum tersedia pada runtime host yang menjalankan test
- Test juga masih memasukkan beberapa status *risky*, sehingga suite belum dianggap sepenuhnya hijau

Area test backend:

- Autentikasi dan dashboard
- CRUD populasi
- CRUD fasilitas kesehatan
- Kontrak endpoint kebencanaan
- Integrasi dan error ML
- RBAC admin/operator/user
- Validasi geometri dan koordinat

Untuk verifikasi penuh backend, jalankan test melalui container PHP/Docker yang memiliki:

- PHP PDO
- Driver PostgreSQL PDO
- PostgreSQL/PostGIS aktif
- Database test yang dikonfigurasi

### 8.3 ML Service

Perintah:

```bash
cd ml-service
.venv/bin/python -m pip install -r requirements-dev.txt
.venv/bin/python -m pytest -q
```

Hasil aktual:

- **29 test lulus, 0 gagal**
- **6 warning**
- Warning utama: artifact model dibuat dengan scikit-learn `1.5.2`, sedangkan test lokal memuatnya menggunakan scikit-learn `1.9.1`
- Ada warning deprecation FastAPI/Starlette TestClient

Hasil test mencakup:

- API key wajib
- API key salah
- API key belum dikonfigurasi
- API key valid
- Endpoint publik `/` dan `/health`
- Endpoint `/ready`
- Status model tersedia/tidak tersedia
- Endpoint kependudukan mengembalikan HTTP `200`
- Endpoint kesehatan, pendidikan, pertanian, dan kebencanaan mengembalikan HTTP `501`

### 8.4 Ringkasan Kesiapan

| Lapisan | Status |
|---|---|
| Frontend test | Lulus |
| Frontend build | Lulus |
| Daftar route Laravel | Berhasil |
| Backend integration test | Terhambat ekstensi PDO pada runtime host |
| ML security/test suite | Lulus |
| Model kependudukan | Tersedia |
| Model kesehatan | Belum tersedia |
| Model pendidikan | Belum tersedia |
| Model pertanian | Belum tersedia |
| Model kebencanaan | Belum tersedia |

### 8.5 Verifikasi data kependudukan

Tanggal verifikasi: **22 November 2026**

Pemeriksaan database PostgreSQL menemukan bahwa sumber utama data kependudukan belum terisi dari hasil ML meskipun endpoint API telah tersedia.

Tindakan yang telah dilakukan:

1. Menambahkan endpoint ML `/api/ml/kependudukan/cluster-all` yang menjalankan model K-Means terhadap 23 wilayah Aceh.
2. Mengubah `PopulationSeeder` agar memanggil ML Service dan menyimpan respons ke tabel `population_cluster_results`.
3. Mengubah frontend production agar membaca `/kependudukan/population-clusters`, bukan data kecamatan dummy.
4. Menyamakan fallback demo dengan data hasil cluster BPS 2024.
5. Menjadikan route login sebagai route bernama `login` sehingga middleware autentikasi mengembalikan `401 Unauthenticated` sebagai JSON API, bukan error route `500`.

Hasil verifikasi:

- Endpoint `/api/ml/kependudukan/cluster-all`: **29 test suite ML lulus**, termasuk validasi 23 wilayah.
- Tabel `population_cluster_results`: **23 baris**.
- Distribusi cluster: Cluster 0 = 13, Cluster 1 = 7, Cluster 2 = 3.
- API tanpa token: `401 Unauthorized`, dengan JSON `{"message":"Unauthenticated."}`.
- API terautentikasi `/api/kependudukan/population-clusters`: `200 OK`, `status: success`, dan mengembalikan 23 record.
- Halaman publik `/analitik/kependudukan` mengambil 23 record secara langsung dari `/api/kependudukan/population-clusters`, bukan dari array CSV frontend statis.
- Route hasil clustering dibuat publik karena halaman analitik dapat diakses tanpa login.
- Frontend test: tetap **58 test lulus**.
- Frontend production build: berhasil.
- Pembagian laki-laki dan perempuan ditampilkan sebagai **Tidak tersedia** pada baris hasil clustering. Dataset ML BPS tidak memiliki fitur gender, sehingga nilai tersebut tidak boleh dianggap nol atau estimasi model.

---

## 9. Temuan Sinkronisasi API

Temuan berikut berasal dari pencocokan route backend dan pemanggilan frontend:

1. Frontend memanggil beberapa endpoint `/geojson` yang belum terdaftar pada route Laravel saat ini:
   - `/api/kependudukan/populations/geojson`
   - `/api/kesehatan/facilities/geojson`
   - `/api/pendidikan/schools/geojson`
   - `/api/pertanian/lands/geojson`

2. Endpoint kebencanaan berikut sudah sinkron:
   - `/api/kebencanaan/incidents/geojson`
   - `/api/kebencanaan/zones/geojson`

3. Saat endpoint GeoJSON belum tersedia, GIS frontend melakukan fallback ke cache dan dataset lokal/mock.

4. Faskes GIS memiliki fallback sekunder ke:
   `/api/kesehatan/facilities?per_page=100`.

5. Pemanggilan frontend kependudukan harus menggunakan prediction job Laravel `/api/v1/ml/predictions`, dengan `dataset_version_id` dan baris fitur. Endpoint FastAPI langsung `/api/ml/kependudukan/cluster` hanya untuk komunikasi internal ML.

6. API model kesehatan, pendidikan, pertanian, dan kebencanaan saat ini sengaja mengembalikan `501` agar tidak menyajikan hasil dummy.

---

## 10. API Manajemen Dataset dan ML Lifecycle

Endpoint berikut tersedia di bawah prefix `/api/v1`:

| Area | Method | Endpoint | Hak akses |
|---|---|---|---|
| Dataset | `POST` | `/datasets/upload` | Admin |
| Dataset | `GET` | `/datasets` | Admin |
| Dataset | `GET` | `/datasets/{id}` | Admin |
| Dataset | `GET` | `/datasets/{id}/versions` | Admin |
| Dataset | `GET` | `/datasets/{id}/imports` | Admin |
| Dataset | `POST` | `/datasets/versions/{version}/validate` | Admin |
| Dataset | `GET` | `/datasets/versions/{version}/validation` | Admin |
| Dataset | `GET` | `/datasets/versions/{version}/preview` | Admin |
| Dataset | `POST` | `/datasets/{dataset}/versions/{version}/import` | Admin |
| Prediction | `POST` | `/ml/predictions` | Admin/Operator |
| Prediction | `GET` | `/ml/predictions` | Admin/Operator |
| Prediction | `GET` | `/ml/predictions/{id}` | Admin/Operator |
| Training | `POST` | `/ml/training-requests` | Admin |
| Training | `GET` | `/ml/training-requests` | Admin |
| Training | `POST` | `/ml/training-requests/{id}/approve` | Admin |
| Training | `POST` | `/ml/training-requests/{id}/reject` | Admin |
| Training | `GET` | `/ml/training-jobs/{id}` | Admin |
| Model | `GET` | `/ml/models` | Admin |
| Model | `GET` | `/ml/models/{id}/versions` | Admin |
| Model | `POST` | `/ml/model-versions/{id}/activate` | Admin |
| Model | `POST` | `/ml/model-approvals/{id}/approve` | Admin |
| Model | `POST` | `/ml/model-approvals/{id}/reject` | Admin |
| Model | `POST` | `/ml/models/{id}/rollback` | Admin |
| Audit | `GET` | `/audit-logs` | Admin |

Pipeline dataset saat ini mendukung CSV, JSON, dan GeoJSON untuk upload. Import produksi yang aktif pada Tahap 3 dibatasi untuk dataset kependudukan. Validasi harus berstatus `passed` sebelum import. Import kependudukan menjalankan clustering ML dan menyimpan hasil ke `population_cluster_results`.

## 11. Cara Menjalankan dan Memverifikasi

### Backend Laravel

```bash
docker compose up -d
docker compose exec app php artisan migrate
docker compose exec app php artisan route:list --path=api
docker compose exec app php artisan test
```

### Frontend

```bash
cd frontend
npm install
npm test
npm run build
npm run dev
```

### ML Service

```bash
cd ml-service
.venv/bin/python -m pip install -r requirements.txt -r requirements-dev.txt
.venv/bin/python -m pytest -q
```
