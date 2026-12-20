/* Bench CMS — cookie banner and cookie settings form. Loaded only on sites that ask for consent.
   Written to WCAG 2.2 AAA: after a choice, focus moves to the confirmation so screen reader and
   keyboard users know it worked; nothing overlays the page. */
(function () {
  'use strict';
  var api = window.benchConsent;
  if (!api) return;

  function all(cats, yes) { var o = {}; cats.forEach(function (c) { o[c] = yes; }); return o; }

  /* ---------- Banner ---------- */
  var banner = document.querySelector('[data-bench-cookies]');
  if (banner) {
    banner.addEventListener('click', function (e) {
      var btn = e.target.closest('[data-bench-consent]');
      if (!btn) return;
      var what = btn.getAttribute('data-bench-consent');
      if (what === 'hide') { banner.parentNode.removeChild(banner); return; }
      api.set(all(api.categories, what === 'accept'));
      banner.querySelector('[data-bench-cookies-ask]').hidden = true;
      banner.querySelector('[data-bench-cookies-hide]').hidden = false;
      var done = banner.querySelector('[data-bench-cookies-done="' + what + '"]');
      done.hidden = false;
      done.focus();
    });
  }

  /* ---------- Cookie page form ---------- */
  var form = document.querySelector('[data-bench-consent-form]');
  if (form) {
    var status = form.querySelector('[data-bench-consent-status]');
    // The server pre-ticks the saved choice; this covers a choice just made in another tab
    var saved = api.get();
    if (saved) api.categories.forEach(function (c) {
      var r = form.querySelector('input[name="' + c + '"][value="' + (saved[c] ? 1 : 0) + '"]');
      if (r) r.checked = true;
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var choice = {};
      api.categories.forEach(function (c) {
        var r = form.querySelector('input[name="' + c + '"]:checked');
        choice[c] = !!r && r.value === '1';
      });
      var reload = api.set(choice);
      if (banner && banner.parentNode) banner.parentNode.removeChild(banner);
      if (reload) {
        // Scripts already running can't be switched off, so start the page afresh
        try { sessionStorage.setItem('bench-consent-saved', '1'); } catch (err) { /* private mode */ }
        location.reload();
        return;
      }
      status.textContent = status.getAttribute('data-saved') || 'Your cookie settings have been saved.';
    });
    try {
      if (sessionStorage.getItem('bench-consent-saved')) {
        sessionStorage.removeItem('bench-consent-saved');
        status.textContent = status.getAttribute('data-saved') || 'Your cookie settings have been saved.';
      }
    } catch (err) { /* private mode */ }
  }
})();
