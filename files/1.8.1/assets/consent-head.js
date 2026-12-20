/* Bench CMS — cookie consent, inlined in <head> by core/consent.php (window.BENCH_CONSENT holds the settings).
   Sets Google Consent Mode defaults before any Google code, and loads optional code only once its
   category is accepted. The banner and the cookie page use window.benchConsent (assets/consent.js). */
(function (w, d) {
  'use strict';
  var C = w.BENCH_CONSENT, loaded = {}, ready = false;
  if (!C) return;
  function has(a, v) { return a.indexOf(v) > -1; }

  function read() {
    var m = d.cookie.match(new RegExp('(?:^|; )' + C.cookie + '=([^;]*)'));
    if (!m) return null;
    var out = {}, raw = m[1];
    try { raw = decodeURIComponent(raw); } catch (e) { return null; }
    raw.split('&').forEach(function (p) { var kv = p.split('='); if (kv[1] === '1' || kv[1] === '0') out[kv[0]] = kv[1] === '1'; });
    for (var i = 0; i < C.cats.length; i++) if (!(C.cats[i] in out)) return null; // a new category: ask again
    return out;
  }

  function write(choice) {
    var v = C.cats.map(function (c) { return c + '=' + (choice[c] ? 1 : 0); }).join('&');
    d.cookie = C.cookie + '=' + encodeURIComponent(v) + '; Max-Age=31536000; Path=' + C.path + '; SameSite=Lax' + (C.secure ? '; Secure' : '');
  }

  /* Google Consent Mode v2 */
  w.dataLayer = w.dataLayer || [];
  function gtag() { w.dataLayer.push(arguments); }
  if (!w.gtag) w.gtag = gtag;
  function signals(s) {
    var ads = C.ads && s.marketing ? 'granted' : 'denied';
    return { analytics_storage: s.analytics ? 'granted' : 'denied', ad_storage: ads, ad_user_data: ads, ad_personalization: ads };
  }
  var state = read() || {};
  if (C.ga) {
    var defaults = signals(state);
    defaults.wait_for_update = 500;
    gtag('consent', 'default', defaults);
    gtag('set', 'ads_data_redaction', true);
  }

  function script(src) { var s = d.createElement('script'); s.async = true; s.src = src; d.head.appendChild(s); }
  function loadGoogle() {
    if (!C.ga || loaded.google) return;
    loaded.google = true;
    if (C.ga.indexOf('GTM-') === 0) {
      w.dataLayer.push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });
      script('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(C.ga));
    } else {
      script('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(C.ga));
      gtag('js', new Date());
      gtag('config', C.ga);
    }
  }
  /* Run a category's <template data-bench-consent-code> (scripts in a template never run on their own) */
  function runCode(cat) {
    if (loaded['code-' + cat]) return;
    if (!ready) return;
    loaded['code-' + cat] = true;
    d.querySelectorAll('template[data-bench-consent-code="' + cat + '"]').forEach(function (tpl) {
      var frag = tpl.content.cloneNode(true);
      frag.querySelectorAll('script').forEach(function (old) {
        var s = d.createElement('script');
        for (var i = 0; i < old.attributes.length; i++) s.setAttribute(old.attributes[i].name, old.attributes[i].value);
        s.text = old.text;
        old.parentNode.replaceChild(s, old);
      });
      d.body.appendChild(frag);
    });
  }
  function apply(s) {
    // Basic mode: Google's script only loads after a yes. GTM can carry marketing tags too.
    if (C.ga && (C.mode === 'advanced' || s.analytics || (C.ga.indexOf('GTM-') === 0 && s.marketing))) loadGoogle();
    C.cats.forEach(function (c) { if (s[c]) runCode(c); });
  }

  /* Delete a category's cookies on this host and its parent domains */
  function forget(cat) {
    var names = (C.names[cat] || []).slice(), pre = C.prefix[cat] || [];
    d.cookie.split('; ').forEach(function (p) {
      var n = p.split('=')[0];
      pre.forEach(function (x) { if (x && n.indexOf(x) === 0 && !has(names, n)) names.push(n); });
    });
    names = names.filter(function (n) { return n !== C.cookie; }); // never the visitor's own choice
    var parts = location.hostname.split('.'), domains = [''];
    for (var i = 0; i < parts.length - 1; i++) domains.push('; Domain=.' + parts.slice(i).join('.'));
    names.forEach(function (n) {
      domains.forEach(function (dom) {
        ['/', C.path].forEach(function (p) { d.cookie = n + '=; Max-Age=0; Path=' + p + dom; });
      });
    });
  }

  w.benchConsent = {
    categories: C.cats.slice(),
    get: read,
    /* choice: {analytics: true, marketing: false}. Returns true if the page should reload
       (something that was running has been switched off). */
    set: function (choice) {
      var before = read() || {}, s = {}, reload = false;
      C.cats.forEach(function (c) { s[c] = !!choice[c]; });
      write(s);
      if (C.ga) gtag('consent', 'update', signals(s));
      C.cats.forEach(function (c) {
        if (!s[c]) {
          forget(c);
          if (before[c] && (loaded['code-' + c] || (c === 'analytics' && loaded.google))) reload = true;
        }
      });
      apply(s);
      return reload;
    }
  };

  if (C.ga && C.mode === 'advanced') loadGoogle();
  if (C.ga && state.analytics) loadGoogle();
  function onReady() { ready = true; apply(read() || {}); }
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', onReady); else onReady();
})(window, document);
