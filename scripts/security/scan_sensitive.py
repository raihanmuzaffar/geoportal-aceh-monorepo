#!/usr/bin/env python3
"""Redacted secret/PII scanner for Git history or a working tree.

Never prints matched values. Reports only path, detector name and count.

Usage:
  scan_sensitive.py history [--repo PATH] [--refs all|<ref>...]
  scan_sensitive.py tree    [--repo PATH]          # tracked + staged + untracked (non-ignored)
  scan_sensitive.py blob    --repo PATH <blob-sha>...  # reachability check of known blobs

Exit code 1 when HIGH-severity findings exist.
"""
from __future__ import annotations

import argparse
import io
import json
import re
import subprocess
import sys
import zipfile
from collections import defaultdict
from pathlib import Path

HIGH = "HIGH"
MEDIUM = "MEDIUM"

DETECTORS: list[tuple[str, str, re.Pattern[bytes]]] = [
    ("private_key", HIGH, re.compile(rb"-----BEGIN (?:RSA |EC |OPENSSH |DSA |PGP )?PRIVATE KEY-----")),
    ("aws_access_key", HIGH, re.compile(rb"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b")),
    ("github_token", HIGH, re.compile(rb"\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{36,}\b|github_pat_[A-Za-z0-9_]{60,}")),
    ("slack_token", HIGH, re.compile(rb"\bxox[baprs]-[A-Za-z0-9-]{10,}")),
    ("google_api_key", HIGH, re.compile(rb"\bAIza[0-9A-Za-z_\-]{35}\b")),
    ("openai_like_key", HIGH, re.compile(rb"\bsk-[A-Za-z0-9_\-]{32,}\b")),
    ("laravel_app_key", HIGH, re.compile(rb"APP_KEY\s*=\s*base64:[A-Za-z0-9+/=]{40,}")),
    ("jwt", MEDIUM, re.compile(rb"\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}")),
    ("url_with_credentials", HIGH, re.compile(rb"\b[a-z][a-z0-9+.-]*://[^\s:/@'\"]{1,64}:[^\s/@'\"]{3,128}@[^\s'\"]+")),
    # NIK/KK: 16 digits, province code 11 (Aceh) or any 2-digit province 11-94; exclude longer digit runs
    ("id_16_digit", HIGH, re.compile(rb"(?<![0-9])(?:1[1-9]|[2-9][0-9])[0-9]{14}(?![0-9])")),
    ("email", MEDIUM, re.compile(rb"\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b")),
    ("phone_id", MEDIUM, re.compile(rb"(?<![0-9])(?:\+62|62|0)8[1-9][0-9]{7,10}(?![0-9])")),
]

# KEY=value assignments where value is not an obvious placeholder
# Upper-case env-style keys only (KEY=value / KEY: value); code identifiers are not matched.
SECRET_ASSIGN = re.compile(
    rb"(?m)^[ \t]*(?:export[ \t]+|-[ \t]+)?([A-Z0-9_]*(?:PASSWORD|PASSWD|SECRET|TOKEN|API_KEY|PRIVATE_KEY|ACCESS_KEY)[A-Z0-9_]*)[ \t]*[=:][ \t]*['\"]?([^\s'\"#]+)"
)
SECRET_KEY_SKIP = re.compile(rb"(?:_EXPIRATION|_TTL|_HEADER|_PATTERN|_LIFETIME|_NAME|_FILE|_PATH|_COST|_ROUNDS|_DRIVER|_PREFIX)$")
PLACEHOLDER = re.compile(
    rb"(?i)^(?:|null|none|false|true|change[_-]?me.*|changeme.*|replace.*|your[_-].*|example.*|placeholder.*|\$\{.*|\$[A-Z_]+|<.*>|\*+|x+|secret|password|test.*|dummy.*|qa[_-].*|env\(.*|redacted.*|required.*|\.\.\.)$"
)

EMAIL_ALLOW = re.compile(
    rb"(?i)@(?:example\.(?:com|org|net|test)|localhost|.*\.test|.*\.example|.*\.invalid|users\.noreply\.github\.com|geoportal\.local|qa\.local)$|^(?:noreply|no-reply|git|user|admin|test)@"
)

TEXT_EXT_SKIP = {".png", ".jpg", ".jpeg", ".gif", ".webp", ".ico", ".woff", ".woff2", ".ttf", ".eot", ".pdf", ".joblib", ".pkl", ".dump", ".gz", ".zip"}
SENSITIVE_NAME = re.compile(
    r"(?i)(^|/)(\.env(\..*)?|.*\.(pem|key|p12|pfx|jks|keystore|dump|sql|sqlite|db|bak|backup)|id_rsa.*|credentials.*\.json)$"
)
ENV_EXAMPLE = re.compile(r"(?i)\.env\.(example|qa\.example|sample|template)$")
DATA_EXT = re.compile(r"(?i)\.(xlsx|xlsm|xls|csv|tsv|json|geojson|parquet)$")


def git(repo: str, *args: str, input_: bytes | None = None) -> bytes:
    return subprocess.run(["git", "-C", repo, *args], check=True, capture_output=True, input=input_).stdout


def xlsx_text(data: bytes) -> bytes:
    try:
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            parts = [z.read(n) for n in z.namelist() if n.startswith("xl/") and n.endswith(".xml")]
        # strip tags
        return re.sub(rb"<[^>]+>", b" ", b"\n".join(parts))
    except Exception:
        return b""


def is_synthetic_id(value: bytes) -> bool:
    """Low-entropy or sequential 16-digit values used as obvious test fixtures."""
    s = value.decode()
    if len(set(s)) <= 4:
        return True
    seq = "1234567890" * 3
    return s in seq or s[2:] in seq or s[4:] in seq or s[6:] in seq


