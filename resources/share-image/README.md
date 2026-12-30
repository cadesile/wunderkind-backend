# Share images

`render.mjs` draws the 1200x630 link-preview pictures for club pages (`/clubs/{id}/{slug}`) and
owner profiles (`/owners/{id}/{slug}`). `App\Service\PublicDirectory\ShareImageService` runs it
with Node, sends the page's public fields as JSON on stdin (`kind` is `club` or `owner`), and
gets a PNG on stdout.

It loads the same sprite code as the page (`public/assets/kit-compositor.js`,
`facility-compositor.js`, `avatar-compositor.js`), so rebuilding a compositor updates the pictures too. After changing
the layout, bump `ShareImageService::DESIGN_VERSION` so saved pictures are drawn again.

Try it: `node resources/share-image/render.mjs < club.json > club.png`

Third-party files, all unmodified:

- `vendor/resvg.mjs`, `vendor/resvg.wasm`: `@resvg/resvg-wasm` 2.6.2 (`index.mjs` and
  `index_bg.wasm`), MPL-2.0, https://github.com/thx/resvg-js
- `fonts/`: Press Start 2P, VT323 and Space Mono from Google Fonts, SIL Open Font License 1.1
