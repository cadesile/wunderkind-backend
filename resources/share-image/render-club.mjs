// Draws a club page's link-preview picture: club JSON on stdin, PNG on stdout.
// See README.md in this directory. Fields: ClubShareImageService::payload().
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { initWasm, Resvg } from './vendor/resvg.mjs';

const W = 1200;
const H = 630;

// The landing page's palette (public/landing.css :root).
const C = {
    bg: '#0d2e28', card: '#1d5c52', dark: '#081f1a', gold: '#f5c842',
    mint: '#3FAA7E', text: '#e4ede4', lead: '#c7d8cf', muted: '#7dac9f',
};

// Advance width of one character, as a share of the font size. All three are monospaced.
const FONTS = {
    pixel: { family: 'Press Start 2P', advance: 1 },
    vt: { family: 'VT323', advance: 0.4 },
    mono: { family: 'Space Mono', advance: 0.612 },
};

const local = (path) => new URL(path, import.meta.url);

// ── Sprites: the page's own compositors, which only need a `window` to hang off ──
const window = {};
const sandbox = vm.createContext({ window });
for (const file of ['kit-compositor.js', 'facility-compositor.js']) {
    vm.runInContext(readFileSync(local(`../../public/assets/${file}`), 'utf8'), sandbox, { filename: file });
}

/** Fits a compositor's SVG inside a box, centred. Never lets one bad config lose the picture. */
function sprite(compose, x, y, w, h) {
    let svg;
    try { svg = compose(); } catch { return ''; }
    return svg.replace(
        /^<svg ([^>]*?)width="[^"]*" height="[^"]*"/,
        `<svg $1x="${x}" y="${y}" width="${w}" height="${h}" shape-rendering="crispEdges"`,
    );
}

// ── Text ──
// XML 1.0 forbids most control characters outright, so drop them before escaping.
const clean = (s) => String(s ?? '').replace(/[\u0000-\u001f\u007f\ufffe\uffff]/g, ' ').replace(/\s+/g, ' ').trim();
const escape = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const chars = (s) => [...s].length;
const width = (s, font, size) => chars(s) * FONTS[font].advance * size;

function text(s, x, y, font, size, fill, anchor = 'start') {
    return `<text x="${x}" y="${y}" font-family="${FONTS[font].family}" font-size="${size}" fill="${fill}" text-anchor="${anchor}">${escape(s)}</text>`;
}

/** Largest size from `sizes` at which the text fits, cut with "…" when even the smallest doesn't. */
function fit(s, font, sizes, max) {
    for (const size of sizes) if (width(s, font, size) <= max) return { s, size };
    const size = sizes[sizes.length - 1];
    const keep = Math.floor(max / (FONTS[font].advance * size)) - 1;
    return { s: [...s].slice(0, keep).join('').trimEnd() + '…', size };
}

function wrap(s, perLine) {
    const lines = [];
    let line = '';
    for (const word of s.split(' ')) {
        if (line !== '' && chars(line) + 1 + chars(word) > perLine) { lines.push(line); line = word; }
        else line = line === '' ? word : `${line} ${word}`;
    }
    return [...lines, line];
}

/** The club name: as large as fits in at most two lines, never splitting a word if avoidable. */
function fitName(name, max) {
    for (const size of [44, 40, 36, 32, 28, 24, 20]) {
        const lines = wrap(name, Math.floor(max / size));
        if (lines.length <= 2 && lines.every((l) => width(l, 'pixel', size) <= max)) return { lines, size };
    }
    const [first, ...rest] = wrap(name, Math.floor(max / 20));
    const lines = rest.length ? [first, rest.join(' ')] : [first];
    return { lines: lines.map((l) => fit(l, 'pixel', [20], max).s), size: 20 };
}

const number = (n) => Math.round(Number(n) || 0).toLocaleString('en-GB');
const box = (x, y, w, h) => `<rect x="${x + 1}" y="${y + 1}" width="${w - 2}" height="${h - 2}" fill="${C.dark}" stroke="${C.card}" stroke-width="2"/>`;

