<?php
// Local hub for energy management and the thermostat: one card per function,
// each showing its live state and opening its own page.
//
// Reads only the small state files the services already keep (RAM except
// shelly_emu.json and prese.json): it writes nothing and controls nothing.
// Every command stays on the page the card opens.
date_default_timezone_set('Europe/Rome');   // PHP on the Pi is UTC; crono's times are local

const SRC = [
    'energy' => '/dev/shm/energy_latest.json',     // mqtt_receiver.py, Shelly Pro EM-50
    'battery' => '/dev/shm/battery_latest.json',   // mqtt_receiver.py, Venus E
    'emu' => '/dev/shm/shelly_emu_state.json',     // shelly_emulator.py
    'emu_cfg' => '/var/www/html/shelly_emu.json',  // shelly_emu.php
    'crono' => '/dev/shm/crono_state.json',        // crono_watcher.py
    'prenota' => '/dev/shm/prenota.json',          // prenota.py
];
const PLUGS = '/var/www/html/prese.json';

function read_json(string $path): ?array
{
    $j = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
    return is_array($j) ? $j : null;
}

if (isset($_GET['data'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $d = ['now' => time()];
    foreach (SRC as $k => $path) $d[$k] = read_json($path);
    // One "ts" (unix seconds) per source, whatever each one calls it.
    foreach (['energy' => 'timestamp', 'battery' => 'timestamp', 'crono' => 'updated'] as $k => $f) {
        if ($d[$k] && isset($d[$k][$f])) $d[$k]['ts'] = strtotime((string)$d[$k][$f]) ?: null;
    }
    if ($d['emu']) unset($d['emu']['history'], $d['emu']['clients']);   // not needed here
    echo json_encode($d);
    exit;
}

$plugs = read_json(PLUGS) ?? [];
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="color-scheme" content="light dark">
  <meta name="theme-color" content="#f8f9ff" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#111418" media="(prefers-color-scheme: dark)">
  <title>Energia e cronotermostato</title>
  <!-- Installable as an app: "Aggiungi alla schermata Home" on the phone. -->
  <link rel="manifest" href="gestione.webmanifest">
  <link rel="icon" type="image/png" sizes="192x192" href="gestione-icona-192.png">
  <link rel="apple-touch-icon" href="gestione-icona-180.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="Gestione">
  <style>
    /* Material 3 colour roles, as in shelly_emu.php. Written by hand: the page must work without internet. */
    :root {
      color-scheme: light dark;
      --primary: #0061a4; --primary-c: #d1e4ff; --on-primary-c: #001d36;
      --secondary-c: #d7e3f7; --on-secondary-c: #101c2b;
      --sun: #8a5100; --sun-c: #ffdcbe; --grid: #6b5778; --grid-c: #f2daff; --heat: #b3261e; --heat-c: #ffdad6;
      --error-c: #ffdad6; --on-error-c: #410002;
      --surface: #f8f9ff; --surface-low: #f2f3fa; --surface-c: #eceef4; --surface-high: #e6e8ee; --surface-highest: #e1e2e8;
      --on-surface: #191c20; --on-surface-v: #43474e; --outline-v: #c3c7cf;
    }
    @media (prefers-color-scheme: dark) {
      :root {
        --primary: #9ecaff; --primary-c: #00497d; --on-primary-c: #d1e4ff;
        --secondary-c: #3b4858; --on-secondary-c: #d7e3f7;
        --sun: #ffb871; --sun-c: #693c00; --grid: #d7bee4; --grid-c: #523f5f; --heat: #ffb4ab; --heat-c: #8c1d18;
        --error-c: #93000a; --on-error-c: #ffdad6;
        --surface: #111418; --surface-low: #191c20; --surface-c: #1d2024; --surface-high: #272a2f; --surface-highest: #32353a;
        --on-surface: #e1e2e8; --on-surface-v: #c3c7cf; --outline-v: #43474e;
      }
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font: 400 1rem/1.5 Roboto, system-ui, sans-serif; background: var(--surface); color: var(--on-surface); min-height: 100vh; -webkit-text-size-adjust: 100%; }
    svg { width: 24px; height: 24px; fill: currentColor; flex: none; }
    a { color: inherit; text-decoration: none; }
    :focus-visible { outline: 3px solid var(--primary); outline-offset: 2px; }

    .bar { position: sticky; top: 0; z-index: 2; display: flex; align-items: center; gap: .25rem; min-height: 64px; padding: 0 .25rem; padding-top: env(safe-area-inset-top); background: var(--surface); }
    .bar h1 { flex: 1; font-size: 1.375rem; font-weight: 400; line-height: 1.75rem; }
    .bar a { width: 48px; height: 48px; border-radius: 50%; display: grid; place-items: center; color: var(--on-surface-v); }
    .bar a:hover { background: var(--surface-high); }
    .bar small { font-size: .75rem; color: var(--on-surface-v); padding-right: .75rem; font-variant-numeric: tabular-nums; }

    main { max-width: 1040px; margin: 0 auto; padding: .25rem 1rem calc(2rem + env(safe-area-inset-bottom)); display: grid; gap: 1.5rem; }
    h2 { font-size: .875rem; font-weight: 500; line-height: 1.25rem; letter-spacing: .007em; color: var(--on-surface-v); margin: 0 0 .5rem .25rem; }

    .now { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .5rem; }
    .stat { background: var(--surface-c); border-radius: 12px; padding: .75rem 1rem; display: grid; grid-template-columns: auto 1fr; column-gap: .75rem; align-items: center; }
    .stat .ico { grid-row: span 3; width: 40px; height: 40px; border-radius: 50%; display: grid; place-items: center; background: var(--c-bg); color: var(--c); }
    .stat .ico svg { width: 22px; height: 22px; }
    .stat .l { font-size: .75rem; line-height: 1rem; font-weight: 500; color: var(--on-surface-v); }
    .stat .v { font-size: 1.5rem; line-height: 2rem; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .stat .s { font-size: .75rem; line-height: 1rem; min-height: 1rem; color: var(--on-surface-v); }
    .sun { --c: var(--sun); --c-bg: var(--sun-c); }
    .home { --c: var(--on-secondary-c); --c-bg: var(--secondary-c); }
    .grid { --c: var(--grid); --c-bg: var(--grid-c); }
    .batt { --c: var(--on-primary-c); --c-bg: var(--primary-c); }
    .heat { --c: var(--heat); --c-bg: var(--heat-c); }

    .cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 300px), 1fr)); gap: .75rem; }
    .card { display: flex; flex-direction: column; gap: .25rem; background: var(--surface-low); border-radius: 12px; padding: 1rem; min-height: 132px; transition: background .15s; }
    .card:hover { background: var(--surface-high); }
    .card .top { display: flex; align-items: center; gap: .75rem; margin-bottom: .25rem; }
    .card .top .ico { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; background: var(--c-bg); color: var(--c); }
    .card .top b { flex: 1; font-weight: 500; }
    .card .top > svg { color: var(--on-surface-v); }
    .card .v { font-size: 1.375rem; line-height: 1.75rem; font-variant-numeric: tabular-nums; }
    .card .s { font-size: .875rem; line-height: 1.25rem; color: var(--on-surface-v); }
    .chip { font-size: .75rem; line-height: 1rem; font-weight: 500; padding: .25rem .625rem; border-radius: 8px; background: var(--surface-highest); color: var(--on-surface-v); white-space: nowrap; }
    .chip.on { background: var(--primary-c); color: var(--on-primary-c); }
    .chip.hot { background: var(--heat-c); color: var(--heat); }
    .chip.bad { background: var(--error-c); color: var(--on-error-c); }

    .links { background: var(--surface-low); border-radius: 12px; overflow: hidden; }
    .links a { display: flex; align-items: center; gap: 1rem; min-height: 56px; padding: .5rem 1rem; }
    .links a + a { border-top: 1px solid var(--outline-v); }
    .links a:hover { background: var(--surface-high); }
    .links span { flex: 1; }
    .links small { display: block; font-size: .75rem; line-height: 1rem; color: var(--on-surface-v); }
    .links svg { color: var(--on-surface-v); }

    @media (min-width: 720px) {
      .now { grid-template-columns: repeat(4, minmax(0, 1fr)); }
      main { padding-left: 1.5rem; padding-right: 1.5rem; }
      .bar { padding-left: .75rem; padding-right: .75rem; }
    }
    @media (prefers-reduced-motion: reduce) { * { transition: none !important; } }
  </style>
