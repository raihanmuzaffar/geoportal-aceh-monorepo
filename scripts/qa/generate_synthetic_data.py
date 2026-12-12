#!/usr/bin/env python3
"""Generate deterministic, non-official QA fixtures (CSV + JSON) for the six ML targets.

Designed exclusively from canonical API/pipeline schemas using a fixed random seed.
Never reads, transforms, or extracts from production or raw datasets.
All outputs are explicitly labelled TEST_FIXTURE (official_data=false, publication_allowed=false).
"""

from __future__ import annotations

import argparse
import csv
import hashlib
import io
import json
import random
import re
import tempfile
from datetime import date, timedelta
from pathlib import Path

DEFAULT_SEED = 20261212

REGIONS = [
    ("1101", "Kabupaten Simeulue"),
    ("1102", "Kabupaten Aceh Singkil"),
    ("1103", "Kabupaten Aceh Selatan"),
    ("1104", "Kabupaten Aceh Tenggara"),
    ("1105", "Kabupaten Aceh Timur"),
    ("1106", "Kabupaten Aceh Tengah"),
    ("1107", "Kabupaten Aceh Barat"),
    ("1108", "Kabupaten Aceh Besar"),
    ("1109", "Kabupaten Pidie"),
    ("1110", "Kabupaten Bireuen"),
    ("1111", "Kabupaten Aceh Utara"),
    ("1112", "Kabupaten Aceh Barat Daya"),
    ("1113", "Kabupaten Gayo Lues"),
    ("1114", "Kabupaten Aceh Tamiang"),
    ("1115", "Kabupaten Nagan Raya"),
    ("1116", "Kabupaten Aceh Jaya"),
    ("1117", "Kabupaten Bener Meriah"),
    ("1118", "Kabupaten Pidie Jaya"),
    ("1171", "Kota Banda Aceh"),
    ("1172", "Kota Sabang"),
    ("1173", "Kota Langsa"),
    ("1174", "Kota Lhokseumawe"),
    ("1175", "Kota Subulussalam"),
]

TARGET_SECTORS = {
    "population_cluster": "kependudukan",
    "population_forecast": "kependudukan",
    "education_indicator_rf": "pendidikan",
    "agriculture_region_cluster": "pertanian",
    "health_region_cluster": "kesehatan",
    "disaster_risk_classification": "kebencanaan",
}

FORBIDDEN_PII_KEYS = {
    "nik", "nip", "no_kk", "nomor_kk", "nama_lengkap", "email", "telepon",
    "phone", "alamat", "tanggal_lahir", "dob", "pasien", "identitas_pasien",
    "diagnosis", "rekam_medis",
}

FORBIDDEN_LEAKAGE_KEYS = {
    "korban_jiwa", "korban_meninggal", "korban_luka", "korban_mengungsi",
    "pengungsi", "warga_terdampak", "kerusakan_rumah", "rumah_rusak",
    "kerusakan_fasilitas", "kerugian_material", "kerugian_rp",
    "nilai_kerusakan", "dampak_kejadian", "damage_idr",
}

LONG_DIGITS = re.compile(r"\d{16,}")


def _population_rows(rng: random.Random) -> list[dict]:
    rows = []
    for idx, (code, name) in enumerate(REGIONS):
        jitter = rng.randint(-1500, 1500)
        population = 95000 + idx * 14000 + (idx % 4) * 3200 + jitter
        rows.append({
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "jumlah_penduduk": population,
            "kepadatan_penduduk_per_km2": round(34.0 + idx * 18.4 + rng.uniform(0.1, 2.5), 2),
            "laju_pertumbuhan_penduduk_persen": round(0.55 + (idx % 6) * 0.26 + rng.uniform(0.01, 0.12), 2),
        })
    return rows


def _forecast_rows(rng: random.Random) -> list[dict]:
    rows = []
    sample_regions = [REGIONS[0], REGIONS[18], REGIONS[21]]
    bases = (92000, 242000, 186000)
    for base_pop, (code, name) in zip(bases, sample_regions):
        current = base_pop
        for step, year in enumerate(range(2016, 2025)):
            delta = 2600 + (step % 3) * 380 + rng.randint(-180, 220)
            current = current + (0 if step == 0 else delta)
            rows.append({
                "kode_wilayah": code,
                "nama_wilayah": name,
                "tahun": year,
                "jumlah_penduduk": current,
            })
    return rows


