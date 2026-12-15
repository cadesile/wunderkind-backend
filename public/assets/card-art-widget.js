// Admin "Card art" widget: the card16 sprite builder as a picker over CardArtType's real
// fields, which templates/admin/field/card_art.html.twig renders but visually hides.
//
// Sibling of sponsor-logo-widget.js. Every key may be "Default" (empty), meaning the card's
// own default picture for that key: the preview lays the stored keys over that default, the
// way the app's cardArtFor() does. The default comes from the form's effectType select (a
// card) or band select (a pack face), per data-default-for.
//
// Drawing is window.composeCardArtSvg from card-compositor.js (the app's card16.ts, bundled).
(function () {
  /** Art panel sizes in sprite px for the large, medium and small card (PackCard's panels at 2x). */
  var PREVIEWS = [
    { w: 106, h: 58 },
    { w: 72, h: 38 },
    { w: 45, h: 24 },
  ];
  var THUMB = { w: 22, h: 18, scale: 2 };
  var KEYS = ['motif', 'frame', 'backdrop', 'accent', 'colour', 'ground'];

  function fieldEl(root, name) {
    return root.querySelector('[id$="_' + name + '"]');
  }

  function setField(root, name, value) {
    var el = fieldEl(root, name);
    if (!el) return;
    el.value = value;
    el.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function options(root, name) {
    var el = fieldEl(root, name);
    if (!el || el.tagName !== 'SELECT') return [];
    return Array.from(el.options).map(function (o) { return { value: o.value, label: o.textContent }; });
  }

  function stored(root) {
    var out = {};
    KEYS.forEach(function (k) {
      var el = fieldEl(root, k);
      if (el && el.value) out[k] = el.value;
    });
    return out;
  }

  /** The default picture under the stored keys: the card's effect, or the pack's band. */
  function base(root) {
    var form = root.closest('form');
    var mode = root.getAttribute('data-default-for');
    if (mode === 'band') {
      var band = form ? form.querySelector('[id$="_band"]') : null;
      var b = band ? band.value : 'low';
      return (window.PACK_ART_DEFAULTS || {})[b] || window.DEFAULT_CARD_ART_CONFIG || {};
    }
    var effect = form ? form.querySelector('[id$="_effectType"]') : null;
    var e = effect ? effect.value : '';
    return (window.CARD_ART_DEFAULTS || {})[e] || window.DEFAULT_CARD_ART_CONFIG || {};
  }

  function config(root, overrides) {
    return Object.assign({}, base(root), stored(root), overrides || {});
  }

  function svg(cfg, w, h, scale) {
    if (typeof window.composeCardArtSvg !== 'function') return '';
    return window.composeCardArtSvg(cfg, w, h, scale);
  }

  function render(root) {
    var preview = root.querySelector('[data-ca-preview]');
    if (!preview) return;
    var cfg = config(root);
    preview.innerHTML = PREVIEWS.map(function (p) {
      return '<div style="border:3px solid #080d1a;line-height:0">' + svg(cfg, p.w, p.h, 2) + '</div>';
    }).join('');
  }

  function syncPressed(root, container, name) {
    var el = fieldEl(root, name);
    var current = el ? el.value : '';
    container.querySelectorAll('[data-value]').forEach(function (btn) {
      btn.setAttribute('aria-pressed', String(btn.getAttribute('data-value') === current));
    });
  }

  function buildGrid(root, container, name) {
    container.innerHTML = '';
    var grid = document.createElement('div');
    grid.className = 'ap-grid';
    options(root, name).forEach(function (o) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-grid-btn';
      btn.setAttribute('data-value', o.value);
      var over = {};
      if (o.value) over[name] = o.value; else over[name] = base(root)[name];
      btn.innerHTML = svg(config(root, over), THUMB.w, THUMB.h, THUMB.scale) + '<span class="ap-grid-label">' + o.label + '</span>';
      btn.addEventListener('click', function () { setField(root, name, o.value); });
      grid.appendChild(btn);
    });
    container.appendChild(grid);
    syncPressed(root, container, name);
  }

  function buildSwatches(root, container, name) {
    container.innerHTML = '';
    var row = document.createElement('div');
    row.className = 'ap-swatch-row';
    options(root, name).forEach(function (o) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-swatch';
      btn.setAttribute('data-value', o.value);
      btn.setAttribute('title', o.label);
      btn.setAttribute('aria-label', o.label);
      if (o.value) {
        btn.style.background = o.value;
      } else {
        btn.style.background = base(root)[name] || '#888';
        btn.textContent = 'D';
        btn.style.color = '#fff';
        btn.style.fontSize = '10px';
      }
      btn.addEventListener('click', function () { setField(root, name, o.value); });
      row.appendChild(btn);
    });
    container.appendChild(row);
    syncPressed(root, container, name);
  }

  window.initCardArtWidget = function (root) {
    var sections = Array.from(root.querySelectorAll('[data-ca-field]'));
    function build() {
      sections.forEach(function (s) {
        var name = s.getAttribute('data-ca-field');
        if (s.getAttribute('data-ca-mode') === 'grid') buildGrid(root, s, name); else buildSwatches(root, s, name);
      });
      render(root);
    }
    build();
    root.addEventListener('change', build);

    // The default picture follows the card's effect / the pack's band as they are changed.
    var form = root.closest('form');
    ['_effectType', '_band'].forEach(function (suffix) {
      var el = form ? form.querySelector('[id$="' + suffix + '"]') : null;
      if (el) el.addEventListener('change', build);
    });

    var reset = root.querySelector('[data-ca-reset]');
    if (reset) {
      reset.addEventListener('click', function () {
        KEYS.forEach(function (k) { var el = fieldEl(root, k); if (el) el.value = ''; });
        build();
      });
    }
  };
})();