</head>

<body>
  <svg width="0" height="0" style="position:absolute" aria-hidden="true">
    <symbol id="i-sun" viewBox="0 0 24 24"><path d="M6.76 4.84l-1.8-1.79-1.41 1.41 1.79 1.79zM4 10.5H1v2h3zm9-9.95h-2V3.5h2zm7.45 3.91l-1.41-1.41-1.79 1.79 1.41 1.41zm-3.21 13.7l1.79 1.8 1.41-1.41-1.8-1.79zM20 10.5v2h3v-2zm-8-5c-3.31 0-6 2.69-6 6s2.69 6 6 6 6-2.69 6-6-2.69-6-6-6zm-1 16.95h2V19.5h-2zm-7.45-3.91l1.41 1.41 1.79-1.8-1.41-1.41z"/></symbol>
    <symbol id="i-home" viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></symbol>
    <symbol id="i-grid" viewBox="0 0 24 24"><path d="M16.01 7L16 3h-2v4h-4V3H8v4h-.01C7 6.99 6 7.99 6 8.99v5.49L9.5 18v3h5v-3l3.5-3.51v-5.5c0-1-1-2-1.99-1.99z"/></symbol>
    <symbol id="i-batt" viewBox="0 0 24 24"><path d="M15.67 4H14V2h-4v2H8.33C7.6 4 7 4.6 7 5.33v15.33C7 21.4 7.6 22 8.33 22h7.33c.74 0 1.34-.6 1.34-1.33V5.33C17 4.6 16.4 4 15.67 4z"/></symbol>
    <symbol id="i-meter" viewBox="0 0 24 24"><path d="M20.38 8.57l-1.23 1.85a8 8 0 0 1-.22 7.58H5.07A8 8 0 0 1 15.58 6.85l1.85-1.23A10 10 0 0 0 3.35 19a2 2 0 0 0 1.72 1h13.85a2 2 0 0 0 1.74-1 10 10 0 0 0-.27-10.44zm-9.79 6.84a2 2 0 0 0 2.83 0l5.66-8.49-8.49 5.66a2 2 0 0 0 0 2.83z"/></symbol>
    <symbol id="i-thermo" viewBox="0 0 24 24"><path d="M15 13V5c0-1.66-1.34-3-3-3S9 3.34 9 5v8c-1.21.91-2 2.37-2 4 0 2.76 2.24 5 5 5s5-2.24 5-5c0-1.63-.79-3.09-2-4zm-4-8c0-.55.45-1 1-1s1 .45 1 1h-1v1h1v2h-1v1h1v2h-2z"/></symbol>
    <symbol id="i-plug" viewBox="0 0 24 24"><path d="M16 7V3h-2v4h-4V3H8v4h-.01C6.9 6.99 6 7.89 6 8.98v5.52L9.5 18v3h5v-3l3.5-3.5V9c0-1.1-.9-2-2-2z"/></symbol>
    <symbol id="i-schedule" viewBox="0 0 24 24"><path d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z"/></symbol>
    <symbol id="i-bolt" viewBox="0 0 24 24"><path d="M11 21h-1l1-7H7.5c-.9 0-.6-.7-.3-1.2L13 3h1l-1 7h3.5c.5 0 .6.3.4.7z"/></symbol>
    <symbol id="i-next" viewBox="0 0 24 24"><path d="M10 6L8.59 7.41 13.17 12l-4.58 4.59L10 18l6-6z"/></symbol>
  </svg>

  <header class="bar">
    <a href="index.php" aria-label="Torna alla stazione meteo"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11H7.8l5.6-5.6L12 4l-8 8 8 8 1.4-1.4L7.8 13H20z"/></svg></a>
    <h1>Energia e cronotermostato</h1>
    <small id="age" role="status"></small>
  </header>

  <main>
    <section aria-labelledby="h-now">
      <h2 id="h-now">Adesso</h2>
      <div class="now">
        <div class="stat sun"><span class="ico"><svg aria-hidden="true"><use href="#i-sun"/></svg></span><span class="l">Sole</span><span class="v" id="pv">–</span><span class="s" id="pv-s"></span></div>
        <div class="stat home"><span class="ico"><svg aria-hidden="true"><use href="#i-home"/></svg></span><span class="l">Casa</span><span class="v" id="casa">–</span><span class="s" id="casa-s"></span></div>
        <div class="stat grid"><span class="ico"><svg aria-hidden="true"><use href="#i-grid"/></svg></span><span class="l">Rete</span><span class="v" id="rete">–</span><span class="s" id="rete-s"></span></div>
        <div class="stat batt"><span class="ico"><svg aria-hidden="true"><use href="#i-batt"/></svg></span><span class="l">Batteria</span><span class="v" id="soc">–</span><span class="s" id="soc-s"></span></div>
      </div>
    </section>

    <section aria-labelledby="h-energy">
      <h2 id="h-energy">Energia</h2>
      <div class="cards">
        <a class="card batt" href="batteria.php">
          <span class="top"><span class="ico"><svg aria-hidden="true"><use href="#i-batt"/></svg></span><b>Batteria</b><span class="chip" id="b-chip">–</span><svg aria-hidden="true"><use href="#i-next"/></svg></span>
          <span class="v" id="b-v">–</span><span class="s" id="b-s"></span>
        </a>
        <a class="card grid" href="shelly_emu.php">
          <span class="top"><span class="ico"><svg aria-hidden="true"><use href="#i-meter"/></svg></span><b>Shelly simulato</b><span class="chip" id="e-chip">–</span><svg aria-hidden="true"><use href="#i-next"/></svg></span>
          <span class="v" id="e-v">–</span><span class="s" id="e-s"></span>
        </a>
        <?php foreach ($plugs as $key => $p): ?>
        <a class="card sun" href="presa.php?p=<?= rawurlencode((string)$key) ?>" data-plug="<?= $h($key) ?>">
          <span class="top"><span class="ico"><svg aria-hidden="true"><use href="#i-plug"/></svg></span><b><?= $h($p['nome'] ?? $key) ?></b><span class="chip" data-f="chip">–</span><svg aria-hidden="true"><use href="#i-next"/></svg></span>
          <span class="v" data-f="v">–</span><span class="s" data-f="s"></span>
        </a>
        <?php endforeach; ?>
      </div>
    </section>

    <section aria-labelledby="h-crono">
      <h2 id="h-crono">Cronotermostato ufficio</h2>
      <div class="cards">
        <a class="card heat" href="crono.php">
          <span class="top"><span class="ico"><svg aria-hidden="true"><use href="#i-thermo"/></svg></span><b>Cronotermostato</b><span class="chip" id="c-chip">–</span><svg aria-hidden="true"><use href="#i-next"/></svg></span>
          <span class="v" id="c-v">–</span><span class="s" id="c-s"></span>
        </a>
      </div>
    </section>

    <section aria-labelledby="h-more">
      <h2 id="h-more">Altre pagine</h2>
      <nav class="links" aria-labelledby="h-more">
        <a href="cronotermostato.php"><svg aria-hidden="true"><use href="#i-schedule"/></svg><span>Fasce orarie<small>Programma settimanale del cronotermostato</small></span><svg aria-hidden="true"><use href="#i-next"/></svg></a>
        <a href="carichi.php"><svg aria-hidden="true"><use href="#i-bolt"/></svg><span>Carichi<small>Registra i consumi degli elettrodomestici e trova l'ora migliore</small></span><svg aria-hidden="true"><use href="#i-next"/></svg></a>
        <a href="index.php"><svg aria-hidden="true"><use href="#i-home"/></svg><span>Stazione meteo<small>Dashboard principale</small></span><svg aria-hidden="true"><use href="#i-next"/></svg></a>
      </nav>
    </section>
  </main>

  <script>
    const $ = id => document.getElementById(id);
    const num = (v, d = 0) => Number(v).toLocaleString('it-IT', { minimumFractionDigits: d, maximumFractionDigits: d });
    const W = v => v == null ? '–' : (Math.abs(v) >= 1000 ? num(v / 1000, 2) + ' kW' : num(Math.round(v) || 0) + ' W');
    const hhmm = ts => new Date(ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
    const fresh = (src, now, max) => src && src.ts && now - src.ts <= max;
    function set(el, text) { if (el.textContent !== text) el.textContent = text; }   // no repeats for screen readers
    function chip(el, text, kind) { set(el, text); el.className = 'chip' + (kind ? ' ' + kind : ''); }

    function showNow(d) {
      const e = d.energy, b = d.battery, ok = fresh(e, d.now, 120), bok = fresh(b, d.now, 120);
      set($('pv'), ok ? W(e.pv_power) : '–');
      set($('pv-s'), ok ? (e.pv_power > 5 ? 'in produzione' : 'fermo') : 'nessun dato');
      set($('casa'), ok ? W(e.casa_power) : '–');
      set($('casa-s'), ok ? 'consumo' : '');
      set($('rete'), ok ? W(Math.abs(e.grid_power)) : '–');
      set($('rete-s'), ok ? (e.grid_power >= 0 ? 'prelievo' : 'immissione') : '');
      set($('soc'), bok && b.soc != null ? num(b.soc, 1) + '%' : '–');
      const ac = bok ? -b.ac_power : null;   // ac_power is negative while charging
      set($('soc-s'), !bok ? 'nessun dato' : ac > 5 ? 'in carica ' + W(ac) : ac < -5 ? 'in scarica ' + W(-ac) : 'ferma');
      set($('age'), ok ? 'agg. ' + hhmm(e.ts) : 'dati vecchi');
    }

    function showBattery(d) {
      const b = d.battery;
      if (!fresh(b, d.now, 120)) { chip($('b-chip'), 'Nessun dato', 'bad'); set($('b-v'), '–'); set($('b-s'), 'Il ricevitore non ha dati recenti dalla batteria'); return; }
      const ac = -b.ac_power;
      chip($('b-chip'), ac > 5 ? 'In carica' : ac < -5 ? 'In scarica' : 'Ferma', Math.abs(ac) > 5 ? 'on' : '');
      set($('b-v'), num(b.soc, 1) + '% · ' + W(Math.abs(ac)));
      set($('b-s'), `Oggi caricati ${num(b.charge_today, 2)} kWh, ceduti ${num(b.discharge_today, 2)} kWh`);
    }

    // Same wording as shelly_emu.php's status card.
    function showEmu(d) {
      const s = d.emu, c = d.emu_cfg || {};
      if (!s || d.now - s.ts > 15) { chip($('e-chip'), 'Fermo', 'bad'); set($('e-v'), 'Servizio fermo'); set($('e-s'), 'La batteria è senza contatore'); return; }
      const winter = s.mode === 'inverno';
      chip($('e-chip'), winter ? 'Inverno' : 'Estate', winter ? 'on' : '');
      let v, t;
      if (s.forced) { v = 'Ricalibrazione'; t = s.paused ? 'Sospesa: riprende con il prelievo sotto 1000 W' : `Carica dalla rete a ${c.recal_w ?? 500} W fino al 100%`; }
      else if (s.charging && s.note === 'carica') { v = 'Carica dalla rete'; t = `Fino al ${c.soc_stop}%` + (s.limited ? ', ridotta per il prelievo massimo' : ''); }
      else if (s.note === 'blocco scarica') { v = 'Scarica bloccata'; t = `La carica dalla rete parte al ${c.soc_start}%`; }
      else if (s.small) { v = 'Consumo basso'; t = `Sotto ${c.min_discharge_w} W la batteria non scarica`; }
      else if (s.capped && s.cap_why === 'riserva') { v = 'Carica tenuta fino all\'alba'; t = (s.reserve && s.reserve.floor ? `Scesa al ${s.reserve.floor}%` : 'Sotto l\'80% al tramonto') + ' e poco sole previsto il giorno dopo'; }
      else if (s.capped) { v = 'Scarica limitata'; t = s.cap_why === 'pomeriggio' ? s.cap_w ? `Pomeriggio sotto il ${c.afternoon_soc}%: al massimo quanto il sole (${W(s.cap_w)})` : `Pomeriggio sotto il ${c.afternoon_soc}%, poco sole: non cede nulla` : `Di notte al massimo ${W(s.cap_w)}, per arrivare alle 9`; }
      else if (s.note !== 'letture reali') { v = 'Letture reali'; t = s.note; }
      else { v = 'Letture reali'; t = winter ? `Scarica bloccata dal ${c.soc_hold}%` + (s.night && s.night_cap_w ? `, adesso al massimo ${W(s.night_cap_w)}` : '') : 'Nessuna modifica'; }
      set($('e-v'), v);
      set($('e-s'), `${t} · inviati ${W(s.sent)}, reali ${W(s.real)}`);
    }

    function showPlugs(d) {
      const pr = d.prenota, all = pr && pr.prese || {}, ok = pr && d.now - pr.ts <= 120;
      for (const card of document.querySelectorAll('[data-plug]')) {
        const p = all[card.dataset.plug], f = n => card.querySelector(`[data-f="${n}"]`);
        if (!ok || !p) { chip(f('chip'), 'Nessun dato', 'bad'); set(f('v'), '–'); set(f('s'), 'Apri la pagina della presa'); continue; }
        let c, kind = '', t;
        if (p.online === false) { c = 'Non in linea'; kind = 'bad'; t = 'La presa non risponde'; }
        else if (!p.attiva) { c = 'Senza prenotazione'; t = 'Parte appena lo avvii'; }
        else if (p.stato === 'prenotata') { c = 'Prenotato'; kind = 'on'; t = p.avvio ? 'Sta partendo' : p.dopoCaldo ? 'Dopo il ' + p.dopoCaldo.n + '° riscaldamento della ' + p.dopoCaldo.nome.toLowerCase() + (p.partenza ? ', verso le ' + hhmm(p.partenza) : '') : 'Parte col sole' + (p.partenza || p.entro ? ' o alle ' + hhmm(p.partenza || p.entro) : ''); }
        else if (p.stato === 'attiva') { c = 'In funzione'; kind = 'on'; t = 'Partito alle ' + hhmm(p.partita) + (p.fase ? ' · ' + p.fase : ''); }
        else { c = p.fase ? 'In funzione' : 'Pronto'; kind = p.fase ? 'on' : ''; t = p.fase || (p.output === false ? 'Presa spenta' : 'Avvialo: il ciclo si prenota da solo'); }
        chip(f('chip'), c, kind);
        set(f('v'), p.output === false ? 'Spenta' : W(p.power));
        set(f('s'), t);
      }
    }

    function showCrono(d) {
      const c = d.crono;
      if (!fresh(c, d.now, 180)) { chip($('c-chip'), 'Nessun dato', 'bad'); set($('c-v'), '–'); set($('c-s'), 'crono_watcher.py non aggiorna lo stato'); return; }
      const on = c.heater === 'ON';
      chip($('c-chip'), c.actuator_problem ? 'Problema' : on ? 'Acceso' : 'Spento', c.actuator_problem ? 'bad' : on ? 'hot' : '');
      const t = v => v == null ? '–' : num(v, 1) + '°C';
      set($('c-v'), `${t(c.temp)} → ${t(c.target)}`);
      const mode = { auto: 'Automatico', manual: 'Manuale', off: 'Spento' }[c.mode] || c.mode;
      // override: {type 'set' | 'off', target, expires_at ISO in UTC}, from crono_watcher.py
      let ov = '';
      if (c.override) {
        const iso = String(c.override.expires_at || ''), end = Date.parse(/Z|[+-]\d\d:?\d\d$/.test(iso) ? iso : iso + 'Z');
        ov = ' · ' + (c.override.type === 'off' ? 'spento a mano' : 'eccezione') + (end ? ' fino alle ' + hhmm(end / 1000) : '');
      }
      set($('c-s'), (c.actuator_problem ? String(c.actuator_problem) : `Modo ${String(mode).toLowerCase()}`) + ov);
    }

    async function load() {
      if (document.hidden) return;
      let d;
      try { d = await (await fetch('gestione.php?data=1', { cache: 'no-store' })).json(); }
      catch (e) { set($('age'), 'Raspberry non raggiungibile'); return; }
      for (const f of [showNow, showBattery, showEmu, showPlugs, showCrono]) {
        try { f(d); } catch (e) { console.error(f.name, e); }   // one bad source must not blank the rest
      }
    }
    document.addEventListener('visibilitychange', load);
    load();
    setInterval(load, 3000);
  </script>
</body>

</html>
