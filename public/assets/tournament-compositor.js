// Admin + landing tournament logo compositor — GENERATED, DO NOT EDIT BY HAND.
//
// Regenerate:  bash scripts/build-tournament-compositor.sh
//
// Source:      wunderkind-app/src/components/tournament-logo-sprite/tournament16.ts
// Source sha:  7bddced095c8b87c
//
// Everything below is that file passed through esbuild (type-stripping only)
// plus scripts/tournament-compositor/entry.ts. The build verifies the source
// against its pixel-hash parity fixture first, so a drifted port fails.
//
// Exposes: window.composeTournamentLogoSvg(config, gridW, gridH, scale, opts)
//          window.tournamentLogoFromSeed(seed, name)
//          window.TOURNAMENT_SPRITE_OPTIONS, window.DEFAULT_TOURNAMENT_LOGO_CONFIG
(() => {
  var __defProp = Object.defineProperty;
  var __defProps = Object.defineProperties;
  var __getOwnPropDescs = Object.getOwnPropertyDescriptors;
  var __getOwnPropSymbols = Object.getOwnPropertySymbols;
  var __hasOwnProp = Object.prototype.hasOwnProperty;
  var __propIsEnum = Object.prototype.propertyIsEnumerable;
  var __defNormalProp = (obj, key, value) => key in obj ? __defProp(obj, key, { enumerable: true, configurable: true, writable: true, value }) : obj[key] = value;
  var __spreadValues = (a, b) => {
    for (var prop in b || (b = {}))
      if (__hasOwnProp.call(b, prop))
        __defNormalProp(a, prop, b[prop]);
    if (__getOwnPropSymbols)
      for (var prop of __getOwnPropSymbols(b)) {
        if (__propIsEnum.call(b, prop))
          __defNormalProp(a, prop, b[prop]);
      }
    return a;
  };
  var __spreadProps = (a, b) => __defProps(a, __getOwnPropDescs(b));

  // tournament16.ts (wunderkind-app/src/components/tournament-logo-sprite, see header)
  var TOURNAMENT_MARKS = [
    { id: "disc", label: "Disc" },
    { id: "block", label: "Block" },
    { id: "diamond", label: "Diamond" },
    { id: "delta", label: "Delta" },
    { id: "hex", label: "Hex" },
    { id: "slant", label: "Slant" },
    { id: "arch", label: "Arch" },
    { id: "burst", label: "Burst" }
  ];
  var TOURNAMENT_FILLS = [
    { id: "solid", label: "Solid" },
    { id: "ring", label: "Ring" },
    { id: "split", label: "Split" },
    { id: "bars", label: "Bars" },
    { id: "inset", label: "Inset" }
  ];
  var TOURNAMENT_ACCENTS = [
    { id: "none", label: "None" },
    { id: "shadow", label: "Shadow" },
    { id: "orbit", label: "Orbit" },
    { id: "spark", label: "Spark" },
    { id: "underline", label: "Underline" }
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
  var DEFAULT_TOURNAMENT_LOGO_CONFIG = {
    mark: "disc",
    fill: "solid",
    accent: "none",
    colour: "#1f4fb8",
    initials: ""
  };
  var LOCKUP_RATIO = 1.6;
  var MIN_GRID = 8;
  var INK_LIGHT = "#f4f3ee";
  var INK_DARK = "#1a1a1a";
  var SPARK = "#f2c230";
  var HEX_RE = /^#[0-9a-fA-F]{6}$/;
  var sanitiseInitials = (s) => (s || "").toUpperCase().replace(/[^A-Z0-9]/g, "").slice(0, 3);
  var isOption = (list, v) => list.some((o) => o.id === v);
  function validateTournamentLogoConfig(input) {
    const raw = input && typeof input === "object" ? input : {};
    const d = DEFAULT_TOURNAMENT_LOGO_CONFIG;
    return {
      mark: isOption(TOURNAMENT_MARKS, raw.mark) ? raw.mark : d.mark,
      fill: isOption(TOURNAMENT_FILLS, raw.fill) ? raw.fill : d.fill,
      accent: isOption(TOURNAMENT_ACCENTS, raw.accent) ? raw.accent : d.accent,
      colour: typeof raw.colour === "string" && HEX_RE.test(raw.colour) ? raw.colour.toLowerCase() : d.colour,
      initials: typeof raw.initials === "string" ? sanitiseInitials(raw.initials) : d.initials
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
  function tournamentRamp(colour) {
    const base = colour.toLowerCase();
    const l = luma(base);
    return {
      base,
      hi: mix(base, "#ffffff", 0.3),
      lo: mix(base, "#000000", 0.3),
      deep: mix(base, "#000000", 0.55),
      ink: l > 0.55 ? INK_DARK : INK_LIGHT,
      word: l < 0.32 ? INK_LIGHT : base,
      spark: base === SPARK ? INK_LIGHT : SPARK
    };
  }
  var FONT = {
    A: ".#. #.# ### #.# #.#",
    B: "##. #.# ##. #.# ##.",
    C: ".## #.. #.. #.. .##",
    D: "##. #.# #.# #.# ##.",
    E: "### #.. ##. #.. ###",
    F: "### #.. ##. #.. #..",
    G: ".## #.. #.# #.# .##",
    H: "#.# #.# ### #.# #.#",
    I: "### .#. .#. .#. ###",
    J: "..# ..# ..# #.# .#.",
    K: "#.# #.# ##. #.# #.#",
    L: "#.. #.. #.. #.. ###",
    M: "#.# ### ### #.# #.#",
    N: "##. #.# #.# #.# #.#",
    O: ".#. #.# #.# #.# .#.",
    P: "##. #.# ##. #.. #..",
    Q: ".#. #.# #.# ##. .##",
    R: "##. #.# ##. #.# #.#",
    S: ".## #.. .#. ..# ##.",
    T: "### .#. .#. .#. .#.",
    U: "#.# #.# #.# #.# ###",
    V: "#.# #.# #.# #.# .#.",
    W: "#.# #.# ### ### #.#",
    X: "#.# #.# .#. #.# #.#",
    Y: "#.# #.# .#. .#. .#.",
    Z: "### ..# .#. #.. ###",
    0: "### #.# #.# #.# ###",
    1: ".#. ##. .#. .#. ###",
    2: "##. ..# .#. #.. ###",
    3: "##. ..# .#. ..# ##.",
    4: "#.# #.# ### ..# ..#",
    5: "### #.. ##. ..# ##.",
    6: ".## #.. ### #.# ###",
    7: "### ..# .#. .#. .#.",
    8: "### #.# ### #.# ###",
    9: "### #.# ### ..# ##.",
    "&": "##. #.. .#. #.# .##",
    "-": "... ... ### ... ...",
    "'": ".#. .#. ... ... ..."
  };
  var sanitiseName = (s) => (s || "").toUpperCase().replace(/[^A-Z0-9 &'-]/g, "").replace(/\s+/g, " ").trim().slice(0, 32);
  var advance = (ch) => ch === " " ? 2 : 4;
  function lineWidth(line, k) {
    let w = 0;
    for (let i = 0; i < line.length; i++) w += advance(line[i]);
    return Math.max(0, w - 1) * k;
  }
  var blockW = (lines, k) => Math.max(...lines.map((l) => lineWidth(l, k)));
  var blockH = (lines, k) => (lines.length * 6 - 1) * k;
  function textCells(lines, k, align) {
    const out = [];
    const bw = blockW(lines, k);
    lines.forEach((line, li) => {
      let cx = align === "center" ? Math.floor((bw - lineWidth(line, k)) / 2) : 0;
      const cy = li * 6 * k;
      for (let i = 0; i < line.length; i++) {
        const rows = (FONT[line[i]] || "").split(" ");
        if (rows.length === 5) for (let gy = 0; gy < 5; gy++) for (let gx = 0; gx < 3; gx++) {
          if (rows[gy][gx] !== "#") continue;
          for (let dy = 0; dy < k; dy++) for (let dx = 0; dx < k; dx++) out.push([cx + gx * k + dx, cy + gy * k + dy]);
        }
        cx += advance(line[i]) * k;
      }
    });
    return out;
  }
  function threeLineSets(text) {
    const words = text.split(" ");
    const sets = [];
    for (let i = 1; i < words.length - 1; i++) for (let j = i + 1; j < words.length; j++) {
      sets.push([words.slice(0, i).join(" "), words.slice(i, j).join(" "), words.slice(j).join(" ")]);
    }
    return sets;
  }
  function lineSets(text) {
    const words = text.split(" ");
    const sets = [[text]];
    for (let i = 1; i < words.length; i++) sets.push([words.slice(0, i).join(" "), words.slice(i).join(" ")]);
    return sets;
  }
  function fitText(text, maxW, maxH, sets = lineSets(text)) {
    let best = null;
    for (const lines of sets) {
      const k = Math.floor(Math.min(maxW / blockW(lines, 1), maxH / blockH(lines, 1)));
      if (k < 1) continue;
      if (!best || k > best.k) best = { lines, k, w: blockW(lines, k), h: blockH(lines, k) };
    }
    return best;
  }
  function inMark(m, u, v) {
    const au = Math.abs(u), av = Math.abs(v);
    switch (m) {
      case "disc":
        return u * u + v * v <= 1;
      case "block":
        return au * au * au * au + av * av * av * av <= 1;
      case "diamond":
        return au + av <= 1.05;
      case "delta":
        return au <= (v + 1) / 2 + 0.04;
      case "hex":
        return av <= 0.88 && au + av * 0.577 <= 1.02;
      case "slant":
        return av <= 0.82 && Math.abs(u + v * 0.38) <= 0.66;
      case "arch":
        return v >= 0 ? au <= 0.86 : u * u / 0.7396 + v * v <= 1;
      case "burst":
        return au <= 0.72 && av <= 0.72 || au + av <= 1.02;
    }
    return false;
  }
  function shapeMask(m, S) {
    const out = [];
    for (let y = 0; y < S; y++) {
      const row = [];
      for (let x = 0; x < S; x++) row.push(inMark(m, (2 * x + 1) / S - 1, (2 * y + 1) / S - 1));
      out.push(row);
    }
    return out;
  }
  function erode(m, t) {
    let cur = m;
    for (let i = 0; i < t; i++) {
      const prev = cur;
      cur = prev.map((row, y) => row.map((on, x) => on && y > 0 && y < prev.length - 1 && x > 0 && x < row.length - 1 && prev[y - 1][x] && prev[y + 1][x] && row[x - 1] && row[x + 1]));
    }
    return cur;
  }
  var OUTLINE = "#080d1a";
  function buildTournamentGrid(config, size, opts = {}) {
    var _a;
    const c = validateTournamentLogoConfig(__spreadValues(__spreadValues({}, DEFAULT_TOURNAMENT_LOGO_CONFIG), config != null ? config : {}));
    const W = Math.max(MIN_GRID, Math.floor(size.width));
    const H = Math.max(MIN_GRID, Math.floor(size.height));
    const r = tournamentRamp(c.colour);
    const g = Array.from({ length: H }, () => new Array(W).fill(null));
    const o = opts.outline ? 1 : 0;
    const IW = W - 2 * o, IH = H - 2 * o;
    const put = (x, y, col) => {
      if (x >= 0 && y >= 0 && x < IW && y < IH) g[y + o][x + o] = col;
    };
    const putIfEmpty = (x, y, col) => {
      if (x >= 0 && y >= 0 && x < IW && y < IH && g[y + o][x + o] === null) g[y + o][x + o] = col;
    };
    const text = c.initials;
    const n = text.length;
    const name = sanitiseName((_a = opts.name) != null ? _a : "");
    const minSide = Math.min(IW, IH);
    const sd = c.accent === "shadow" ? Math.max(1, Math.floor(minSide / 16)) : 0;
    const ub = c.accent === "underline" ? Math.max(1, Math.round(minSide / 12)) : 0;
    const boxW = IW - sd;
    const boxH = IH - sd - ub * 2;
    let S = Math.min(boxW, boxH);
    let mx = Math.floor((boxW - S) / 2);
    let my = Math.floor((boxH - S) / 2);
    let word = null;
    let initialsInMark = n > 0;
    let content = { x: mx, y: my, w: S, h: S };
    if (boxW >= boxH * LOCKUP_RATIO && (name || n > 0)) {
      const side = boxH;
      const gap = Math.max(1, Math.round(side / 6));
      const availW = boxW - side - gap;
      let fit = name ? fitText(name, availW, side * 0.7) : null;
      if (!fit && name) fit = fitText(name, availW, side, threeLineSets(name));
      if (!fit && n > 0) {
        fit = fitText(text, availW, side * 0.62);
        initialsInMark = !fit;
      }
      if (fit) {
        const w = side + gap + fit.w;
        S = side;
        mx = Math.floor((boxW - w) / 2);
        my = 0;
        word = __spreadProps(__spreadValues({}, fit), { x: mx + side + gap, y: Math.floor((side - fit.h) / 2), align: "left" });
        content = { x: mx, y: 0, w, h: side };
      }
    } else if (name) {
      const gap = Math.max(1, Math.round(boxH / 16));
      const minMark = Math.max(MIN_GRID, Math.ceil(boxH * 0.5));
      let best = null;
      for (const lines of lineSets(name)) {
        for (let k = Math.floor(boxW / blockW(lines, 1)); k >= 1; k--) {
          if (boxH - blockH(lines, k) - gap < minMark) continue;
          if (!best || k > best.k) best = { lines, k, w: blockW(lines, k), h: blockH(lines, k) };
          break;
        }
      }
      if (best) {
        S = Math.min(boxW, boxH - best.h - gap);
        const total = S + gap + best.h;
        my = Math.floor((boxH - total) / 2);
        mx = Math.floor((boxW - S) / 2);
        const wx = Math.floor((boxW - best.w) / 2);
        word = __spreadProps(__spreadValues({}, best), { x: wx, y: my + S + gap, align: "center" });
        content = { x: Math.min(mx, wx), y: my, w: Math.max(S, best.w), h: total };
      }
    }
    let ix = mx, iy = my, iS = S;
    if (c.accent === "orbit") {
      const ob = Math.max(2, Math.round(S / 7));
      ix += ob;
      iy += ob;
      iS -= ob * 2;
    }
    let spark = null;
    const sparkP = c.accent === "spark" ? Math.max(1, Math.round(S / 10)) : 0;
    if (sparkP) {
      const cut = sparkP + 1;
      iy += cut;
      iS -= cut;
      ix += Math.floor(cut / 2);
    }
    if (iS >= 4) {
      const M = shapeMask(c.mark, iS);
      const T = M.map((row) => row.map((on) => on ? "B" : null));
      const ringish = c.fill === "ring" || c.fill === "inset";
      const t = Math.max(1, Math.round(iS / 7));
      const inner = ringish ? erode(M, t) : null;
      const barStart = Math.round(iS * 0.45);
      const barH = Math.max(1, Math.round(iS / 10));
      for (let y = 0; y < iS; y++) for (let x = 0; x < iS; x++) {
        if (!M[y][x]) continue;
        const u = (2 * x + 1) / iS - 1, v = (2 * y + 1) / iS - 1;
        if (inner && inner[y][x]) T[y][x] = c.fill === "inset" ? "I" : null;
        else if (c.fill === "split" && u + v > 0) T[y][x] = "D";
        else if (c.fill === "bars" && y >= barStart && Math.floor((y - barStart) / barH) % 2 === 0) T[y][x] = null;
      }
      if (initialsInMark) {
        const wf = c.mark === "delta" ? 0.5 : c.mark === "slant" || c.mark === "diamond" ? 0.56 : 0.66;
        const availW = ringish ? Math.min(iS - 2 * t - 2, Math.floor(iS * wf)) : Math.floor(iS * wf);
        const availH = ringish ? iS - 2 * t - 2 : Math.floor(iS * 0.5);
        const k = Math.floor(Math.min(availW / lineWidth(text, 1), availH / 5));
        if (k >= 1) {
          const cy = c.mark === "delta" ? Math.round(iS * 0.64) : iS / 2;
          const tx = Math.floor((iS - lineWidth(text, k)) / 2);
          const ty = Math.floor(cy - 5 * k / 2);
          const cells = textCells([text], k, "left").map(([x, y]) => [x + tx, y + ty]);
          if (c.fill === "bars" || c.fill === "solid") {
            for (const [x, y] of cells) for (let dy = -1; dy <= 1; dy++) for (let dx = -1; dx <= 1; dx++) {
              const hx = x + dx, hy = y + dy;
              if (hy >= 0 && hy < iS && hx >= 0 && hx < iS && M[hy][hx] && T[hy][hx] === null) T[hy][hx] = "B";
            }
          }
          const tok = ringish ? "Y" : "X";
          for (const [x, y] of cells) if (y >= 0 && y < iS && x >= 0 && x < iS) T[y][x] = tok;
        }
      }
      const filled = (x, y) => y >= 0 && y < iS && x >= 0 && x < iS && T[y][x] !== null;
      for (let y = 0; y < iS; y++) for (let x = 0; x < iS; x++) {
        const tk = T[y][x];
        if (!tk) continue;
        const col = tk === "B" ? !filled(x, y - 1) ? r.hi : !filled(x, y + 1) ? r.lo : r.base : tk === "D" ? r.lo : tk === "Y" ? r.base : r.ink;
        put(ix + x, iy + y, col);
      }
      if (sparkP) for (let d = 0; d < iS && !spark; d++) {
        for (let i = 0; i <= d && !spark; i++) {
          const x = iS - 1 - i, y = d - i;
          if (M[y][x]) spark = { x: ix + x, y: iy + y, p: sparkP };
        }
      }
    }
    if (word) for (const [x, y] of textCells(word.lines, word.k, word.align)) put(word.x + x, word.y + y, r.word);
    if (c.accent === "orbit") {
      const D = shapeMask("disc", S);
      const E = erode(D, 1);
      for (let y = 0; y < S; y++) for (let x = 0; x < S; x++) {
        if (!D[y][x] || E[y][x]) continue;
        const u = (2 * x + 1) / S - 1, v = (2 * y + 1) / S - 1;
        if (u > 0 && v < 0 && Math.abs(u + v) < 0.5) continue;
        putIfEmpty(mx + x, my + y, r.base);
      }
    }
    if (spark) {
      const arms = [];
      for (let i = -spark.p; i <= spark.p; i++) arms.push([spark.x + i, spark.y], [spark.x, spark.y + i]);
      const isArm = (x, y) => arms.some(([ax, ay]) => ax === x && ay === y);
      for (const [x, y] of arms) for (const [dx, dy] of [[1, 0], [-1, 0], [0, 1], [0, -1]]) {
        const hx = x + dx, hy = y + dy;
        if (!isArm(hx, hy) && hx >= 0 && hy >= 0 && hx < IW && hy < IH && g[hy + o][hx + o] !== null) put(hx, hy, r.deep);
      }
      for (const [x, y] of arms) put(x, y, r.spark);
    }
    if (ub) {
      const uy = content.y + content.h + ub;
      for (let y = 0; y < ub; y++) for (let x = 0; x < content.w; x++) put(content.x + x, uy + y, word ? r.word : r.base);
    }
    if (sd) {
      const snap = g.map((row) => row.slice());
      for (let y = o; y < H - o; y++) for (let x = o; x < W - o; x++) {
        if (snap[y][x] === null) continue;
        const tx = x + sd, ty = y + sd;
        if (tx < W - o && ty < H - o && snap[ty][tx] === null) g[ty][tx] = r.deep;
      }
    }
    if (o) {
      const snap = g.map((row) => row.slice());
      const on = (x, y) => y >= 0 && y < H && x >= 0 && x < W && snap[y][x] !== null;
      for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) {
        if (snap[y][x] === null && (on(x - 1, y) || on(x + 1, y) || on(x, y - 1) || on(x, y + 1))) g[y][x] = OUTLINE;
      }
    }
    return g;
  }
  function renderTournamentLogo(config, size, opts = {}) {
    const g = buildTournamentGrid(config, size, opts);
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
  function hashSeed(id) {
    let h = 5381;
    for (let i = 0; i < id.length; i++) h = (Math.imul(h, 33) ^ id.charCodeAt(i)) >>> 0;
    return h;
  }
  function seededRng(seed) {
    let s = seed >>> 0;
    return () => {
      s = Math.imul(s, 1664525) + 1013904223 >>> 0;
      return s / 4294967296;
    };
  }
  var STOP_WORDS = ["THE", "AND", "OF", "LTD", "LIMITED", "PLC", "GROUP", "CO", "INC", "LLC", "SONS"];
  function initialsFromName(tournamentName) {
    const words = (tournamentName || "").replace(/['\u2019]/g, "").toUpperCase().split(/[^A-Z0-9]+/).filter((w) => w && !STOP_WORDS.includes(w));
    return sanitiseInitials(words.slice(0, 3).map((w) => w[0]).join(""));
  }
  function tournamentLogoFromSeed(seed, tournamentName = "") {
    const next = seededRng(hashSeed(seed));
    const pick = (xs) => xs[Math.floor(next() * xs.length)];
    const logo = {
      mark: pick(TOURNAMENT_MARKS).id,
      fill: pick(TOURNAMENT_FILLS).id,
      accent: pick(TOURNAMENT_ACCENTS).id,
      colour: pick(KIT_COLORS),
      initials: initialsFromName(tournamentName)
    };
    if (logo.fill === "solid" && logo.accent === "none") logo.accent = pick(TOURNAMENT_ACCENTS.slice(1)).id;
    return logo;
  }

  // scripts/tournament-compositor/entry.ts
  function composeTournamentLogoSvg(config, width, height, scale = 2, opts = {}) {
    var _a, _b;
    const image = renderTournamentLogo(config != null ? config : {}, { width, height }, { name: opts.name, outline: (_a = opts.outline) != null ? _a : false });
    const pad = Math.max(0, Math.round((_b = opts.padding) != null ? _b : 0));
    const w = image.width + pad * 2;
    const h = image.height + pad * 2;
    const bg = opts.backgroundColor ? `<rect x="0" y="0" width="${w}" height="${h}" fill="${opts.backgroundColor}"></rect>` : "";
    const paths = image.paths.map((p) => `<path d="${p.d}" fill="${p.color}"></path>`).join("");
    const content = pad > 0 ? `<g transform="translate(${pad} ${pad})">${paths}</g>` : paths;
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${w} ${h}" width="${w * scale}" height="${h * scale}" shape-rendering="crispEdges">${bg}${content}</svg>`;
  }
  window.composeTournamentLogoSvg = composeTournamentLogoSvg;
  window.tournamentLogoFromSeed = tournamentLogoFromSeed;
  window.TOURNAMENT_SPRITE_OPTIONS = {
    marks: TOURNAMENT_MARKS.map((o) => o.id),
    fills: TOURNAMENT_FILLS.map((o) => o.id),
    accents: TOURNAMENT_ACCENTS.map((o) => o.id),
    colours: KIT_COLORS
  };
  window.DEFAULT_TOURNAMENT_LOGO_CONFIG = DEFAULT_TOURNAMENT_LOGO_CONFIG;
})();
