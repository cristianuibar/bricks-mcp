#!/usr/bin/env bash
set -euo pipefail

ZIP="${1:?Usage: verify-release-zip.sh <zip>}"
ALLOWLIST="$(cd "$(dirname "$0")" && pwd)/release-allowlist.txt"

if [ ! -f "$ALLOWLIST" ]; then
	echo "Missing release allowlist: ${ALLOWLIST}" >&2
	exit 1
fi

mapfile -t ALLOW < <(grep -vE '^[[:space:]]*(#|$)' "$ALLOWLIST")
if [ ${#ALLOW[@]} -eq 0 ]; then
	echo "Release allowlist is empty" >&2
	exit 1
fi

declare -A ALLOWED=()
for entry in "${ALLOW[@]}"; do
	ALLOWED["$entry"]=1
done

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
	IFS='/' read -ra parts <<< "$rel"
	top="${parts[0]}"
	bad=0
	for part in "${parts[@]}"; do
		if [ -z "$part" ] || [ "$part" = "." ] || [ "$part" = ".." ]; then
			bad=1
			break
		fi
	done
	if [ "$bad" -eq 1 ] || [ -z "${ALLOWED[$top]+x}" ]; then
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
