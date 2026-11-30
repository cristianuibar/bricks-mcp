#!/usr/bin/env bash
set -euo pipefail

if [ $# -ne 1 ]; then
	echo "Usage: $0 <out-dir>" >&2
	exit 2
fi

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "${SCRIPT_DIR}/release-paths.sh"
release_load_allowlist "${SCRIPT_DIR}/release-allowlist.txt"

mkdir -p "$1"
OUT_DIR="$(cd "$1" && pwd)"
STAGE_ROOT="$(mktemp -d)"
trap 'rm -rf "${STAGE_ROOT}"' EXIT
STAGE="${STAGE_ROOT}/bricks-mcp"
ZIP="${OUT_DIR}/bricks-mcp.zip"

mkdir -p "$STAGE"
(
	cd "$ROOT"
	git ls-files -z -- "${ALLOW[@]}" | while IFS= read -r -d '' path; do
		if release_path_ok "$path"; then
			printf '%s\0' "$path"
		fi
	done | tar --null -T - -cf -
) | tar -xf - -C "$STAGE"

rm -f "$ZIP"
(
	cd "$STAGE_ROOT"
	zip -rq "$ZIP" bricks-mcp
)
