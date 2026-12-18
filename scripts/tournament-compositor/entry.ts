// Entry point for the admin/landing tournament-logo compositor bundle.
//
// This file is the ONLY hand-written part of public/assets/tournament-compositor.js. Everything else in that
// bundle is tournament16.ts passed through esbuild with no transformation beyond type-stripping — see
// scripts/build-tournament-compositor.sh (a copy of build-trophy-compositor.sh with the paths swapped and the
// parity step hashing buildTournamentGrid(config, size, options) per fixture case). Same shape as
// scripts/{avatar,kit,trophy}-compositor.

import {
  renderTournamentLogo,
  tournamentLogoFromSeed,
  DEFAULT_TOURNAMENT_LOGO_CONFIG,
  TOURNAMENT_MARKS,
  TOURNAMENT_FILLS,
  TOURNAMENT_ACCENTS,
  KIT_COLORS,
  type TournamentLogoConfig,
} from './tournament16';

interface ComposeOptions {
  /** Tournament name, set in pixel type wherever it fits. */
  name?: string;
  /** 1px stroke-colour outline. Default false, as the other compositors. */
  outline?: boolean;
  /** Flat rect behind the sprite, e.g. the card surface in an email or OG image. Default none. */
  backgroundColor?: string;
  /** Breathing room in SPRITE px so the viewBox stays integral. */
  padding?: number;
}

/**
 * One SVG string. `width`/`height` are the grid in SPRITE px and `scale` is dp per sprite px, straight
 * through — no SCALE_RATIO, the sprite has no 8-bit predecessor (same reasoning as composeTrophySvg).
 */
function composeTournamentLogoSvg(
  config: Partial<TournamentLogoConfig> | null | undefined,
  width: number,
  height: number,
  scale: number = 2,
  opts: ComposeOptions = {},
): string {
  const image = renderTournamentLogo(config ?? {}, { width, height }, { name: opts.name, outline: opts.outline ?? false });
  const pad = Math.max(0, Math.round(opts.padding ?? 0));
  const w = image.width + pad * 2;
  const h = image.height + pad * 2;
  const bg = opts.backgroundColor
    ? `<rect x="0" y="0" width="${w}" height="${h}" fill="${opts.backgroundColor}"></rect>`
    : '';
  const paths = image.paths.map((p) => `<path d="${p.d}" fill="${p.color}"></path>`).join('');
  const content = pad > 0 ? `<g transform="translate(${pad} ${pad})">${paths}</g>` : paths;
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${w} ${h}" `
    + `width="${w * scale}" height="${h * scale}" shape-rendering="crispEdges">${bg}${content}</svg>`;
}

declare const window: Record<string, unknown>;

window.composeTournamentLogoSvg = composeTournamentLogoSvg;
// The widget's Randomise: seed with a throwaway id. TournamentLogoFactory::generate() is the PHP twin.
window.tournamentLogoFromSeed = tournamentLogoFromSeed;
// Read by TournamentLogoOptionParityTest (node -e, as AvatarSpriteOptionParityTest) — membership AND order.
window.TOURNAMENT_SPRITE_OPTIONS = {
  marks: TOURNAMENT_MARKS.map((o) => o.id),
  fills: TOURNAMENT_FILLS.map((o) => o.id),
  accents: TOURNAMENT_ACCENTS.map((o) => o.id),
  colours: KIT_COLORS,
};
window.DEFAULT_TOURNAMENT_LOGO_CONFIG = DEFAULT_TOURNAMENT_LOGO_CONFIG;
