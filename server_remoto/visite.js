/*
 * Visite beacon (stats page visite.php, endpoint visite_beacon.php), same idea
 * as steplab.net's _common/live.js: a page view when the page first becomes
 * visible, a heartbeat every 30 s while visible, "bye" when the tab is hidden
 * or closed. Only a browser that runs the page sends it, so bots that fetch
 * the HTML and leave are never counted. No cookies, no third parties.
 */
(function () {
  if (window.__visite || !window.fetch || !window.URLSearchParams) return;
  window.__visite = 1;
  var EP = 'visite_beacon.php', timer = null, sent = false;
  // One id per page load: heartbeats extend this view, not a new one.
  var pv = (Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2) + '000000000000').slice(0, 12);
  function send(e, extra, beacon) {
    var b = new URLSearchParams(extra || {});
    b.set('e', e); b.set('p', pv);
    try {
      if (beacon && navigator.sendBeacon) { navigator.sendBeacon(EP, b); return; }
      fetch(EP, { method: 'POST', body: b, credentials: 'same-origin', cache: 'no-store', keepalive: true }).catch(function () {});
    } catch (x) {}
  }
  // Device model, sent once with the page view. Chromium hides it from the
  // User-Agent ("Android 10; K") but gives it via User-Agent Client Hints;
  // Safari never does, so the screen (CSS px @ density) lets the stats page
  // guess the iPhone family. iPadOS Safari poses as a Mac: touch gives it away.
  var hints = { s: screen.width + 'x' + screen.height + '@' + Math.round((window.devicePixelRatio || 1) * 100) / 100 };
  if (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1) hints.m = 'iPad';
  var hintsReady = new Promise(function (done) {
    var uad = navigator.userAgentData;
    if (!uad || !uad.getHighEntropyValues) return done();
    setTimeout(done, 800);
    uad.getHighEntropyValues(['model']).then(function (v) { if (v && v.model) hints.m = v.model; }, function () {}).then(done);
  });
  function beat() { clearInterval(timer); timer = setInterval(function () { send('hb'); }, 30000); }
  function show() {
    if (!sent) {
      sent = true;
      hintsReady.then(function () {
        var x = { u: location.pathname + location.search, r: document.referrer || '', s: hints.s };
        if (hints.m) x.m = hints.m;
        send('pv', x);
      });
    } else {
      send('hb');
    }
    beat();
  }
  function hide() { clearInterval(timer); if (sent) send('bye', null, true); }
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') show(); else hide();
  });
  window.addEventListener('pagehide', hide);
  window.addEventListener('pageshow', function (ev) { if (ev.persisted && document.visibilityState === 'visible') show(); });
  if (document.visibilityState === 'visible') setTimeout(show, 300);
})();
