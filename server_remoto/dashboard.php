<?php
declare(strict_types=1);

/**
 * dashboard.php — the same data as index.php, laid out in Fluent 2 style.
 *
 * Nothing here computes a number: the page reads the very same snapshot as
 * index.php (meteo_payload_get) and live.php, and the markup addresses its
 * fields with the same data-live hooks, so the two pages can never disagree.
 * The browser-side cards (sky, rain, PV forecast) run the same Open-Meteo
 * script as index.php, against the same element IDs.
 *
 * Unlike index.php it does not write icache.html.
 */

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

date_default_timezone_set('Europe/Rome');

require_once 'funzioni.php';
require_once 'connessione.php'; // Defines $link
require_once __DIR__ . '/instant_lib.php';
require_once __DIR__ . '/pv_learn_lib.php';

$p = meteo_payload_get($link instanceof mysqli ? $link : null);

if ($p === null) {
  http_response_code(503);
  exit('Dati non disponibili');
}

$emAvailable = !empty($p['emAvailable']);
$battAvailable = !empty($p['battAvailable']);
$rev = (int) ($p['rev'] ?? 0);
$casaHref = !empty($p['oraria']['casaShow']) ? '#oraria' : 'grafico.php?var=casa';

/** 20 px line icons in the Fluent System Icons manner (regular weight). */
const DB_ICONS = [
  'thermo' => '<path d="M10 3a2 2 0 0 0-2 2v6.3a3.5 3.5 0 1 0 4 0V5a2 2 0 0 0-2-2Z"/><path d="M10 9v4.5"/>',
  'sun' => '<circle cx="10" cy="10" r="3.2"/><path d="M10 2.5v1.5M10 16v1.5M2.5 10H4M16 10h1.5M4.7 4.7l1 1M14.3 14.3l1 1M4.7 15.3l1-1M14.3 5.7l1-1"/>',
  'home' => '<path d="M3.5 9 10 3.5 16.5 9"/><path d="M5 8v8.5h3.5V12h3v4.5H15V8"/>',
  'cloud' => '<path d="M6 15.5a3.5 3.5 0 0 1-.4-7A4.5 4.5 0 0 1 14.3 8a3.8 3.8 0 0 1 .2 7.5H6Z"/>',
  'rain' => '<path d="M6 12.5a3.5 3.5 0 0 1-.4-7A4.5 4.5 0 0 1 14.3 5a3.8 3.8 0 0 1 .2 7.5H6Z"/><path d="M7 15l-.8 2M10.5 15l-.8 2M14 15l-.8 2"/>',
  'gauge' => '<path d="M3.5 13.5a6.5 6.5 0 1 1 13 0"/><path d="M10 13.5 13 8.5"/><circle cx="10" cy="13.5" r="1"/>',
  'water' => '<path d="M2.5 8c1.3 0 1.9-1 3.1-1s1.9 1 3.1 1 1.9-1 3.1-1 1.9 1 3.1 1 1.9-1 2.6-1"/><path d="M2.5 12c1.3 0 1.9-1 3.1-1s1.9 1 3.1 1 1.9-1 3.1-1 1.9 1 3.1 1 1.9-1 2.6-1"/><path d="M2.5 16c1.3 0 1.9-1 3.1-1s1.9 1 3.1 1 1.9-1 3.1-1 1.9 1 3.1 1 1.9-1 2.6-1"/>',
  'panel' => '<path d="M4 6h12l1.5 8h-15L4 6Z"/><path d="M3.2 10h13.6M8 6l-.6 8M12 6l.6 8M10 14v3M7 17h6"/>',
  'plug' => '<path d="M7.5 3v3.5M12.5 3v3.5"/><path d="M5.5 6.5h9V9a4.5 4.5 0 0 1-9 0V6.5Z"/><path d="M10 13.5V17"/>',
  'grid' => '<path d="M10 2.5 6 17.5M10 2.5l4 15M5 7h10M6.3 11.5h7.4M3.5 17.5h13"/>',
  'arrowDown' => '<path d="M10 3.5v12M5.5 11l4.5 4.5 4.5-4.5"/>',
  'battery' => '<rect x="2.5" y="6" width="13" height="8" rx="1.5"/><path d="M17.5 8.5v3"/><path d="M9.5 7.5 7.5 10.3h2.5l-1.5 2.5"/>',
  'bolt' => '<path d="M11 2.5 4.5 11h4.5l-1 6.5L15.5 9H11l0-6.5Z"/>',
  'board' => '<rect x="3" y="3" width="14" height="14" rx="1.5"/><path d="M3 7.5h14M7.5 7.5V17"/>',
  'chart' => '<path d="M3.5 3.5v13h13"/><path d="M6.5 13l3-4 2.5 2.5 4-5.5"/>',
  'clock' => '<circle cx="10" cy="10" r="6.5"/><path d="M10 6.5V10l2.5 1.5"/>',
  'table' => '<rect x="3" y="3" width="14" height="14" rx="1.5"/><path d="M3 7.5h14M3 12h14M8 3v14"/>',
  'calendar' => '<rect x="3" y="4" width="14" height="13" rx="1.5"/><path d="M3 8h14M7 2.5v3M13 2.5v3"/>',
  'chevron' => '<path d="M8 5l5 5-5 5"/>',
  'moon' => '<path d="M15.5 12.6A6.5 6.5 0 0 1 7.4 4.5a6.5 6.5 0 1 0 8.1 8.1Z"/>',
  'auto' => '<circle cx="10" cy="10" r="6.5"/><path d="M10 3.5a6.5 6.5 0 0 1 0 13Z" fill="currentColor"/>',
  'open' => '<path d="M8 4H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1v-3"/><path d="M11 4h5v5M16 4l-7 7"/>',
];

function ico(string $name): string
{
  return '<svg class="fi" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.4"'
    . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . DB_ICONS[$name] . '</svg>';
}

