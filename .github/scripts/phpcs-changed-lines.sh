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
import xml.etree.ElementTree as ET

base, head, report_path = sys.argv[1], sys.argv[2], sys.argv[3]
files = sys.argv[4:]

def load_phpcs_excludes():
    if not os.path.isfile("phpcs.xml"):
        return []
    root = ET.parse("phpcs.xml").getroot()
    compiled = []
    for el in root.findall("exclude-pattern"):
        pattern = (el.text or "").strip()
        if not pattern:
            continue
        pattern = pattern.replace("\\,", ",").replace("*", ".*")
        compiled.append(re.compile(pattern, re.IGNORECASE))
    return compiled

def in_lint_scope(path, excludes):
    rel = path.replace("\\", "/").lstrip("/")
    if rel.startswith("./"):
        rel = rel[2:]
    if not rel.endswith(".php"):
        return False
    if rel.startswith("vendor/") or rel.startswith("tests/"):
        return False
    if any(part.startswith(".") for part in rel.split("/")):
        return False
    probes = (rel, "/" + rel)
    for compiled in excludes:
        for probe in probes:
            if compiled.search(probe):
                return False
    return True

def line_numbers(path):
    with open(path, "rb") as handle:
        data = handle.read()
    if not data:
        return set()
    count = data.count(b"\n")
    if not data.endswith(b"\n"):
        count += 1
    return set(range(1, count + 1))

changed: dict[str, set[int]] = {f: set() for f in files}
excludes = load_phpcs_excludes()

renamed_from: dict[str, str] = {}
status = subprocess.check_output(
    ["git", "diff", "-z", "-M", "--name-status", base, head],
)
records = status.split(b"\0")
if records and records[-1] == b"":
    records.pop()
index = 0
while index < len(records):
    kind = records[index].decode("utf-8", "surrogateescape")
    if not kind:
        index += 1
        continue
    if kind[0] in "RC":
        old = records[index + 1].decode("utf-8", "surrogateescape")
        new = records[index + 2].decode("utf-8", "surrogateescape")
        if kind[0] == "R":
            renamed_from[new] = old
        index += 3
    else:
        index += 2

for path in files:
    old = renamed_from.get(path)
    if old and not in_lint_scope(old, excludes):
        changed[path] = line_numbers(path)
        continue
    spec = [old, path] if old else [path]
    diff = subprocess.check_output(
        ["git", "diff", "-U0", "-M", base, head, "--", *spec],
        text=True,
        stderr=subprocess.DEVNULL,
    )
    for line in diff.splitlines():
        match = re.match(r"@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@", line)
        if not match:
            continue
        start = int(match.group(1))
        count = int(match.group(2) or "1")
        if count == 0:
            continue
        changed[path].update(range(start, start + count))

with open(report_path, encoding="utf-8") as fh:
    data = json.load(fh, strict=False)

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
