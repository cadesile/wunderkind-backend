// Browser entry for the admin card art compositor. Bundled with the app's card16.ts by
// scripts/build-card-compositor.sh into public/assets/card-compositor.js.
import {
  renderCardArt, validateCardArtConfig, CARD_ART_DEFAULTS, PACK_ART_DEFAULTS, DEFAULT_CARD_ART_CONFIG,
  CARD_MOTIFS, CARD_FRAMES, CARD_BACKDROPS, CARD_ACCENTS, KIT_COLORS, type CardArtConfig,
} from './card16';

/** One card's art as an inline <svg>, gridW × gridH sprite px at `scale` screen px each. */
function composeCardArtSvg(config: Partial<CardArtConfig> | null, gridW: number, gridH: number, scale = 2): string {
  const img = renderCardArt(config, { width: gridW, height: gridH });
  const paths = img.paths.map((p) => `<path d="${p.d}" fill="${p.color}"/>`).join('');
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${img.width * scale}" height="${img.height * scale}" viewBox="0 0 ${img.width} ${img.height}" shape-rendering="crispEdges">${paths}</svg>`;
}

const w = window as unknown as Record<string, unknown>;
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
  colours: KIT_COLORS,
};
