#!/usr/bin/env bash
#
# Build a drop-in WHMCS release zip containing only the runtime payload.
#
# The archive mirrors the WHMCS directory tree (modules/gateways/...), so the
# end user extracts it into their WHMCS root and every file lands in place.
# Dev tooling (tests/, composer.json, CI) lives at the repo root and is NOT
# included.
#
# Usage: ./build/make-release.sh

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

VERSION="$(tr -d '[:space:]' < VERSION)"
DIST="dist"
NAME="whmcs-cryptapi-v${VERSION}"
ZIP="${DIST}/${NAME}.zip"

command -v zip >/dev/null 2>&1 || { echo "error: 'zip' is required" >&2; exit 1; }

mkdir -p "$DIST"
rm -f "$ZIP"

# Ship only modules/ ; strip macOS/editor cruft.
zip -r "$ZIP" modules \
    -x '*.DS_Store' \
    -x '__MACOSX*' > /dev/null

echo "Built ${ZIP}"
echo
echo "Contents:"
unzip -l "$ZIP" | awk 'NR>3 && $4 != "" {print "  " $4}' | grep -v '^\s*$' | sed '/^  ---/d'
