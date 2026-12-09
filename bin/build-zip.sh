#!/usr/bin/env bash
# Build an installable release zip: plugin code + prefixed WP Foundation and WP Site Sync, no dev tools.
# Usage: bin/build-zip.sh [output-dir]   (default: dist/)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SLUG="ad-network"
OUT="$(cd "${1:-$ROOT}" && pwd)"; [ -z "${1:-}" ] && OUT="$ROOT/dist"
VERSION="$(sed -n 's/^ \* Version: *//p' "$ROOT/$SLUG.php" | tr -d '[:space:]')"
WORK="$(mktemp -d)"; trap 'rm -rf "$WORK"' EXIT
DEST="$WORK/$SLUG"

mkdir -p "$DEST" "$OUT"
cp -r "$ROOT"/{$SLUG.php,readme.txt,composer.json,composer.lock,src,assets} "$DEST/"
mkdir -p "$DEST/tools/strauss"
cp "$ROOT"/tools/strauss/{composer.json,composer.lock,strauss.php} "$DEST/tools/strauss/"

cd "$DEST"
# Full install runs Strauss (installed apart, in tools/strauss/), which writes vendor-prefixed/.
composer install --no-interaction --no-progress --quiet
# Rebuild the autoloader for runtime code only, then drop everything else in vendor/.
composer dump-autoload --no-dev --classmap-authoritative --quiet
find vendor -mindepth 1 -maxdepth 1 ! -name autoload.php ! -name composer -exec rm -rf {} +
# Any composer/* packages also live in vendor/composer/.
find vendor/composer -mindepth 1 -maxdepth 1 -type d -exec rm -rf {} +
rm -f composer.json composer.lock
rm -rf tools

# Fail the build if an unprefixed copy of the library slipped in.
if grep -rqE "namespace Bignall\\\\(WPFoundation|WPSiteSync)" vendor vendor-prefixed 2>/dev/null; then
	echo "Unprefixed WP Foundation or WP Site Sync found in build" >&2; exit 1
fi

rm -f "$OUT/$SLUG-$VERSION.zip"
(cd "$WORK" && zip -qr "$OUT/$SLUG-$VERSION.zip" "$SLUG")
echo "$OUT/$SLUG-$VERSION.zip"
