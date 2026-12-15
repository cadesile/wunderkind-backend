#!/usr/bin/env bash
#
# Regenerates public/assets/card-compositor.js from the tournament card art sprite source.
#
#   bash scripts/build-card-compositor.sh [path/to/card16.ts]
#
# Sibling of scripts/build-sponsor-compositor.sh. The source is the app's own copy,
# wunderkind-app/src/components/card-sprite/card16.ts, so the app and the admin draw from one
# file. Requires the wunderkind-app checkout beside this one (override with APP_DIR) and its
# esbuild binary (override with ESBUILD). Nothing is written there.

set -euo pipefail

cd "$(dirname "$0")/.."

APP_DIR="${APP_DIR:-../wunderkind-app}"
SRC="${1:-$APP_DIR/src/components/card-sprite/card16.ts}"
OUT="public/assets/card-compositor.js"
ESBUILD="${ESBUILD:-$APP_DIR/node_modules/.bin/esbuild}"

[[ -f "$SRC" ]]     || { echo "card16.ts not found at $SRC" >&2; exit 1; }
[[ -x "$ESBUILD" ]] || { echo "esbuild not found at $ESBUILD (run npm install in $APP_DIR)" >&2; exit 1; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

cp "$SRC" "$WORK/card16.ts"
cp scripts/card-compositor/entry.ts "$WORK/entry.ts"

"$ESBUILD" "$WORK/entry.ts" --bundle --format=iife --target=es2017 --outfile="$WORK/bundle.js" >/dev/null

perl -pi -e 's#// .*/card16\.ts$#// card16.ts (wunderkind-app/src/components/card-sprite, see header)#; s#// .*/entry\.ts$#// scripts/card-compositor/entry.ts#' "$WORK/bundle.js"

if command -v shasum >/dev/null; then SRC_HASH="$(shasum -a 256 "$SRC" | cut -c1-16)"; else SRC_HASH="$(sha256sum "$SRC" | cut -c1-16)"; fi

{
  echo "// Admin tournament card art compositor — GENERATED, DO NOT EDIT BY HAND."
  echo "//"
  echo "// Regenerate:  bash scripts/build-card-compositor.sh"
  echo "//"
  echo "// Source:      wunderkind-app/src/components/card-sprite/card16.ts"
  echo "// Source sha:  $SRC_HASH"
  echo "//"
  echo "// Exposes: window.composeCardArtSvg(config, gridW, gridH, scale)"
  echo "//          window.CARD_ART_DEFAULTS, window.PACK_ART_DEFAULTS, window.DEFAULT_CARD_ART_CONFIG"
  echo "//          window.CARD_SPRITE_OPTIONS, window.validateCardArtConfig"
  cat "$WORK/bundle.js"
} > "$OUT"

echo "Wrote $OUT ($(wc -l < "$OUT" | tr -d ' ') lines, source sha $SRC_HASH)"