function draw(club) {
    const out = [];

    // Background: the page's faint 40px grid.
    out.push(`<rect width="${W}" height="${H}" fill="${C.bg}"/>`);
    for (let x = 40; x < W; x += 40) out.push(`<rect x="${x - 1}" width="1" height="${H}" fill="${C.card}" opacity="0.25"/>`);
    for (let y = 40; y < H; y += 40) out.push(`<rect y="${y - 1}" width="${W}" height="1" fill="${C.card}" opacity="0.25"/>`);

    // ── Left: who the club is ──
    const L = 40;
    const LW = 552;
    out.push(sprite(() => window.composeKitSvg({ ...club.homeKit, ...club.badge }, 'badge', null, 1), L, 44, 128, 136));

    const tx = L + 152;
    const tw = LW - 152;
    const place = clean([club.country, club.tier ? `Tier ${club.tier}` : '', `Season ${club.season}`].filter(Boolean).join(' · ')).toUpperCase();
    const label = fit(place, 'mono', [20, 18, 16, 14], tw);
    const name = fitName(clean(club.name).toUpperCase(), tw);
    const lineHeight = Math.round(name.size * 1.25);
    const blockHeight = 20 + 22 + name.lines.length * lineHeight;
    let y = Math.round(112 - blockHeight / 2) + 16;
    out.push(text(label.s, tx, y, 'mono', label.size, C.mint));
    y += 22 + name.size;
    for (const line of name.lines) {
        out.push(text(line, tx, y, 'pixel', name.size, C.gold));
        y += lineHeight;
    }

    const owned = 'Owned by ';
    const owner = fit(clean(club.owner), 'mono', [26, 24, 22, 20], LW - width(owned, 'mono', 26));
    out.push(text(owned.trimEnd(), L, 236, 'mono', 26, C.lead));
    out.push(text(owner.s, L + width(owned, 'mono', 26), 236, 'mono', owner.size, C.gold));
    if (club.town) {
        const town = fit(clean([club.town, club.region].filter(Boolean).join(', ')), 'mono', [22, 20, 18], LW);
        out.push(text(town.s, L, 272, 'mono', town.size, C.lead));
    }

    const stats = [
        ['league', clean(club.league) || 'Unplaced', C.gold],
        ['fans', number(club.fans), C.text],
        ['last crowd', number(club.lastCrowd), C.text],
        [club.trophies === 1 ? 'trophy' : 'trophies', number(club.trophies), C.mint],
    ];
    const bw = 268;
    const bh = 112;
    stats.forEach(([caption, value, colour], i) => {
        const x = L + (i % 2) * (bw + 16);
        const by = 304 + Math.floor(i / 2) * (bh + 16);
        const v = fit(value, 'vt', [64, 56, 48, 40, 34, 28], bw - 40);
        out.push(box(x, by, bw, bh));
        out.push(text(caption, x + 20, by + 34, 'mono', 20, C.muted));
        out.push(text(v.s, x + 20, by + 90, 'vt', v.size, colour));
    });

    const logo = readFileSync(local('../../public/logo-48.png')).toString('base64');
    out.push(`<image x="${L}" y="558" width="48" height="48" href="data:image/png;base64,${logo}"/>`);
    out.push(text('BUILDMYCLUB.CO.UK', L + 64, 592, 'pixel', 20, C.gold));

    // ── Right: the ground and the kits ──
    const P = { x: 616, y: 32, w: 552, h: 566 };
    out.push(box(P.x, P.y, P.w, P.h));
    out.push(sprite(() => window.composeStadiumSvg(club.stadium ?? {}, { rotation: 0, time: 'day' }, 1), P.x + 12, P.y + 44, 528, 357));

    const footY = P.y + P.h - 44;
    out.push(text(`${number(club.facilities)} facilities built`, P.x + 24, footY, 'mono', 20, C.muted));
    // No stored kit: leave the slot empty rather than draw the compositor's default and call
    // it this club's (the page does the same).
    const kits = [club.homeKit, club.awayKit].filter(Boolean);
    kits.forEach((kit, i) => {
        const x = P.x + P.w - 24 - (kits.length - i) * 116 + 8;
        out.push(sprite(() => window.composeKitSvg(kit, 'kit', 'full', 1), x, P.y + P.h - 140, 102, 120));
    });

    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${W} ${H}" width="${W}" height="${H}">${out.join('')}</svg>`;
}

const club = JSON.parse(readFileSync(0, 'utf8'));
await initWasm(readFileSync(local('./vendor/resvg.wasm')));
const png = new Resvg(draw(club), {
    font: {
        fontBuffers: ['PressStart2P', 'VT323', 'SpaceMono'].map((f) => readFileSync(local(`./fonts/${f}-Regular.ttf`))),
        defaultFontFamily: 'Space Mono',
    },
}).render().asPng();
process.stdout.write(png);
