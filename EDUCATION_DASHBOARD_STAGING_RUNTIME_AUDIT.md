# EDUCATION DASHBOARD — STAGING RUNTIME REFERENCE AUDIT

**Tanggal Audit:** 2026-12-13
**Staging URL:** `https://staging.geopotralaceh.web.id`
**Local Source:** `/home/raihan/Documents/geoportal-aceh-release-1`
**Branch Lokal:** `ci/verify-p0-p1-p2`
**Mode:** READ-ONLY

---

## 1. Ringkasan Eksekutif & Batasan Inspeksi

- **Status Staging:** `https://staging.geopotralaceh.web.id` aktif dan merespons `HTTP/2 200` melalui Caddy + Nginx.
- **Versi Build Staging:** Header `last-modified: Sat, 12 Dec 2026 11:46:07 GMT` dengan bundle frontend `/assets/index-CYfqt0Nc.js` dan `/assets/index-BbspZwsr.css`.
- **Batasan Inspeksi Browser & Autentikasi:**
  - Lingkungan audit ini tidak memiliki akses browser interaktif maupun kredensial akun `admin` dan `admin_ml`.
  - Sesuai aturan keamanan (tidak melewati RBAC atau mengakses halaman tanpa izin), inspeksi runtime staging dilakukan pada level HTTP/HTML publik, sedangkan pemetaan halaman terproteksi (`Admin` dan `Admin ML`) didasarkan pada source code lokal dan perbandingan status deployment.

---

## 2. Runtime Staging yang Diperiksa

Hasil pemeriksaan HTTP `https://staging.geopotralaceh.web.id/`:
- **Title:** `Geoportal Aceh` (`lang="id"`)
- **CSP:** `default-src 'self'`, `connect-src 'self'`, `img-src` mengizinkan OpenStreetMap, ArcGIS, dan CartoDB basemaps.
- **Asset Bundle:** `/assets/index-CYfqt0Nc.js` & `/assets/index-BbspZwsr.css` (build 12 Des 2026 11:46 GMT).

---

## 3. Pemetaan Halaman Admin, Pendidikan, dan Admin ML (Source Lokal)