/** Card header: tinted icon tile, title, optional subtitle and chevron. */
function cardHead(string $icon, string $tone, string $title, string $sub = '', bool $chev = true): string
{
  return '<header class="card-head"><span class="tile tone-' . $tone . '">' . ico($icon) . '</span>'
    . '<span class="head-text"><span class="card-title">' . $title . '</span>'
    . ($sub !== '' ? '<span class="card-sub">' . $sub . '</span>' : '') . '</span>'
    . ($chev ? '<span class="chev">' . ico('chevron') . '</span>' : '') . '</header>';
}
?>
<!doctype html>
<html lang="it">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="color-scheme" content="light dark">
  <meta name="theme-color" content="#f5f5f5" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#1f1f1f" media="(prefers-color-scheme: dark)">
  <title>Dashboard Cesana</title>
  <script>
    /* Theme before first paint: the saved choice (auto / light / dark, per
       browser), "auto" following the OS and its changes. */
    (function () {
      var root = document.documentElement;
      var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
      function saved() {
        try { return localStorage.getItem('dashTheme') || 'auto'; } catch (e) { return 'auto'; }
      }
      function paint(pref) {
        var dark = pref === 'dark' || (pref === 'auto' && mq && mq.matches);
        root.setAttribute('data-theme', dark ? 'dark' : 'light');
        root.setAttribute('data-theme-pref', pref);
        document.querySelectorAll('[data-theme-set]').forEach(function (b) {
          b.setAttribute('aria-pressed', b.getAttribute('data-theme-set') === pref ? 'true' : 'false');
        });
      }
      window.dashTheme = function (pref) {
        try { localStorage.setItem('dashTheme', pref); } catch (e) { }
        paint(pref);
      };
      window.dashThemeSync = function () { paint(saved()); };
      if (mq) {
        var onChange = function () { if (saved() === 'auto') paint('auto'); };
        if (mq.addEventListener) mq.addEventListener('change', onChange); else mq.addListener(onChange);
      }
      paint(saved());
    })();
  </script>
  <style>
    /* Fluent 2 tokens (web light / dark). The --accent-* and --text-* names
       are the ones the payload's colours already use, so the same strings
       ("var(--accent-red)") paint correctly here. */
    :root {
      --bg: #f5f5f5;
      --card: #ffffff;
      --card-hover: #fafafa;
      --subtle: #f5f5f5;
      --fg1: #242424;
      --fg2: #424242;
      --fg3: #616161;
      --fg4: #707070;
      --stroke1: #d1d1d1;
      --stroke2: #e0e0e0;
      --stroke3: #f0f0f0;
      --brand: #0f6cbd;
      --brand-hover: #115ea3;
      --brand-bg: #ebf3fc;
      --track: #ebebeb;
      --yest: #d1d1d1;
      --shadow2: 0 0 2px rgba(0, 0, 0, .12), 0 1px 2px rgba(0, 0, 0, .14);
      --shadow4: 0 0 2px rgba(0, 0, 0, .12), 0 2px 4px rgba(0, 0, 0, .14);
      --shadow8: 0 0 2px rgba(0, 0, 0, .12), 0 4px 8px rgba(0, 0, 0, .14);
      --pulse: rgba(15, 108, 189, .16);

      --accent-red: #d13438;
      --accent-orange: #e3620c;
      --accent-yellow: #c19c00;
      --accent-green: #107c10;
      --accent-blue: #0f6cbd;
      --accent-teal: #038387;
      --accent-purple: #8764b8;
      --accent-ice: #0099bc;
      --accent-dry: #8e562e;
      --text-main: var(--fg1);
      --text-muted: var(--fg3);
      --text-faint: var(--fg4);
      --line: var(--stroke2);

      --r-m: 4px;
      --r-l: 8px;
      --r-xl: 12px;
      --font: "Segoe UI Variable Text", "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, "Helvetica Neue", sans-serif;
      --font-display: "Segoe UI Variable Display", "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, "Helvetica Neue", sans-serif;
    }

    /* Dark tokens: data-theme is set before first paint by the script in
       <head>, from the saved choice (auto / light / dark) and the OS. */
    :root[data-theme="dark"] {
      color-scheme: dark;
        --bg: #1f1f1f;
        --card: #292929;
        --card-hover: #2e2e2e;
        --subtle: #333333;
        --fg1: #ffffff;
        --fg2: #d6d6d6;
        --fg3: #adadad;
        --fg4: #999999;
        --stroke1: #666666;
        --stroke2: #525252;
        --stroke3: #3d3d3d;
        --brand: #479ef5;
        --brand-hover: #62abf5;
        --brand-bg: #082338;
        --track: #3d3d3d;
        --yest: #5c5c5c;
        --shadow2: 0 0 2px rgba(0, 0, 0, .24), 0 1px 2px rgba(0, 0, 0, .28);
        --shadow4: 0 0 2px rgba(0, 0, 0, .24), 0 2px 4px rgba(0, 0, 0, .28);
        --shadow8: 0 0 2px rgba(0, 0, 0, .24), 0 4px 8px rgba(0, 0, 0, .28);
        --pulse: rgba(71, 158, 245, .22);

        --accent-red: #e37d80;
        --accent-orange: #f98845;
        --accent-yellow: #f2c661;
        --accent-green: #54b054;
        --accent-blue: #479ef5;
        --accent-teal: #4cc3c6;
        --accent-purple: #a083c9;
        --accent-ice: #4bb4d3;
        --accent-dry: #c58d5e;
    }

    :root[data-theme="light"] { color-scheme: light; }

    * { box-sizing: border-box; }

    html { -webkit-text-size-adjust: 100%; }

    body {
      margin: 0;
      background: var(--bg);
      color: var(--fg1);
      font-family: var(--font);
      font-size: 14px;
      line-height: 20px;
      -webkit-font-smoothing: antialiased;
    }

    a { color: inherit; text-decoration: none; }

    .fi { width: 20px; height: 20px; flex-shrink: 0; display: block; }

    /* ---------- App bar ---------- */
    .appbar {
      position: sticky;
      top: 0;
      z-index: 10;
      background: var(--card);
      box-shadow: var(--shadow2);
    }

    .appbar-inner {
      max-width: 1440px;
      margin: 0 auto;
      padding: 10px 24px;
      display: flex;
      align-items: center;
      gap: 16px;
      flex-wrap: wrap;
    }

    .brand { display: flex; align-items: center; gap: 10px; min-width: 0; }

    .brand-mark {
      width: 32px;
      height: 32px;
      border-radius: var(--r-l);
      background: var(--brand);
      color: #fff;
      display: grid;
      place-items: center;
    }

    .brand-name { font-size: 16px; line-height: 22px; font-weight: 600; white-space: nowrap; }

    .brand-sub { font-size: 12px; line-height: 16px; color: var(--fg3); white-space: nowrap; }

    .nav { display: flex; gap: 4px; margin-left: 8px; flex-wrap: wrap; }

    .nav a {
      padding: 5px 10px;
      border-radius: var(--r-m);
      color: var(--fg2);
      font-weight: 400;
      white-space: nowrap;
    }

    .nav a:hover { background: var(--subtle); color: var(--fg1); }

    .nav a.active { color: var(--brand); font-weight: 600; background: var(--brand-bg); }

    .live {
      margin-left: auto;
      display: flex;
      align-items: center;
      gap: 12px;
      font-size: 12px;
      line-height: 16px;
      color: var(--fg3);
      font-variant-numeric: tabular-nums;
    }

    .live b { color: var(--fg1); font-weight: 600; }

    /* Theme switch: Fluent-style segmented buttons. */
    .theme-switch {
      display: inline-flex;
      border: 1px solid var(--stroke1);
      border-radius: var(--r-m);
      overflow: hidden;
    }

    .theme-switch button {
      appearance: none;
      border: 0;
      background: none;
      color: var(--fg2);
      padding: 4px 8px;
      cursor: pointer;
      display: grid;
      place-items: center;
    }

    .theme-switch button + button { border-left: 1px solid var(--stroke1); }

    .theme-switch button:hover { background: var(--subtle); color: var(--fg1); }

    .theme-switch button[aria-pressed="true"] { background: var(--brand-bg); color: var(--brand); }

    .theme-switch button:focus-visible { outline: 2px solid var(--fg1); outline-offset: -2px; }

    .theme-switch .fi { width: 16px; height: 16px; }

    .live-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 2px 8px;
      border-radius: 999px;
      background: color-mix(in srgb, var(--accent-green) 12%, transparent);
      color: var(--accent-green);
      font-weight: 600;
    }

    .live-badge::before {
      content: "";
      width: 6px;
      height: 6px;
      border-radius: 50%;
      background: currentColor;
    }

    .live-badge.stale {
      background: color-mix(in srgb, var(--accent-red) 12%, transparent);
      color: var(--accent-red);
    }

    /* ---------- Layout ---------- */
    main { max-width: 1440px; margin: 0 auto; padding: 20px 24px 40px; }

    .section-title {
      display: flex;
      align-items: baseline;
      gap: 8px;
      margin: 28px 0 12px;
      font-family: var(--font-display);
      font-size: 20px;
      line-height: 28px;
      font-weight: 600;
    }

    .section-title small { font-family: var(--font); font-size: 12px; font-weight: 400; color: var(--fg3); }

    .grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(290px, 1fr));
      gap: 16px;
      /* Every card in a row as tall as the tallest one: no steps on a wide
         monitor. The card is a column and its field list sits at the
         bottom, so the Min / Max rows line up across the row too. */
      align-items: stretch;
    }

    .grid > .card { display: flex; flex-direction: column; }

    .grid > .card > .props { margin-top: auto; }

    .grid > .card > :not(.props):has(+ .props) { margin-bottom: 14px; }

    .wide { grid-column: 1 / -1; }

    .span2 { grid-column: span 2; }

    @media (max-width: 640px) {
      .span2 { grid-column: auto; }
    }

    /* ---------- KPI strip ---------- */
    .kpis {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
      gap: 1px;
      background: var(--stroke2);
      border-radius: var(--r-xl);
      overflow: hidden;
      box-shadow: var(--shadow4);
    }

    .kpi { background: var(--card); padding: 14px 18px; display: block; transition: background .1s; }

    .kpi:hover { background: var(--card-hover); }

    .kpi-label { font-size: 12px; line-height: 16px; color: var(--fg3); display: flex; align-items: center; gap: 6px; }

    .kpi-label .fi { width: 16px; height: 16px; }

    .kpi-value {
      font-family: var(--font-display);
      font-size: 28px;
      line-height: 36px;
      font-weight: 600;
      font-variant-numeric: tabular-nums;
      white-space: nowrap;
    }

    .kpi-value .unit { font-size: 14px; font-weight: 400; color: var(--fg3); margin-left: 3px; }

    .kpi-note { font-size: 12px; line-height: 16px; font-weight: 600; }

    /* ---------- Cards ---------- */
    .card {
      display: block;
      background: var(--card);
      border-radius: var(--r-xl);
      box-shadow: var(--shadow4);
      padding: 16px;
      min-width: 0;
      transition: box-shadow .15s, background .15s;
    }

    a.card:hover { box-shadow: var(--shadow8); background: var(--card-hover); }

    a.card:focus-visible, .kpi:focus-visible, .nav a:focus-visible, .tab:focus-visible {
      outline: 2px solid var(--fg1);
      outline-offset: 2px;
    }

    .card-head { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }

    .tile {
      width: 36px;
      height: 36px;
      border-radius: var(--r-l);
      display: grid;
      place-items: center;
      flex-shrink: 0;
      color: var(--tone);
      background: color-mix(in srgb, var(--tone) 12%, transparent);
      font-size: 20px;
      line-height: 1;
    }

    .tone-red { --tone: var(--accent-red); }
    .tone-orange { --tone: var(--accent-orange); }
    .tone-yellow { --tone: var(--accent-yellow); }
    .tone-green { --tone: var(--accent-green); }
    .tone-blue { --tone: var(--accent-blue); }
    .tone-teal { --tone: var(--accent-teal); }
    .tone-purple { --tone: var(--accent-purple); }
    .tone-ice { --tone: var(--accent-ice); }
    .tone-grey { --tone: var(--fg3); }

    .head-text { display: flex; flex-direction: column; min-width: 0; flex: 1; }

    .card-title { font-size: 14px; line-height: 20px; font-weight: 600; }

    .card-sub { font-size: 12px; line-height: 16px; color: var(--fg3); }

    .chev { color: var(--fg4); opacity: 0; transition: opacity .15s, transform .15s; }

    .chev .fi { width: 16px; height: 16px; }

    a.card:hover .chev { opacity: 1; transform: translateX(2px); }

    .badge {
      display: none;
      align-items: center;
      gap: 4px;
      padding: 0 8px;
      height: 20px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 600;
      white-space: nowrap;
    }

    .freezing .badge-freeze,
    .night-mode .badge-night { display: inline-flex; }

    .badge-freeze { color: var(--accent-ice); background: color-mix(in srgb, var(--accent-ice) 14%, transparent); }

    .badge-night { color: var(--fg2); background: var(--subtle); }

    .metric {
      display: flex;
      align-items: baseline;
      gap: 4px;
      font-family: var(--font-display);
      font-size: 32px;
      line-height: 40px;
      font-weight: 600;
      font-variant-numeric: tabular-nums;
      flex-wrap: wrap;
    }

    .metric .unit { font-family: var(--font); font-size: 16px; line-height: 22px; font-weight: 400; color: var(--fg3); }

    .metric .sep { color: var(--stroke1); font-weight: 300; margin: 0 6px; }

    .status { margin-top: 4px; font-size: 12px; line-height: 16px; font-weight: 600; }

    .note { margin-top: 4px; font-size: 12px; line-height: 16px; color: var(--fg3); }

    .note-strong { margin-top: 4px; font-size: 12px; line-height: 16px; font-weight: 600; }

    /* Property list: label above, value below, as Fluent's "field" layout. */
    .props {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(84px, 1fr));
      gap: 10px 12px;
      margin: 14px 0 0;
      padding-top: 12px;
      border-top: 1px solid var(--stroke3);
    }

    .props > div { min-width: 0; }

    .props dt { font-size: 12px; line-height: 16px; color: var(--fg3); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    .props dd {
      margin: 2px 0 0;
      font-size: 14px;
      line-height: 20px;
      font-weight: 600;
      font-variant-numeric: tabular-nums;
    }

    .props dd small { font-weight: 400; color: var(--fg3); }

    .val-min { color: var(--accent-blue); }
    .val-max { color: var(--accent-red); }
    .trend-up { color: var(--accent-red); }
    .trend-down { color: var(--accent-blue); }
    .trend-neutral { color: var(--fg3); }

    /* Payload trend fragments come with display:block and their own weight. */
    .props dd [class^="trend-"] { display: inline !important; font-weight: 600 !important; }

    /* Segmented bar: parts of one number (house sources, battery flow). */
    .mix-bar {
      display: flex;
      height: 8px;
      border-radius: 4px;
      overflow: hidden;
      background: var(--track);
      margin-top: 12px;
      gap: 2px;
    }

    .mix-seg { height: 100%; transition: width .4s ease; }

    .mix-seg:first-child { border-radius: 4px 0 0 4px; }

    .mix-legend {
      display: flex;
      flex-wrap: wrap;
      gap: 4px 14px;
      margin-top: 8px;
      font-size: 12px;
      line-height: 16px;
      color: var(--fg2);
    }

    .mix-legend > span { display: inline-flex; align-items: center; gap: 6px; }

    .dot { width: 8px; height: 8px; border-radius: 2px; flex-shrink: 0; }

    .progress {
      height: 8px;
      border-radius: 4px;
      background: var(--track);
      overflow: hidden;
      margin-top: 10px;
    }

    .progress > div { height: 100%; border-radius: 4px; transition: width .4s ease, background .4s; }

    /* Last ten readings (PV, house) from the payload. */
    .eff-bars {
      display: flex;
      align-items: flex-end;
      gap: 3px;
      height: 36px;
      margin-top: 10px;
      border-bottom: 1px solid var(--stroke2);
    }

    .eff-bar { flex: 1; border-radius: 2px 2px 0 0; min-height: 2px; }

    /* Carichi consigliati. */
    .load-list { margin-top: 10px; display: grid; gap: 2px; }

    .load-row { display: flex; align-items: center; gap: 10px; padding: 3px 0; font-weight: 600; }

    .load-dot { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }

    .load-best {
      margin-top: 12px;
      padding: 10px 12px;
      border-radius: var(--r-l);
      background: var(--subtle);
      font-size: 12px;
      line-height: 18px;
      color: var(--fg3);
    }

    .load-best-head { font-weight: 600; color: var(--fg2); margin-bottom: 2px; }

    .load-best-row { display: flex; justify-content: space-between; gap: 8px; }

    .load-best-row b { color: var(--fg1); font-weight: 600; text-align: right; }

    /* Rain. */
    .rain-row { display: grid; grid-template-columns: repeat(6, 1fr); gap: 4px; margin-top: 14px; }

    .rain-item {
      display: flex;
      flex-direction: column;
      align-items: center;
      padding: 6px 2px;
      border-radius: var(--r-m);
      background: var(--subtle);
      font-variant-numeric: tabular-nums;
    }

    .rain-when { font-size: 11px; line-height: 14px; color: var(--fg3); }

    .rain-mm { font-size: 14px; line-height: 20px; font-weight: 600; }

    .rain-prob { font-size: 11px; line-height: 14px; color: var(--fg4); min-height: 14px; }

    .rain-chart { margin-top: 6px; }

    .rain-bars { display: flex; align-items: flex-end; gap: 3px; height: 56px; border-bottom: 1px solid var(--stroke2); }

    .rain-bar { flex: 1; min-width: 0; border-radius: 2px 2px 0 0; background: var(--accent-blue); }

    .rain-hours { display: flex; gap: 3px; margin-top: 3px; }

    .rain-hours span { flex: 1; min-width: 0; text-align: center; font-size: 10px; color: var(--fg4); font-variant-numeric: tabular-nums; }

    .rain-chart-caption { font-size: 12px; line-height: 16px; color: var(--fg3); margin-top: 6px; }

    /* PV week. */
    .fc-rows { display: grid; gap: 6px; font-size: 12px; color: var(--fg3); font-variant-numeric: tabular-nums; }

    .fc-row { display: grid; grid-template-columns: 4em 1fr 3em; align-items: center; gap: 8px; }

    .fc-row.fc-today { font-weight: 600; color: var(--fg1); }

    .fc-day { white-space: nowrap; }

    .fc-track { height: 10px; display: flex; gap: 2px; background: var(--track); border-radius: 3px; overflow: hidden; }

    .fc-bar { background: var(--accent-yellow); }

    .fc-bar-rest { opacity: .45; }

    .fc-val { text-align: right; color: var(--fg1); font-weight: 600; }

    /* Diagnostic key/value tables (Quadro, Venus E). */
    .kv-group {
      margin: 14px 0 4px;
      font-size: 12px;
      line-height: 16px;
      font-weight: 600;
      color: var(--fg3);
    }

    .kv-group:first-of-type, .kv-block > .kv-group:first-child { margin-top: 0; }

    .kv-block + .kv-block { margin-top: 0; }

    .kv { display: grid; grid-template-columns: 1fr auto; font-size: 13px; line-height: 20px; }

    .kv > span { padding: 4px 0; border-bottom: 1px solid var(--stroke3); }

    .kv .v { text-align: right; font-weight: 600; font-variant-numeric: tabular-nums; }

    .kv .dir { font-weight: 400; color: var(--fg3); }

    .kv-cols { columns: 2 260px; column-gap: 32px; }

    .kv-cols > .kv-block { break-inside: avoid; }

    /* Efficiency per power class. */
    .curve-chart {
      display: flex;
      align-items: flex-end;
      gap: 3px;
      height: 150px;
      border-bottom: 1px solid var(--stroke2);
    }

    .curve-col {
      flex: 1;
      height: 100%;
      padding-top: 14px;
      display: flex;
      flex-direction: column;
      justify-content: flex-end;
      align-items: center;
    }

    .curve-val {
      font-size: 10px;
      color: var(--fg3);
      line-height: 12px;
      height: 12px;
      margin-bottom: -12px;
      transform: translateY(-13px);
      flex-shrink: 0;
      font-variant-numeric: tabular-nums;
    }

    .curve-bar { flex-shrink: 0; width: 100%; border-radius: 2px 2px 0 0; background: var(--accent-orange); }

    .curve-bar.empty { height: 2px; background: var(--fg4); opacity: .3; }

    .curve-axis { position: relative; height: 16px; font-size: 10px; color: var(--fg3); margin-top: 2px; }

    .curve-axis span { position: absolute; transform: translateX(-50%); }

    .curve-axis span:first-child { transform: none; }

    .curve-axis span:last-child { transform: translateX(-100%); }

    /* Data tables (statistics). */
    .dtable { width: 100%; border-collapse: collapse; font-size: 13px; line-height: 18px; font-variant-numeric: tabular-nums; }

    .dtable th {
      text-align: right;
      font-size: 12px;
      font-weight: 600;
      color: var(--fg3);
      padding: 6px 8px;
      border-bottom: 1px solid var(--stroke2);
      white-space: nowrap;
    }

    .dtable th:first-child, .dtable td:first-child { text-align: left; padding-left: 0; }

    .dtable td { text-align: right; padding: 8px; border-bottom: 1px solid var(--stroke3); font-weight: 600; white-space: nowrap; }

    .dtable td:first-child { font-weight: 400; color: var(--fg2); }

    .dtable td small { display: block; font-weight: 400; color: var(--fg3); font-size: 12px; }

    .dtable tr:first-child td { background: transparent; }

    .table-scroll { overflow-x: auto; margin: 0 -2px; }

    /* ---------- Hourly energy ---------- */
    .tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--stroke2); margin: -4px 0 14px; overflow-x: auto; }

    .tab {
      appearance: none;
      border: 0;
      background: none;
      font: inherit;
      color: var(--fg2);
      padding: 10px 12px;
      cursor: pointer;
      position: relative;
      white-space: nowrap;
      border-radius: var(--r-m) var(--r-m) 0 0;
    }

    .tab:hover { color: var(--fg1); background: var(--subtle); }

    .tab[aria-selected="true"] { color: var(--fg1); font-weight: 600; }

    .tab[aria-selected="true"]::after {
      content: "";
      position: absolute;
      left: 12px;
      right: 12px;
      bottom: -1px;
      height: 3px;
      border-radius: 2px;
      background: var(--brand);
    }

    .tab-panel[hidden] { display: none !important; }

    .hourly-chart { width: 100%; height: 230px; display: block; }

    .chart text { fill: var(--fg3); font-size: 11px; font-family: var(--font); font-variant-numeric: tabular-nums; }

    .hourly-legend {
      display: flex;
      flex-wrap: wrap;
      gap: 6px 18px;
      margin-top: 8px;
      font-size: 12px;
      color: var(--fg2);
    }

    .hourly-legend > span { display: inline-flex; align-items: center; gap: 6px; }

    .hourly-legend b { font-weight: 600; color: var(--fg1); font-variant-numeric: tabular-nums; }

    .dash { width: 16px; height: 0; border-top: 2px dashed #f97316; }

    .totals-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
      gap: 12px 24px;
      margin-top: 18px;
      padding-top: 14px;
      border-top: 1px solid var(--stroke3);
    }

    .totals-title { font-size: 12px; font-weight: 600; color: var(--fg3); margin-bottom: 2px; }

    .hourly-totals { width: 100%; display: block; }

    .foot-note { margin-top: 12px; font-size: 12px; color: var(--fg3); }

    .link-btn {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      margin-top: 12px;
      padding: 5px 12px;
      border: 1px solid var(--stroke1);
      border-radius: var(--r-m);
      font-weight: 600;
      color: var(--fg1);
      background: var(--card);
    }

    .link-btn:hover { background: var(--subtle); }

    .link-btn .fi { width: 16px; height: 16px; }

    footer { max-width: 1440px; margin: 0 auto; padding: 0 24px 32px; font-size: 12px; color: var(--fg4); }

    /* A value just patched in by the poller. */
    .pulse { animation: pulse 1.2s ease-out; border-radius: 3px; }

    @keyframes pulse {
      0% { background: var(--pulse); }
      100% { background: transparent; }
    }

    @media (prefers-reduced-motion: reduce) {
      .pulse { animation: none; }
      .mix-seg, .progress > div { transition: none; }
    }

    @media (max-width: 640px) {
      .appbar-inner { padding: 8px 16px; gap: 8px; }
      .nav { order: 3; margin-left: -10px; width: 100%; overflow-x: auto; flex-wrap: nowrap; }
      .live { margin-left: auto; }
      main { padding: 12px 16px 32px; }
      footer { padding: 0 16px 24px; }
      .section-title { margin-top: 22px; }
      .kpi { padding: 12px 14px; }
      .kpi-value { font-size: 22px; line-height: 28px; }
      .metric { font-size: 28px; line-height: 36px; }
      .hourly-chart { height: 190px; }
    }
  </style>
