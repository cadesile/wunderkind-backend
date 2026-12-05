// Builds config/geo/world-countries.json: each game country's cells on the homepage pixel
// map, as SVG path strings in grid units, so the page can light up the countries that are
// LIVE (Courtney, 2026-11-29, thread "Move world map up the homepage").
//
// Source: Natural Earth 50m admin-0 MAP UNITS (public domain), downloaded on first run into
// .cache/. Map units rather than countries because the game plays England, Scotland, Wales and
// Northern Ireland separately (the same choice as the app's scripts/maps/build-maps.mjs).
//
// Each unit is rasterised on the SAME grid as world-pixel.png (raster.mjs) and clipped to its
// land, so a highlight sits exactly on the pixels underneath. Per country:
//   fill  every cell, merged into one rectangle per horizontal run
//   edge  the cells on the country's border (a neighbour is sea or another country)
// A country too small to own a cell at 0.75 degrees (Andorra, San Marino, Gibraltar...) gets
// the one cell under its label point, so it still shows as a single lit pixel.
//
// Run from this folder:  npm ci && node build-world-countries.mjs
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { feature } from 'topojson-client';
import { WEST, NORTH, CELL, cols, rows, ringsOf, rasterise } from './raster.mjs';

// Football codes from App\Enum\Country, not ISO: EN/SC/WA/NI are the home nations, XK Kosovo.
const GAME_COUNTRIES = 'EN IT DE ES BR AR NL FR PT NG GH JP KR SE DK IE CI SN CN US CA PL SC WA BE MX TR IN SA CO EG TN AL AD AM AT AZ BY BA BG HR CY CZ EE FO FI GE GI GR HU IS IL KZ XK LV LI LT LU MT MD ME MK NI NO RO SM RS SK SI CH UA CL ZA AU'.split(' ');
const HOME_NATIONS = { EN: 'ENG', SC: 'SCT', WA: 'WLS', NI: 'NIR' };

// Not in the 50m map units at all: lit as the single cell under this [lng, lat].
const POINT_ONLY = { GI: [-5.35, 36.14] };

const NE = 'https://raw.githubusercontent.com/nvkelso/natural-earth-vector/master/geojson/';
const CACHE = new URL('./.cache/', import.meta.url);
async function load(name) {
  mkdirSync(CACHE, { recursive: true });
  const file = new URL(`${name}.geojson`, CACHE);
  if (!existsSync(file)) {
    const res = await fetch(NE + name + '.geojson');
    if (!res.ok) throw new Error(`${name}: HTTP ${res.status}`);
    writeFileSync(file, Buffer.from(await res.arrayBuffer()));
  }
  return JSON.parse(readFileSync(file, 'utf8')).features;
}

function unitCode(p) {
  for (const [code, gu] of Object.entries(HOME_NATIONS)) if (p.GU_A3 === gu) return code;
  if (p.ADM0_A3 === 'KOS') return 'XK';
  const iso = p.ISO_A2_EH !== '-99' ? p.ISO_A2_EH : p.ISO_A2;
  return GAME_COUNTRIES.includes(iso) && !HOME_NATIONS[iso] ? iso : null;
}

const require = createRequire(import.meta.url);
const topo = JSON.parse(readFileSync(require.resolve('world-atlas/land-50m.json'), 'utf8'));
const isLand = rasterise(feature(topo, topo.objects.land).features.flatMap((f) => ringsOf(f.geometry)));

const units = await load('ne_50m_admin_0_map_units');
const byCode = new Map();
for (const u of units) {
  const code = unitCode(u.properties);
  if (!code || !u.geometry) continue;
  if (!byCode.has(code)) byCode.set(code, { rings: [], label: null });
  const e = byCode.get(code);
  e.rings.push(...ringsOf(u.geometry));
  // The biggest unit's label point wins (France's, not French Guiana's).
  const area = u.properties.LABELRANK ?? 99;
  if (u.properties.LABEL_X != null && (!e.label || area < e.label.rank)) {
    e.label = { x: u.properties.LABEL_X, y: u.properties.LABEL_Y, rank: area };
  }
}

const runsPath = (cells) => {
  // cells: Set of r*cols+c. One "M c r h w v 1 h -w z" per horizontal run.
  const sorted = [...cells].sort((a, b) => a - b);
  let d = '';
  for (let i = 0; i < sorted.length; ) {
    const r = Math.floor(sorted[i] / cols), c = sorted[i] % cols;
    let w = 1;
    while (i + w < sorted.length && sorted[i + w] === sorted[i] + w && Math.floor(sorted[i + w] / cols) === r) w++;
    d += `M${c} ${r}h${w}v1h-${w}z`;
    i += w;
  }
  return d;
};

const out = { grid: { cols, rows }, countries: {} };
const missing = [];
for (const code of GAME_COUNTRIES) {
  const e = byCode.get(code) ?? (POINT_ONLY[code] ? { rings: [], label: { x: POINT_ONLY[code][0], y: POINT_ONLY[code][1] } } : null);
  if (!e) { missing.push(code); continue; }
  const mask = rasterise(e.rings);
  const cells = new Set();
  for (let i = 0; i < mask.length; i++) if (mask[i] && isLand[i]) cells.add(i);
  if (cells.size === 0 && e.label) {
    const c = Math.min(cols - 1, Math.max(0, Math.floor((e.label.x - WEST) / CELL)));
    const r = Math.min(rows - 1, Math.max(0, Math.floor((NORTH - e.label.y) / CELL)));
    cells.add(r * cols + c);
  }
  if (cells.size === 0) { missing.push(code); continue; }
  const edge = new Set();
  for (const i of cells) {
    const r = Math.floor(i / cols), c = i % cols;
    const nb = [r > 0 ? i - cols : -1, r < rows - 1 ? i + cols : -1, r * cols + ((c + 1) % cols), r * cols + ((c - 1 + cols) % cols)];
    if (nb.some((n) => n < 0 || !cells.has(n))) edge.add(i);
  }
  out.countries[code] = { cells: cells.size, fill: runsPath(cells), edge: runsPath(edge) };
}

const file = new URL('../../config/geo/world-countries.json', import.meta.url);
mkdirSync(new URL('.', file), { recursive: true });
writeFileSync(file, JSON.stringify(out) + '\n');
console.log(`world-countries.json: ${Object.keys(out.countries).length} countries on ${cols}x${rows}` + (missing.length ? `, MISSING ${missing.join(' ')}` : ''));
for (const [k, v] of Object.entries(out.countries)) if (v.cells < 3) console.log(`  ${k}: ${v.cells} cell(s)`);