Berdasarkan [App.tsx](file:///home/raihan/Documents/geoportal-aceh-release-1/frontend/src/App.tsx):

| Area | Route | Allowed Roles | Komponen Utama |
| :--- | :--- | :--- | :--- |
| **Dashboard Admin** | `/dashboard` | `admin`, `admin_ml`, `operator`, `analis` | [Dashboard.tsx](file:///home/raihan/Documents/geoportal-aceh-release-1/frontend/src/pages/Dashboard.tsx) |
| **Halaman Pendidikan** | `/pendidikan` | Semua role terautentikasi (dalam `DashboardLayout`) | [PendidikanPage.tsx](file:///home/raihan/Documents/geoportal-aceh-release-1/frontend/src/pages/domain/PendidikanPage.tsx) |
| **Dashboard Admin ML** | `/admin/ml`, `/admin/ml/:section` | `admin_ml` | [MlManagementPage.tsx](file:///home/raihan/Documents/geoportal-aceh-release-1/frontend/src/pages/MlManagementPage.tsx) |
| **Publik Analitik Pendidikan** | `/analitik/pendidikan` | Publik | `DomainStatusPage` (`slug="pendidikan"`) |

---

## 4. Komponen dan Fitur yang Terlihat di Source Lokal

### A. Halaman Pendidikan (`/pendidikan`)
Berdasarkan [PendidikanPage.tsx](file:///home/raihan/Documents/geoportal-aceh-release-1/frontend/src/pages/domain/PendidikanPage.tsx):
- **KPI & Filter:** Filter jenjang (`SD`, `SMP`, `SMA`, `SMK`), filter wilayah berjenjang (`CascadingRegionFilter`), pencarian teks, paginasi (`PAGE_SIZE = 5`), dan ekspor CSV.
- **CRUD Sekolah:** Modal tambah/edit/detail/hapus sekolah dengan validasi Laravel dan RBAC (`useRBAC()`).
- **Panel Terintegrasi:**
  - `EducationLevelPanel`: manajemen/tampilan master jenjang pendidikan.
  - `SectorReadinessPanel`: kesiapan data sektor pendidikan.
  - `SectorMlPanel`: ringkasan hasil ML untuk sektor pendidikan.
- **Loading & Error States:** Menggunakan `CardSkeleton`, `ErrorState`, `FormFieldError`, serta penanganan khusus jika schema tabel jenjang belum siap (`schemaNotReady`) atau akses ditolak (`AKSES DITOLAK`).

### B. Dashboard Admin (`/dashboard`) & Admin ML (`/admin/ml`)
- **Dashboard Admin:** Menampilkan ringkasan lintas sektor, peta (`MapView`, `LayerControl`, `MapPublishedMlLayer`), dan monitoring sektor (termasuk `pendidikan` via `dashboardMonitoringService.ts`).
- **Dashboard Admin ML:** Halaman khusus `admin_ml` ([MlManagementPage.tsx](file:///home/raihan/Documents/geoportal-aceh-release-1/frontend/src/pages/MlManagementPage.tsx)) untuk manajemen dataset, training, evaluasi, dan publikasi model ML.

---

## 5. Perbedaan Runtime Staging vs Source Lokal

Terdapat perbedaan signifikan antara image yang berjalan di staging (build **12 Des 2026**) dengan workspace lokal (`ci/verify-p0-p1-p2`, **13 Des 2026**):

1. **Commit Terbaru Belum Ter-deploy:**
   - Branch lokal memiliki 5+ commit terbaru pada `2026-12-13` terkait penyelarasan fixture PostgreSQL 16 dan verifikasi P0/P1/P2.
2. **Perubahan Lokal Uncommitted (Modified):**
   - Frontend: `App.tsx`, `DashboardLayout.tsx`, `PublicHeader.tsx`, `LayerControl.tsx` (+57/-1), `MapPublishedMlLayer.tsx` (+27/-3), `MapView.tsx` (+42/-1), `Dashboard.tsx`.
   - Backend: `routes/api.php`, `routes/api/kesehatan.php`, `routes/api/pendidikan.php`.
   - Infra: `docker-compose.dokploy.yml`.
3. **File Baru Lokal (Untracked):**
   - `frontend/src/components/analytics/LatestPublishedMl.tsx`
   - `frontend/src/pages/AccountPage.tsx` & `frontend/src/services/accountService.ts`
   - `backend/app/Http/Controllers/Api/AccountController.php`
   - `reference/dashboard_pendidikan_aceh.html` (referensi visual redesign).

---

## 6. Data Pendidikan yang Tersedia

Berdasarkan [pendidikan.php](file:///home/raihan/Documents/geoportal-aceh-release-1/backend/routes/api/pendidikan.php) dan [pendidikanService.ts](file:///home/raihan/Documents/geoportal-aceh-release-1/frontend/src/services/pendidikanService.ts):
- **Sekolah (`/api/pendidikan/schools` & `/geojson`):** `id`, `nama_sekolah`, `jenjang` (`SD|SMP|SMA|SMK`), `jenjang_id`, `jenjang_detail`, `status` (`Negeri|Swasta`), koordinat (`longitude`, `latitude`), wilayah.
- **Master Jenjang (`/api/pendidikan/jenjang`):** `kode_jenjang`, `nama_jenjang`, `schools_count`, `status_aktif`.
- **RBAC:**
  - Read `schools` & `jenjang`: `admin`, `admin_ml`, `operator`, `analis`, `user`.
  - Write `schools`: `admin`, `operator` (delete hanya `admin`).
  - Write `jenjang`: hanya `admin`.

---

## 7. Rekomendasi Implementasi Redesign (Mengacu `reference/dashboard_pendidikan_aceh.html`)

Referensi visual [dashboard_pendidikan_aceh.html](file:///home/raihan/Documents/geoportal-aceh-release-1/reference/dashboard_pendidikan_aceh.html) menampilkan *Dashboard Analisis dan Prediksi Pendidikan Kabupaten/Kota di Provinsi Aceh (Random Forest Regression, Data 2019–2024)* dengan 6 blok utama:
- **A.** Peta Choropleth Rata-rata Lama Sekolah (klik wilayah + zoom).
- **B.** Grafik Jumlah Sekolah, Guru, dan Murid (toggle Per Kabupaten/Kota vs Per Jenjang).
- **C.** Rasio Murid per Guru (line chart).
- **D.** RLS Aktual vs Prediksi.
- **E.** Faktor yang Memengaruhi Prediksi (feature importance).
- **F.** Temuan dan Rekomendasi.

### Rencana untuk Admin Biasa (`/pendidikan` & `/dashboard`)
- Pertahankan fungsi operasional CRUD sekolah & master jenjang di `PendidikanPage.tsx`.
- Tambahkan tab/mode **Analitik & Visualisasi** yang mengadopsi layout grid 12-kolom dari referensi HTML (KPI cards, filter Kabupaten/Kota + Jenjang + Tahun, peta choropleth/Leaflet terintegrasi, grafik Sekolah/Guru/Murid, Rasio Murid-Guru, dan panel Temuan).
- Gunakan data riil dari `pendidikanService` + `LatestPublishedMl` / `SectorMlPanel` dengan fallback state yang jelas jika data tahunan/RLS belum tersedia.

### Rencana untuk Admin ML (`/admin/ml`)
- Fokuskan pada kontrol pipeline ML sektor pendidikan: status dataset training (2019–2024), metrik evaluasi Random Forest Regression, *feature importance* (blok E), perbandingan RLS Aktual vs Prediksi (blok D), serta aksi publikasi hasil ke dashboard Admin biasa.

---

## 8. Risiko Deployment

1. **Drift Staging vs Lokal:** Staging masih menjalankan build 12 Des 2026; perubahan P0/P1/P2, `LatestPublishedMl`, dan `AccountPage` belum ada di staging.
2. **Perubahan Belum Di-commit:** Ada 13 file modified dan banyak file untracked di `ci/verify-p0-p1-p2` yang berisiko tidak ikut ter-deploy jika pipeline CI/CD hanya menarik dari remote branch.
3. **Kesiapan Schema:** `PendidikanPage.tsx` masih memiliki guard `schemaNotReady` untuk tabel master jenjang—pastikan migrasi berjalan sebelum merilis fitur baru yang bergantung pada `jenjang_id`.
4. **Ketersediaan Data Referensi:** Desain HTML referensi menggunakan data agregat Guru, Murid, dan RLS (2019–2024). Perlu dipastikan endpoint backend menyediakan agregat tersebut agar UI tidak bergantung pada data statis.