</head>

<body>
  <div class="appbar">
    <div class="appbar-inner">
      <div class="brand">
        <span class="brand-mark"><?php echo ico('sun'); ?></span>
        <span>
          <div class="brand-name">Stazione Meteo Cesana</div>
          <div class="brand-sub">Lentiai (BL) &middot; 264 m slm</div>
        </span>
      </div>
      <nav class="nav" aria-label="Pagine">
        <a class="active" href="dashboard.php" aria-current="page">Dashboard</a>
        <a href="previsioni.php">Previsioni</a>
        <a href="grafico.php?var=temperatura">Grafici</a>
        <a href="energia_giorni.php">Energia</a>
        <a href="fulldata.php">Vista classica</a>
      </nav>
      <!-- Two clocks: the reading's (server, in the payload) and the last
           answer from live.php (this browser's own clock). -->
      <div class="live">
        <span>Dato <b data-live="headerTime"><?php echo $p['headerTime']; ?></b></span>
        <span class="live-badge" id="live-badge">Aggiornato <span id="live-updated">&mdash;</span></span>
        <span class="theme-switch" role="group" aria-label="Tema">
          <button type="button" data-theme-set="auto" title="Tema automatico (sistema)" aria-label="Automatico"
            onclick="dashTheme('auto')"><?php echo ico('auto'); ?></button>
          <button type="button" data-theme-set="light" title="Tema chiaro" aria-label="Chiaro"
            onclick="dashTheme('light')"><?php echo ico('sun'); ?></button>
          <button type="button" data-theme-set="dark" title="Tema scuro" aria-label="Scuro"
            onclick="dashTheme('dark')"><?php echo ico('moon'); ?></button>
        </span>
      </div>
    </div>
  </div>

  <main>
    <!-- ================= Sintesi ================= -->
    <div class="kpis" style="margin-top:4px;">
      <a class="kpi" href="grafico.php?var=tombra">
        <div class="kpi-label"><?php echo ico('thermo'); ?>Ombra</div>
        <div class="kpi-value"><span data-live="tempOmbra.val"></span><span class="unit">°C</span></div>
        <div class="kpi-note" style="color:var(--fg3); font-weight:400;">Umidità <span data-live="humi.val"></span>%</div>
      </a>
      <a class="kpi" href="grafico.php?var=press">
        <div class="kpi-label"><?php echo ico('gauge'); ?>Pressione</div>
        <div class="kpi-value"><span data-live="pres.val"></span><span class="unit">hPa</span></div>
        <div class="kpi-note" data-live="pres.text" data-live-color="pres.color"></div>
      </a>
      <?php if ($emAvailable): ?>
        <a class="kpi" href="grafico.php?var=pvPower" data-live-href="pv.link">
          <div class="kpi-label"><?php echo ico('panel'); ?>Fotovoltaico</div>
          <div class="kpi-value"><span data-live="pv.val"></span><span class="unit">W</span></div>
          <div class="kpi-note" style="color:var(--fg3); font-weight:400;">Picco 24h <span data-live="pv.peak"></span></div>
        </a>
        <a class="kpi" href="<?php echo $casaHref; ?>">
          <div class="kpi-label"><?php echo ico('home'); ?>Consumo casa</div>
          <div class="kpi-value"><span data-live="casa.val"></span><span class="unit">W</span></div>
          <div class="kpi-note" style="color:var(--accent-purple);" data-live="casa.share" data-live-show="casa.shareShow"></div>
        </a>
        <a class="kpi" href="grafico.php?var=gridPower">
          <div class="kpi-label"><?php echo ico('grid'); ?>Rete</div>
          <div class="kpi-value"><span data-live="grid.val"></span><span class="unit">W</span></div>
          <div class="kpi-note" data-live-html="grid.flow" data-live-color="grid.flowColor"></div>
        </a>
      <?php endif; ?>
      <?php if ($battAvailable): ?>
        <a class="kpi" href="grafico.php?var=battSoc">
          <div class="kpi-label"><?php echo ico('battery'); ?>Batteria</div>
          <div class="kpi-value"><span data-live="batteria.val"></span><span class="unit">%</span></div>
          <div class="kpi-note" data-live-html="batteria.flow" data-live-color="batteria.flowColor"></div>
        </a>
      <?php endif; ?>
    </div>

    <!-- ================= Meteo ================= -->
    <h2 class="section-title">Meteo <small>sensori della stazione e modello Open-Meteo</small></h2>
    <div class="grid">
      <?php foreach ([
        ['tempSole', 'Temperatura sole', 'grafico.php?var=temperatura', 'orange'],
        ['tempOmbra', 'Temperatura ombra', 'grafico.php?var=tombra', 'blue'],
        ['tempInterno', 'Temperatura interno', 'grafico.php?var=tMobile', 'red'],
      ] as [$tk, $tl, $th, $tt]): ?>
        <a class="card" href="<?php echo $th; ?>" data-card="<?php echo $tk; ?>">
          <?php echo cardHead('thermo', $tt, $tl . ' <span class="badge badge-freeze">&#10052; Gelo</span>'); ?>
          <div class="metric"><span data-live="<?php echo $tk; ?>.val"></span><span class="unit">°C</span></div>
          <dl class="props">
            <div><dt>Min 24h</dt><dd class="val-min" data-live="<?php echo $tk; ?>.min" data-suffix="°"></dd></div>
            <div><dt>Trend</dt><dd data-live-html="<?php echo $tk; ?>.trend"></dd></div>
            <div><dt>Max 24h</dt><dd class="val-max" data-live="<?php echo $tk; ?>.max" data-suffix="°"></dd></div>
          </dl>
        </a>
      <?php endforeach; ?>

      <!-- Cielo: Open-Meteo `current`, filled in by the nowcast script. -->
      <a class="card" href="previsioni.php" data-card="sky">
        <header class="card-head"><span class="tile tone-blue" id="sky-icon">&#9729;&#65039;</span>
          <span class="head-text"><span class="card-title">Cielo</span><span class="card-sub" id="sky-sub">Caricamento&hellip;</span></span>
          <span class="chev"><?php echo ico('chevron'); ?></span></header>
        <div class="metric" style="font-size:24px; line-height:32px;" id="sky-text">&mdash;</div>
        <div class="note" id="sky-layers"></div>
        <dl class="props">
          <div><dt>Nuvole</dt><dd id="sky-cloud">&mdash;</dd></div>
          <div><dt>Prossime 12h</dt><dd id="sky-cloud12">&mdash;</dd></div>
          <div><dt>Visibilità</dt><dd id="sky-vis">&mdash;</dd></div>
          <div><dt>Sole ora</dt><dd id="sky-irr">&mdash;</dd></div>
          <div><dt id="sky-irr-peak-label">Picco</dt><dd id="sky-irr-peak">&mdash;</dd></div>
          <div><dt id="sky-pv-label">FV previsto</dt><dd id="sky-pv">&mdash;</dd></div>
        </dl>
        <div class="note" id="sky-pr"></div>
      </a>

      <!-- Pioggia: Open-Meteo 15' buckets, or 12 hourly bars while it rains. -->
      <a class="card span2" href="previsioni.php" data-card="rain">
        <?php echo cardHead('rain', 'blue', 'Pioggia prevista', 'Prossimi 90 minuti'); ?>
        <div class="metric" id="rain-value"><span id="rain-total">&mdash;</span><span class="unit">mm / 90'</span></div>
        <div id="rain-chart" class="rain-chart" style="display:none;">
          <div class="rain-bars" id="rain-bars"></div>
          <div class="rain-hours" id="rain-hours"></div>
          <div class="rain-chart-caption" id="rain-chart-caption"></div>
        </div>
        <div class="status" id="rain-summary">Caricamento&hellip;</div>
        <div class="note" id="rain-next" style="display:none;">&#128337; <span id="rain-next-text"></span></div>
        <div class="rain-row" id="rain-row">
          <?php for ($i = 0; $i < 6; $i++): ?>
            <div class="rain-item"><span class="rain-when" data-rain-when="<?php echo $i; ?>">&nbsp;</span><span class="rain-mm"
                data-rain="<?php echo $i; ?>">&mdash;</span><span class="rain-prob" data-rain-prob="<?php echo $i; ?>"></span></div>
          <?php endfor; ?>
        </div>
      </a>

      <!-- Pressione e umidità; the humidity row opens its own chart. -->
      <a class="card" href="grafico.php?var=press" data-card="pres">
        <header class="card-head"><span class="tile tone-purple" id="pres-icon">&#9925;</span>
          <span class="head-text"><span class="card-title">Pressione &middot; Umidità</span>
            <span class="card-sub">Previsione dalla tendenza barometrica</span></span>
          <span class="chev"><?php echo ico('chevron'); ?></span></header>
        <div class="metric"><span data-live="pres.val"></span><span class="unit">hPa</span><span class="sep">|</span><span
            data-live="humi.val"></span><span class="unit">%</span></div>
        <div class="status" data-live="pres.text" data-live-color="pres.color"></div>
        <div class="note" data-live-show="pres.timing">&#128337; <span data-live="pres.timing"></span></div>
        <div class="note-strong" style="color:var(--accent-ice);" data-live-show="pres.ice">&#10052; Rischio gelo</div>
        <dl class="props">
          <div><dt>Livello mare</dt><dd data-live="pres.mslp"></dd></div>
          <div><dt>Trend 3h</dt><dd data-live="pres.trendText" data-live-trendclass="pres.trendClass"></dd></div>
          <div onclick="event.preventDefault(); event.stopPropagation(); location.href='grafico.php?var=hombra';"
            title="Umidità (ombra): tocca per il grafico" style="cursor:pointer;"><dt>Umidità 24h</dt><dd data-live="humi.range"></dd></div>
        </dl>
      </a>

      <a class="card" href="grafico.php?var=portata" data-card="piave">
        <?php echo cardHead('water', 'blue', 'Fiume Piave', 'Portata'); ?>
        <div class="metric"><span data-live="piave.val"></span><span class="unit">m³/s</span>
          <span class="trend-up" data-live-show="piave.rising" style="font-size:16px;" title="In crescita">&#9650;</span></div>
        <div class="status" data-live="piave.statusText" data-live-color="piave.statusColor"></div>
        <dl class="props">
          <div><dt>Trend orario</dt><dd data-live-html="piave.trend"></dd></div>
        </dl>
      </a>
    </div>

    <?php if ($emAvailable): ?>
      <!-- ================= Energia ================= -->
      <h2 class="section-title">Energia <small>Shelly Pro EM-50 sul quadro principale</small></h2>
      <div class="grid">
        <a class="card" href="<?php echo $p['pv']['link']; ?>" data-live-href="pv.link" data-card="pv">
          <?php echo cardHead('panel', 'yellow', 'Produzione fotovoltaico <span class="badge badge-night">&#127769; Notte</span>', '3 kWp &middot; 28° &middot; 30° est'); ?>
          <div class="metric"><span data-live="pv.val"></span><span class="unit">W</span></div>
          <div class="eff-bars" data-live-html="pv.bars"></div>
          <div class="note">Ultime 10 letture &middot; max <span data-live="pv.barsMax"></span></div>
          <div class="note-strong" data-live-show="pv.skyText" data-live-color="pv.skyColor">&#9728; <span data-live="pv.skyText"></span></div>
          <dl class="props">
            <div><dt>Picco 24h</dt><dd data-live="pv.peak"></dd></div>
            <div><dt>Ieri stessa ora</dt><dd data-live="pv.yesterday"></dd></div>
            <div><dt>Teorica sereno</dt><dd style="color:#f97316;" data-live="pv.teo"></dd></div>
            <div><dt>Resa</dt><dd data-live="pv.resa"></dd></div>
          </dl>
        </a>

        <a class="card" href="previsioni.php" data-card="pvWeek">
          <?php echo cardHead('calendar', 'yellow', 'FV previsto 7 giorni', 'kWh per giornata'); ?>
          <div class="fc-rows" id="pv-week"></div>
          <div class="rain-chart-caption" id="pv-week-caption">Caricamento&hellip;</div>
        </a>

        <?php if ($battAvailable): ?>
          <a class="card" href="<?php echo $p['pv']['link']; ?>" data-live-href="pv.link" data-card="carichi">
            <?php echo cardHead('plug', 'green', 'Carichi consigliati'); ?>
            <div class="metric" style="font-size:24px; line-height:32px;" data-live="carichi.state" data-live-color="carichi.stateColor"></div>
            <div class="note" data-live="carichi.why"></div>
            <div class="load-list" data-live-html="carichi.list"></div>
            <div id="carichi-best" class="load-best" style="display:none;"></div>
            <div class="mix-legend">
              <span><i class="dot" style="background:var(--accent-green);"></i>FV + batteria</span>
              <span><i class="dot" style="background:var(--accent-yellow);"></i>Poco FV</span>
              <span><i class="dot" style="background:var(--accent-red);"></i>Niente avanzo</span>
              <span><i class="dot" style="background:var(--fg3);"></i>Batteria bassa</span>
            </div>
            <dl class="props">
              <div><dt data-live="carichi.surplusLabel"></dt><dd data-live="carichi.surplus"></dd></div>
              <div><dt>Batteria</dt><dd data-live="carichi.residuo"></dd></div>
            </dl>
          </a>
        <?php endif; ?>

        <a class="card" href="<?php echo $casaHref; ?>" data-card="casa">
          <?php echo cardHead('home', 'purple', 'Consumo casa'); ?>
          <div class="metric"><span data-live="casa.val"></span><span class="unit">W</span></div>
          <div class="eff-bars" data-live-html="casa.bars"></div>
          <div class="note">Ultime 10 letture &middot; max <span data-live="casa.barsMax"></span></div>
          <div class="note-strong" style="color:var(--accent-purple);" data-live-show="casa.shareShow" data-live="casa.share"></div>
          <div data-live-show="casa.mix.show">
            <div class="mix-bar">
              <div class="mix-seg" title="Fotovoltaico" data-live-width="casa.mix.pv" style="background:var(--accent-green);"></div>
              <div class="mix-seg" title="Batteria" data-live-width="casa.mix.batt" style="background:var(--accent-yellow);"></div>
              <div class="mix-seg" title="Rete" data-live-width="casa.mix.grid" style="background:var(--accent-red);"></div>
            </div>
            <div class="mix-legend">
              <span><i class="dot" style="background:var(--accent-green);"></i>FV <b data-live="casa.mix.pvW"></b></span>
              <span><i class="dot" style="background:var(--accent-yellow);"></i>Batteria <b data-live="casa.mix.battW"></b></span>
              <span><i class="dot" style="background:var(--accent-red);"></i>Rete <b data-live="casa.mix.gridW"></b></span>
            </div>
          </div>
          <dl class="props">
            <div><dt>Picco 24h</dt><dd data-live="casa.peak"></dd></div>
            <div><dt>Dispersione</dt><dd data-live="casa.loss"></dd></div>
          </dl>
        </a>

        <?php if ($battAvailable): ?>
          <!-- Only while the battery charges: kept in the DOM, shown by the poller. -->
          <a class="card" href="grafico.php?var=casaBatt" data-card="casaBatt" data-live-show="casaBatt.charging">
            <?php echo cardHead('home', 'teal', 'Casa + batteria', 'Mentre il pacco carica'); ?>
            <div class="metric"><span data-live="casaBatt.val"></span><span class="unit">W</span></div>
            <div class="status" data-live="casaBatt.breakdown" data-live-color="casaBatt.breakdownColor"></div>
            <div data-live-show="casaBatt.mix.show">
              <div class="mix-bar">
                <div class="mix-seg" title="Casa" data-live-width="casaBatt.mix.casa" style="background:var(--accent-purple);"></div>
                <div class="mix-seg" title="Batteria" data-live-width="casaBatt.mix.batt" style="background:var(--accent-teal);"></div>
              </div>
              <div class="mix-legend">
                <span><i class="dot" style="background:var(--accent-purple);"></i>Casa <b data-live="casaBatt.mix.casaW"></b></span>
                <span><i class="dot" style="background:var(--accent-teal);"></i>Batteria <b data-live="casaBatt.mix.battW"></b></span>
              </div>
            </div>
            <dl class="props">
              <div><dt>Picco 24h</dt><dd data-live="casaBatt.peak"></dd></div>
            </dl>
          </a>
        <?php endif; ?>

        <a class="card" href="grafico.php?var=gridPower" data-card="grid">
          <?php echo cardHead('grid', 'blue', 'Scambio rete', '&gt; 0 prelievo &middot; &lt; 0 immissione'); ?>
          <div class="metric"><span data-live="grid.val"></span><span class="unit">W</span></div>
          <div class="status" data-live-html="grid.flow" data-live-color="grid.flowColor"></div>
          <dl class="props">
            <div><dt>Max prelievo</dt><dd class="val-max" data-live="grid.maxIn"></dd></div>
            <div><dt>Max immissione</dt><dd class="val-min" data-live="grid.maxOut"></dd></div>
          </dl>
        </a>

        <a class="card" href="grafico.php?var=prelievo" data-card="prelievo">
          <?php echo cardHead('arrowDown', 'red', 'Prelievo rete'); ?>
          <div class="metric"><span data-live="prelievo.val"></span><span class="unit">W</span></div>
          <div class="status" data-live-html="prelievo.stateText" data-live-color="prelievo.stateColor"></div>
          <dl class="props">
            <div><dt>Quota consumo</dt><dd data-live-show="prelievo.shareShow" data-live="prelievo.share"></dd></div>
            <div><dt>Max 24h</dt><dd class="val-max" data-live="prelievo.max"></dd></div>
          </dl>
        </a>

        <?php if (!empty($p['quadro']['show'])): ?>
          <div class="card span2" data-card="quadro">
            <?php echo cardHead('board', 'grey', 'Quadro principale', 'Letture dei due TA del contatore', false); ?>
            <div class="kv-cols">
              <div class="kv-block">
                <div class="kv-group">Scambio rete</div>
                <div class="kv">
                  <span>Corrente</span><span class="v"><span data-live="quadro.iGrid"></span> <span class="dir" data-live="quadro.dirGrid"></span></span>
                  <span>Potenza attiva</span><span class="v" data-live="quadro.wGrid"></span>
                  <span>Fattore di potenza</span><span class="v" data-live="quadro.pfGrid"></span>
                  <span>Tensione</span><span class="v" data-live="quadro.vGrid"></span>
                </div>
                <div class="kv-group">Linea</div>
                <div class="kv">
                  <span>Tensione</span><span class="v" data-live="quadro.vLine"></span>
                  <span>Frequenza</span><span class="v" data-live="quadro.hz"></span>
                </div>
              </div>
              <div class="kv-block">
                <div class="kv-group">Fotovoltaico</div>
                <div class="kv">
                  <span>Corrente</span><span class="v" data-live="quadro.iPv"></span>
                  <span>Potenza attiva</span><span class="v" data-live="quadro.wPv"></span>
                  <span>Fattore di potenza</span><span class="v" data-live="quadro.pfPv"></span>
                  <span>Tensione</span><span class="v" data-live="quadro.vPv"></span>
                </div>
              </div>
            </div>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($battAvailable): ?>
      <!-- ================= Batteria ================= -->
      <h2 class="section-title">Batteria <small>Marstek Venus E</small></h2>
      <div class="grid">
        <a class="card" href="grafico.php?var=battSoc" data-card="batteria">
          <?php echo cardHead('battery', 'green', 'Stato di carica'); ?>
          <div class="metric"><span data-live="batteria.val"></span><span class="unit">%</span></div>
          <div class="progress"><div data-live-width="batteria.fill" data-live-bg="batteria.fillColor"></div></div>
          <div class="status" data-live-html="batteria.flow" data-live-color="batteria.flowColor"></div>
          <!-- Register 42000 read back from the pack: who is driving it now. -->
          <div class="note-strong" data-live="batteria.ctrl" data-live-color="batteria.ctrlColor"></div>
          <div class="note-strong" data-live-show="batteria.etaShow" data-live-color="batteria.etaColor">&#9203;
            <span data-live="batteria.eta"></span><span data-live-html="batteria.etaClock"></span></div>
          <div class="note-strong" data-live-show="batteria.tempShow" data-live-color="batteria.tempColor">&#127777;
            <span data-live="batteria.temp"></span><span data-live="batteria.tempNote"></span></div>
          <dl class="props">
            <div><dt>Potenza</dt><dd data-live="batteria.power"></dd></div>
            <div><dt>Residuo</dt><dd data-live="batteria.residuo"></dd></div>
            <div><dt>Range 24h</dt><dd data-live="batteria.range"></dd></div>
          </dl>
        </a>

        <a class="card" href="grafico.php?var=battPower" data-card="battFlow" data-live-show="battFlow.show">
          <?php echo cardHead('bolt', 'orange', 'Potenza batteria', 'In ingresso all\'inverter del pacco'); ?>
          <div class="metric"><span data-live="battFlow.val"></span><span class="unit">W</span></div>
          <div class="status" data-live="battFlow.state" style="color:var(--fg2);"></div>
          <div class="mix-bar">
            <div class="mix-seg" title="Dalla rete" data-live-width="battFlow.grid" style="background:var(--accent-red);"></div>
            <div class="mix-seg" title="Usata" data-live-width="battFlow.used" style="background:var(--accent-green);"></div>
            <div class="mix-seg" title="Dispersa" data-live-width="battFlow.loss" style="background:#64748b;"></div>
          </div>
          <div class="mix-legend">
            <span data-live-show="battFlow.gridShow"><i class="dot" style="background:var(--accent-red);"></i>Da rete <b data-live="battFlow.gridW"></b></span>
            <span><i class="dot" style="background:var(--accent-green);"></i><span data-live="battFlow.usedLabel"></span> <b data-live="battFlow.usedW"></b></span>
            <span><i class="dot" style="background:#64748b;"></i>Dispersa <b data-live="battFlow.lossW"></b></span>
          </div>
          <dl class="props">
            <div><dt>Rendimento</dt><dd data-live="battFlow.eff"></dd></div>
          </dl>
        </a>

        <?php if (!empty($p['battRaw']['show'])): ?>
          <!-- Everything the pack sends, as stored: no thresholds, no colours. -->
          <div class="card span2" data-card="battRaw">
            <?php echo cardHead('table', 'grey', 'Dati Venus E', 'Letti alle <span data-live="battRaw.ts"></span>', false); ?>
            <div class="kv-cols">
              <?php foreach (BATT_RAW_ROWS as $group => $rows): ?>
                <div class="kv-block">
                  <div class="kv-group"><?php echo htmlspecialchars($group); ?></div>
                  <div class="kv">
                    <?php foreach ($rows as $k => [$label]): ?>
                      <span><?php echo htmlspecialchars($label); ?></span><span class="v" data-live="battRaw.<?php echo $k; ?>"></span>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>

        <?php
        $curveCards = [
          'battCurve' => ['Rendimento in scarica per potenza erogata', 'W erogati in AC · rendimento AC / DC in %', 'eff_dis', 'dis'],
          'battCurveChg' => ['Rendimento in carica per potenza prelevata', 'W prelevati in AC · rendimento DC / AC in %', 'eff_chg', 'chg'],
        ];
        foreach ($curveCards as $ck => [$cLabel, $cNote, $cKey, $cT]):
          if (empty($p[$ck])) continue;
          $cMax = BATT_CURVES[$cKey]['max'];
          $cTick = $cMax > 1000 ? 250 : 150;
        ?>
          <a class="card wide" href="rendimento_classi.php?t=<?php echo $cT; ?>" data-card="<?php echo $ck; ?>"
            title="Istogramma di ogni classe">
            <?php echo cardHead('chart', 'orange', $cLabel, $cNote . ' · <span data-live="' . $ck . '.note"></span>'); ?>
            <div class="curve-chart" data-live-html="<?php echo $ck; ?>.bars"></div>
            <div class="curve-axis">
              <?php for ($w = 0; $w <= $cMax; $w += $cTick): ?>
                <span style="left:<?php echo round($w / $cMax * 100, 2); ?>%;"><?php echo $w; ?></span>
              <?php endfor; ?>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($p['oraria'])): ?>
      <!-- ================= Energia oraria ================= -->
      <h2 class="section-title" id="oraria">Energia ora per ora <small>oggi a colori, ieri in grigio</small></h2>
      <div class="card" data-card="oraria">
        <div class="tabs" role="tablist" aria-label="Canale">
          <?php foreach (['pv' => 'Produzione FV', 'casa' => 'Consumo casa', 'batt' => 'Dalla batteria'] as $ch => $tLabel): ?>
            <button class="tab" role="tab" id="tab-<?php echo $ch; ?>" aria-controls="panel-<?php echo $ch; ?>"
              aria-selected="false" data-tab="<?php echo $ch; ?>" data-live-show="oraria.<?php echo $ch; ?>Show"><?php echo $tLabel; ?></button>
          <?php endforeach; ?>
        </div>
        <?php foreach ([
          'pv' => ['Produzione FV per ora', 'var(--hc-pv)'],
          'casa' => ['Consumo casa per ora', 'var(--hc-casa)'],
          'batt' => ['Energia dalla batteria per ora', 'var(--hc-batt)'],
        ] as $ch => [$title, $color]): ?>
          <div class="tab-panel" role="tabpanel" id="panel-<?php echo $ch; ?>" aria-labelledby="tab-<?php echo $ch; ?>" hidden>
            <svg class="hourly-chart chart" id="hourly-<?php echo $ch; ?>" role="img" aria-label="<?php echo $title; ?>"></svg>
            <div class="hourly-legend">
              <span><i class="dot" style="background:<?php echo $color; ?>"></i>Oggi <b id="hourly-<?php echo $ch; ?>-today"></b></span>
              <?php if ($ch === 'casa'): ?>
                <span><i class="dot" style="background:var(--hc-casa-pv)"></i>FV <b id="hourly-casa_pv-today"></b></span>
                <span><i class="dot" style="background:var(--hc-casa-batt)"></i>Batteria <b id="hourly-casa_batt-today"></b></span>
                <span><i class="dot" style="background:var(--hc-casa-grid)"></i>Rete <b id="hourly-casa_grid-today"></b></span>
              <?php endif; ?>
              <span><i class="dot" style="background:var(--yest)"></i>Ieri <b id="hourly-<?php echo $ch; ?>-yest"></b></span>
              <?php if ($ch === 'pv'): ?>
                <span><i class="dash"></i>Teorica sereno <b id="hourly-pv-teo"></b></span>
              <?php endif; ?>
            </div>
            <?php if ($ch === 'casa' || $ch === 'pv'): ?>
              <div class="totals-grid">
                <?php foreach (['giorno' => 'Oggi', 'mese' => 'Questo mese', 'anno' => "Quest'anno"] as $per => $perLabel): ?>
                  <div>
                    <div class="totals-title"><?php echo $perLabel; ?></div>
                    <svg class="hourly-totals chart" id="hourly-<?php echo $ch; ?>-totals-<?php echo $per; ?>" role="img"
                      aria-label="<?php echo $ch === 'casa' ? 'Consumo casa per sorgente' : 'Produzione FV usata e immessa'; ?>, <?php echo htmlspecialchars($perLabel); ?>"></svg>
                  </div>
                <?php endforeach; ?>
              </div>
              <?php if ($ch === 'pv'): ?>
                <div class="foot-note">
                  Contatori FV dal <?php echo date('d/m/Y', strtotime(ENERGY_PV_FROM)); ?> &middot;
                  Teorica: cielo sereno, <?php echo rtrim(rtrim(number_format(PV_KWP, 1), '0'), '.'); ?> kWp,
                  inclinazione <?php echo round(PV_TILT); ?>&deg;,
                  <?php echo round(abs(PV_AZIMUTH)) . '&deg; verso ' . (PV_AZIMUTH < 0 ? 'est' : 'ovest'); ?>,
                  lat. <?php echo number_format(PV_SITE_LAT, 2); ?>&deg;
                </div>
              <?php endif; ?>
              <a class="link-btn" href="energia_giorni.php">Giorno per giorno <?php echo ico('chevron'); ?></a>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($p['stats']['show']) || !empty($p['srcStats']['show'])): ?>
      <!-- ================= Statistiche ================= -->
      <h2 class="section-title">Statistiche <small>Oggi riparte a mezzanotte</small></h2>
      <div class="grid">
        <?php if (!empty($p['stats']['show'])): ?>
          <a class="card span2" href="grafico.php?var=battSoc" data-card="stats">
            <?php echo cardHead('chart', 'green', 'Statistiche batteria', 'Ore di scarica (e kWh alla casa) e ore di carica'); ?>
            <div class="table-scroll">
              <table class="dtable">
                <thead>
                  <tr><th></th><th>Scarica 100%</th><th>Scarica parziale</th><th>Carica FV</th><th>Carica rete</th></tr>
                </thead>
                <tbody>
                  <?php foreach (['today' => 'Oggi', 'yest' => 'Ieri', 'tot' => 'Totale'] as $sk => $sl): ?>
                    <tr>
                      <td><?php echo $sl; ?></td>
                      <td><span data-live="stats.<?php echo $sk; ?>Full"></span><small data-live="stats.<?php echo $sk; ?>FullE"></small></td>
                      <td><span data-live="stats.<?php echo $sk; ?>Part"></span><small data-live="stats.<?php echo $sk; ?>PartE"></small></td>
                      <td style="color:var(--accent-green);" data-live="stats.<?php echo $sk; ?>ChgPv"></td>
                      <td style="color:var(--accent-red);" data-live="stats.<?php echo $sk; ?>ChgGrid"></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <dl class="props">
              <div><dt>A riserva</dt><dd><span data-live="stats.hits"></span> <small>volte</small></dd></div>
              <div><dt>Ultima riserva</dt><dd data-live="stats.last"></dd></div>
              <div><dt>Periodo</dt><dd data-live="stats.window"></dd></div>
              <div><dt>Top-up oggi</dt><dd><span data-live="stats.topToday"></span> <small>volte</small></dd></div>
              <div><dt>Top-up totale</dt><dd><span data-live="stats.topTotal"></span> <small>volte</small></dd></div>
              <div><dt>Ultimo top-up</dt><dd data-live="stats.topLast"></dd></div>
              <div><dt>Ultimo 100%</dt><dd data-live="stats.lastFull"></dd></div>
            </dl>
          </a>
        <?php endif; ?>

        <?php if (!empty($p['srcStats']['show'])): ?>
          <a class="card" href="grafico.php?var=gridPower" data-card="srcStats">
            <?php echo cardHead('clock', 'yellow', 'Statistiche FV e rete', 'Tempo per stato; FV &gt; 0 include rete + FV'); ?>
            <div class="table-scroll">
              <table class="dtable">
                <thead><tr><th></th><th>FV &gt; 0</th><th>Rete + FV</th><th>Solo rete</th></tr></thead>
                <tbody>
                  <?php foreach (['today' => 'Oggi', 'yest' => 'Ieri', 'tot' => 'Totale'] as $sk => $sl): ?>
                    <tr>
                      <td><?php echo $sl; ?></td>
                      <td style="color:var(--accent-yellow);" data-live="srcStats.<?php echo $sk; ?>Pv"></td>
                      <td style="color:var(--accent-orange);" data-live="srcStats.<?php echo $sk; ?>Mix"></td>
                      <td style="color:var(--accent-red);" data-live="srcStats.<?php echo $sk; ?>Grid"></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </main>

  <footer>&copy; <?php echo date('Y'); ?> Cesana Beach &middot; Alt. 264 m slm &middot; Powered by Steplab</footer>

  <style>
    /* Hourly chart colours, shared by the SVG (style fills) and the legends. */
    :root {
      --hc-pv: #eaa300; --hc-casa: #8764b8; --hc-batt: #107c10;
      --hc-casa-pv: #107c10; --hc-casa-batt: #eaa300; --hc-casa-grid: #d13438;
    }
    :root[data-theme="dark"] {
      --hc-pv: #f2c661; --hc-casa: #a083c9; --hc-batt: #54b054;
      --hc-casa-pv: #54b054; --hc-casa-batt: #f2c661; --hc-casa-grid: #e37d80;
    }
  </style>

  <script>
    /**
     * Live refresh, as in index.php: the page starts from the payload PHP
     * embedded below, then long-polls live.php with the rev it is showing.
     */
    (function () {
      if (window.dashThemeSync) window.dashThemeSync();   // mark the saved theme's button
      var INITIAL =<?php echo json_encode($p, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR); ?>;
      var rev = <?php echo $rev; ?>;
      var emAvailable = <?php echo $emAvailable ? 'true' : 'false'; ?>;
      var battAvailable = <?php echo $battAvailable ? 'true' : 'false'; ?>;
      var backoff = 0, inFlight = false, firstPoll = true, quiet = true;

      function flatten(obj, prefix, out) {
        for (var k in obj) {
          if (!Object.prototype.hasOwnProperty.call(obj, k)) continue;
          var v = obj[k], key = prefix ? prefix + '.' + k : k;
          if (v && typeof v === 'object' && !Array.isArray(v)) flatten(v, key, out);
          else out[key] = v;
        }
        return out;
      }

      function pulse(el) {
        if (quiet) return;
        el.classList.remove('pulse');
        void el.offsetWidth;
        el.classList.add('pulse');
      }

      function card(name) { return document.querySelector('[data-card="' + name + '"]'); }

      var updatedEl = document.getElementById('live-updated');
      var badgeEl = document.getElementById('live-badge');
      function markUpdated() {
        updatedEl.textContent = new Date().toLocaleTimeString('it-IT', { hour12: false });
        badgeEl.classList.remove('stale');
      }
      function markStale() { badgeEl.classList.add('stale'); }

      /* ---------- Hourly bar charts (same drawing as index.php) ---------- */
      var SVGNS = 'http://www.w3.org/2000/svg';
      var HOURLY_COLORS = { pv: 'var(--hc-pv)', casa: 'var(--hc-casa)', batt: 'var(--hc-batt)' };
      var PV_TEO = <?php echo json_encode(pvClearSkyHourly(mktime(0, 0, 0))); ?>;
      var CASA_PARTS = [
        { key: 'casa_pv', label: 'FV', color: 'var(--hc-casa-pv)' },
        { key: 'casa_batt', label: 'Batteria', color: 'var(--hc-casa-batt)' },
        { key: 'casa_grid', label: 'Rete', color: 'var(--hc-casa-grid)' }
      ];
      function fmtWh(wh) { return wh >= 1000 ? (wh / 1000).toFixed(2) + ' kWh' : Math.round(wh) + ' Wh'; }
      function whH(wh) { return Math.round(wh) + ' Wh'; }

      function maker(svg) {
        return function (name, attrs, text) {
          var e = document.createElementNS(SVGNS, name);
          for (var k in attrs) e.setAttribute(k, attrs[k]);
          if (text != null) e.textContent = text;
          svg.appendChild(e);
          return e;
        };
      }

      function renderAllHourly(o) {
        if (!o) return;
        Object.keys(HOURLY_COLORS).forEach(function (ch) {
          if (!o[ch]) return;
          var parts = (ch === 'casa') ? CASA_PARTS.filter(function (pt) { return o[pt.key]; })
            .map(function (pt) { return { key: pt.key, label: pt.label, color: pt.color, vals: o[pt.key].today }; }) : null;
          renderHourly(ch, { today: o[ch].today, yest: o[ch].yest, hour: o.hour, parts: parts,
            teo: (ch === 'pv') ? PV_TEO : null });
        });
        renderTotals(o);
      }

      /* Bar IDs ([FV-TOT], [CASA-RETE], ...) as in docs/barre-energia.html. */
      function renderTotals(o) {
        var sum = function (a) { return (a || []).reduce(function (s, v) { return s + v; }, 0); };
        var totali = o.totali || {};
        ['giorno', 'mese', 'anno'].forEach(function (per) {
          var t = totali[per];
          if (!t && per === 'giorno') {
            t = {};
            ['casa', 'pv', 'batt'].concat(CASA_PARTS.map(function (pt) { return pt.key; })).forEach(function (k) {
              if (o[k]) t[k] = sum(o[k].today);
            });
          }
          var casaRows = null, pvRows = null;
          if (t && 'casa' in t) {
            casaRows = [{ label: 'Totale', color: HOURLY_COLORS.casa, wh: t.casa }];
            CASA_PARTS.filter(function (pt) { return pt.key in t; }).forEach(function (pt) {
              casaRows.push({ label: pt.label, color: pt.color, wh: t[pt.key] });
              if (pt.key === 'casa_batt' && 'casa_batt_full' in t) {
                casaRows.push({ label: 'Batt. 100%', color: '#ca8a04', wh: t.casa_batt_full },
                  { label: 'Batt. parz.', color: '#fcd34d', wh: t.casa_batt_part });
              }
            });
            if ('batt_grid' in t) {
              casaRows[0].wh += t.batt_grid;
              casaRows.push({ label: 'Batt Chg', color: '#fca5a5', wh: t.batt_grid });
            }
          }
          if (t && 'pv' in t) {
            pvRows = [{ label: 'Totale', color: HOURLY_COLORS.pv, wh: t.pv }];
            if ('export' in t) {
              var pvGrid = ('pv_grid' in t) ? t.pv_grid : Math.min(t.export, t.pv);
              var used = Math.max(0, t.pv - pvGrid);
              pvRows.push({ label: 'Usata', color: '#16a34a', wh: used },
                { label: 'Immessa', color: '#3b82f6', wh: pvGrid });
              var pvCasa = ('pv_casa' in t) ? t.pv_casa : t.casa_pv;
              if (pvCasa != null) {
                pvRows.push({ label: 'Carica FV', color: '#14b8a6', wh: Math.max(0, used - pvCasa) });
              }
            }
            if ('batt_grid' in t) pvRows.push({ label: 'Carica rete', color: '#fca5a5', wh: t.batt_grid, noPct: true });
            if ('batt' in t) pvRows.push({ label: 'Scaricata', color: '#f59e0b', wh: t.batt, noPct: true });
            if ('batt_loss' in t) pvRows.push({ label: 'Dispersione', color: '#64748b', wh: t.batt_loss, noPct: true });
          }
          renderTotalsChart(document.getElementById('hourly-casa-totals-' + per), casaRows);
          renderTotalsChart(document.getElementById('hourly-pv-totals-' + per), pvRows);
        });
      }

      /** rows[0] is the total; the others show their share of it. */
      function renderTotalsChart(svg, rows) {
        if (!svg) return;
        svg.parentNode.style.display = rows ? '' : 'none';
        if (!rows || !svg.clientWidth) return;
        var tot = rows[0].wh || 0;
        var W = svg.clientWidth, rowH = 26, H = rows.length * rowH;
        var L = 78, R = 112, pw = Math.max(W - L - R, 10);
        var max = Math.max.apply(null, rows.map(function (r) { return r.wh; }).concat([1]));
        svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
        svg.setAttribute('height', H);
        while (svg.firstChild) svg.removeChild(svg.firstChild);
        var el = maker(svg);
        rows.forEach(function (r, i) {
          var cy = i * rowH + rowH / 2, w = r.wh / max * pw;
          el('text', { x: L - 8, y: cy + 4, 'text-anchor': 'end' }, r.label);
          el('rect', { x: L, y: cy - 7, width: pw, height: 14, rx: 3, style: 'fill:var(--track)' });
          if (w > 0) el('rect', { x: L, y: cy - 7, width: w, height: 14, rx: 3, style: 'fill:' + r.color });
          var pct = (i > 0 && tot > 0 && !r.noPct) ? ' (' + Math.round(r.wh / tot * 100) + '%)' : '';
          el('text', { x: L + pw + 8, y: cy + 4 }, fmtWh(r.wh) + pct);
        });
      }

      function renderHourly(ch, d) {
        var svg = document.getElementById('hourly-' + ch);
        if (!svg || !d) return;
        var sum = function (a) { return a.reduce(function (s, v) { return s + v; }, 0); };
        var teoEl = document.getElementById('hourly-' + ch + '-teo');
        if (teoEl && d.teo) teoEl.textContent = fmtWh(sum(d.teo));
        var tEl = document.getElementById('hourly-' + ch + '-today');
        var yEl = document.getElementById('hourly-' + ch + '-yest');
        if (tEl) tEl.textContent = fmtWh(sum(d.today));
        if (yEl) yEl.textContent = fmtWh(sum(d.yest));
        (d.parts || []).forEach(function (pt) {
          var pEl = document.getElementById('hourly-' + pt.key + '-today');
          if (pEl) pEl.textContent = fmtWh(sum(pt.vals));
        });
        if (!svg.clientWidth) return;   // panel in a hidden tab: drawn when shown

        var color = HOURLY_COLORS[ch];
        var W = svg.clientWidth, H = svg.clientHeight || 230;
        var L = 52, R = 8, T = 10, B = 24;
        var pw = W - L - R, ph = H - T - B, slot = pw / 24;
        var max = Math.max.apply(null, d.today.concat(d.yest, d.teo || [], [100]));
        var mag = Math.pow(10, Math.floor(Math.log10(max)));
        var top = [1, 2, 5, 10].map(function (k) { return k * mag; }).filter(function (v) { return v >= max; })[0];
        var y = function (v) { return T + ph - v / top * ph; };

        svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
        while (svg.firstChild) svg.removeChild(svg.firstChild);
        var el = maker(svg);
        for (var g = 0; g <= 4; g++) {
          var v = top * g / 4, gy = y(v);
          el('line', { x1: L, x2: W - R, y1: gy, y2: gy, 'stroke-width': 1, style: 'stroke:var(--stroke3)' });
          el('text', { x: L - 6, y: gy + 4, 'text-anchor': 'end' }, Math.round(v) + ' Wh');
        }
        for (var h = 0; h < 24; h++) {
          var x = L + h * slot;
          if (d.yest[h] > 0) {
            el('rect', { x: x + slot * 0.08, y: y(d.yest[h]), width: slot * 0.84,
              height: T + ph - y(d.yest[h]), rx: 2, style: 'fill:var(--yest)' });
          }
          if (d.today[h] > 0 && h <= d.hour) {
            var segs = [], base = 0;
            (d.parts || []).forEach(function (pt) {
              var pv = Math.min(pt.vals[h], d.today[h] - base);
              if (pv > 0) { segs.push([base, pv, pt.color]); base += pv; }
            });
            if (d.today[h] - base > 0.5 || !segs.length) segs.push([base, d.today[h] - base, color]);
            segs.forEach(function (sg) {
              el('rect', { x: x + slot * 0.22, y: y(sg[0] + sg[1]), width: slot * 0.56,
                height: y(sg[0]) - y(sg[0] + sg[1]), style: 'fill:' + sg[2],
                opacity: h === d.hour ? 0.55 : 1 });
            });
          }
          if (h % 3 === 0) {
            el('text', { x: x + slot / 2, y: H - 6, 'text-anchor': 'middle' }, (h < 10 ? '0' : '') + h);
          }
          var hit = el('rect', { x: x, y: T, width: slot, height: ph, fill: 'transparent' });
          var t = document.createElementNS(SVGNS, 'title');
          t.textContent = (h < 10 ? '0' : '') + h + ':00–' + (h < 9 ? '0' : '') + (h + 1) + ':00\n' +
            'Oggi: ' + (h <= d.hour ? whH(d.today[h]) + (h === d.hour ? ' (in corso)' : '') : '—') +
            (h <= d.hour ? (d.parts || []).map(function (pt) { return '\n  ' + pt.label + ': ' + whH(pt.vals[h]); }).join('') : '') +
            '\nIeri: ' + whH(d.yest[h]) +
            (d.teo ? '\nTeorica: ' + whH(d.teo[h]) : '');
          hit.appendChild(t);
        }
        if (d.teo) {
          var pts = [];
          for (var k = 0; k < 24; k++) {
            if (d.teo[k] > 0 || d.teo[k - 1] > 0 || d.teo[k + 1] > 0) {
              pts.push((L + (k + 0.5) * slot).toFixed(1) + ',' + y(d.teo[k]).toFixed(1));
            }
          }
          if (pts.length) {
            el('polyline', { points: pts.join(' '), fill: 'none', stroke: '#f97316',
              'stroke-width': 2, 'stroke-dasharray': '5 4', 'stroke-linejoin': 'round', 'pointer-events': 'none' });
          }
        }
      }

      var hourlyData = INITIAL.oraria || null;
      window.pvHourly = hourlyData;   // read by the PV week card below

      /* ---------- Tabs of the hourly card ---------- */
      var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab'));
      function selectTab(name) {
        tabs.forEach(function (b) {
          var on = b.getAttribute('data-tab') === name;
          b.setAttribute('aria-selected', on ? 'true' : 'false');
          b.tabIndex = on ? 0 : -1;
          document.getElementById('panel-' + b.getAttribute('data-tab')).hidden = !on;
        });
        try { localStorage.setItem('dashTab', name); } catch (e) { }
        renderAllHourly(hourlyData);
      }
      function visibleTabs() { return tabs.filter(function (b) { return b.style.display !== 'none'; }); }
      function ensureTab() {
        var vis = visibleTabs();
        if (!vis.length) return;
        var cur = tabs.filter(function (b) { return b.getAttribute('aria-selected') === 'true'; })[0];
        if (cur && cur.style.display !== 'none') return;
        var want = null;
        try { want = localStorage.getItem('dashTab'); } catch (e) { }
        var pick = vis.filter(function (b) { return b.getAttribute('data-tab') === want; })[0] || vis[0];
        selectTab(pick.getAttribute('data-tab'));
      }
      tabs.forEach(function (b) {
        b.addEventListener('click', function () { selectTab(b.getAttribute('data-tab')); });
        b.addEventListener('keydown', function (e) {
          if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
          var vis = visibleTabs(), i = vis.indexOf(b);
          var next = vis[(i + (e.key === 'ArrowRight' ? 1 : vis.length - 1)) % vis.length];
          selectTab(next.getAttribute('data-tab'));
          next.focus();
        });
      });

      var PRES_ICONS = { sun: '☀️', partly_cloudy: '⛅', snow: '❄️', sleet: '🌨️', snow_storm: '🌨️',
        rain: '🌧️', storm: '⛈️', cloud: '☁️' };

      /* ---------- Apply a payload to the page ---------- */
      function apply(p) {
        var f = flatten(p, '', {});
        if (p.oraria) { hourlyData = p.oraria; window.pvHourly = hourlyData; }

        document.querySelectorAll('[data-live]').forEach(function (el) {
          var k = el.getAttribute('data-live');
          if (!(k in f)) return;
          var next = String(f[k]) + (el.getAttribute('data-suffix') || '');
          if (el.textContent.trim() === next.trim()) return;
          el.textContent = next;
          pulse(el);
        });
        document.querySelectorAll('[data-live-html]').forEach(function (el) {
          var k = el.getAttribute('data-live-html');
          if (!(k in f) || el.__html === String(f[k])) return;
          el.innerHTML = f[k];
          el.__html = String(f[k]);
          pulse(el);
        });
        document.querySelectorAll('[data-live-color]').forEach(function (el) {
          var k = el.getAttribute('data-live-color');
          if (!(k in f) || el.__liveColor === f[k]) return;
          el.style.color = f[k];
          el.__liveColor = f[k];
        });
        document.querySelectorAll('[data-live-show]').forEach(function (el) {
          var k = el.getAttribute('data-live-show');
          if (!(k in f)) return;
          var v = f[k];
          var next = (v === '' || v === false || v === null) ? 'none' : '';
          if (el.style.display !== next) el.style.display = next;
        });
        document.querySelectorAll('[data-live-width]').forEach(function (el) {
          var k = el.getAttribute('data-live-width');
          if (k in f && el.style.width !== f[k]) el.style.width = f[k];
        });
        document.querySelectorAll('[data-live-bg]').forEach(function (el) {
          var k = el.getAttribute('data-live-bg');
          if (!(k in f) || el.__liveBg === f[k]) return;
          el.style.background = f[k];
          el.__liveBg = f[k];
        });
        document.querySelectorAll('[data-live-href]').forEach(function (el) {
          var k = el.getAttribute('data-live-href');
          if (k in f) el.setAttribute('href', f[k]);
        });
        document.querySelectorAll('[data-live-trendclass]').forEach(function (el) {
          var k = el.getAttribute('data-live-trendclass');
          if (!(k in f)) return;
          el.classList.remove('trend-up', 'trend-down');
          if (f[k]) el.classList.add(f[k]);
        });

        var presIcon = document.getElementById('pres-icon');
        if (presIcon && p.pres) presIcon.textContent = PRES_ICONS[p.pres.icon] || '⛅';

        [['tempSole', p.tempSole], ['tempOmbra', p.tempOmbra], ['tempInterno', p.tempInterno]].forEach(function (pair) {
          var c = card(pair[0]);
          if (c && pair[1]) c.classList.toggle('freezing', !!pair[1].freezing);
        });
        if (card('pv') && p.pv) card('pv').classList.toggle('night-mode', !!p.pv.night);

        ensureTab();
        renderAllHourly(hourlyData);
      }

      apply(INITIAL);
      quiet = false;
      window.addEventListener('resize', function () { renderAllHourly(hourlyData); });

      function schedule(ms) { setTimeout(function () { if (!document.hidden) poll(); }, ms); }

      function poll() {
        if (inFlight) return;
        inFlight = true;
        var ctrl = ('AbortController' in window) ? new AbortController() : null;
        var killer = setTimeout(function () { if (ctrl) ctrl.abort(); }, 45000);
        var started = Date.now();
        var wasFirst = firstPoll;
        firstPoll = false;

        fetch('live.php?rev=' + rev + (wasFirst ? '&wait=0' : ''), { cache: 'no-store', signal: ctrl ? ctrl.signal : undefined })
          .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
          .then(function (data) {
            backoff = 0;
            markUpdated();
            var changed = false;
            if (data && !data.nochange && typeof data.rev === 'number') {
              changed = true;
              // Sections exist only while the meter / battery report: a flip is a layout change.
              if (!!data.emAvailable !== emAvailable || !!data.battAvailable !== battAvailable) { location.reload(); return; }
              rev = data.rev;
              apply(data);
            }
            schedule((!changed && !wasFirst && Date.now() - started < 2000) ? 5000 : 0);
          })
          .catch(function () {
            markStale();
            backoff = Math.min(backoff ? backoff * 2 : 5000, 60000);
            schedule(backoff);
          })
          .then(function () { clearTimeout(killer); inFlight = false; });
      }

      document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
      poll();
    })();
  </script>

  <script>
    /**
     * Rain nowcast, sky, solar forecast, best hour per load and PV week:
     * Open-Meteo straight from the browser. Same code as index.php, against
     * the same element IDs.
     */
    (function () {
      var LAT = 46.0186, LON = 11.9931;
      var SLOTS = 6;
      var REFRESH_MS = 10 * 60 * 1000;
      <?php
        $pvBase = 250;
        $yCasa = array_slice($p['oraria']['casa']['yest'] ?? [], 8, 11);
        $yCasa = array_values(array_filter($yCasa, static fn($v) => $v > 0));
        if (count($yCasa) >= 5) {
          sort($yCasa);
          $pvBase = (int) round($yCasa[intdiv(count($yCasa), 2)]);
        }
      ?>
      var PV = <?php echo json_encode([
        'kwp' => PV_KWP, 'tilt' => PV_TILT, 'azimuth' => PV_AZIMUTH, 'pr' => PV_PR,
        'baseW' => $pvBase, 'loads' => CARICHI, 'learn' => pvLearnModel(),
      ]); ?>;

      function prAt(ms) {
        var L = PV.learn;
        if (!L) return PV.pr;
        var v = L.prHour[new Date(ms).getHours()];
        return (typeof v === 'number') ? v : L.prAll;
      }

      var URL = 'https://api.open-meteo.com/v1/forecast'
        + '?latitude=' + LAT + '&longitude=' + LON
        + '&minutely_15=precipitation'
        + '&hourly=precipitation_probability'
        + '&forecast_days=2&timezone=UTC';

      var URL_H = 'https://api.open-meteo.com/v1/forecast'
        + '?latitude=' + LAT + '&longitude=' + LON
        + '&hourly=precipitation,precipitation_probability,cloud_cover,global_tilted_irradiance'
        + '&tilt=' + PV.tilt + '&azimuth=' + PV.azimuth
        + '&current=weather_code,is_day,cloud_cover,cloud_cover_low,cloud_cover_mid,cloud_cover_high,visibility'
        + '&forecast_days=8&timezone=UTC';

      var rowEl = document.getElementById('rain-row');
      var summaryEl = document.getElementById('rain-summary');
      var totalEl = document.getElementById('rain-total');
      var nextEl = document.getElementById('rain-next');
      var nextTextEl = document.getElementById('rain-next-text');
      var valueEl = document.getElementById('rain-value');
      var chartEl = document.getElementById('rain-chart');
      var barsEl = document.getElementById('rain-bars');
      var hoursEl = document.getElementById('rain-hours');
      var captionEl = document.getElementById('rain-chart-caption');
      var CHART_HOURS = 12;

      function ts(s) { return Date.parse(s + ':00Z'); }

      function slotIndex(times, t, stepMin) {
        var span = stepMin * 60000;
        for (var i = 0; i < times.length; i++) {
          var start = ts(times[i]);
          if (t >= start && t < start + span) return i;
        }
        return -1;
      }

      function num(v) { return (typeof v === 'number' && isFinite(v)) ? v : null; }

      function describe(mmh) {
        if (mmh < 0.1) return ['Asciutto', 'var(--text-muted)'];
        if (mmh < 1) return ['Pioviggine', 'var(--accent-teal)'];
        if (mmh < 4) return ['Pioggia debole', 'var(--accent-blue)'];
        if (mmh < 10) return ['Pioggia', 'var(--accent-blue)'];
        return ['Rovescio', 'var(--accent-red)'];
      }

      function fmt(mmh) {
        if (mmh === null) return '—';
        if (mmh < 0.1) return '0';
        return mmh < 10 ? mmh.toFixed(1) : Math.round(mmh).toString();
      }

      function fail(msg) {
        summaryEl.textContent = msg;
        summaryEl.style.color = 'var(--text-muted)';
        totalEl.textContent = '—';
        chartEl.style.display = 'none';
        valueEl.style.display = '';
        rowEl.style.display = '';
      }

      function hourIndex(times, t) {
        for (var i = 0; i < times.length; i++) {
          var end = ts(times[i]);
          if (t < end && t >= end - 3600000) return i;
        }
        return -1;
      }

      function renderChart(hTimes, hPrec, c) {
        var bars = [], peak = 0, sum = 0;
        for (var h = 0; h < CHART_HOURS && c + h < hTimes.length; h++) {
          var mm = num(hPrec[c + h]);
          bars.push({ start: ts(hTimes[c + h]) - 3600000, mmh: mm });
          if (mm !== null) { sum += mm; if (mm > peak) peak = mm; }
        }
        var scale = Math.max(peak, 2);
        var barsHtml = '', hoursHtml = '';
        for (var b = 0; b < bars.length; b++) {
          var x = bars[b];
          var pct = x.mmh === null ? 0 : Math.max(x.mmh >= 0.1 ? 6 : 0, x.mmh / scale * 100);
          var color = x.mmh !== null && x.mmh >= 0.1 ? describe(x.mmh)[1] : 'var(--text-muted)';
          var hhmm = function (t) {
            return new Date(t).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit', hour12: false });
          };
          var from = hhmm(x.start), to = hhmm(x.start + 3600000);
          barsHtml += '<div class="rain-bar" style="height:' + pct.toFixed(0) + '%;background:' + color
            + '" title="' + from + '–' + to + ' · ' + fmt(x.mmh) + ' mm"></div>';
          hoursHtml += '<span' + (b === 0 ? ' style="font-weight:700;color:var(--text-muted)"' : '') + '>'
            + from.slice(0, 2) + '</span>';
        }
        barsEl.innerHTML = barsHtml;
        hoursEl.innerHTML = hoursHtml;
        captionEl.textContent = (sum < 0.05 ? '0' : sum.toFixed(1)) + ' mm in ' + bars.length
          + ' h · max ' + fmt(peak) + ' mm/h';
      }

      function renderRaining(hourly, now) {
        var hTimes = hourly && hourly.hourly && hourly.hourly.time;
        var hPrec = hourly && hourly.hourly && hourly.hourly.precipitation;
        if (!hTimes || !hPrec) return false;
        var c = hourIndex(hTimes, now);
        if (c < 0) return false;
        var first = -1, peakIdx = -1, peak = 0;
        for (var h = 0; h < CHART_HOURS && c + h < hTimes.length; h++) {
          var mm = num(hPrec[c + h]);
          if (mm === null || mm < 0.1) continue;
          if (first < 0) first = h;
          if (mm > peak) { peak = mm; peakIdx = c + h; }
        }
        if (first < 0) return false;

        renderChart(hTimes, hPrec, c);
        valueEl.style.display = 'none';
        rowEl.style.display = 'none';
        chartEl.style.display = '';

        var at = first === 0 ? c : peakIdx;
        var prob = num((hourly.hourly.precipitation_probability || [])[at]);
        var d = describe(num(hPrec[at]));
        summaryEl.textContent = d[0] + (prob !== null ? ' · ' + Math.round(prob) + '%' : '');
        summaryEl.style.color = d[1];

        if (first === 0) {
          nextTextEl.textContent = 'in corso';
        } else {
          var startAt = ts(hTimes[c + first]) - 3600000;
          var mins = Math.max(0, Math.round((startAt - now) / 60000));
          nextTextEl.textContent = 'inizio ' + (mins < 60 ? 'tra ~' + mins + ' min' :
            'verso le ' + new Date(startAt).toLocaleTimeString('it-IT',
              { hour: '2-digit', minute: '2-digit', hour12: false }));
        }
        nextEl.style.display = '';
        return true;
      }

      function render(data, hourly) {
        var mTimes = data && data.minutely_15 && data.minutely_15.time;
        var mPrec = data && data.minutely_15 && data.minutely_15.precipitation;
        var now = Date.now();
        if (renderRaining(hourly, now)) return;

        chartEl.style.display = 'none';
        valueEl.style.display = '';
        rowEl.style.display = '';
        if (!mTimes || !mPrec) { fail('Previsione non disponibile'); return; }

        var hTimes = (data.hourly && data.hourly.time) || [];
        var hProb = (data.hourly && data.hourly.precipitation_probability) || [];
        var maxMmh = 0, total = 0, maxProb = null, firstWet = null;
        var base = slotIndex(mTimes, now, 15);
        if (base < 0) { fail('Previsione non disponibile'); return; }

        for (var k = 0; k < SLOTS; k++) {
          var i = base + k;
          var start = i < mTimes.length ? ts(mTimes[i]) : null;
          var mm = start === null ? null : num(mPrec[i]);
          var mmh = mm === null ? null : mm * 4;
          var j = start === null ? -1 : slotIndex(hTimes, start, 60);
          var prob = j >= 0 ? num(hProb[j]) : null;

          var whenEl = document.querySelector('[data-rain-when="' + k + '"]');
          var valEl = document.querySelector('[data-rain="' + k + '"]');
          var probEl = document.querySelector('[data-rain-prob="' + k + '"]');
          if (whenEl) {
            whenEl.textContent = start === null ? '—' : (k === 0 ? 'ora' :
              new Date(start).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit', hour12: false }));
          }
          if (valEl) {
            valEl.textContent = fmt(mmh);
            valEl.style.color = (mmh !== null && mmh >= 0.1) ? describe(mmh)[1] : 'var(--text-muted)';
          }
          if (probEl) probEl.textContent = prob === null ? '' : Math.round(prob) + '%';

          if (mmh !== null && mmh > maxMmh) maxMmh = mmh;
          if (prob !== null && (maxProb === null || prob > maxProb)) maxProb = prob;
          if (mm !== null) {
            total += mm;
            if (firstWet === null && mm >= 0.05) firstWet = start;
          }
        }

        totalEl.textContent = total < 0.05 ? '0' : total.toFixed(1);
        var d = describe(maxMmh);
        summaryEl.textContent = d[0] + (maxProb !== null ? ' · ' + Math.round(maxProb) + '%' : '');
        summaryEl.style.color = d[1];

        if (firstWet !== null) {
          var mins = Math.max(0, Math.round((firstWet - now) / 60000));
          nextTextEl.textContent = mins <= 0 ? 'in corso' : 'inizio tra ~' + mins + ' min';
          nextEl.style.display = '';
        } else {
          nextEl.style.display = 'none';
        }
      }

      var WMO = {
        0: ['☀️', 'Sereno'], 1: ['🌤️', 'Poco nuvoloso'], 2: ['⛅', 'Parz. nuvoloso'],
        3: ['☁️', 'Coperto'], 45: ['🌫️', 'Nebbia'], 48: ['🌫️', 'Nebbia gelata'],
        51: ['🌧️', 'Pioviggine'], 53: ['🌧️', 'Pioviggine'], 55: ['🌧️', 'Pioviggine forte'],
        56: ['🌨️', 'Pioviggine gelata'], 57: ['🌨️', 'Pioviggine gelata'],
        61: ['🌧️', 'Pioggia debole'], 63: ['🌧️', 'Pioggia'], 65: ['🌧️', 'Pioggia forte'],
        66: ['🌨️', 'Pioggia gelata'], 67: ['🌨️', 'Pioggia gelata'],
        71: ['❄️', 'Neve debole'], 73: ['❄️', 'Neve'], 75: ['❄️', 'Neve forte'],
        77: ['❄️', 'Granuli di neve'], 80: ['🌦️', 'Rovesci'], 81: ['🌦️', 'Rovesci'],
        82: ['⛈️', 'Rovesci forti'], 85: ['🌨️', 'Rovesci di neve'], 86: ['🌨️', 'Rovesci di neve'],
        95: ['⛈️', 'Temporale'], 96: ['⛈️', 'Temporale e grandine'], 99: ['⛈️', 'Temporale e grandine']
      };
      var WMO_NIGHT = { 0: '🌙', 1: '🌙', 2: '☁️' };

      function describeCloud(pct) {
        if (pct < 13) return 'sereno';
        if (pct < 38) return 'poco nuvoloso';
        if (pct < 63) return 'parz. nuvoloso';
        if (pct < 88) return 'nuvoloso';
        return 'coperto';
      }

      function setText(id, s) { var e = document.getElementById(id); if (e) e.textContent = s; }

      function renderSky(hourly) {
        var cur = hourly && hourly.current;
        var code = cur ? num(cur.weather_code) : null;
        var cover = cur ? num(cur.cloud_cover) : null;
        if (code === null && cover === null) {
          setText('sky-text', '—');
          setText('sky-sub', 'Dati non disponibili');
          return;
        }
        var w = code !== null && WMO[code] ? WMO[code] : ['❓', '—'];
        var glyph = (cur.is_day === 0 && WMO_NIGHT[code]) ? WMO_NIGHT[code] : w[0];
        setText('sky-icon', glyph);
        setText('sky-text', w[1]);
        setText('sky-sub', cur.is_day === 0 ? 'Notte' : 'Giorno');
        setText('sky-cloud', cover === null ? '—' : Math.round(cover) + '%');

        var parts = [];
        [['basse', 'cloud_cover_low'], ['medie', 'cloud_cover_mid'], ['alte', 'cloud_cover_high']]
          .forEach(function (p) {
            var v = num(cur[p[1]]);
            if (v !== null) parts.push(p[0] + ' ' + Math.round(v) + '%');
          });
        setText('sky-layers', parts.length ? 'Nuvole ' + parts.join(' · ') : '');

        var avg = null;
        var hTimes = hourly.hourly && hourly.hourly.time;
        var hCloud = hourly.hourly && hourly.hourly.cloud_cover;
        if (hTimes && hCloud) {
          var c = slotIndex(hTimes, Date.now(), 60), sum = 0, n = 0;
          for (var h = 1; c >= 0 && h <= CHART_HOURS && c + h < hTimes.length; h++) {
            var v = num(hCloud[c + h]);
            if (v !== null) { sum += v; n++; }
          }
          if (n) avg = sum / n;
        }
        setText('sky-cloud12', avg === null ? '—' : Math.round(avg) + '% ' + describeCloud(avg));

        var vis = num(cur.visibility);
        setText('sky-vis', vis === null ? '—' :
          (vis >= 10000 ? Math.round(vis / 1000) + ' km' : (vis / 1000).toFixed(1) + ' km'));
      }

      function hh(ms) { var d = new Date(ms); return (d.getHours() < 10 ? '0' : '') + d.getHours(); }

      function fmtPvW(w) { return w >= 1000 ? (w / 1000).toFixed(1) + ' kW' : Math.round(w) + ' W'; }

      function renderSolar(hourly) {
        var h = hourly && hourly.hourly;
        var times = h && h.time, gti = h && h.global_tilted_irradiance;
        var bestEl = document.getElementById('carichi-best');
        if (!times || !gti) {
          setText('sky-irr', '—'); setText('sky-irr-peak', '—'); setText('sky-pv', '—');
          if (bestEl) bestEl.style.display = 'none';
          return;
        }
        var now = Date.now();
        var slots = [];
        for (var i = 0; i < times.length; i++) {
          var g = num(gti[i]);
          var end = ts(times[i]);
          if (g === null || end <= now) continue;
          var start = end - 3600000;
          slots.push({ start: start, gti: g, pvW: g * PV.kwp * prAt(start),
                       frac: start < now ? (end - now) / 3600000 : 1 });
        }
        var cur = (slots.length && slots[0].start <= now) ? slots[0] : null;
        setText('sky-irr', cur ? Math.round(cur.gti) + ' W/m²' : '—');

        var today = new Date(now).toDateString();
        var tomorrow = new Date(now + 86400000).toDateString();
        function onDay(d) {
          return slots.filter(function (s) { return new Date(s.start).toDateString() === d; });
        }
        var day = 'oggi', hz = onDay(today);
        if (!hz.some(function (s) { return s.pvW >= 100; })) { day = 'domani'; hz = onDay(tomorrow); }

        var peak = null, wh = 0;
        hz.forEach(function (s) {
          if (!peak || s.gti > peak.gti) peak = s;
          wh += s.pvW * s.frac;
        });
        setText('sky-irr-peak-label', 'Picco ' + day);
        setText('sky-irr-peak', peak && peak.gti >= 1 ? Math.round(peak.gti) + ' W/m² · ' + hh(peak.start) : '—');
        setText('sky-pv-label', day === 'oggi' ? 'FV resto oggi' : 'FV domani');
        setText('sky-pv', hz.length ? (wh / 1000).toFixed(1) + ' kWh' : '—');
        var L = PV.learn;
        setText('sky-pr', L && L.giorni
          ? 'Rendimento appreso ' + Math.round(L.prAll * 100) + '% (' + L.giorni + ' gg)'
            + (L.err !== null && L.giorniErr ? ' · errore medio ±' + Math.round(L.err * 100) + '% su ' + L.giorniErr + ' gg' : '')
          : 'Rendimento ' + Math.round(PV.pr * 100) + '% (fisso, ancora da imparare)');

        if (!bestEl) return;
        var names = Object.keys(PV.loads).sort(function (a, b) { return PV.loads[a] - PV.loads[b]; });
        var rows = names.map(function (name) {
          var need = PV.loads[name], from = -1, to = -1, best = null;
          for (var k = 0; k < hz.length; k++) {
            var surplus = hz[k].pvW - PV.baseW;
            if (!best || surplus > best.surplus) best = { s: hz[k], surplus: surplus };
            if (surplus >= need) { if (from < 0) from = k; to = k; }
            else if (from >= 0) break;
          }
          var when, color;
          if (from >= 0) {
            var a = hz[from].start, b = hz[to].start + 3600000;
            when = (a <= now ? 'adesso' : 'dalle ' + hh(a)) + ' alle ' + hh(b);
            color = 'var(--accent-green)';
          } else if (best && best.surplus > 0) {
            when = 'meglio alle ' + hh(best.s.start) + ' (+' + fmtPvW(best.surplus) + ')';
            color = 'var(--accent-yellow)';
          } else {
            when = 'poco sole ' + day;
            color = 'var(--text-muted)';
          }
          return '<div class="load-best-row"><span>' + name + '</span><b style="color:' + color + ';">'
            + when + '</b></div>';
        });
        bestEl.innerHTML = '<div class="load-best-head">Ora migliore ' + day
          + (peak && peak.pvW >= 50 ? ' · FV max ~' + fmtPvW(peak.pvW) + ' alle ' + hh(peak.start) : '')
          + '</div>' + rows.join('');
        bestEl.style.display = '';
      }

      function renderPvWeek(hourly) {
        var box = document.getElementById('pv-week');
        if (!box) return;
        var h = hourly && hourly.hourly;
        var times = h && h.time, gti = h && h.global_tilted_irradiance;
        if (!times || !gti) {
          box.innerHTML = '';
          setText('pv-week-caption', 'Previsione non disponibile');
          return;
        }

        var now = new Date(), days = [], byKey = {};
        for (var k = 0; k < 7; k++) {
          var d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + k);
          days.push(byKey[d.toDateString()] = { date: d, wh: 0, done: 0, n: 0 });
        }

        var msNow = now.getTime(), hourNow = now.getHours();
        var o = window.pvHourly, measured = !!(o && o.pv && o.pv.today
          && (o.hour === hourNow || o.hour === hourNow - 1));
        if (measured) {
          for (var m = 0; m <= hourNow; m++) days[0].done += num(o.pv.today[m]) || 0;
          days[0].n = 1;
        }

        for (var i = 0; i < times.length; i++) {
          var g = num(gti[i]);
          var end = ts(times[i]), start = end - 3600000;
          var day = byKey[new Date(start).toDateString()];
          if (g === null || !day) continue;
          var frac = 1;
          if (measured && day === days[0]) {
            if (end <= msNow) continue;
            if (start < msNow) frac = (end - msNow) / 3600000;
          }
          day.wh += g * PV.kwp * prAt(start) * frac;
          day.n++;
        }

        var peak = 0, total = 0, known = 0;
        days.forEach(function (x) {
          if (!x.n) return;
          var sum = x.done + x.wh;
          total += sum; known++;
          if (sum > peak) peak = sum;
        });

        box.innerHTML = days.map(function (x, idx) {
          var name = idx === 0 ? 'Oggi'
            : x.date.toLocaleDateString('it-IT', { weekday: 'short' }) + ' ' + x.date.getDate();
          var sum = x.done + x.wh;
          var val = x.n ? (sum / 1000).toFixed(1) : '—';
          var bars = '';
          if (x.n && peak > 0) {
            if (x.done > 0) {
              bars += '<div class="fc-bar" style="width:' + (x.done / peak * 100).toFixed(1) + '%"></div>';
              if (x.wh > 0) {
                bars += '<div class="fc-bar fc-bar-rest" style="width:' + (x.wh / peak * 100).toFixed(1) + '%"></div>';
              }
            } else {
              bars = '<div class="fc-bar' + (idx === 0 && measured ? ' fc-bar-rest' : '') + '" style="width:'
                + Math.max(x.wh > 0 ? 2 : 0, x.wh / peak * 100).toFixed(1) + '%"></div>';
            }
          }
          return '<div class="fc-row' + (idx === 0 ? ' fc-today' : '') + '" title="'
            + x.date.toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric', month: 'long' })
            + ': ' + val + ' kWh'
            + (idx === 0 && measured ? ' (' + (x.done / 1000).toFixed(1) + ' prodotti, ' + (x.wh / 1000).toFixed(1) + ' previsti)' : '')
            + '"><span class="fc-day">' + name + '</span>'
            + '<div class="fc-track">' + bars + '</div>'
            + '<span class="fc-val">' + val + '</span></div>';
        }).join('');
        setText('pv-week-caption', !known ? 'Previsione non disponibile'
          : (measured ? 'Oggi: ' + (days[0].done / 1000).toFixed(1) + ' prodotti + '
              + (days[0].wh / 1000).toFixed(1) + ' previsti · ' : 'kWh per giornata intera · ')
            + 'totale ' + (total / 1000).toFixed(1) + ' kWh');
      }

      function get(url) {
        return fetch(url, { cache: 'no-store' })
          .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
          .catch(function () { return null; });
      }

      function load() {
        Promise.all([get(URL), get(URL_H)])
          .then(function (res) { renderSky(res[1]); renderSolar(res[1]); renderPvWeek(res[1]); render(res[0], res[1]); })
          .catch(function () { fail('Previsione non disponibile'); });
      }

      load();
      setInterval(function () { if (!document.hidden) load(); }, REFRESH_MS);
    })();
  </script>
<script src="visite.js?v=2" defer></script>
</body>

</html>
