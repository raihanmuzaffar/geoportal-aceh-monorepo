import re
from typing import Any

PROVINCE_CODE = "11"
PROVINCE_NAME = "Aceh"

ACEH_REGENCIES: dict[str, dict[str, str]] = {
    "1101": {"bps": "1101", "kemendagri": "11.09", "name": "Kabupaten Simeulue"},
    "1102": {"bps": "1102", "kemendagri": "11.10", "name": "Kabupaten Aceh Singkil"},
    "1103": {"bps": "1103", "kemendagri": "11.01", "name": "Kabupaten Aceh Selatan"},
    "1104": {"bps": "1104", "kemendagri": "11.02", "name": "Kabupaten Aceh Tenggara"},
    "1105": {"bps": "1105", "kemendagri": "11.03", "name": "Kabupaten Aceh Timur"},
    "1106": {"bps": "1106", "kemendagri": "11.04", "name": "Kabupaten Aceh Tengah"},
    "1107": {"bps": "1107", "kemendagri": "11.05", "name": "Kabupaten Aceh Barat"},
    "1108": {"bps": "1108", "kemendagri": "11.06", "name": "Kabupaten Aceh Besar"},
    "1109": {"bps": "1109", "kemendagri": "11.07", "name": "Kabupaten Pidie"},
    "1110": {"bps": "1110", "kemendagri": "11.11", "name": "Kabupaten Bireuen"},
    "1111": {"bps": "1111", "kemendagri": "11.08", "name": "Kabupaten Aceh Utara"},
    "1112": {"bps": "1112", "kemendagri": "11.12", "name": "Kabupaten Aceh Barat Daya"},
    "1113": {"bps": "1113", "kemendagri": "11.13", "name": "Kabupaten Gayo Lues"},
    "1114": {"bps": "1114", "kemendagri": "11.16", "name": "Kabupaten Aceh Tamiang"},
    "1115": {"bps": "1115", "kemendagri": "11.15", "name": "Kabupaten Nagan Raya"},
    "1116": {"bps": "1116", "kemendagri": "11.14", "name": "Kabupaten Aceh Jaya"},
    "1117": {"bps": "1117", "kemendagri": "11.17", "name": "Kabupaten Bener Meriah"},
    "1118": {"bps": "1118", "kemendagri": "11.18", "name": "Kabupaten Pidie Jaya"},
    "1171": {"bps": "1171", "kemendagri": "11.71", "name": "Kota Banda Aceh"},
    "1172": {"bps": "1172", "kemendagri": "11.72", "name": "Kota Sabang"},
    "1173": {"bps": "1173", "kemendagri": "11.74", "name": "Kota Langsa"},
    "1174": {"bps": "1174", "kemendagri": "11.73", "name": "Kota Lhokseumawe"},
    "1175": {"bps": "1175", "kemendagri": "11.75", "name": "Kota Subulussalam"},
}

KEMENDAGRI_TO_BPS: dict[str, dict[str, str]] = {
    v["kemendagri"]: v for v in ACEH_REGENCIES.values()
}


def _clean_region_name(value: str) -> str:
    collapsed = re.sub(r"\s+", " ", value.strip()).lower()
    return re.sub(r"^(kabupaten|kabupatan|kab\.?|kota)\s+", "", collapsed).strip()


