#!/usr/bin/env bash

release_load_allowlist() {
	local file="$1"
	if [ ! -f "$file" ]; then
		echo "Missing release allowlist: ${file}" >&2
		exit 1
	fi
	declare -g -a ALLOW=()
	mapfile -t ALLOW < <(grep -vE '^[[:space:]]*(#|$)' "$file")
	if [ ${#ALLOW[@]} -eq 0 ]; then
		echo "Release allowlist is empty" >&2
		exit 1
	fi
}

release_path_ok() {
	local rel="$1"
	local part top entry
	local -a parts=()
	rel="${rel%/}"
	[ -n "$rel" ] || return 1
	IFS='/' read -ra parts <<< "$rel"
	top="${parts[0]}"
	for entry in "${ALLOW[@]}"; do
		[ "$top" = "$entry" ] || continue
		for part in "${parts[@]}"; do
			case "$part" in
				''|'.'|'..'|tests|logs|node_modules) return 1 ;;
				.gitkeep) ;;
				.*) return 1 ;;
				*.log) return 1 ;;
			esac
		done
		return 0
	done
	return 1
}