def _education_rows(rng: random.Random) -> list[dict]:
    rows = []
    for year_offset, year in enumerate((2023, 2024)):
        for idx, (code, name) in enumerate(REGIONS):
            sekolah_sd = 58 + idx * 6 + year_offset * 2
            sekolah_smp = 22 + idx * 3 + year_offset
            sekolah_sma = 12 + idx * 2
            total_sekolah = sekolah_sd + sekolah_smp + sekolah_sma
            murid_sd = 5200 + idx * 340 + rng.randint(-80, 80)
            murid_smp = 2400 + idx * 160 + rng.randint(-50, 50)
            murid_sma = 1600 + idx * 110 + rng.randint(-40, 40)
            guru = 540 + idx * 38 + year_offset * 10
            ratio = round((murid_sd + murid_smp + murid_sma) / guru, 2)
            ruang_baik = round(64.0 + (idx % 9) * 3.2 + rng.uniform(0.0, 1.2), 2)
            label = (
                "baik"
                if (ratio < 15.8 and ruang_baik >= 74.0)
                else ("sedang" if ratio < 16.4 else "perlu_perhatian")
            )
            rows.append({
                "kode_wilayah": code,
                "nama_wilayah": name,
                "tahun": year,
                "jumlah_sekolah": total_sekolah,
                "jumlah_sekolah_sd": sekolah_sd,
                "jumlah_sekolah_smp": sekolah_smp,
                "jumlah_sekolah_sma": sekolah_sma,
                "jumlah_guru": guru,
                "jumlah_murid_sd": murid_sd,
                "jumlah_murid_smp": murid_smp,
                "jumlah_murid_sma": murid_sma,
                "persen_ruang_baik": ruang_baik,
                "rasio_murid_guru": ratio,
                "kategori_kondisi_pendidikan": label,
            })
    return rows


def _agriculture_rows(rng: random.Random) -> list[dict]:
    rows = []
    for idx, (code, name) in enumerate(REGIONS):
        area = round(3500.0 + idx * 850.0 + rng.uniform(-90.0, 90.0), 2)
        productivity = round(4.2 + (idx % 5) * 0.35 + rng.uniform(0.01, 0.14), 2)
        rows.append({
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "komoditas": "Padi",
            "luas_panen_ha": area,
            "curah_hujan_mm": round(1850.0 + (idx % 5) * 140.0 + rng.uniform(-20.0, 20.0), 1),
            "suhu_c": round(26.6 + (idx % 4) * 0.4, 1),
            "produksi_ton": round(area * productivity, 2),
            "produktivitas": productivity,
        })
    return rows


def _health_rows(rng: random.Random) -> list[dict]:
    rows = []
    for idx, (code, name) in enumerate(REGIONS):
        rs = 1 + (idx % 5)
        faskes = 10 + idx * 2
        nakes = 210 + idx * 45 + rng.randint(-10, 10)
        rows.append({
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2024,
            "jumlah_rumah_sakit": rs,
            "jumlah_faskes": faskes,
            "jumlah_tenaga_medis": nakes,
            "rasio_tenaga_medis_per_1000": round(1.35 + (idx % 7) * 0.24, 2),
            "indeks_sanitasi": round(68.0 + (idx % 10) * 2.5 + rng.uniform(0.0, 0.8), 2),
            "cakupan_kia": round(74.0 + (idx % 8) * 2.4, 2),
        })
    return rows


def _disaster_rows(rng: random.Random) -> list[dict]:
    labels = ("rendah", "sedang", "tinggi")
    base = date(2023, 1, 10)
    rows = []
    for r_idx in range(36):
        code, name = REGIONS[r_idx % len(REGIONS)]
        slope = round(3.0 + (r_idx % 12) * 2.1 + rng.uniform(0.0, 0.7), 2)
        rain = round(120.0 + (r_idx % 10) * 24.0 + rng.uniform(0.0, 8.0), 1)
        freq = (r_idx % 7) + 1
        river_dist = round(0.4 + (r_idx % 9) * 0.85, 2)
        label = labels[r_idx % 3]
        rows.append({
            "kode_wilayah": code,
            "nama_wilayah": name,
            "tahun": 2022 + (r_idx % 3),
            "bulan": (r_idx % 12) + 1,
            "latitude": round(2.55 + (r_idx % 9) * 0.34, 4),
            "longitude": round(95.35 + (r_idx % 10) * 0.27, 4),
            "jenis_bencana": ("Banjir", "Longsor", "Gempa")[r_idx % 3],
            "elevasi_m": round(12.0 + (r_idx % 15) * 28.0, 1),
            "kemiringan_lereng_deg": slope,
            "curah_hujan_mm": rain,
            "jarak_sungai_km": river_dist,
            "frekuensi_historis": freq,
            "tanggal_kejadian": (base + timedelta(days=r_idx * 19)).isoformat(),
            "kategori_risiko": label,
        })
    return rows


DATASETS = {
    "population_cluster": _population_rows,
    "population_forecast": _forecast_rows,
    "education_indicator_rf": _education_rows,
    "agriculture_region_cluster": _agriculture_rows,
    "health_region_cluster": _health_rows,
    "disaster_risk_classification": _disaster_rows,
}


def _walk(value):
    if isinstance(value, dict):
        for key, child in value.items():
            yield str(key), child
            yield from _walk(child)
    elif isinstance(value, list):
        for child in value:
            yield from _walk(child)
    elif isinstance(value, str):
        yield "", value


