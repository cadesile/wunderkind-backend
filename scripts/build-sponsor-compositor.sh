#!/usr/bin/env bash
#
# Regenerates public/assets/sponsor-compositor.js from the sponsor logo sprite source.
#
#   bash scripts/build-sponsor-compositor.sh [path/to/sponsor16.ts]
#
# Sibling of scripts/build-trophy-compositor.sh, kept self-contained for the same
# reason (each sprite's source location and fixture shape differ). Differences:
#
#  - The source is the app's own copy, wunderkind-app/src/components/sponsor-sprite/
#    sponsor16.ts, so the app and the admin draw from one file.
#  - The parity fixture also carries `seeds`: sponsorLogoFromSeed() outputs that
#    SponsorLogoFactory::generate() must reproduce (SponsorLogoFactoryTest reads it).
#  - Portable sed (perl -pi), so it runs on macOS and Linux alike.
#
# Requires the wunderkind-app checkout beside this one, for the source and for its
# esbuild binary (override with ESBUILD=/path/to/esbuild). Nothing is written there.

set -euo pipefail

cd "$(dirname "$0")/.."

APP_DIR="${APP_DIR:-../wunderkind-app}"
SRC="${1:-$APP_DIR/src/components/sponsor-sprite/sponsor16.ts}"
FIXTURE="$(dirname "$SRC")/__fixtures__/parity.json"
OUT="public/assets/sponsor-compositor.js"
ESBUILD="${ESBUILD:-$APP_DIR/node_modules/.bin/esbuild}"

[[ -f "$SRC" ]]     || { echo "sponsor16.ts not found at $SRC" >&2; exit 1; }
[[ -f "$FIXTURE" ]] || { echo "parity fixture not found at $FIXTURE" >&2; exit 1; }
[[ -x "$ESBUILD" ]] || { echo "esbuild not found at $ESBUILD (run npm install in $APP_DIR)" >&2; exit 1; }

SRC="$(cd "$(dirname "$SRC")" && pwd)/$(basename "$SRC")"
FIXTURE="$(cd "$(dirname "$FIXTURE")" && pwd)/$(basename "$FIXTURE")"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

cp "$SRC" "$WORK/sponsor16.ts"
cp scripts/sponsor-compositor/entry.ts "$WORK/entry.ts"

# ── 1. Parity gate: the source must still match the approved builder ──────────
"$ESBUILD" "$WORK/sponsor16.ts" --format=esm --target=es2020 --outfile="$WORK/sponsor16.mjs" >/dev/null

cat > "$WORK/parity.mjs" <<'PARITY'
import { readFileSync } from 'node:fs';
import { buildSponsorGrid, sponsorLogoFromSeed } from './sponsor16.mjs';

const fx = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const hash = (grid) => {
  let h = 0x811c9dc5, filled = 0;
  for (let y = 0; y < grid.length; y++) for (let x = 0; x < grid[y].length; x++) {
    const v = grid[y][x];
    if (v === null || v === undefined) continue;
    filled++;
    for (const c of `${x},${y},${v};`) { h ^= c.charCodeAt(0); h = Math.imul(h, 0x01000193) >>> 0; }
  }
  return { fnv: h.toString(16).padStart(8, '0'), filled, w: grid[0].length, h: grid.length };
};

let fail = 0, total = 0;
for (const [name, c] of Object.entries(fx.cases)) {
  total++;
  const got = hash(buildSponsorGrid(c.config, c.size, c.options ?? {}));
  if (got.fnv !== c.fnv || got.filled !== c.filled || got.w !== c.width || got.h !== c.height) {
    fail++;
    console.error(`  FAIL ${name}: want ${c.fnv}/${c.filled}/${c.width}x${c.height}, got ${got.fnv}/${got.filled}/${got.w}x${got.h}`);
  }
}
for (const s of fx.seeds ?? []) {
  total++;
  const got = JSON.stringify(sponsorLogoFromSeed(s.id, s.company));
  if (got !== JSON.stringify(s.logo)) { fail++; console.error(`  FAIL seed ${s.id}: got ${got}`); }
}
console.log(`  parity: ${total - fail}/${total} cases match`);
process.exit(fail ? 1 : 0);
PARITY

echo "Checking parity against $FIXTURE"
( cd "$WORK" && node parity.mjs "$FIXTURE" )

# ── 2. Bundle entry + sponsor16 into one browser IIFE ────────────────────────
"$ESBUILD" "$WORK/entry.ts" \
  --bundle --format=iife --target=es2017 --outfile="$WORK/bundle.js" >/dev/null

# Stable source-path comments, so a no-op rebuild is a no-op diff.
perl -pi -e 's#// .*/sponsor16\.ts$#// sponsor16.ts (wunderkind-app/src/components/sponsor-sprite, see header)#; s#// .*/entry\.ts$#// scripts/sponsor-compositor/entry.ts#' "$WORK/bundle.js"

if command -v shasum >/dev/null; then SRC_HASH="$(shasum -a 256 "$SRC" | cut -c1-16)"; else SRC_HASH="$(sha256sum "$SRC" | cut -c1-16)"; fi

{
  echo "// Admin + landing sponsor logo compositor — GENERATED, DO NOT EDIT BY HAND."
  echo "//"
  echo "// Regenerate:  bash scripts/build-sponsor-compositor.sh"
  echo "//"
  echo "// Source:      wunderkind-app/src/components/sponsor-sprite/sponsor16.ts"
  echo "// Source sha:  $SRC_HASH"
  echo "//"
  echo "// Everything below is that file passed through esbuild (type-stripping only)"
  echo "// plus scripts/sponsor-compositor/entry.ts. The build verifies the source"
  echo "// against its pixel-hash parity fixture first, so a drifted port fails."
  echo "//"
  echo "// Exposes: window.composeSponsorLogoSvg(config, gridW, gridH, scale, opts)"
  echo "//          window.sponsorLogoFromSeed(seed, company)"
  echo "//          window.SPONSOR_SPRITE_OPTIONS, window.DEFAULT_SPONSOR_LOGO_CONFIG"
  cat "$WORK/bundle.js"
} > "$OUT"

echo "Wrote $OUT ($(wc -l < "$OUT" | tr -d ' ') lines, source sha $SRC_HASH)"
