#!/usr/bin/env python3
"""Show redacted context for scanner findings. Values are masked; only key names / surrounding tokens are shown."""
import re, subprocess, sys, json

repo = "."
data = json.load(open(sys.argv[1]))
want = set(sys.argv[2:])
ID = re.compile(rb"(?<![0-9])(?:1[1-9]|[2-9][0-9])[0-9]{14}(?![0-9])")
SA = re.compile(rb"(?im)^\s*(?:export\s+)?([A-Z0-9_]*(?:PASSWORD|PASSWD|SECRET|TOKEN|API_KEY|PRIVATE_KEY|ACCESS_KEY)[A-Z0-9_]*)\s*[=:]\s*['\"]?([^\s'\"#]+)")
EM = re.compile(rb"\b[A-Za-z0-9._%+-]+@([A-Za-z0-9.-]+\.[A-Za-z]{2,})\b")
seen = set()
for f in data["findings"]:
    if f["path"] in seen or (want and f["path"] not in want):
        continue
    if f["path"].endswith(".xlsx"):
        continue
    seen.add(f["path"])
    blob = f.get("blob")
    raw = subprocess.run(["git", "cat-file", "blob", blob], capture_output=True).stdout if blob else open(f["path"], "rb").read()
    print("==", f["path"], f["detectors"])
    for i, line in enumerate(raw.splitlines(), 1):
        out = None
        if ID.search(line):
            out = ID.sub(lambda m: b"<D16>", line)
        m = SA.search(line)
        if m:
            v = m.group(2)
            out = (m.group(1) + b" = <len=%d %s>" % (len(v), b"envref" if v.startswith((b"env(", b"$")) else b"literal"))
        if EM.search(line):
            out = EM.sub(lambda m: b"<email@" + m.group(1) + b">", out or line)
        if out:
            print(f"  L{i}: {out.decode('utf-8','replace').strip()[:200]}")