def normalize_region_code(
    raw_code: Any,
    scheme_hint: str | None = None,
    region_name: str | None = None,
) -> dict[str, Any]:
    """Normalize an Aceh region code as a string, preserving leading zeros and resolving BPS<->Kemendagri."""
    raw_str = "" if raw_code is None else str(raw_code).strip()
    if not raw_str:
        return {"valid": False, "scheme": "unknown", "normalized_code": None, "reason": "Kode wilayah kosong."}

    if re.search(r"[eE]", raw_str) or raw_str.startswith("-"):
        return {"valid": False, "scheme": "unknown", "normalized_code": None, "reason": "Format kode wilayah numerik tidak valid."}

    hint = scheme_hint.strip().lower() if scheme_hint else None
    excel_truncated = False

    m_kem = re.match(r"^(\d{2})\.(\d{1,2})$", raw_str)
    if m_kem:
        if m_kem.group(1) != PROVINCE_CODE:
            return {"valid": False, "scheme": "kemendagri", "normalized_code": None, "reason": f"Kode provinsi Kemendagri bukan Aceh ({m_kem.group(1)})."}
        seg = m_kem.group(2)
        if len(seg) == 1:
            seg = f"{seg}0"
            excel_truncated = True
        kem_code = f"{m_kem.group(1)}.{seg}"
        meta = KEMENDAGRI_TO_BPS.get(kem_code)
        if not meta:
            return {"valid": False, "scheme": "kemendagri", "normalized_code": None, "reason": f"Kode Kemendagri '{kem_code}' tidak dikenal di Aceh."}
        mismatch = bool(region_name and _clean_region_name(region_name) and _clean_region_name(region_name) != _clean_region_name(meta["name"]))
        return {
            "valid": not mismatch,
            "level": "regency",
            "scheme": "kemendagri",
            "normalized_code": meta["bps"],
            "kemendagri_code": meta["kemendagri"],
            "canonical_name": meta["name"],
            "excel_truncated": excel_truncated,
            "name_mismatch": mismatch,
            "reason": f"Nama '{region_name}' tidak cocok dengan Kemendagri {kem_code} ({meta['name']})." if mismatch else None,
        }

    m_bps = re.match(r"^\d{4}$", raw_str)
    if m_bps:
        if hint == "kemendagri":
            return {"valid": False, "scheme": "bps", "normalized_code": None, "reason": f"Kode '{raw_str}' bukan skema Kemendagri (11.XX)."}
        meta = ACEH_REGENCIES.get(raw_str)
        if not meta:
            return {"valid": False, "scheme": "bps", "normalized_code": None, "reason": f"Kode wilayah BPS '{raw_str}' tidak dikenal di Aceh."}
        mismatch = bool(region_name and _clean_region_name(region_name) and _clean_region_name(region_name) != _clean_region_name(meta["name"]))
        return {
            "valid": not mismatch,
            "level": "regency",
            "scheme": "bps",
            "normalized_code": meta["bps"],
            "kemendagri_code": meta["kemendagri"],
            "canonical_name": meta["name"],
            "excel_truncated": False,
            "name_mismatch": mismatch,
            "reason": f"Potensi tabrakan BPS/Kemendagri: nama '{region_name}' tidak cocok dengan BPS {raw_str} ({meta['name']})." if mismatch else None,
        }

    if raw_str == PROVINCE_CODE:
        return {
            "valid": True,
            "level": "province",
            "scheme": "bps",
            "normalized_code": PROVINCE_CODE,
            "canonical_name": PROVINCE_NAME,
            "excel_truncated": False,
            "name_mismatch": False,
            "reason": None,
        }

    if re.match(r"^11\.\d{2}\.\d{2}(?:\.\d{4})?$", raw_str) or re.match(r"^11\d{2}\d{3}(?:\d{3})?$", raw_str):
        reg_key = f"11{raw_str[3:5]}" if "." in raw_str else raw_str[:4]
        parent_meta = KEMENDAGRI_TO_BPS.get(f"11.{raw_str[3:5]}") if "." in raw_str else ACEH_REGENCIES.get(reg_key)
        if not parent_meta:
            return {"valid": False, "scheme": "unknown", "normalized_code": None, "reason": f"Induk kabupaten/kota untuk '{raw_str}' tidak dikenal."}
        return {
            "valid": True,
            "level": "village" if (raw_str.count(".") == 3 or len(raw_str) == 10) else "district",
            "scheme": "kemendagri" if "." in raw_str else "bps",
            "normalized_code": raw_str,
            "bps_regency_code": parent_meta["bps"],
            "canonical_name": parent_meta["name"],
            "excel_truncated": False,
            "name_mismatch": False,
            "reason": None,
        }

    return {"valid": False, "scheme": "unknown", "normalized_code": None, "reason": f"Format kode wilayah '{raw_str}' tidak valid."}
