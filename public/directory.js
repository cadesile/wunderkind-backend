/* ══════════════════════════════════════════════════════════════════════
   Build My Club — public owners directory (owners hub, owner profile, club page)

   Draws the sprites from data attributes with the same compositors the home page
   uses (loaded by base.html.twig before landing.js and this file), and wires the
   SHARE buttons. Everything else on these pages is server-rendered and works
   without JavaScript.

     [data-dir-avatar]    owner appearance JSON, data-crop head|full
     [data-dir-badge]     {home, away, badge} club identity
     [data-dir-kit]       one kit config
     [data-dir-stadium]   FacilityConfigBuilder::buildStadium() output
     [data-dir-trophy]    a TrophyConfig (league title or cup)
     [data-dir-cup-logo]  {logo, name}: a cup's tournament logo, always placed
                          beside its trophy (Courtney's rule for cups)
     [data-dir-share]     SHARE button: the phone's share sheet where there is
                          one, else copy the link
   ══════════════════════════════════════════════════════════════════════ */
(function () {
    'use strict';

    function attr(el, name) {
        var raw = el.getAttribute(name);
        if (!raw) return null;
        try { return JSON.parse(raw); } catch (e) { return null; }
    }

    function each(selector, fn) {
        document.querySelectorAll(selector).forEach(function (el) {
            var mount = function () { try { fn(el); } catch (e) { /* a bad config leaves an empty slot */ } };
            if (typeof mountWhenVisible === 'function') mountWhenVisible(el, mount); else mount();
        });
    }

    each('[data-dir-avatar]', function (el) {
        if (typeof composePlayerSpriteSvg !== 'function') return;
        var crop = el.getAttribute('data-crop') === 'full' ? 'full' : 'head';
        el.innerHTML = composePlayerSpriteSvg(attr(el, 'data-dir-avatar') || {}, 'staff', crop, crop === 'full' ? 3 : 2);
    });

    each('[data-dir-badge]', function (el) {
        if (typeof clubBadgeOnlyHtml !== 'function') return;
        el.innerHTML = clubBadgeOnlyHtml(attr(el, 'data-dir-badge') || {});
    });

    each('[data-dir-kit]', function (el) {
        var kit = attr(el, 'data-dir-kit');
        // No stored kit: leave the slot empty rather than draw the compositor's default
        // and call it this club's.
        if (!kit || typeof composeKitSvg !== 'function') { el.hidden = true; return; }
        el.innerHTML = composeKitSvg(kit, 'kit', 'full', 3);
    });

    each('[data-dir-stadium]', function (el) {
        if (typeof composeStadiumSvg !== 'function') return;
        el.innerHTML = composeStadiumSvg(attr(el, 'data-dir-stadium') || {}, { rotation: 0, time: 'day' }, 2);
    });

    each('[data-dir-trophy]', function (el) {
        var cfg = attr(el, 'data-dir-trophy');
        if (!cfg || !cfg.style || typeof CupSprites === 'undefined') { el.hidden = true; return; }
        el.innerHTML = CupSprites.trophySvg(cfg);
    });

    each('[data-dir-cup-logo]', function (el) {
        var cfg = attr(el, 'data-dir-cup-logo') || {};
        if (typeof CupSprites === 'undefined') return;
        el.innerHTML = CupSprites.logoSvg(cfg.logo || null, cfg.name || '', 'md');
    });

    document.querySelectorAll('[data-dir-share]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var url = btn.getAttribute('data-share-url') || location.href;
            var title = btn.getAttribute('data-share-title') || document.title;
            var done = btn.parentNode.querySelector('.dir-share-done');

            if (navigator.share) {
                navigator.share({ title: title, url: url }).catch(function () { /* cancelled */ });
                return;
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(function () {
                    if (done) { done.hidden = false; setTimeout(function () { done.hidden = true; }, 2500); }
                });
            }
        });
    });

    // ── Shared link visit (phase 2) ─────────────────────────────────────────
    // A page opened from a link shared in the app carries ?s={code}. Once it has been open
    // and visible for two seconds, tell the server, which pays the owner for a new visitor.
    // Link-preview fetchers run no script, so they never get here. The code is then dropped
    // from the address bar, so a visitor who shares the page on doesn't pass it along.
    (function () {
        var main = document.querySelector('main.dir[data-share-code]');
        if (!main) return;
        var code = main.getAttribute('data-share-code');
        try {
            var u = new URL(location.href);
            u.searchParams.delete('s');
            history.replaceState(null, '', u.pathname + u.search + u.hash);
        } catch (e) { /* old browser: leave the address alone */ }

        var sent = false;
        function send() {
            if (sent || document.visibilityState !== 'visible') return;
            sent = true;
            var body = new FormData();
            body.append('code', code);
            if (navigator.sendBeacon && navigator.sendBeacon('/share/visit', body)) return;
            fetch('/share/visit', { method: 'POST', body: body, keepalive: true, credentials: 'omit' }).catch(function () {});
        }
        var timer = setTimeout(send, 2000);
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible' && !sent) { clearTimeout(timer); timer = setTimeout(send, 2000); }
        });
    }());
}());
