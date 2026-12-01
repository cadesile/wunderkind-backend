// Admin "Appearance" widget — visual swatch/icon-grid/toggle picker overlay
// for AppearanceType's real fields, which templates/admin/field/appearance.html.twig
// renders but visually hides (Bootstrap `.visually-hidden`, not `display:none`,
// so native validation/tab-order/screen-reader behavior is untouched).
//
// This script never hardcodes an enum's value list: every picker reads its
// options straight from the corresponding hidden <select>'s own <option>
// elements (colour swatches read the hex straight off the option's own value,
// since hairColor/lip/primary/secondary are all hex-backed enums), so it can
// never drift from what AppearanceType actually allows. Picking an option
// sets the hidden field's `.value` (or `.checked` for the two boolean
// fields) and dispatches a native `change` event, which the inline render()
// in appearance.html.twig already listens for to rebuild the big live
// preview via window.composePlayerSpriteSvg — this widget doesn't touch that
// preview directly.
(function () {
  function fieldEl(root, name) {
    return root.querySelector('[id$="_' + name + '"]');
  }

  function currentAppearance(root) {
    function v(name) {
      var el = fieldEl(root, name);
      if (!el) return '';
      return el.type === 'checkbox' ? el.checked : el.value;
    }
    return {
      hair: v('hair'), hairColor: v('hairColor'), headband: !!v('headband'), skin: v('skin'),
      face: v('face'), facial: v('facial'), lip: v('lip'),
      primary: v('primary'), secondary: v('secondary'),
      kit: v('kit'), shorts: v('shorts'), socks: v('socks'),
      outfit: v('outfit'), trousers: v('trousers'), glasses: !!v('glasses'),
      // AvatarExtras, stored flat beside the config — composePlayerSpriteSvg()
      // splits them back apart via the sprite's own splitAvatarConfig(). Without
      // these the live preview silently ignores every accessory and tattoo.
      earring: !!v('earring'), armband: !!v('armband'),
      wristband: !!v('wristband'), snood: !!v('snood'),
      headwear: v('headwear') || 'none', neckwear: v('neckwear') || 'none',
      tattoos: multiValues(root, 'tattoos'),
      // Build tiers exist only with AppearanceType's `with_build` (Personal assistants).
      height: v('height') || undefined, weight: v('weight') || undefined,
    };
  }

  /**
   * Suggested swatches for a free-colour field (AppearanceType `free_colours`), from the
   * section's data-ap-palette JSON. Such a field is a text input, not a <select>.
   */
  function paletteFor(root, name) {
    var section = root.querySelector('[data-ap-field="' + name + '"]');
    var raw = section && section.getAttribute('data-ap-palette');
    if (!raw) return [];
    try {
      var list = JSON.parse(raw);
      return Array.isArray(list) ? list.map(function (hex) { return { value: hex, label: hex }; }) : [];
    } catch (e) {
      return [];
    }
  }

  /** Every pickable value for a field: a <select>'s options, else its suggested palette. */
  function choiceValues(root, name) {
    var opts = selectOptions(root, name);
    return opts.length ? opts : paletteFor(root, name);
  }

  /** The selected values of a <select multiple>, which `tattoos` is. */
  function multiValues(root, name) {
    var el = fieldEl(root, name);
    if (!el || !el.options) return [];
    return Array.from(el.options).filter(function (o) { return o.selected; })
      .map(function (o) { return o.value; });
  }

  function setMultiValue(root, name, value, on) {
    var el = fieldEl(root, name);
    if (!el || !el.options) return;
    Array.from(el.options).forEach(function (o) {
      if (o.value === value) o.selected = on;
    });
    el.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function setField(root, name, value, opts) {
    var el = fieldEl(root, name);
    if (!el) return;
    if (el.type === 'checkbox') {
      el.checked = !!value;
    } else {
      el.value = value;
    }
    if (!opts || opts.dispatch !== false) {
      el.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }

  function selectOptions(root, name) {
    var el = fieldEl(root, name);
    if (!el || el.tagName !== 'SELECT') return [];
    return Array.from(el.options).map(function (o) {
      return { value: o.value, label: o.textContent };
    });
  }

  function thumb(root, personType, overrides, size) {
    if (typeof window.composePlayerSpriteSvg !== 'function') return '';
    var appearance = Object.assign(currentAppearance(root), overrides);
    return window.composePlayerSpriteSvg(appearance, personType, 'small', size);
  }

  function syncSwatchGroup(root, container, name) {
    var current = (fieldEl(root, name) ? fieldEl(root, name).value : '').toLowerCase();
    container.querySelectorAll('.ap-swatch').forEach(function (btn) {
      btn.setAttribute('aria-pressed', String((btn.getAttribute('data-value') || '').toLowerCase() === current));
    });
    var picker = container.querySelector('.ap-colour-input');
    if (picker && /^#[0-9a-f]{6}$/.test(current)) picker.value = current;
  }

  function syncGridGroup(root, container, name) {
    var current = fieldEl(root, name) ? fieldEl(root, name).value : '';
    container.querySelectorAll('.ap-grid-btn').forEach(function (btn) {
      btn.setAttribute('aria-pressed', String(btn.getAttribute('data-value') === current));
    });
  }

  function syncToggle(root, container, name) {
    var el = fieldEl(root, name);
    var on = el ? el.checked : false;
    var track = container.querySelector('.ap-toggle-track');
    var thumbEl = container.querySelector('.ap-toggle-thumb');
    if (track) track.style.background = on ? '#E8CF59' : '#4a5568';
    if (thumbEl) thumbEl.style.transform = on ? 'translateX(14px)' : 'translateX(0)';
  }

  function buildSwatchGroup(root, container, name, swatches) {
    container.innerHTML = '';
    var row = document.createElement('div');
    row.className = 'ap-swatch-row';
    swatches.forEach(function (s) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-swatch';
      btn.style.background = s.hex;
      btn.setAttribute('aria-label', s.label);
      btn.setAttribute('data-value', s.value);
      btn.addEventListener('click', function () {
        setField(root, name, s.value);
      });
      row.appendChild(btn);
    });
    container.appendChild(row);
    syncSwatchGroup(root, container, name);
  }

  /** hairColor/lip/primary/secondary are hex-backed enums — the option's own value IS the hex. */
  function buildPlainSwatchGroup(root, container, name) {
    var el = fieldEl(root, name);
    var free = el && el.tagName !== 'SELECT';
    var opts = (free ? paletteFor(root, name) : selectOptions(root, name)).map(function (o) {
      return { value: o.value, label: o.label, hex: o.value };
    });
    buildSwatchGroup(root, container, name, opts);
    if (!free) return;

    // Free colour (AppearanceType `free_colours`): any hex via the native colour picker, which
    // writes the hidden text field like a swatch click does.
    var row = container.querySelector('.ap-swatch-row');
    var picker = document.createElement('input');
    picker.type = 'color';
    picker.className = 'ap-colour-input';
    picker.setAttribute('aria-label', 'Custom colour');
    picker.title = 'Custom colour';
    picker.value = /^#[0-9a-fA-F]{6}$/.test(el.value) ? el.value.toLowerCase() : '#000000';
    picker.addEventListener('change', function () {
      setField(root, name, picker.value.toLowerCase());
    });
    row.appendChild(picker);
  }

  /** Label-only chips for a small <select> (the build tiers). */
  function buildChipGroup(root, container, name) {
    container.innerHTML = '';
    var row = document.createElement('div');
    row.className = 'ap-swatch-row';
    selectOptions(root, name).forEach(function (o) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-chip';
      btn.setAttribute('data-value', o.value);
      var label = document.createElement('span');
      label.className = 'ap-chip-label';
      label.textContent = o.label;
      btn.appendChild(label);
      btn.addEventListener('click', function () {
        setField(root, name, o.value);
      });
      row.appendChild(btn);
    });
    container.appendChild(row);
    syncChipGroup(root, container, name);
  }

  /** skin is an id, not a hex — look its base colour up via window.SKIN_SHADES. */
  function buildSkinSwatchGroup(root, container, name) {
    var opts = selectOptions(root, name).map(function (o) {
      var shade = (window.SKIN_SHADES && window.SKIN_SHADES[o.value]) || { c: '#8a8478' };
      return { value: o.value, label: o.label, hex: shade.c };
    });
    buildSwatchGroup(root, container, name, opts);
  }

  function buildGridGroup(root, container, name, options, personType, thumbSize) {
    container.innerHTML = '';
    var grid = document.createElement('div');
    grid.className = 'ap-grid';
    options.forEach(function (o) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-grid-btn';
      btn.setAttribute('data-value', o.value);
      var overrides = {};
      overrides[name] = o.value;
      btn.innerHTML = thumb(root, personType, overrides, thumbSize)
        + '<span class="ap-grid-label">' + o.label + '</span>';
      btn.addEventListener('click', function () {
        setField(root, name, o.value);
      });
      grid.appendChild(btn);
    });
    container.appendChild(grid);
    syncGridGroup(root, container, name);
  }

  /**
   * Tattoos: a LIST, so each tile toggles independently rather than replacing the
   * selection. Two things make this different from buildGridGroup():
   *
   *  - the backing field is a <select multiple>, so a click flips one option;
   *  - the sprite draws ink only on BARE SKIN, so a tile whose tattoo this role and
   *    outfit would cover is not offered at all. That mirrors the sprite's own
   *    visibleTattoos() and the server-side Tattoo::visibleFor(). Staff keep the
   *    arm pair only in the polo and the rolled-sleeve shirt, which is why this
   *    rebuilds when `outfit` changes.
   *
   * Each tile previews the tattoo ON its own crop (arm/leg/head), because a
   * head-and-shoulders thumbnail cannot show a calf.
   */
  var TATTOO_CROPS = { sleeve: 'arm', band: 'arm', hand: 'arm', leg: 'leg', neck: 'head', face: 'head' };

  function visibleTattoos(personType, outfit) {
    if (personType === 'player') return ['sleeve', 'band', 'hand', 'leg', 'neck', 'face'];
    var bareForearms = outfit === 'polo' || outfit === 'shirt';
    return ['hand', 'neck', 'face'].concat(bareForearms ? ['sleeve', 'band'] : []);
  }

  function buildMultiGroup(root, container, name, personType) {
    var all = selectOptions(root, name);
    var outfit = (fieldEl(root, 'outfit') || {}).value;
    var allowed = visibleTattoos(personType, outfit);

    container.innerHTML = '';
    var grid = document.createElement('div');
    grid.className = 'ap-grid';

    all.filter(function (o) { return allowed.indexOf(o.value) !== -1; }).forEach(function (o) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-grid-btn';
      btn.setAttribute('data-value', o.value);

      var overrides = { tattoos: [o.value] };
      var crop = TATTOO_CROPS[o.value] || 'head';
      var svg = typeof window.composePlayerSpriteSvg === 'function'
        ? window.composePlayerSpriteSvg(
            Object.assign(currentAppearance(root), overrides), personType, crop, 56,
          )
        : '';

      btn.innerHTML = svg + '<span class="ap-grid-label">' + o.label + '</span>';
      btn.addEventListener('click', function () {
        var on = multiValues(root, name).indexOf(o.value) === -1;
        setMultiValue(root, name, o.value, on);
      });
      grid.appendChild(btn);
    });

    container.appendChild(grid);
    syncMultiGroup(root, container, name);
  }

  // aria-pressed, not a class — it is what .ap-grid-btn[aria-pressed="true"] already
  // styles, so a multi-select tile highlights exactly like a single-select one.
  function syncMultiGroup(root, container, name) {
    var selected = multiValues(root, name);
    container.querySelectorAll('.ap-grid-btn').forEach(function (btn) {
      btn.setAttribute('aria-pressed', String(selected.indexOf(btn.getAttribute('data-value')) !== -1));
    });
  }

  /**
   * shorts/socks/trousers are KitPart references ('primary'|'secondary'|
   * 'white'|'black'), not colors themselves — they resolve to whatever the
   * live primary/secondary fields currently hold (or the fixed white/black),
   * exactly like the compositor's own col() helper. A full kit/sprite
   * thumbnail can't show this: shorts/socks aren't visible in the head-and-
   * shoulders 'small' crop used for every other grid field, so every option
   * rendered as an identical shirt icon regardless of which part color was
   * selected. Render plain color chips instead.
   */
  function resolvePartColor(root, partValue) {
    if (partValue === 'primary') { var p = fieldEl(root, 'primary'); return p ? p.value : '#c8202f'; }
    if (partValue === 'secondary') { var s = fieldEl(root, 'secondary'); return s ? s.value : '#f4f3ee'; }
    if (partValue === 'white') return '#f4f3ee';
    if (partValue === 'black') return '#1a1a1a';
    return '#8a8478';
  }

  function syncChipGroup(root, container, name) {
    var current = fieldEl(root, name) ? fieldEl(root, name).value : '';
    container.querySelectorAll('.ap-chip').forEach(function (btn) {
      btn.setAttribute('aria-pressed', String(btn.getAttribute('data-value') === current));
    });
  }

  function buildColorPartGroup(root, container, name) {
    container.innerHTML = '';
    var row = document.createElement('div');
    row.className = 'ap-swatch-row';
    selectOptions(root, name).forEach(function (o) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ap-chip';
      btn.setAttribute('data-value', o.value);
      var swatch = document.createElement('span');
      swatch.className = 'ap-chip-swatch';
      swatch.style.background = resolvePartColor(root, o.value);
      var label = document.createElement('span');
      label.className = 'ap-chip-label';
      label.textContent = o.label;
      btn.appendChild(swatch);
      btn.appendChild(label);
      btn.addEventListener('click', function () {
        setField(root, name, o.value);
      });
      row.appendChild(btn);
    });
    container.appendChild(row);
    syncChipGroup(root, container, name);
  }

  function buildToggle(root, container, name, label) {
    container.innerHTML = '';
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'ap-toggle-btn';
    btn.innerHTML =
      '<span class="ap-toggle-track"><span class="ap-toggle-thumb"></span></span>'
      + '<span class="ap-toggle-label">' + label + '</span>';
    btn.addEventListener('click', function () {
      var el = fieldEl(root, name);
      setField(root, name, !(el && el.checked));
    });
    container.appendChild(btn);
    syncToggle(root, container, name);
  }

  window.initAppearanceWidget = function (root, personType) {
    var sections = Array.from(root.querySelectorAll('[data-ap-field]'));
    var built = {}; // field name -> true once its section's markup exists

    function panelFor(section) {
      return section.closest('[data-appearance-panel]');
    }

    function buildSection(section) {
      var name = section.getAttribute('data-ap-field');
      var mode = section.getAttribute('data-ap-mode');
      if (mode === 'swatch') {
        buildPlainSwatchGroup(root, section, name);
      } else if (mode === 'skinswatch') {
        buildSkinSwatchGroup(root, section, name);
      } else if (mode === 'grid') {
        buildGridGroup(root, section, name, selectOptions(root, name), personType, 56);
      } else if (mode === 'colorpart') {
        buildColorPartGroup(root, section, name);
      } else if (mode === 'chips') {
        buildChipGroup(root, section, name);
      } else if (mode === 'toggle') {
        buildToggle(root, section, name, section.getAttribute('data-ap-label') || name);
      } else if (mode === 'multi') {
        buildMultiGroup(root, section, name, personType);
      }
      built[name] = true;
    }

    function buildVisiblePanelSections() {
      sections.forEach(function (section) {
        var panel = panelFor(section);
        var name = section.getAttribute('data-ap-field');
        if (panel && !panel.hidden && !built[name]) {
          buildSection(section);
        }
      });
    }

    // Build the initially-visible tab eagerly; the other tab builds lazily
    // the first time it's opened (see the tab click handler below).
    buildVisiblePanelSections();

    var tabButtons = Array.from(root.querySelectorAll('[data-appearance-tab]'));
    tabButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-appearance-tab');
        tabButtons.forEach(function (b) {
          b.setAttribute('aria-selected', String(b === btn));
        });
        root.querySelectorAll('[data-appearance-panel]').forEach(function (panel) {
          panel.hidden = panel.getAttribute('data-appearance-panel') !== target;
        });
        buildVisiblePanelSections();
      });
    });

    // Every thumbnail renders the *whole* sprite, so any single field
    // changing invalidates all of them, not just its own group. Rebuild the
    // currently-visible tab immediately; the hidden tab is marked stale and
    // rebuilds lazily next time it's opened, via buildVisiblePanelSections.
    root.addEventListener('change', function () {
      Object.keys(built).forEach(function (name) { delete built[name]; });
      buildVisiblePanelSections();
    });

    var randomiseBtn = root.querySelector('[data-appearance-randomise]');
    if (randomiseBtn) {
      randomiseBtn.addEventListener('click', function () {
        // Players always default to a neutral expression; only staff/scout/agent get a varied one.
        var randomFields = personType === 'player'
          ? ['hair', 'hairColor', 'skin', 'facial', 'lip']
          : ['hair', 'hairColor', 'skin', 'facial', 'lip', 'face'];
        randomFields.forEach(function (name) {
          var opts = choiceValues(root, name);
          if (!opts.length) return;
          var pick = opts[Math.floor(Math.random() * opts.length)];
          setField(root, name, pick.value, { dispatch: false });
        });
        if (personType === 'player') {
          setField(root, 'face', 'neutral', { dispatch: false });
        }
        setField(root, 'headband', Math.random() < (personType === 'player' ? 0.001 : 0.20), { dispatch: false });

        var kitColorOpts = choiceValues(root, 'primary');
        if (kitColorOpts.length) {
          var primaryPick = kitColorOpts[Math.floor(Math.random() * kitColorOpts.length)];
          var secondaryPick = primaryPick;
          while (secondaryPick.value === primaryPick.value && kitColorOpts.length > 1) {
            secondaryPick = kitColorOpts[Math.floor(Math.random() * kitColorOpts.length)];
          }
          setField(root, 'primary', primaryPick.value, { dispatch: false });
          setField(root, 'secondary', secondaryPick.value, { dispatch: false });
        }

        if (personType === 'player') {
          ['kit', 'shorts', 'socks'].forEach(function (name) {
            var opts = choiceValues(root, name);
            if (!opts.length) return;
            var pick = opts[Math.floor(Math.random() * opts.length)];
            setField(root, name, pick.value, { dispatch: false });
          });
        } else {
          ['outfit', 'trousers'].forEach(function (name) {
            var opts = choiceValues(root, name);
            if (!opts.length) return;
            var pick = opts[Math.floor(Math.random() * opts.length)];
            setField(root, name, pick.value, { dispatch: false });
          });
          setField(root, 'glasses', Math.random() < 0.30, { dispatch: false });
        }

        // One synthetic change on the root (not a real field) triggers both
        // the existing preview render() and our rebuild listener above
        // exactly once, instead of once per randomised field.
        root.dispatchEvent(new Event('change'));
      });
    }
  };
})();
