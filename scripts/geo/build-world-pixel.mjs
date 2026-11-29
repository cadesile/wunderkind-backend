// Builds public/images/world-pixel.png, the homepage plot map's land layer.
//
// Natural Earth land (public domain, via the world-atlas package) is sampled on a plain
// longitude/latitude grid: one pixel per CELL degrees, so the PNG is tiny and the page scales it
// up with `image-rendering: pixelated` to get the chunky pixel-art look. Because the grid IS an
// equirectangular projection, the page places a town at
//   x = (lng - WEST) / (EAST - WEST),  y = (NORTH - lat) / (NORTH - SOUTH)
// with no map library at all. Keep the bounds below in step with WORLD_MAP_BOUNDS in
// templates/landing/sections/_plot_map.html.twig.
//
// The grid and rasteriser live in raster.mjs, shared with build-world-countries.mjs.
//
// Run from this folder:  npm ci && node build-world-pixel.mjs
import { readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { feature } from 'topojson-client';
import { PNG } from 'pngjs';
import { WEST, EAST, NORTH, SOUTH, cols, rows, ringsOf, rasterise } from './raster.mjs';

const require = createRequire(import.meta.url);
const topo = JSON.parse(readFileSync(require.resolve('world-atlas/land-50m.json'), 'utf8'));
const land = feature(topo, topo.objects.land);

const rings = land.features.flatMap((f) => ringsOf(f.geometry));
const isLand = rasterise(rings);

// Landing palette: --card for land, --mint-dim for the coast so the outline reads as a
// pixel-art edge. Sea stays transparent and takes the panel background from CSS.
const LAND = [0x1d, 0x5c, 0x52];
const COAST = [0x2d, 0x8a, 0x63];
const at = (r, c) => (r < 0 || r >= rows ? 0 : isLand[r * cols + ((c + cols) % cols)]);

const png = new PNG({ width: cols, height: rows });
for (let r = 0; r < rows; r++) {
  for (let c = 0; c < cols; c++) {
    const i = (r * cols + c) * 4;
    if (!at(r, c)) { png.data[i + 3] = 0; continue; }
    const coast = !at(r - 1, c) || !at(r + 1, c) || !at(r, c - 1) || !at(r, c + 1);
    const [R, G, B] = coast ? COAST : LAND;
    png.data[i] = R; png.data[i + 1] = G; png.data[i + 2] = B; png.data[i + 3] = 255;
  }
}

const out = new URL('../../public/images/world-pixel.png', import.meta.url);
writeFileSync(out, PNG.sync.write(png, { colorType: 6 }));
console.log(`world-pixel.png ${cols}x${rows}, bounds W${WEST} E${EAST} N${NORTH} S${SOUTH}`);