def _validate(name: str, rows: list[dict]) -> None:
    if not rows:
        raise ValueError(f"{name}: no rows")
    for key, value in _walk(rows):
        lowered = key.lower()
        if lowered in FORBIDDEN_PII_KEYS:
            raise ValueError(f"{name}: forbidden PII key {key!r}")
        if lowered in FORBIDDEN_LEAKAGE_KEYS:
            raise ValueError(f"{name}: forbidden post-event leakage key {key!r}")
        if isinstance(value, str) and LONG_DIGITS.search(value):
            raise ValueError(f"{name}: 16+ digit sequence found")
    if name == "population_forecast":
        codes = {row["kode_wilayah"] for row in rows}
        if len(codes) < 2:
            raise ValueError(f"{name}: expected at least 2 regional series")
        for code in codes:
            years = sorted(row["tahun"] for row in rows if row["kode_wilayah"] == code)
            if years != list(range(2016, 2025)):
                raise ValueError(f"{name}: non-contiguous years for {code}")
    if name in ("education_indicator_rf", "disaster_risk_classification"):
        label_col = (
            "kategori_kondisi_pendidikan"
            if name == "education_indicator_rf"
            else "kategori_risiko"
        )
        counts: dict[str, int] = {}
        for row in rows:
            lbl = str(row[label_col])
            counts[lbl] = counts.get(lbl, 0) + 1
        if len(counts) < 2 or min(counts.values()) < 3:
            raise ValueError(f"{name}: insufficient class balance in {label_col}: {counts}")


def _render_csv(rows: list[dict]) -> str:
    fieldnames = list(rows[0].keys())
    buf = io.StringIO()
    writer = csv.DictWriter(buf, fieldnames=fieldnames, lineterminator="\n")
    writer.writeheader()
    writer.writerows(rows)
    return buf.getvalue()


def _write_dataset(out_dir: Path, seed: int = DEFAULT_SEED) -> dict:
    manifest = {
        "dataset_classification": "TEST_FIXTURE",
        "official_data": False,
        "publication_allowed": False,
        "seed": seed,
        "purpose": "Deterministic synthetic QA fixtures (CSV + JSON) for the six canonical ML targets.",
        "generated_by": "scripts/qa/generate_synthetic_data.py",
        "files": {},
    }
    out_dir.mkdir(parents=True, exist_ok=True)
    for idx, (name, factory) in enumerate(DATASETS.items()):
        target_rng = random.Random(seed + idx * 1009)
        rows = factory(target_rng)
        _validate(name, rows)
        columns = list(rows[0].keys())

        json_payload = {
            "dataset_classification": "TEST_FIXTURE",
            "official_data": False,
            "publication_allowed": False,
            "seed": seed,
            "sector": TARGET_SECTORS[name],
            "target_code": name,
            "rows": rows,
        }
        raw_json = json.dumps(json_payload, indent=2, ensure_ascii=False) + "\n"
        json_path = out_dir / f"{name}.json"
        json_path.write_text(raw_json, encoding="utf-8")
        manifest["files"][json_path.name] = {
            "format": "json",
            "sector": TARGET_SECTORS[name],
            "target_code": name,
            "rows": len(rows),
            "columns": columns,
            "sha256": hashlib.sha256(raw_json.encode("utf-8")).hexdigest(),
        }

        raw_csv = _render_csv(rows)
        csv_path = out_dir / f"{name}.csv"
        csv_path.write_text(raw_csv, encoding="utf-8")
        manifest["files"][csv_path.name] = {
            "format": "csv",
            "sector": TARGET_SECTORS[name],
            "target_code": name,
            "rows": len(rows),
            "columns": columns,
            "sha256": hashlib.sha256(raw_csv.encode("utf-8")).hexdigest(),
        }

    manifest_path = out_dir / "manifest.json"
    manifest_path.write_text(
        json.dumps(manifest, indent=2, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )
    return manifest


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--out",
        type=Path,
        default=Path(__file__).resolve().parents[2] / "qa" / "datasets" / "synthetic",
    )
    parser.add_argument(
        "--seed",
        type=int,
        default=DEFAULT_SEED,
        help=f"Deterministic PRNG seed (default: {DEFAULT_SEED}).",
    )
    parser.add_argument(
        "--self-check",
        action="store_true",
        help="Generate twice into temporary directories, assert deterministic checksums, then exit.",
    )
    args = parser.parse_args()

    if args.self_check:
        with tempfile.TemporaryDirectory() as tmp1, tempfile.TemporaryDirectory() as tmp2:
            m1 = _write_dataset(Path(tmp1), seed=args.seed)
            m2 = _write_dataset(Path(tmp2), seed=args.seed)
            if m1["files"] != m2["files"]:
                raise RuntimeError("Determinism check failed: SHA-256 mismatch across identical seeds")
        print(f"self-check OK: {len(DATASETS)} targets ({len(m1['files'])} CSV/JSON files), seed={args.seed}")
        return

    manifest = _write_dataset(args.out, seed=args.seed)
    print(f"wrote {len(manifest['files'])} synthetic fixture files to {args.out} (seed={args.seed})")


if __name__ == "__main__":
    main()
