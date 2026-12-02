// Admin "Sponsor logo" widget — the Sponsor Logo builder as a picker over SponsorLogoType's
// real fields, which templates/admin/field/sponsor_logo.html.twig renders but visually hides.
//
// Fourth sibling of appearance-widget.js, kit-identity-widget.js and trophy-config-widget.js,
// and the same shape: a thumbnail grid per enum field, hex swatches for the colour, and a
// Randomise button, all driving the hidden inputs. Options come from the hidden <select>s,
// which SponsorLogoFactory fills from its own MARKS / FILLS / ACCENTS and KitColor — the
// lists SponsorLogoOptionParityTest pins to the sprite's.
//
// Drawing is window.composeSponsorLogoSvg from sponsor-compositor.js (the app's sponsor16.ts,
// bundled), so what an admin sees here is what the device draws.
(function () {
  /** Preview sizes in SPRITE px at 2x: the builder's lead, square, wide and board. */
  var PREVIEWS = [
    { w: 14, h: 14, name: false },
    { w: 32, h: 32, name: true },
    { w: 72, h: 24, name: true },
    { w: 112, h: 20, name: true },
  ];
  var THUMB = { w: 18, h: 18, scale: 2 };

  function fieldEl(root, name) {
    return root.querySelector('[id$="_' + name + '"]');
  }

  /** The Sponsor form's company field, outside this widget. */
  function companyName(root) {
    var form = root.closest('form');
    var el = form ? form.querySelector('[id$="_company"]') : null;
    return el ? el.value : '';
  }

  function setField(root, name, value, opts) {
    var el = fieldEl(root, name);
    if (!el) return;
    el.value = value;
    if (!opts || opts.dispatch !== false) {
      el.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }

  function selectOptions(root, name) {
    var el = fieldEl(root, name);
    if (!el || el.tagName !== 'SELECT') return [];
    return Array.from(el.options)
      .filter(function (o) { return o.value !== ''; })
      .map(function (o) { return { value: o.value, label: o.textContent }; });
  }

  function currentConfig(root) {
    function v(name) { var el = fieldEl(root, name); return el ? el.value : ''; }
    return { mark: v('mark'), fill: v('fill'), accent: v('accent'), colour: v('colour'), initials: v('initials') };
  }

  function svg(config, w, h, scale, name) {
    if (typeof window.composeSponsorLogoSvg !== 'function') return '';
    return window.composeSponsorLogoSvg(config, w, h, scale, name ? { name: name } : {});
  }

  function render(root) {
    var preview = root.querySelector('[data-sl-preview]');
    if (!preview) return;
    var config = currentConfig(root);
    var name = companyName(root);
    preview.innerHTML = PREVIEWS.map(function (p) {
      return '<div>' + svg(config, p.w, p.h, 2, p.name ? name : '') + '</div>';
    }).join('');
  }

  function syncPressed(root, container, name, selector) {
    var el = fieldEl(root, name);
    var current = el ? el.value : '';
    container.querySelectorAll(selector).forEach(function (btn) {
      btn.setAttribute('aria-pressed', String(btn.getAttribute('data-value') === current));
    });
  }

  function buildGridGroup(root, container, name) {
    container.innerHTML = '';
    var grid = document.createElement('div');
    grid.className = 'ap-grid';
    selectOptions(root, name).forEach(function (o) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-grid-btn';
      btn.setAttribute('data-value', o.value);
      var overrides = {};
      overrides[name] = o.value;
      btn.innerHTML = svg(Object.assign(currentConfig(root), overrides), THUMB.w, THUMB.h, THUMB.scale, '')
        + '<span class="ap-grid-label">' + o.label + '</span>';
      btn.addEventListener('click', function () { setField(root, name, o.value); });
      grid.appendChild(btn);
    });
    container.appendChild(grid);
    syncPressed(root, container, name, '.ap-grid-btn');
  }

  function buildSwatchGroup(root, container, name) {
    container.innerHTML = '';
    var row = document.createElement('div');
    row.className = 'ap-swatch-row';
    selectOptions(root, name).forEach(function (o) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-swatch';
      btn.style.background = o.value;
      btn.setAttribute('aria-label', o.label);
      btn.setAttribute('title', o.label);
      btn.setAttribute('data-value', o.value);
      btn.addEventListener('click', function () { setField(root, name, o.value); });
      row.appendChild(btn);
    });
    container.appendChild(row);
    syncPressed(root, container, name, '.ap-swatch');
  }

  /** "Pellow & Sons Builders" → "PB": the sprite's own rule, via a seeded logo's initials. */
  function initialsFromName(name) {
    if (typeof window.sponsorLogoFromSeed !== 'function') return '';
    return window.sponsorLogoFromSeed('x', name).initials;
  }

  window.initSponsorLogoWidget = function (root) {
    var sections = Array.from(root.querySelectorAll('[data-sl-field]'));
    var initialsInput = root.querySelector('[data-sl-initials]');

    function buildSections() {
      sections.forEach(function (section) {
        var name = section.getAttribute('data-sl-field');
        if (section.getAttribute('data-sl-mode') === 'grid') buildGridGroup(root, section, name);
        else buildSwatchGroup(root, section, name);
      });
      if (initialsInput && document.activeElement !== initialsInput) {
        initialsInput.value = (fieldEl(root, 'initials') || {}).value || '';
      }
      render(root);
    }

    buildSections();
    root.addEventListener('change', buildSections);

    if (initialsInput) {
      initialsInput.addEventListener('input', function () {
        var clean = initialsInput.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 3);
        initialsInput.value = clean;
        setField(root, 'initials', clean);
      });
    }

    var fromName = root.querySelector('[data-sl-initials-from-name]');
    if (fromName) {
      fromName.addEventListener('click', function () {
        setField(root, 'initials', initialsFromName(companyName(root)));
      });
    }

    // Redraw the named previews while the company field is edited.
    var form = root.closest('form');
    var company = form ? form.querySelector('[id$="_company"]') : null;
    if (company) company.addEventListener('input', function () { render(root); });

    var randomiseBtn = root.querySelector('[data-sl-randomise]');
    if (randomiseBtn) {
      randomiseBtn.addEventListener('click', function () {
        // The builder's own Randomise: the seeded generator with a throwaway seed, so the
        // admin rolls logos exactly as SponsorLogoFactory::generate() does.
        if (typeof window.sponsorLogoFromSeed !== 'function') return;
        var config = window.sponsorLogoFromSeed(String(Math.random()), companyName(root));
        setField(root, 'mark', config.mark, { dispatch: false });
        setField(root, 'fill', config.fill, { dispatch: false });
        setField(root, 'accent', config.accent, { dispatch: false });
        setField(root, 'colour', config.colour, { dispatch: false });
        setField(root, 'initials', config.initials, { dispatch: false });
        root.dispatchEvent(new Event('change'));
      });
    }
  };
})();
