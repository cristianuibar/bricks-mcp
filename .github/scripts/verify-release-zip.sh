#!/usr/bin/env bash
set -euo pipefail

ZIP="${1:?Usage: verify-release-zip.sh <zip>}"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "${SCRIPT_DIR}/release-paths.sh"
release_load_allowlist "${SCRIPT_DIR}/release-allowlist.txt"

ENTRIES="$(unzip -Z1 "$ZIP")"

outside=()
while IFS= read -r path; do
	[ -n "$path" ] || continue
	case "$path" in
		bricks-mcp/ | bricks-mcp)
			continue
			;;
		bricks-mcp/*)
			rel="${path#bricks-mcp/}"
			;;
		*)
			outside+=("$path")
			continue
			;;
	esac
	rel="${rel%/}"
	if [ -z "$rel" ]; then
		continue
	fi
	if ! release_path_ok "$rel"; then
		outside+=("$path")
	fi
done <<< "$ENTRIES"

if [ ${#outside[@]} -gt 0 ]; then
	echo "ZIP contains entries outside the release allowlist:" >&2
	printf '%s\n' "${outside[@]}" >&2
	exit 1
fi

for REQUIRED in bricks-mcp/bricks-mcp.php bricks-mcp/includes/data/GUIDE.md; do
	if ! grep -qxF "$REQUIRED" <<<"$ENTRIES"; then
		echo "ZIP is missing ${REQUIRED}" >&2
		exit 1
	fi
done

echo "verify-release-zip: OK"
