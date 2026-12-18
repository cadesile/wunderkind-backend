// Admin tournament card art compositor — GENERATED, DO NOT EDIT BY HAND.
//
// Regenerate:  bash scripts/build-card-compositor.sh
//
// Source:      wunderkind-app/src/components/card-sprite/card16.ts
// Source sha:  c1746db5e41c13fb
//
// Exposes: window.composeCardArtSvg(config, gridW, gridH, scale)
//          window.CARD_ART_DEFAULTS, window.PACK_ART_DEFAULTS, window.DEFAULT_CARD_ART_CONFIG
//          window.CARD_SPRITE_OPTIONS, window.validateCardArtConfig
(() => {
  // card16.ts (wunderkind-app/src/components/card-sprite, see header)
  var CARD_MOTIFS = [
    { id: "bolt", label: "Bolt" },
    { id: "megaphone", label: "Megaphone" },
    { id: "heart", label: "Heart" },
    { id: "board", label: "Tactics board" },
    { id: "swords", label: "Swords" },
    { id: "hand", label: "Hand" },
    { id: "ball", label: "Ball" },
    { id: "star", label: "Star" },
    { id: "coins", label: "Coins" },
    { id: "ticket", label: "Ticket" },
    { id: "magnifier", label: "Magnifier" },
    { id: "snowflake", label: "Snowflake" },
    { id: "eraser", label: "Eraser" },
    { id: "shield", label: "Shield" },
    { id: "trophy", label: "Trophy" },
    { id: "boot", label: "Boot" },
    { id: "cards", label: "Card fan" }
  ];
  var CARD_FRAMES = [
    { id: "none", label: "None" },
    { id: "tile", label: "Tile" },
    { id: "disc", label: "Disc" },
    { id: "diamond", label: "Diamond" },
    { id: "badge", label: "Badge" }
  ];
  var CARD_BACKDROPS = [
    { id: "plain", label: "Plain" },
    { id: "rays", label: "Rays" },
    { id: "rings", label: "Rings" },
    { id: "stripes", label: "Stripes" },
    { id: "checker", label: "Checker" },
    { id: "dots", label: "Dots" },
    { id: "spotlight", label: "Spotlight" }
  ];
  var CARD_ACCENTS = [
    { id: "none", label: "None" },
    { id: "shadow", label: "Shadow" },
    { id: "glow", label: "Glow" },
    { id: "spark", label: "Spark" },
    { id: "speed", label: "Speed lines" }
  ];
  var KIT_COLORS = [
    "#c8202f",
    "#7a1f2b",
    "#f07a1a",
    "#f2c230",
    "#1f8a4c",
    "#0f4d33",
    "#7fb8e6",
    "#1f4fb8",
    "#1b2a4a",
    "#5b2c83",
    "#f4f3ee",
    "#1a1a1a"
  ];
  var DEFAULT_CARD_ART_CONFIG = {
    motif: "star",
    frame: "none",
    backdrop: "rays",
    accent: "none",
    colour: "#f2c230",
    ground: "#1b2a4a"
  };
  var MOTIF_SIZE = 12;
  var MIN_GRID = 14;
  var OUTLINE = "#080d1a";
  var INK_LIGHT = "#f4f3ee";
  var INK_DARK = "#1a1a1a";
  var SPARK = "#f2c230";
  var HEX_RE = /^#[0-9a-fA-F]{6}$/;
  var isOption = (list, v) => list.some((o) => o.id === v);
  function validateCardArtConfig(input, fallback = DEFAULT_CARD_ART_CONFIG) {
    const raw = input && typeof input === "object" ? input : {};
    const d = fallback;
    return {
      motif: isOption(CARD_MOTIFS, raw.motif) ? raw.motif : d.motif,
      frame: isOption(CARD_FRAMES, raw.frame) ? raw.frame : d.frame,
      backdrop: isOption(CARD_BACKDROPS, raw.backdrop) ? raw.backdrop : d.backdrop,
      accent: isOption(CARD_ACCENTS, raw.accent) ? raw.accent : d.accent,
      colour: typeof raw.colour === "string" && HEX_RE.test(raw.colour) ? raw.colour.toLowerCase() : d.colour,
      ground: typeof raw.ground === "string" && HEX_RE.test(raw.ground) ? raw.ground.toLowerCase() : d.ground
    };
  }
  var rgb = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
  var hex2 = (n) => n.toString(16).padStart(2, "0");
  function mix(a, b, t) {
    const A = rgb(a), B = rgb(b);
    return "#" + A.map((v, i) => hex2(Math.round(v + (B[i] - v) * t))).join("");
  }
  function luma(h) {
    const [r, g, b] = rgb(h);
    return (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;
  }
  function cardRamp(colour) {
    const base = colour.toLowerCase();
    const dark = luma(base) < 0.15;
    return {
      base,
      hi: mix(base, "#ffffff", dark ? 0.45 : 0.32),
      lo: mix(base, "#000000", dark ? 0.15 : 0.3),
      deep: mix(base, "#000000", dark ? 0.35 : 0.55)
    };
  }
  var MOTIFS = {
    bolt: [
      "......#####.",
      ".....####x..",
      "....+###x...",
      "...+###x....",
      "..+#######..",
      "..########..",
      "......###...",
      ".....###....",
      "....###.....",
      "...##x......",
      "..##........",
      "..#........."
    ],
    megaphone: [
      ".........##.",
      ".......####.",
      ".....##+###.",
      ".####+#+###.",
      ".#xx#+#+###.",
      ".#xx#+#+###.",
      ".####x#x###.",
      ".....##x###.",
      "..kk...####.",
      "..kk.....##.",
      "..kk........",
      "............"
    ],
    heart: [
      "............",
      ".###...###..",
      "##+##.#####.",
      "#+#########.",
      "#+#########.",
      "###########.",
      ".#########..",
      "..#######x..",
      "...#####x...",
      "....###x....",
      ".....#......",
      "............"
    ],
    board: [
      "....kkkk....",
      ".###xkkx###.",
      ".#wwwwwwww#.",
      ".#wkwkwwww#.",
      ".#wwkwwwww#.",
      ".#wkwkwwkw#.",
      ".#wwwwwkwk#.",
      ".#wwwwkwkw#.",
      ".#wwwkwwww#.",
      ".#wwwwwwww#.",
      ".##########.",
      "............"
    ],
    swords: [
      "ww........ww",
      "w+w......w+w",
      ".w+w....w+w.",
      "..w+w..w+w..",
      "...w+ww+w...",
      "....w++w....",
      "....w++w....",
      "...#w..w#...",
      "..###..###..",
      ".#x#....#x#.",
      "#x#......#x#",
      ".#........#."
    ],
    hand: [
      "....#.#.....",
      "..#.#.#.#...",
      "..#.#.#.#...",
      "..#+#+#+#...",
      "..#+#+#+#.#.",
      "..#######+#.",
      "..#######+#.",
      "..########..",
      "..x######...",
      "...x####....",
      "...#####....",
      "...#####...."
    ],
    ball: [
      "....kkkk....",
      "..kkwwwwkk..",
      ".kwwwkkwwwk.",
      ".kwwkkkkwwk.",
      "kwwwwkkwwwwk",
      "kkwwwwwwwwkk",
      "kkkwwwwwwkkk",
      "kkwwwwwwwwkk",
      ".kwwwwwwwwk.",
      ".kwwkwwkwwk.",
      "..kkwwwwkk..",
      "....kkkk...."
    ],
    star: [
      ".....#......",
      "....###.....",
      "....#+#.....",
      "###########.",
      ".####+####..",
      "..#######...",
      "..#######...",
      ".####.####..",
      ".###...###..",
      "##.......##.",
      "............",
      "............"
    ],
    coins: [
      "............",
      "...######...",
      "..#++++++#..",
      "..########..",
      "..xxxxxxxx..",
      "..########..",
      "..xxxxxxxx..",
      "..########..",
      "..xxxxxxxx..",
      "..########..",
      "...xxxxxx...",
      "............"
    ],
    ticket: [
      "............",
      "............",
      "############",
      "#++##x######",
      "#####.#kkk##",
      ".####x#####.",
      ".####.#kk##.",
      "#####x######",
      "############",
      "............",
      "............",
      "............"
    ],
    magnifier: [
      "...####.....",
      "..#++++#....",
      ".#+ww+++#...",
      ".#+w++++#...",
      ".#++++++#...",
      ".#++++++#...",
      "..#++++#....",
      "...####x....",
      ".......xx...",
      "........kk..",
      "........kkk.",
      ".........kk."
    ],
    snowflake: [
      ".....#......",
      "..#..#..#...",
      "...#.#.#....",
      "#...###...#.",
      ".#...#...#..",
      "###########.",
      ".#...#...#..",
      "#...###...#.",
      "...#.#.#....",
      "..#..#..#...",
      ".....#......",
      "............"
    ],
    eraser: [
      "............",
      "......####..",
      ".....#+++##.",
      "....#+++#x#.",
      "...#+++#xx#.",
      "..#www#xx#..",
      ".#www#xx#...",
      "#www#xx#....",
      "#ww#xx#.....",
      ".##xx#......",
      "..###.......",
      "............"
    ],
    shield: [
      ".##########.",
      ".#++++#xxx#.",
      ".#+###xxxx#.",
      ".#+###xxxx#.",
      ".#+###xxxx#.",
      ".#####xxxx#.",
      "..####xxx#..",
      "..####xxx#..",
      "...###xx#...",
      "....##x#....",
      ".....##.....",
      "............"
    ],
    trophy: [
      ".##########.",
      "##+#######x#",
      "#.+#######x#",
      "#.+#######.#",
      ".#+######x#.",
      "..##+###x#..",
      "....#+#x....",
      ".....##.....",
      ".....##.....",
      "...######...",
      "...kkkkkk...",
      "...kkkkkk..."
    ],
    boot: [
      "............",
      "..######....",
      "..#++++#....",
      "..#+####....",
      "..#+####....",
      "..#+#####...",
      "..#+######..",
      "..#+#######.",
      ".##+########",
      ".###########",
      ".k.k.k.k.k..",
      "............"
    ],
    cards: [
      ".....kkkkkk.",
      "..kkkkwwwwk.",
      ".kwwwkw##wk.",
      ".kwwkww##wk.",
      ".kwwkwwwwwk.",
      "kwwkwww##wk.",
      "kwwkwww##wk.",
      "kwwkwwwwwwk.",
      "kwwkkkkkkkk.",
      "kwwwwwwk....",
      "kkkkkkkk....",
      "............"
    ]
  };
  var MOTIF_INK = (ch, r) => {
    switch (ch) {
      case "#":
        return r.base;
      case "+":
        return r.hi;
      case "x":
        return r.lo;
      case "w":
        return INK_LIGHT;
      case "k":
        return INK_DARK;
      default:
        return null;
    }
  };
  function motifCells(m) {
    const rows = MOTIFS[m].map((r) => r.padEnd(MOTIF_SIZE, ".").slice(0, MOTIF_SIZE).split(""));
    let top = MOTIF_SIZE, bottom = -1, left = MOTIF_SIZE, right = -1;
    rows.forEach((row, y) => row.forEach((ch, x) => {
      if (ch === ".") return;
      top = Math.min(top, y);
      bottom = Math.max(bottom, y);
      left = Math.min(left, x);
      right = Math.max(right, x);
    }));
    if (bottom < 0) return [["."]];
    return rows.slice(top, bottom + 1).map((r) => r.slice(left, right + 1));
  }
  function backdropCell(b, x, y, W, H, g) {
    const dx = 2 * x + 1 - W, dy = 2 * y + 1 - H;
    switch (b) {
      case "plain":
        return g.base;
      case "rays": {
        const odd = Math.abs(dx) >= Math.abs(dy) !== (dx >= 0 === dy >= 0);
        return odd ? g.lo : g.base;
      }
      case "rings": {
        const d = Math.max(Math.abs(dx), Math.abs(dy) * Math.max(1, Math.round(W / H)));
        return Math.floor(d / 8) % 2 ? g.lo : g.base;
      }
      case "stripes":
        return Math.floor((x + y) / 3) % 2 ? g.lo : g.base;
      case "checker":
        return (Math.floor(x / 4) + Math.floor(y / 4)) % 2 ? g.lo : g.base;
      case "dots":
        return x % 4 === 1 && y % 4 === 1 ? g.hi : g.base;
      case "spotlight": {
        const e = dx * dx * H * H + dy * dy * W * W;
        const r2 = W * W * H * H;
        if (e * 5 <= r2 * 2) return g.hi;
        if (e * 10 <= r2 * 9) return g.base;
        return g.lo;
      }
    }
    return g.base;
  }
  function inFrame(f, x, y, P) {
    const u = 2 * x + 1 - P, v = 2 * y + 1 - P;
    const au = Math.abs(u), av = Math.abs(v);
    switch (f) {
      case "none":
        return false;
      case "tile":
        return true;
      case "disc":
        return u * u + v * v <= P * P;
      case "diamond":
        return au + av <= P + 1;
      case "badge":
        return v <= P * 0.2 ? au <= P - 1 : au + (v - P * 0.2) * 1.15 <= P - 1;
    }
    return false;
  }
  function buildCardArtGrid(config, size, opts = {}) {
    const c = validateCardArtConfig(config);
    const W = Math.max(MIN_GRID, Math.floor(size.width));
    const H = Math.max(MIN_GRID, Math.floor(size.height));
    const outline = opts.outline !== false;
    const r = cardRamp(c.colour);
    const g = cardRamp(c.ground);
    const grid = [];
    for (let y = 0; y < H; y++) {
      const row = [];
      for (let x = 0; x < W; x++) row.push(backdropCell(c.backdrop, x, y, W, H, g));
      grid.push(row);
    }
    const cells = motifCells(c.motif);
    const mh = cells.length, mw = cells[0].length;
    const margin = c.frame === "none" ? 2 : 4;
    const k = Math.max(1, Math.floor(Math.min((W - 2 * margin) / MOTIF_SIZE, (H - 2 * margin) / MOTIF_SIZE)));
    const sw = mw * k, sh = mh * k;
    const ox = Math.floor((W - sw) / 2), oy = Math.floor((H - sh) / 2);
    if (c.frame !== "none") {
      const P = MOTIF_SIZE * k + 2 * Math.max(2, k);
      const px = Math.floor((W - P) / 2), py = Math.floor((H - P) / 2);
      const plate = mix(g.deep, "#000000", 0.2);
      const inside = (x, y) => x >= 0 && y >= 0 && x < P && y < P && inFrame(c.frame, x, y, P);
      for (let y = 0; y < P; y++) for (let x = 0; x < P; x++) {
        if (!inside(x, y)) continue;
        const edge = !inside(x - 1, y) || !inside(x + 1, y) || !inside(x, y - 1) || !inside(x, y + 1);
        const gx = px + x, gy = py + y;
        if (gy >= 0 && gy < H && gx >= 0 && gx < W) grid[gy][gx] = edge ? r.lo : plate;
      }
    }
    const solid = (x, y) => {
      const mx = Math.floor((x - ox) / k), my = Math.floor((y - oy) / k);
      return x >= ox && y >= oy && mx < mw && my < mh && cells[my][mx] !== ".";
    };
    if (c.accent === "shadow") {
      const d = Math.max(1, Math.floor(k / 2) + 1);
      for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) {
        if (!solid(x, y) && solid(x - d, y - d)) grid[y][x] = mix(g.deep, "#000000", 0.35);
      }
    } else if (c.accent === "glow") {
      const d = Math.max(1, Math.floor(k / 2));
      for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) {
        if (solid(x, y)) continue;
        let near = false;
        for (let j = -d - 1; j <= d + 1 && !near; j++) for (let i = -d - 1; i <= d + 1 && !near; i++) {
          if (Math.abs(i) + Math.abs(j) <= d + 1 && solid(x + i, y + j)) near = true;
        }
        if (near) grid[y][x] = r.hi;
      }
    } else if (c.accent === "speed") {
      const len = Math.max(3, 3 * k);
      [0.3, 0.55, 0.8].forEach((f, i) => {
        const y0 = oy + Math.floor(sh * f);
        const x1 = ox - 1 - (i === 1 ? 0 : k);
        for (let t = 0; t < Math.max(1, Math.floor(k / 2)); t++) {
          for (let x = Math.max(0, x1 - len); x <= x1; x++) if (y0 + t < H && x >= 0) grid[y0 + t][x] = r.hi;
        }
      });
    }
    for (let y = 0; y < sh; y++) for (let x = 0; x < sw; x++) {
      const ink = MOTIF_INK(cells[Math.floor(y / k)][Math.floor(x / k)], r);
      if (ink) grid[oy + y][ox + x] = ink;
    }
    if (outline) {
      for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) {
        if (solid(x, y)) continue;
        if (solid(x - 1, y) || solid(x + 1, y) || solid(x, y - 1) || solid(x, y + 1)) grid[y][x] = OUTLINE;
      }
    }
    if (c.accent === "spark") {
      const s = Math.max(1, Math.floor(k / 2));
      const spark = (cx, cy) => {
        for (let t = -2 * s; t <= 2 * s; t++) {
          for (const [x, y] of [[cx + t, cy], [cx, cy + t]]) {
            if (x >= 0 && y >= 0 && x < W && y < H && !solid(x, y)) grid[y][x] = SPARK;
          }
        }
      };
      spark(ox + sw + s, oy + s);
      spark(ox - s - 1, oy + sh - s - 1);
    }
    return grid;
  }
  function renderCardArt(config, size, opts = {}) {
    const g = buildCardArtGrid(config, size, opts);
    const H = g.length, W = g[0].length;
    const by = {};
    const order = [];
    for (let y = 0; y < H; y++) {
      let x = 0;
      while (x < W) {
        const col = g[y][x];
        if (!col) {
          x++;
          continue;
        }
        let e = x + 1;
        while (e < W && g[y][e] === col) e++;
        if (!(col in by)) {
          by[col] = "";
          order.push(col);
        }
        by[col] += `M${x} ${y}h${e - x}v1h${x - e}z`;
        x = e;
      }
    }
    return { width: W, height: H, paths: order.map((color) => ({ color, d: by[color] })) };
  }
  var CARD_ART_DEFAULTS = {
    fresh_legs: { motif: "bolt", frame: "none", backdrop: "rays", accent: "speed", colour: "#f2c230", ground: "#1f4fb8" },
    team_talk: { motif: "megaphone", frame: "none", backdrop: "rings", accent: "shadow", colour: "#f07a1a", ground: "#5b2c83" },
    togetherness: { motif: "heart", frame: "disc", backdrop: "dots", accent: "glow", colour: "#c8202f", ground: "#1b2a4a" },
    tactical_edge: { motif: "board", frame: "none", backdrop: "checker", accent: "shadow", colour: "#7fb8e6", ground: "#0f4d33" },
    giant_killer: { motif: "swords", frame: "none", backdrop: "rays", accent: "shadow", colour: "#f4f3ee", ground: "#7a1f2b" },
    clean_hands: { motif: "hand", frame: "none", backdrop: "stripes", accent: "shadow", colour: "#f4f3ee", ground: "#1f8a4c" },
    spot_kick_ace: { motif: "ball", frame: "none", backdrop: "spotlight", accent: "shadow", colour: "#f4f3ee", ground: "#1f8a4c" },
    star_turn: { motif: "star", frame: "none", backdrop: "spotlight", accent: "spark", colour: "#f2c230", ground: "#1b2a4a" },
    prize_boost: { motif: "coins", frame: "none", backdrop: "rays", accent: "spark", colour: "#f2c230", ground: "#0f4d33" },
    fee_back: { motif: "ticket", frame: "none", backdrop: "stripes", accent: "shadow", colour: "#7fb8e6", ground: "#1b2a4a" },
    scout_report: { motif: "magnifier", frame: "none", backdrop: "checker", accent: "shadow", colour: "#f07a1a", ground: "#5b2c83" },
    calm_heads: { motif: "snowflake", frame: "disc", backdrop: "dots", accent: "glow", colour: "#7fb8e6", ground: "#1b2a4a" },
    tactical_reset: { motif: "eraser", frame: "none", backdrop: "stripes", accent: "shadow", colour: "#c8202f", ground: "#5b2c83" },
    clean_sheet_pact: { motif: "shield", frame: "none", backdrop: "rings", accent: "glow", colour: "#1f4fb8", ground: "#1a1a1a" }
  };
  var PACK_ART_DEFAULTS = {
    low: { motif: "cards", frame: "none", backdrop: "stripes", accent: "shadow", colour: "#7fb8e6", ground: "#1b2a4a" },
    mid: { motif: "cards", frame: "none", backdrop: "rays", accent: "shadow", colour: "#c8202f", ground: "#1f4fb8" },
    high: { motif: "cards", frame: "none", backdrop: "spotlight", accent: "spark", colour: "#f2c230", ground: "#7a1f2b" }
  };

  // scripts/card-compositor/entry.ts
  function composeCardArtSvg(config, gridW, gridH, scale = 2) {
    const img = renderCardArt(config, { width: gridW, height: gridH });
    const paths = img.paths.map((p) => `<path d="${p.d}" fill="${p.color}"/>`).join("");
    return `<svg xmlns="http://www.w3.org/2000/svg" width="${img.width * scale}" height="${img.height * scale}" viewBox="0 0 ${img.width} ${img.height}" shape-rendering="crispEdges">${paths}</svg>`;
  }
  var w = window;
  w.composeCardArtSvg = composeCardArtSvg;
  w.validateCardArtConfig = validateCardArtConfig;
  w.CARD_ART_DEFAULTS = CARD_ART_DEFAULTS;
  w.PACK_ART_DEFAULTS = PACK_ART_DEFAULTS;
  w.DEFAULT_CARD_ART_CONFIG = DEFAULT_CARD_ART_CONFIG;
  w.CARD_SPRITE_OPTIONS = {
    motif: CARD_MOTIFS.map((o) => o.id),
    frame: CARD_FRAMES.map((o) => o.id),
    backdrop: CARD_BACKDROPS.map((o) => o.id),
    accent: CARD_ACCENTS.map((o) => o.id),
    colours: KIT_COLORS
  };
})();
