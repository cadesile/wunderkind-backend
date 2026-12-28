# Club share image

`render-club.mjs` draws the 1200x630 link-preview picture for a club page
(`/clubs/{id}/{slug}`). `App\Service\PublicDirectory\ClubShareImageService` runs it with Node,
sends the club's public fields as JSON on stdin, and gets a PNG on stdout.

It loads the same sprite code as the page (`public/assets/kit-compositor.js`,
`facility-compositor.js`), so rebuilding a compositor updates the pictures too. After changing
the layout, bump `ClubShareImageService::DESIGN_VERSION` so saved pictures are drawn again.

Try it: `node resources/share-image/render-club.mjs < club.json > club.png`

Third-party files, all unmodified:

- `vendor/resvg.mjs`, `vendor/resvg.wasm`: `@resvg/resvg-wasm` 2.6.2 (`index.mjs` and
  `index_bg.wasm`), MPL-2.0, https://github.com/thx/resvg-js
- `fonts/`: Press Start 2P, VT323 and Space Mono from Google Fonts, SIL Open Font License 1.1