def scan_bytes(path: str, data: bytes) -> dict[str, int]:
    hits: dict[str, int] = defaultdict(int)
    low = path.lower()
    ext = Path(low).suffix
    if ext in (".xlsx", ".xlsm"):
        data = xlsx_text(data)
    elif ext in TEXT_EXT_SKIP:
        return {}
    elif b"\x00" in data[:8000] and ext != ".xls":
        return {}
    for name, _sev, pat in DETECTORS:
        for m in pat.finditer(data):
            if name == "email" and EMAIL_ALLOW.search(m.group(0)):
                continue
            if name == "id_16_digit":
                if m.start() > 0 and data[m.start() - 1:m.start()] == b".":
                    continue  # decimal fraction, e.g. 0.1234567890123456
                # Synthetic exemption only applies to test/QA fixture paths; data files stay HIGH.
                if re.search(r"(^|/)(tests?|qa)/", path) and is_synthetic_id(m.group(0)):
                    hits["synthetic_id_16_digit"] += 1
                    continue
            hits[name] += 1
    for m in SECRET_ASSIGN.finditer(data):
        val = m.group(2)
        if b"(" in val:
            continue  # code expression, not a literal
        if SECRET_KEY_SKIP.search(m.group(1)) or PLACEHOLDER.match(val) or len(val) < 6:
            continue
        hits["secret_assignment"] += 1
    return dict(hits)


def severity(path: str, hits: dict[str, int]) -> str:
    sev = {n: s for n, s, _ in DETECTORS}
    sev["secret_assignment"] = HIGH
    sev["synthetic_id_16_digit"] = "INFO"
    # lock files and vendored hashes routinely contain long digit runs
    if re.search(r"(?i)(package-lock\.json|composer\.lock|\.min\.js|\.map)$", path):
        hits = {k: v for k, v in hits.items() if k not in ("id_16_digit", "phone_id", "email")}
    return HIGH if any(sev.get(k) == HIGH for k in hits) else (MEDIUM if any(sev.get(k) == MEDIUM for k in hits) else ("INFO" if hits else ""))


def iter_history_blobs(repo: str, refs: list[str]):
    rev_args = ["--all"] if refs == ["all"] else refs
    out = git(repo, "rev-list", "--objects", *rev_args)
    seen: dict[str, str] = {}
    for line in out.decode("utf-8", "replace").splitlines():
        parts = line.split(" ", 1)
        if len(parts) == 2 and parts[0] not in seen:
            seen[parts[0]] = parts[1]
    # filter blobs
    shas = list(seen)
    types = git(repo, "cat-file", "--batch-check=%(objectname) %(objecttype) %(objectsize)", input_="\n".join(shas).encode() + b"\n")
    for line in types.decode().splitlines():
        sha, typ, size = line.split()
        if typ == "blob":
            yield sha, seen[sha], int(size)


def read_blob(repo: str, sha: str) -> bytes:
    return git(repo, "cat-file", "blob", sha)


def report(findings, title):
    high = [f for f in findings if f["severity"] == HIGH]
    print(json.dumps({"scan": title, "files_with_findings": len(findings), "high": len(high), "findings": findings}, indent=1))
    return 1 if high else 0


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("mode", choices=["history", "tree", "blob"])
    ap.add_argument("--repo", default=".")
    ap.add_argument("--refs", nargs="*", default=["all"])
    ap.add_argument("--max-size", type=int, default=20_000_000)
    ap.add_argument("shas", nargs="*")
    a = ap.parse_args()

    if a.mode == "blob":
        res = {}
        for sha in a.shas:
            r = subprocess.run(["git", "-C", a.repo, "cat-file", "-e", sha], capture_output=True)
            present = r.returncode == 0
            reach = False
            if present:
                objs = git(a.repo, "rev-list", "--objects", "--all").decode()
                reach = any(l.startswith(sha) for l in objs.splitlines())
            res[sha] = {"object_present": present, "reachable_from_refs": reach}
        print(json.dumps(res, indent=1))
        return 1 if any(v["reachable_from_refs"] for v in res.values()) else 0

    findings = []
    if a.mode == "history":
        for sha, path, size in iter_history_blobs(a.repo, a.refs):
            flags = []
            if SENSITIVE_NAME.search(path) and not ENV_EXAMPLE.search(path):
                flags.append("sensitive_filename")
            if size > a.max_size:
                flags.append("oversize_skipped")
                hits = {}
            else:
                hits = scan_bytes(path, read_blob(a.repo, sha))
            sev = severity(path, hits)
            if flags and not sev:
                sev = HIGH if "sensitive_filename" in flags else MEDIUM
            if sev:
                findings.append({"path": path, "blob": sha, "severity": sev, "detectors": hits, "flags": flags})
        return report(findings, f"history:{a.refs}")

    # tree mode: index (staged) + worktree tracked + untracked non-ignored
    root = Path(a.repo)
    files = git(a.repo, "ls-files", "-z", "--cached", "--others", "--exclude-standard").decode().split("\0")
    for rel in sorted({f for f in files if f}):
        p = root / rel
        flags = []
        if SENSITIVE_NAME.search(rel) and not ENV_EXAMPLE.search(rel):
            flags.append("sensitive_filename")
        if not p.is_file():
            continue
        size = p.stat().st_size
        hits = scan_bytes(rel, p.read_bytes()) if size <= a.max_size else {}
        sev = severity(rel, hits)
        if flags and not sev:
            sev = HIGH
        if sev:
            findings.append({"path": rel, "severity": sev, "detectors": hits, "flags": flags})
    return report(findings, "tree")


if __name__ == "__main__":
    sys.exit(main())
