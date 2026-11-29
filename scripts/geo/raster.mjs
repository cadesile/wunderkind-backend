// Shared by build-world-pixel.mjs and build-world-countries.mjs: the homepage map's pixel grid
// and the scanline rasteriser that fills it. Both layers MUST sample the same grid, or a
// highlighted country would drift off the land underneath it. Keep the bounds in step with
// WORLD_MAP_BOUNDS in templates/landing/sections/_plot_map.html.twig.
export const WEST = -180, EAST = 180, NORTH = 84, SOUTH = -58; // Antarctica cropped off
export const CELL = 0.75;
export const cols = Math.round((EAST - WEST) / CELL);
export const rows = Math.round((NORTH - SOUTH) / CELL);

/** Every ring of a (Multi)Polygon geometry, unwrapped across the antimeridian. */
export function ringsOf(geometry) {
  const polys = geometry.type === 'Polygon' ? [geometry.coordinates] : geometry.coordinates;
  const rings = [];
  for (const poly of polys) {
    for (const ring of poly) {
      const out = [ring[0].slice()];
      for (let i = 1; i < ring.length; i++) {
        let x = ring[i][0];
        const prev = out[i - 1][0];
        while (x - prev > 180) x -= 360;
        while (prev - x > 180) x += 360;
        out.push([x, ring[i][1]]);
      }
      rings.push(out);
    }
  }
  return rings;
}

// Scanline fill in plain lng/lat, ring by ring, XOR-ing each ring's spans so lakes punch
// holes. A ring that crosses the antimeridian (the quantised topology has a few) is unwrapped
// first, so its longitudes run past +-180 and the spans wrap round the grid instead of
// striping the whole row. geoContains per cell is exact but takes minutes; this is instant.
/** @returns {Uint8Array} cols*rows, 1 where a cell centre is inside the rings. */
export function rasterise(rings) {
  const mask = new Uint8Array(cols * rows);
  for (let r = 0; r < rows; r++) {
    const lat = NORTH - (r + 0.5) * CELL;
    for (const ring of rings) {
      const xs = [];
      for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
        const [x1, y1] = ring[j], [x2, y2] = ring[i];
        if ((y1 > lat) !== (y2 > lat)) xs.push(x1 + ((lat - y1) / (y2 - y1)) * (x2 - x1));
      }
      if (xs.length < 2) continue;
      xs.sort((a, b) => a - b);
      for (let k = 0; k + 1 < xs.length; k += 2) {
        const c0 = Math.ceil((xs[k] - WEST) / CELL - 0.5);
        const c1 = Math.floor((xs[k + 1] - WEST) / CELL - 0.5);
        for (let c = c0; c <= c1; c++) mask[r * cols + (((c % cols) + cols) % cols)] ^= 1;
      }
    }
  }
  return mask;
}
