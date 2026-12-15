// Copied from sponsor-logo-widget.js on 2026-12-15 (Courtney: duplicate it completely, evolve separately).
// Additions over the sponsor widget: colour pickers beside the template's Primary/Secondary colour
// text fields ([data-tl-colour]), a branding strip over the preview, and "Use primary colour".
//
// Admin "Tournament logo" widget — the Tournament Logo builder as a picker over TournamentLogoType's
// real fields, which templates/admin/field/tournament_logo.html.twig renders but visually hides.
//
// Fourth sibling of appearance-widget.js, kit-identity-widget.js and trophy-config-widget.js,
// and the same shape: a thumbnail grid per enum field, hex swatches for the colour, and a
// Randomise button, all driving the hidden inputs. Options come from the hidden <select>s,
// which TournamentLogoFactory fills from its own MARKS / FILLS / ACCENTS and KitColor — the
// lists TournamentLogoOptionParityTest pins to the sprite's.
//
// Drawing is window.composeTournamentLogoSvg from tournament-compositor.js (the app's tournament16.ts,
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

  /** The CompetitionTemplate form's name field, outside this widget. */
  function tournamentName(root) {
    var form = root.closest('form');
    var el = form ? form.querySelector('[id$="_name"]') : null;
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
    if (typeof window.composeTournamentLogoSvg !== 'function') return '';
    return window.composeTournamentLogoSvg(config, w, h, scale, name ? { name: name } : {});
  }

  var HEX = /^#[0-9a-fA-F]{6}$/;

  /** The template's brand colour text field ('primary' | 'secondary'), outside this widget. */
  function brandField(root, which) {
    var form = root.closest('form');
    return form ? form.querySelector('[data-tl-colour="' + which + '"]') : null;
  }

  function brandColour(root, which) {
    var el = brandField(root, which);
    var v = el ? el.value.trim() : '';
    if (v && v.charAt(0) !== '#') v = '#' + v;
    return HEX.test(v) ? v.toLowerCase() : null;
  }

  /** Primary over secondary, as the app's TournamentBrandStripe draws it. Nothing without a primary. */
  function stripe(root) {
    var p = brandColour(root, 'primary');
    if (!p) return '<div style="font-size:11px;color:#888">No brand colours set</div>';
    var s = brandColour(root, 'secondary');
    return '<div style="width:144px;border:1px solid #000">'
      + '<div style="height:' + (s ? 4 : 8) + 'px;background:' + p + '"></div>'
      + (s ? '<div style="height:4px;background:' + s + '"></div>' : '')
      + '</div>';
  }

  function render(root) {
    var preview = root.querySelector('[data-tl-preview]');
    if (!preview) return;
    var config = currentConfig(root);
    var name = tournamentName(root);
    preview.innerHTML = stripe(root) + PREVIEWS.map(function (p) {
      return '<div>' + svg(config, p.w, p.h, 2, p.name ? name : '') + '</div>';
    }).join('');
  }

  /** A native colour picker beside each brand colour text field, kept in step both ways. Blank stays blank. */
  function attachBrandPickers(root) {
    ['primary', 'secondary'].forEach(function (which) {
      var text = brandField(root, which);
      if (!text || text.getAttribute('data-tl-picker') === '1') return;
      text.setAttribute('data-tl-picker', '1');
      var wrap = document.createElement('div');
      wrap.style.cssText = 'display:flex;gap:8px;align-items:center';
      text.parentNode.insertBefore(wrap, text);
      wrap.appendChild(text);
      text.style.maxWidth = '120px';
      var picker = document.createElement('input');
      picker.type = 'color';
      picker.value = brandColour(root, which) || '#000000';
      picker.style.cssText = 'width:40px;height:32px;padding:0;border:1px solid #000';
      var clear = document.createElement('button');
      clear.type = 'button';
      clear.className = 'ap-tab-btn';
      clear.style.padding = '2px 8px';
      clear.textContent = 'Clear';
      wrap.appendChild(picker);
      wrap.appendChild(clear);
      picker.addEventListener('input', function () { text.value = picker.value; render(root); });
      text.addEventListener('input', function () {
        var c = brandColour(root, which);
        if (c) picker.value = c;
        render(root);
      });
      clear.addEventListener('click', function () { text.value = ''; render(root); });
    });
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
    // The colour field is free text here (it can take the primary brand colour), so the swatches
    // come from the sprite's own palette rather than a <select>.
    var swatches = selectOptions(root, name);
    if (!swatches.length && window.TOURNAMENT_SPRITE_OPTIONS) {
      swatches = window.TOURNAMENT_SPRITE_OPTIONS.colours.map(function (hex) { return { value: hex, label: hex }; });
    }
    swatches.forEach(function (o) {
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
    if (typeof window.tournamentLogoFromSeed !== 'function') return '';
    return window.tournamentLogoFromSeed('x', name).initials;
  }

  window.initTournamentLogoWidget = function (root) {
    var sections = Array.from(root.querySelectorAll('[data-tl-field]'));
    var initialsInput = root.querySelector('[data-tl-initials]');

    function buildSections() {
      sections.forEach(function (section) {
        var name = section.getAttribute('data-tl-field');
        if (section.getAttribute('data-tl-mode') === 'grid') buildGridGroup(root, section, name);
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

    var fromName = root.querySelector('[data-tl-initials-from-name]');
    if (fromName) {
      fromName.addEventListener('click', function () {
        setField(root, 'initials', initialsFromName(tournamentName(root)));
      });
    }

    // Redraw the named previews while the name field is edited.
    var form = root.closest('form');
    var nameField = form ? form.querySelector('[id$="_name"]') : null;
    if (nameField) nameField.addEventListener('input', function () { render(root); });

    attachBrandPickers(root);

    // Logo colour from the template's primary colour. The factory accepts any #rrggbb, so the logo
    // can match the brand exactly even when it is not one of the 12 swatches.
    var usePrimary = root.querySelector('[data-tl-colour-from-primary]');
    if (usePrimary) {
      usePrimary.addEventListener('click', function () {
        var p = brandColour(root, 'primary');
        if (!p) return;
        setField(root, 'colour', p);
      });
    }

    var randomiseBtn = root.querySelector('[data-tl-randomise]');
    if (randomiseBtn) {
      randomiseBtn.addEventListener('click', function () {
        // The builder's own Randomise: the seeded generator with a throwaway seed, so the
        // admin rolls logos exactly as TournamentLogoFactory::generate() does.
        if (typeof window.tournamentLogoFromSeed !== 'function') return;
        var config = window.tournamentLogoFromSeed(String(Math.random()), tournamentName(root));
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
