#!/usr/bin/env bash
# Run PHPCS but only fail on violations in added/changed lines (PR-scoped gate).
set -euo pipefail

BASE_SHA="${1:?Base SHA required}"
HEAD_SHA="${2:?Head SHA required}"
shift 2
FILES=("$@")

if [ ${#FILES[@]} -eq 0 ]; then
	echo "No PHP files to check"
	exit 0
fi

TMP_REPORT="$(mktemp)"
trap 'rm -f "$TMP_REPORT"' EXIT

php -d memory_limit=512M vendor/bin/phpcs --report=json --report-file="$TMP_REPORT" "${FILES[@]}" || true

python3 - "$BASE_SHA" "$HEAD_SHA" "$TMP_REPORT" "${FILES[@]}" <<'PY'
import json
import os
import re
import subprocess
import sys

base, head, report_path = sys.argv[1], sys.argv[2], sys.argv[3]
files = sys.argv[4:]

changed: dict[str, set[int]] = {f: set() for f in files}

renamed_from: dict[str, str] = {}
status = subprocess.check_output(
    ["git", "diff", "-M", "--name-status", base, head],
    text=True,
)
for line in status.splitlines():
    parts = line.split("\t")
    if len(parts) == 3 and parts[0].startswith("R"):
        renamed_from[parts[2]] = parts[1]

for path in files:
    spec = [path]
    old = renamed_from.get(path)
    if old:
        spec = [old, path]
    diff = subprocess.check_output(
        ["git", "diff", "-U0", "-M", base, head, "--", *spec],
        text=True,
        stderr=subprocess.DEVNULL,
    )
    for line in diff.splitlines():
        m = re.match(r"@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@", line)
        if not m:
            continue
        start = int(m.group(1))
        count = int(m.group(2) or "1")
        if count == 0:
            continue
        changed[path].update(range(start, start + count))

with open(report_path, encoding="utf-8") as fh:
    data = json.load(fh)

blocking = []
# PHPCS JSON keys "files" by the (absolute) file path; values carry no name.
for file_path, f in data.get("files", {}).items():
    rel = os.path.relpath(file_path)
    for msg in f.get("messages", []):
        line = msg.get("line", 0)
        severity = msg.get("type", "")
        if severity != "ERROR":
            continue
        for path, lines in changed.items():
            if rel == os.path.normpath(path) and line in lines:
                blocking.append((path, line, msg.get("source", ""), msg.get("message", "")))
                break

if blocking:
    print("PHPCS errors on changed lines:")
    for path, line, source, message in blocking:
        print(f"  {path}:{line} [{source}] {message}")
    sys.exit(1)

print("PHPCS changed-line gate passed")
PY