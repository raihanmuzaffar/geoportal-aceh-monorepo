"""Reproducible dataset reconciliation and consolidation pipeline (Tahap 7A-3).

Strictly read-only on `data/raw/*` and `data/processed/*`. Writes consolidated CSVs,
source provenance `.metadata.json`, SHA-256 checksums, and `.quality_report.json` under
`data/consolidated/`. Never interpolates missing series, never guesses truncated integers,
and never creates synthetic features or classification labels.
"""

from __future__ import annotations

import csv
import hashlib
import json
import re
from collections import defaultdict
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

from routers._region_utils import ACEH_REGENCIES, normalize_region_code
from routers.datasets import CANONICAL_CONTRACTS, _evaluate_dataset

BASE_DIR = Path(__file__).resolve().parents[1]
RAW_DIR = BASE_DIR / "data" / "raw"
CONSOLIDATED_DIR = BASE_DIR / "data" / "consolidated"

TRUNCATED_THOUSAND_DOT_RE = re.compile(r"^\d+\.\d{1,2}$")
THREE_DIGIT_DOT_INT_RE = re.compile(r"^\d{1,3}(?:\.\d{3})+$")


def sha256_file(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def _rel_path(path: Path) -> str:
    try:
        return str(path.relative_to(BASE_DIR))
    except ValueError:
        return str(path)


def parse_id_int_strict(raw_val: Any) -> tuple[bool, int | None, str | None]:
    """Parse integer strings with dot thousand separators; quarantine truncated dots."""
    s = "" if raw_val is None else str(raw_val).strip()
    if not s:
        return False, None, "empty"
    if TRUNCATED_THOUSAND_DOT_RE.match(s):
        return False, None, "truncated_thousand_decimal"
    if THREE_DIGIT_DOT_INT_RE.match(s):
        return True, int(s.replace(".", "")), None
    if re.match(r"^\d+$", s):
        return True, int(s), None
    return False, None, "non_integer_format"


def write_csv_with_checksum(path: Path, fieldnames: list[str], rows: list[dict[str, Any]]) -> str:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("w", encoding="utf-8", newline="") as f:
        writer = csv.DictWriter(f, fieldnames=fieldnames)
        writer.writeheader()
        writer.writerows(rows)
    return sha256_file(path)


def write_json(path: Path, payload: dict[str, Any]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(payload, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")


def consolidate_kependudukan(raw_dir: Path = RAW_DIR, out_dir: Path = CONSOLIDATED_DIR) -> dict[str, Any]:
    src_csv = raw_dir / "kependudukan" / "bps-kependudukan-2024.csv"
    src_meta_path = raw_dir / "kependudukan" / "bps-kependudukan-2024.metadata.json"
    src_meta = json.loads(src_meta_path.read_text(encoding="utf-8"))

    with src_csv.open("r", encoding="utf-8-sig", newline="") as f:
        raw_rows = list(csv.DictReader(f))

    clean_rows: list[dict[str, Any]] = []
    seen_regions: set[str] = set()
    for row in raw_rows:
        norm = normalize_region_code(row["kode_wilayah"], scheme_hint="bps", region_name=row["nama_wilayah"])
        if not norm["valid"] or norm["normalized_code"] in seen_regions:
            raise ValueError(f"Kependudukan BPS 2024 gagal verifikasi wilayah: {row}")
        seen_regions.add(norm["normalized_code"])
        clean_rows.append({
            "kode_wilayah": norm["normalized_code"],
            "nama_wilayah": norm["canonical_name"],
            "tahun": 2024,
            "jumlah_penduduk": int(row["jumlah_penduduk"]),
            "kepadatan_penduduk_per_km2": float(row["kepadatan_penduduk_per_km2"]),
            "laju_pertumbuhan_penduduk_persen": float(row["laju_pertumbuhan_penduduk_persen"]),
        })

    clean_rows.sort(key=lambda r: r["kode_wilayah"])
    sector_out = out_dir / "kependudukan"
    out_csv = sector_out / "kependudukan_cluster_2024.csv"
    fieldnames = [
        "kode_wilayah",
        "nama_wilayah",
        "tahun",
        "jumlah_penduduk",
        "kepadatan_penduduk_per_km2",
        "laju_pertumbuhan_penduduk_persen",
    ]
    checksum = write_csv_with_checksum(out_csv, fieldnames, clean_rows)

    # Reconciliation audit for time-series CSVs (SARIMAX) without altering raw numbers
    jp_rows = list(csv.DictReader((raw_dir / "kependudukan" / "jumlah-penduduk.csv").open("r", encoding="utf-8-sig")))
    kp_rows = list(csv.DictReader((raw_dir / "kependudukan" / "kepadatan-penduduk.csv").open("r", encoding="utf-8-sig")))
    lp_rows = list(csv.DictReader((raw_dir / "kependudukan" / "laju-pertumbuhan.csv").open("r", encoding="utf-8-sig")))

    stale_2023_matches = []
    jp_map = {(r["bps_kode_kabupaten"], r["tahun"]): r["jumlah_penduduk"] for r in jp_rows}
    for code in sorted(ACEH_REGENCIES):
        if jp_map.get((code, "2023")) == jp_map.get((code, "2020")):
            stale_2023_matches.append(code)

    malformed_density_spaces = [
        {"kode_wilayah": r["bps_kode_kabupaten"], "tahun": r["tahun"], "raw_value": r["kepadatan_penduduk_per_km^2"]}
        for r in kp_rows
        if " " in str(r["kepadatan_penduduk_per_km^2"])
    ]
    scale_10x_growth = [
        {"kode_wilayah": r["bps_kode_kabupaten"], "tahun": r["tahun"], "raw_value": r["laju_pertumbuhan_penduduk_pertahun"]}
        for r in lp_rows
        if float(str(r["laju_pertumbuhan_penduduk_pertahun"]).replace(",", ".")) > 5.0
    ]

    validation = _evaluate_dataset(
        sector="kependudukan",
        target_slug="population_cluster",
        headers=fieldnames,
        rows=clean_rows,
        checksum=checksum,
        scheme_hint="bps",
        source_organization="Badan Pusat Statistik (BPS) Provinsi Aceh - WebAPI",
        license_basis="Publikasi Statistik Resmi BPS (SP2020 Proyeksi)",
    )

    cluster_meta = {
        "sector": "kependudukan",
        "target": "population_cluster",
        "source_organization": "Badan Pusat Statistik (BPS) Provinsi Aceh - WebAPI",
        "source_reference": "bps-kependudukan-2024.metadata.json (var_id 573, 55, 600)",
        "source_verified": True,
        "period": "2024",
        "region_coverage": "23 Kabupaten/Kota Provinsi Aceh",
        "units": {
            "jumlah_penduduk": "jiwa (integer)",
            "kepadatan_penduduk_per_km2": "jiwa/km2",
            "laju_pertumbuhan_penduduk_persen": "persen (%)",
        },
        "transformations": [
            "Menjaga kode_wilayah sebagai string BPS 4-digit (1101-1175).",
            "Menstandarkan nama_wilayah kanonik dari crosswalk RegionCodeNormalizer.",
            "Menambahkan kolom tahun=2024 sesuai metadata resmi BPS WebAPI tanpa mengubah nilai numerik sumber.",
        ],
        "upstream_raw_sha256": sha256_file(src_csv),
        "consolidated_sha256": checksum,
        "upstream_indicators": src_meta.get("indikator", {}),
        "pii_guard": "zero PII; BAST Metadata Dummy - Copy.xlsx dikecualikan mutlak",
        "generated_at_utc": datetime.now(timezone.utc).isoformat(),
    }
    write_json(sector_out / "kependudukan_cluster_2024.metadata.json", cluster_meta)
    write_json(sector_out / "kependudukan_cluster_2024.quality_report.json", validation)

    sarimax_audit = {
        "sector": "kependudukan",
        "target": "population_forecast",
        "algorithm": "SARIMAX",
        "readiness_status": "INSUFFICIENT_DATA",
        "source_verified": False,
        "unit_conflicts": {
            "jumlah_penduduk.csv": "ribu jiwa (float, mis. 98.6 vs 98633 jiwa pada SP2020 WebAPI)",
            "laju_pertumbuhan.csv": "skala 10x keliru (mis. 15,6 vs 1.56%)",
        },
        "structural_breaks": [
            "Transisi seri SP2010 (2010-2019) ke SP2020 (2020-2024), termasuk selisih Aceh Utara 742.7 ribu vs 631,984 jiwa.",
            f"Nilai tahun 2023 identik persis dengan tahun 2020 pada {len(stale_2023_matches)} wilayah (indikasi duplikasi/stale data).",
        ],
        "stale_2023_regions_count": len(stale_2023_matches),
        "malformed_density_spaces": malformed_density_spaces,
        "scale_10x_growth_count": len(scale_10x_growth),
        "policy_decision": "Tidak membuat file training SARIMAX atau melakukan interpolasi buatan hingga seri tahunan SP2020 WebAPI satuan jiwa diperoleh resmi.",
    }
    write_json(sector_out / "population_forecast_reconciliation_audit.json", sarimax_audit)

    return {
        "kependudukan_cluster": {"file": _rel_path(out_csv), "checksum": checksum, "status": validation["dataset_status"], "source_verified": True, "rows": len(clean_rows)},
        "population_forecast": {"file": _rel_path(sector_out / "population_forecast_reconciliation_audit.json"), "status": "INSUFFICIENT_DATA", "source_verified": False},
    }


def consolidate_pendidikan(raw_dir: Path = RAW_DIR, out_dir: Path = CONSOLIDATED_DIR) -> dict[str, Any]:
    edu_dir = raw_dir / "pendidikan"
    sector_out = out_dir / "pendidikan"

    quarantined_students: list[dict[str, Any]] = []
    intact_students: dict[tuple[str, int, str, str], int] = {}

    murid_files = [
        ("SD", edu_dir / "jumlah-murid-sekolah-dasar-sd.csv"),
        ("SMP", edu_dir / "jumlah-murid-sekolah-menengah-pertama-smp.csv"),
        ("SMA", edu_dir / "jumlah-murid-sekolah-menengah-atas-sma.csv"),
    ]
    for level, path in murid_files:
        with path.open("r", encoding="utf-8-sig", newline="") as f:
            for idx, row in enumerate(csv.DictReader(f, delimiter=";"), start=2):
                norm = normalize_region_code(
                    row["kemendagri_kode_kabupaten_kota"],
                    scheme_hint="kemendagri",
                    region_name=row["kemendagri_nama_kabupaten_kota"],
                )
                ok, val, err = parse_id_int_strict(row["jumlah_siswa"])
                key = (norm["normalized_code"] or "", int(row["tahun"]), row["semester"].strip(), level)
                if not ok:
                    quarantined_students.append({
                        "file": path.name,
                        "row": idx,
                        "jenjang": level,
                        "raw_kemendagri_code": row["kemendagri_kode_kabupaten_kota"].strip(),
                        "bps_kode_wilayah": norm["normalized_code"],
                        "nama_wilayah": norm["canonical_name"],
                        "tahun": int(row["tahun"]),
                        "semester": row["semester"].strip(),
                        "raw_jumlah_siswa": row["jumlah_siswa"].strip(),
                        "reason": err,
                    })
                else:
                    intact_students[key] = val

    quarantine_csv = sector_out / "pendidikan_quarantined_murid_truncated.csv"
    quarantine_sha = write_csv_with_checksum(
        quarantine_csv,
        ["file", "row", "jenjang", "raw_kemendagri_code", "bps_kode_wilayah", "nama_wilayah", "tahun", "semester", "raw_jumlah_siswa", "reason"],
        quarantined_students,
    )

    # Reconcile intact teacher & SD/SMP school counts aggregated cleanly per (kode_wilayah, tahun, semester)
    guru_agg: dict[tuple[str, int, str], dict[str, int]] = defaultdict(lambda: {"guru_sd": 0, "guru_smp": 0, "guru_sma": 0, "guru_smk": 0})
    guru_sources = [
        ("guru_sd", edu_dir / "jumlah-guru-sekolah-dasar-sd-berdasarkan-jenis-kelamin.csv", "kemendagri_kode_kabupaten_ kota", "kemendagri_nama_kabupaten_ kota", "jumlah_guru_sd"),
        ("guru_smp", edu_dir / "jumlah-guru-sekolah-menengah-pertama-smp.csv", "kemendagri_kode_kabupaten_kota", "kemendagri_nama_kabupaten_kota", "jumlah_guru_smp"),
        ("guru_sma", edu_dir / "jumlah-guru-sekolah-menengah-atas-sma.csv", "kemendagri_kode_kabupaten_kota", "kemendagri_nama_kabupaten_kota", "jumlah_guru_sma"),
        ("guru_smk", edu_dir / "jumlah-guru-sekolah-menengah-kejuruan-smk.csv", "kemendagri_kode_kabupaten_kota", "kemendagri_nama_kabupaten_kota", "jumlah_guru_smk"),
    ]
    for field, path, code_col, name_col, val_col in guru_sources:
        with path.open("r", encoding="utf-8-sig", newline="") as f:
            for row in csv.DictReader(f, delimiter=";"):
                norm = normalize_region_code(row[code_col], scheme_hint="kemendagri", region_name=row[name_col])
                ok, val, _ = parse_id_int_strict(row[val_col])
                if norm["valid"] and ok and val is not None:
                    guru_agg[(norm["normalized_code"], int(row["tahun"]), row["semester"].strip())][field] += val

    sekolah_agg: dict[tuple[str, int, str], dict[str, int]] = defaultdict(lambda: {"sekolah_sd": 0, "sekolah_smp": 0})
    for row in csv.DictReader((edu_dir / "jumlah-sekolah-dasar-sd-berdasarkan-status-sekolah.csv").open("r", encoding="utf-8-sig"), delimiter=";"):
        norm = normalize_region_code(row["kemendagri_kode_kabupaten_kota"], scheme_hint="kemendagri", region_name=row["kemendagri_nama_kabupaten_kota"])
        ok, val, _ = parse_id_int_strict(row["jumlah_sekolah"])
        if norm["valid"] and ok and val is not None:
            sekolah_agg[(norm["normalized_code"], int(row["tahun"]), row["semester"].strip())]["sekolah_sd"] += val

    for row in csv.DictReader((edu_dir / "jumlah-sekolah-menengah-pertama-smp.csv").open("r", encoding="utf-8-sig"), delimiter=";"):
        norm = normalize_region_code(row["kemendagri_kode_kabupaten_kota"], scheme_hint="kemendagri", region_name=row["kemendagri_nama_kabupaten_kota"])
        ok, val, _ = parse_id_int_strict(row["smp"])
        if norm["valid"] and ok and val is not None:
            sekolah_agg[(norm["normalized_code"], int(row["tahun"]), row["semester"].strip())]["sekolah_smp"] += val

    consolidated_rows: list[dict[str, Any]] = []
    for (bps_code, tahun, semester) in sorted(guru_agg):
        sd_val = intact_students.get((bps_code, tahun, semester, "SD"))
        smp_val = intact_students.get((bps_code, tahun, semester, "SMP"))
        sma_val = intact_students.get((bps_code, tahun, semester, "SMA"))
        g = guru_agg[(bps_code, tahun, semester)]
        s = sekolah_agg[(bps_code, tahun, semester)]
        # Only compute rasio_murid_guru when BOTH students & teachers for SD+SMP+SMA are verified intact
        rasio = None
        if sd_val is not None and smp_val is not None and sma_val is not None:
            denom = g["guru_sd"] + g["guru_smp"] + g["guru_sma"]
            if denom > 0:
                rasio = round((sd_val + smp_val + sma_val) / denom, 4)

        consolidated_rows.append({
            "kode_wilayah": bps_code,
            "nama_wilayah": ACEH_REGENCIES[bps_code]["name"],
            "tahun": tahun,
            "semester": semester,
            "jumlah_sekolah_sd": s["sekolah_sd"],
            "jumlah_sekolah_smp": s["sekolah_smp"],
            "jumlah_guru_sd": g["guru_sd"],
            "jumlah_guru_smp": g["guru_smp"],
            "jumlah_guru_sma": g["guru_sma"],
            "jumlah_guru_smk": g["guru_smk"],
            "jumlah_murid_sd": "" if sd_val is None else sd_val,
            "jumlah_murid_smp": "" if smp_val is None else smp_val,
            "jumlah_murid_sma": "" if sma_val is None else sma_val,
            "rasio_murid_guru_sd_smp_sma": "" if rasio is None else rasio,
        })

    out_csv = sector_out / "pendidikan_reconciled_2019_2024.csv"
    fieldnames = list(consolidated_rows[0].keys())
    checksum = write_csv_with_checksum(out_csv, fieldnames, consolidated_rows)

    write_json(sector_out / "pendidikan_reconciled_2019_2024.metadata.json", {
        "sector": "pendidikan",
        "target": "education_indicator_rf",
        "source_organization": "Belum terverifikasi resmi (Kemendikdasmen / Dinas Pendidikan Aceh - perlu konfirmasi .metadata.json)",
        "source_verified": False,
        "region_crosswalk": "Kemendagri 11.01-11.75 (termasuk perbaikan 11.1->11.10) dipetakan 1:1 ke BPS 1101-1175.",
        "quarantined_truncated_student_records": len(quarantined_students),
        "quarantine_file_sha256": quarantine_sha,
        "complete_target_rows_with_all_3_levels_intact": sum(1 for r in consolidated_rows if r["rasio_murid_guru_sd_smp_sma"] != ""),
        "total_rows": len(consolidated_rows),
        "excluded_files": [
            "Jumlah Pendidik Dan Tenaga Pendidik...2025.xls (format binary OLE2 tidak didukung tanpa xlrd)",
            "[Metode Baru] Rata-rata Lama Sekolah, 2026.xlsx (periode 2026 berbeda rentang tahun dengan 2019-2024)",
        ],
        "consolidated_sha256": checksum,
        "readiness_status": "NEEDS_REVIEW",
    })

    return {
        "file": _rel_path(out_csv),
        "quarantine_file": _rel_path(quarantine_csv),
        "quarantined_count": len(quarantined_students),
        "total_rows": len(consolidated_rows),
        "checksum": checksum,
        "status": "NEEDS_REVIEW",
        "source_verified": False,
    }


def consolidate_pertanian(
    raw_dir: Path = RAW_DIR,
    out_dir: Path = CONSOLIDATED_DIR,
    luas_panen_csv: Path | None = None,
) -> dict[str, Any]:
    sector_out = out_dir / "pertanian"
    src_csv = raw_dir / "pertanian" / "produksi-padi-1.csv"

    prod_rows: list[dict[str, Any]] = []
    luas_lookup: dict[tuple[str, int], float] = {}
    if luas_panen_csv is not None and luas_panen_csv.is_file():
        with luas_panen_csv.open("r", encoding="utf-8-sig", newline="") as f:
            sample = f.read(2048)
            f.seek(0)
            delim = ";" if sample.count(";") > sample.count(",") else ","
            for row in csv.DictReader(f, delimiter=delim):
                code_raw = row.get("bps_kode_kabupaten_kota") or row.get("kode_wilayah")
                norm = normalize_region_code(code_raw, scheme_hint="bps")
                val_raw = row.get("luas_panen_ha") or row.get("luas_panen")
                if norm["valid"] and norm["normalized_code"] and val_raw not in (None, ""):
                    luas_lookup[(norm["normalized_code"], int(row["tahun"]))] = float(str(val_raw).replace(",", "."))

    with src_csv.open("r", encoding="utf-8-sig", newline="") as f:
        for row in csv.DictReader(f):
            norm = normalize_region_code(row["bps_kode_kabupaten_kota"], scheme_hint="bps", region_name=row["bps_nama_kabupaten_kota"])
            if not norm["valid"]:
                raise ValueError(f"Kode wilayah pertanian tidak valid: {row}")
            tahun = int(row["tahun"])
            produksi = float(row["produksi_padi"])
            rec: dict[str, Any] = {
                "kode_wilayah": norm["normalized_code"],
                "nama_wilayah": norm["canonical_name"],
                "tahun": tahun,
                "komoditas": "Padi",
                "produksi_ton": produksi,
            }
            if luas_lookup:
                lp = luas_lookup.get((norm["normalized_code"], tahun))
                rec["luas_panen_ha"] = "" if lp is None else lp
                rec["produktivitas"] = round(produksi / lp, 4) if (lp is not None and lp > 0) else ""
            prod_rows.append(rec)

    prod_rows.sort(key=lambda r: (r["tahun"], r["kode_wilayah"]))
    out_csv = sector_out / "pertanian_produksi_padi_2018_2024.csv"
    fieldnames = list(prod_rows[0].keys())
    checksum = write_csv_with_checksum(out_csv, fieldnames, prod_rows)

    validation = _evaluate_dataset(
        sector="pertanian",
        target_slug="agriculture_region_cluster",
        headers=fieldnames,
        rows=prod_rows,
        checksum=checksum,
        scheme_hint="bps",
        source_organization="BPS Provinsi Aceh / OpenData Aceh (memerlukan konfirmasi .metadata.json & companion luas panen)",
        license_basis="Publikasi Statistik Padi BPS",
        source_verified=bool(luas_lookup),
        unit_definitions={"produksi_ton": "ton"},
    )

    write_json(sector_out / "pertanian_produksi_padi_2018_2024.metadata.json", {
        "sector": "pertanian",
        "target": "agriculture_region_cluster",
        "source_organization": "BPS Provinsi Aceh (produksi-padi-1.csv)",
        "source_reference": "https://data.acehprov.go.id/dataset/60483864-be99-421f-91a7-7767168de018",
        "source_verified": False,
        "has_companion_luas_panen": bool(luas_lookup),
        "reconciled_vs_rekap_csv": "rekap-produksi-padi-provinsi-aceh1.csv tidak dipakai karena hanya 2018-2023 dan kehilangan 6 baris Kota Sabang (1172).",
        "consolidated_sha256": checksum,
        "readiness_status": "INSUFFICIENT_DATA" if not luas_lookup else validation["dataset_status"],
    })
    write_json(sector_out / "pertanian_produksi_padi_2018_2024.quality_report.json", validation)

    return {
        "file": _rel_path(out_csv),
        "checksum": checksum,
        "rows": len(prod_rows),
        "status": validation["dataset_status"],
        "source_verified": False,
    }


def consolidate_kesehatan(raw_dir: Path = RAW_DIR, out_dir: Path = CONSOLIDATED_DIR) -> dict[str, Any]:
    sector_out = out_dir / "kesehatan"
    rs_path = raw_dir / "kesehatan" / "jumlah-rumah-sakit.csv"
    nk_path = raw_dir / "kesehatan" / "jumlah-tenaga-kesehatan.csv"

    rs_map: dict[tuple[str, int], int] = {}
    for row in csv.DictReader(rs_path.open("r", encoding="utf-8-sig"), delimiter=";"):
        norm = normalize_region_code(row["bps_kode_kabupaten"], scheme_hint="bps", region_name=row["bps_nama_kabupaten"])
        if norm["valid"] and norm["normalized_code"]:
            rs_map[(norm["normalized_code"], int(row["tahun"]))] = int(row["rumah_sakit_umum"])

    clinical_cats = {
        "dokter_umum": "dokter umum",
        "dokter_gigi": "dokter gigi",
        "perawat": "perawat",
        "bidan": "bidan",
        "kefarmasian": "kefarmasian",
        "atlm": "ahli teknologi laboratorium medik",
        "kesehatan_masyarakat": "tenaga kesehatan masyarakat",
        "kesehatan_lingkungan": "tenaga kesehatan lingkungan",
        "tenaga_kesehatan_lain": "tenaga kesehatan",
    }
    rev_cat = {v: k for k, v in clinical_cats.items()}

    nakes_map: dict[tuple[str, int], dict[str, int]] = defaultdict(dict)
    for row in csv.DictReader(nk_path.open("r", encoding="utf-8-sig"), delimiter=";"):
        norm = normalize_region_code(row["bps_kode_kabupaten"], scheme_hint="bps", region_name=row["bps_nama_kabupaten"])
        cat_clean = row["tenaga_kesehatan"].strip()
        if cat_clean == "tenaga non kesehatan":
            continue
        ok, val, _ = parse_id_int_strict(row["jumlah_tenaga_kesehatan"])
        mapped_col = rev_cat.get(cat_clean)
        if norm["valid"] and norm["normalized_code"] and ok and val is not None and mapped_col:
            key = (norm["normalized_code"], int(row["tahun"]))
            nakes_map[key][mapped_col] = nakes_map[key].get(mapped_col, 0) + val

    consolidated_rows: list[dict[str, Any]] = []
    # Strict intersection 2018-2023 where both RS Umum and Tenaga Kesehatan exist; DO NOT invent 2023 pop ratios
    for (bps_code, tahun) in sorted(rs_map):
        n = nakes_map.get((bps_code, tahun), {})
        clinical_sum = sum(
            n.get(k, 0)
            for k in ("dokter_umum", "dokter_gigi", "perawat", "bidan", "kefarmasian", "atlm", "kesehatan_masyarakat", "kesehatan_lingkungan")
        )
        consolidated_rows.append({
            "kode_wilayah": bps_code,
            "nama_wilayah": ACEH_REGENCIES[bps_code]["name"],
            "tahun": tahun,
            "jumlah_rumah_sakit": rs_map[(bps_code, tahun)],
            "jumlah_tenaga_medis": clinical_sum,
            "nakes_perawat": n.get("perawat", 0),
            "nakes_bidan": n.get("bidan", 0),
            "nakes_kefarmasian": n.get("kefarmasian", 0),
            "nakes_dokter_umum": n.get("dokter_umum", ""),
        })

    out_csv = sector_out / "kesehatan_rs_nakes_2018_2023.csv"
    fieldnames = list(consolidated_rows[0].keys())
    if len(consolidated_rows) != 138:
        raise ValueError(f"Kardinalitas join kesehatan diharapkan 138 baris (23 kab/kota x 6 tahun), ditemukan {len(consolidated_rows)}.")
    checksum = write_csv_with_checksum(out_csv, fieldnames, consolidated_rows)

    validation = _evaluate_dataset(
        sector="kesehatan",
        target_slug="health_region_cluster",
        headers=fieldnames,
        rows=consolidated_rows,
        checksum=checksum,
        scheme_hint="bps",
        source_organization="BPS / Dinkes Aceh (menunggu verifikasi .metadata.json atas fluktuasi 2021-2023)",
        license_basis="Profil Kesehatan / Statistik Daerah",
        source_verified=False,
        unit_definitions={"jumlah_rumah_sakit": "unit", "jumlah_tenaga_medis": "jiwa"},
    )

    write_json(sector_out / "kesehatan_rs_nakes_2018_2023.metadata.json", {
        "sector": "kesehatan",
        "target": "health_region_cluster",
        "source_organization": "Belum terverifikasi penuh (perlu konfirmasi .metadata.json Dinkes/BPS)",
        "source_verified": False,
        "join_cardinality": "1:1 pada kunci (kode_wilayah, tahun) utk irisan 2018-2023 (138 baris)",
        "pii_guard": "zero PII; hanya agregat regional",
        "denominator_policy": "Rasio per 10.000 penduduk TIDAK dihitung karena SP2020 terverifikasi lokal hanya tersedia tahun 2024.",
        "detected_source_anomalies": [
            "Kategori 'dokter umum' & 'dokter gigi' berhenti muncul di file mentah mulai 2022.",
            "Kategori 'kefarmasian ' memiliki trailing space pada file mentah.",
            "Penurunan ekstrem tahunan bergantian di Banda Aceh & Aceh Utara (mis. 2712 -> 271 pada 2023) perlu konfirmasi instansi sumber.",
        ],
        "consolidated_sha256": checksum,
        "readiness_status": "NEEDS_REVIEW",
    })
    write_json(sector_out / "kesehatan_rs_nakes_2018_2023.quality_report.json", validation)

    return {
        "file": _rel_path(out_csv),
        "checksum": checksum,
        "rows": len(consolidated_rows),
        "status": "NEEDS_REVIEW",
        "source_verified": False,
    }


def document_kebencanaan(out_dir: Path = CONSOLIDATED_DIR) -> dict[str, Any]:
    sector_out = out_dir / "kebencanaan"
    payload = {
        "sector": "kebencanaan",
        "target": "disaster_risk_classification",
        "algorithm": "RandomForestClassifier",
        "readiness_status": "NO_DATA",
        "source_verified": False,
        "official_references": [
            {"agency": "BNPB", "portal": "https://inarisk.bnpb.go.id", "artifact": "Indeks Risiko Bencana Indonesia (IRBI)"},
            {"agency": "BPBA / Pemerintah Aceh", "portal": "https://data.acehprov.go.id", "artifact": "Dataset Indeks Risiko Bencana menurut Kabupaten/Kota Aceh"},
        ],
        "policy_decision": "Zero synthetic risk labels created; post-event impact metrics prohibited as predictors.",
        "generated_at_utc": datetime.now(timezone.utc).isoformat(),
    }
    out_json = sector_out / "kebencanaan_readiness_status.json"
    write_json(out_json, payload)
    return {"file": _rel_path(out_json), "status": "NO_DATA", "source_verified": False}


def run_all(raw_dir: Path = RAW_DIR, out_dir: Path = CONSOLIDATED_DIR, luas_panen_csv: Path | None = None) -> dict[str, Any]:
    manifest = {
        "generated_at_utc": datetime.now(timezone.utc).isoformat(),
        "raw_root_mutated": False,
        "targets": {
            **consolidate_kependudukan(raw_dir, out_dir),
            "education_indicator_rf": consolidate_pendidikan(raw_dir, out_dir),
            "agriculture_region_cluster": consolidate_pertanian(raw_dir, out_dir, luas_panen_csv=luas_panen_csv),
            "health_region_cluster": consolidate_kesehatan(raw_dir, out_dir),
            "disaster_risk_classification": document_kebencanaan(out_dir),
        },
    }
    write_json(out_dir / "reconciliation_manifest.json", manifest)
    return manifest


if __name__ == "__main__":
    summary = run_all()
    print(json.dumps(summary, indent=2, ensure_ascii=False))
