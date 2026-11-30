#!/usr/bin/env bash
set -euo pipefail

if [ $# -ne 1 ]; then
	echo "Usage: $0 <out-dir>" >&2
	exit 2
fi

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
ALLOWLIST="$(cd "$(dirname "$0")" && pwd)/release-allowlist.txt"
mkdir -p "$1"
OUT_DIR="$(cd "$1" && pwd)"
STAGE_ROOT="$(mktemp -d)"
trap 'rm -rf "${STAGE_ROOT}"' EXIT
STAGE="${STAGE_ROOT}/bricks-mcp"
ZIP="${OUT_DIR}/bricks-mcp.zip"

if [ ! -f "$ALLOWLIST" ]; then
	echo "Missing release allowlist: ${ALLOWLIST}" >&2
	exit 1
fi

mapfile -t ALLOW < <(grep -vE '^[[:space:]]*(#|$)' "$ALLOWLIST")
if [ ${#ALLOW[@]} -eq 0 ]; then
	echo "Release allowlist is empty" >&2
	exit 1
fi

mkdir -p "$STAGE"
(
	cd "$ROOT"
	git ls-files -z -- "${ALLOW[@]}" | tar --null -T - -cf -
) | tar -xf - -C "$STAGE"

rm -f "$ZIP"
(
	cd "$STAGE_ROOT"
	zip -rq "$ZIP" bricks-mcp
)
