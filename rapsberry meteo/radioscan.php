<?php
// Radio scan 433 MHz: shows every device decoded by rtl_433 via the Nooelec RTL-SDR v5.
// Data comes from /run/rtl433/devices.json, written by rtl433-collector.service.
const STATE_FILE = '/run/rtl433/devices.json';

// IPv4 addresses of the Ethernet and Wi-Fi interfaces, plus the Wi-Fi network name.
function network_info(): array {
    $out = ['eth' => [], 'wifi' => [], 'ssid' => ''];
    foreach (net_get_interfaces() ?: [] as $name => $iface) {
        $kind = str_starts_with($name, 'eth') || str_starts_with($name, 'en') ? 'eth'
              : (str_starts_with($name, 'wl') ? 'wifi' : null);
        if (!$kind) continue;
        foreach ($iface['unicast'] ?? [] as $u) {
            if (($u['family'] ?? 0) === AF_INET && !empty($u['address'])) $out[$kind][] = $u['address'];
        }
    }
    $ssid = @shell_exec('nmcli -t -g GENERAL.CONNECTION device show wlan0 2>/dev/null');
    $out['ssid'] = trim((string)$ssid);
    // Wi-Fi signal in dBm, from the kernel ("wlan0: 0000   34.  -76.  -256 ...").
    $out['rssi'] = null;
    foreach (@file('/proc/net/wireless') ?: [] as $line) {
        if (preg_match('/^\s*wlan0:\s+\S+\s+\S+\s+(-?\d+)\./', $line, $m)) $out['rssi'] = (int)$m[1];
    }
    return $out;
}

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $raw = @file_get_contents(STATE_FILE);
    $head = '{"now":' . json_encode(microtime(true)) . ',"net":' . json_encode(network_info());
    if ($raw === false) {
        echo $head . ',"error":' . json_encode('Nessun dato: il servizio rtl433-collector non è attivo?') . '}';
    } else {
        // Splice server time and network info in, so "x s ago" does not depend on the browser clock.
        echo $head . ',' . substr($raw, 1);
    }
    exit;
}
$net = network_info();
header('Cache-Control: no-store');
?><!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Radio Scan</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500&family=Roboto+Mono:wght@500&display=swap" rel="stylesheet">
<style>
:root {
  --md-primary: #006a6a; --md-on-primary: #ffffff;
  --md-primary-container: #9cf1f0; --md-on-primary-container: #002020;
  --md-secondary-container: #cce8e7; --md-on-secondary-container: #051f1f;
  --md-error: #ba1a1a; --md-tertiary: #4b607c;
  --md-surface: #f4fbfa; --md-on-surface: #161d1d; --md-on-surface-variant: #3f4948;
  --md-surface-container: #e9efee; --md-surface-container-low: #eff5f4;
  --md-outline: #6f7979; --md-outline-variant: #bec9c8;
  --ok: #2e9d4f; --warn: #e0a100;
}
@media (prefers-color-scheme: dark) {
  :root {
    --md-primary: #80d5d4; --md-on-primary: #003737;
    --md-primary-container: #004f4f; --md-on-primary-container: #9cf1f0;
    --md-secondary-container: #324b4b; --md-on-secondary-container: #cce8e7;
    --md-error: #ffb4ab; --md-tertiary: #b3c8e8;
    --md-surface: #0e1514; --md-on-surface: #dde4e3; --md-on-surface-variant: #bec9c8;
    --md-surface-container: #1a2121; --md-surface-container-low: #161d1d;
    --md-outline: #889392; --md-outline-variant: #3f4948;
  }
}
* { box-sizing: border-box; }
body { margin: 0; background: var(--md-surface); color: var(--md-on-surface);
  font-family: Roboto, system-ui, -apple-system, "Segoe UI", sans-serif; }
.top-app-bar { height: 64px; padding: 0 16px; display: flex; align-items: center; gap: 12px;
  background: var(--md-surface-container); }
.top-app-bar h1 { font-size: 22px; font-weight: 400; margin: 0; flex: 1; }
main { max-width: 1200px; margin: 0 auto; padding: 16px; display: grid; gap: 16px; }
.card { background: var(--md-surface-container-low); border-radius: 12px; padding: 16px;
  box-shadow: 0 1px 2px rgba(0,0,0,.3), 0 1px 3px 1px rgba(0,0,0,.15); }
.stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; }
@media (max-width: 700px) { .stats { grid-template-columns: repeat(2, 1fr); } }
.stat .label { font-size: 12px; font-weight: 500; letter-spacing: .5px; color: var(--md-on-surface-variant); text-transform: uppercase; }
.stat .value { font-family: "Roboto Mono", ui-monospace, monospace; font-size: 28px; font-weight: 500; margin-top: 4px; }
.stat.hero { background: var(--md-primary-container); color: var(--md-on-primary-container); box-shadow: none; }
.stat.hero .label { color: inherit; opacity: .8; }
.chip { display: inline-flex; align-items: center; gap: 8px; height: 32px; padding: 0 12px;
  border: 1px solid var(--md-outline-variant); border-radius: 8px; font-size: 14px; font-weight: 500; white-space: nowrap; }
.chip.net b { font-weight: 500; }
@media (max-width: 700px) {
  .top-app-bar { height: auto; flex-wrap: wrap; padding: 12px 16px; }
  .top-app-bar h1 { flex-basis: 100%; }
}
.chip .dot { width: 8px; height: 8px; border-radius: 50%; background: var(--md-outline); }
.chip[data-s="ok"] .dot { background: var(--ok); }
.chip[data-s="warn"] .dot { background: var(--warn); }
.chip[data-s="err"] .dot { background: var(--md-error); }
.toolbar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
.toolbar h2 { font-size: 16px; font-weight: 500; margin: 0; }
.segmented { display: inline-flex; border: 1px solid var(--md-outline); border-radius: 20px; overflow: hidden; }
.segmented button { height: 36px; padding: 0 14px; border: 0; background: transparent; cursor: pointer;
  font: 500 14px Roboto, system-ui, sans-serif; color: var(--md-on-surface); }
.segmented button + button { border-left: 1px solid var(--md-outline); }
.segmented button[aria-pressed="true"] { background: var(--md-secondary-container); color: var(--md-on-secondary-container); }
input[type=search] { height: 36px; padding: 0 12px; border-radius: 8px; border: 1px solid var(--md-outline);
  background: transparent; color: inherit; font: 14px Roboto, system-ui, sans-serif; min-width: 200px; }
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
th { text-align: left; font-size: 12px; font-weight: 500; letter-spacing: .4px; text-transform: uppercase;
  color: var(--md-on-surface-variant); padding: 8px; border-bottom: 1px solid var(--md-outline-variant); white-space: nowrap; }
td { padding: 10px 8px; border-bottom: 1px solid var(--md-outline-variant); vertical-align: top; }
tr.stale td { opacity: .55; }
.model { font-weight: 500; }
.ident, .muted { color: var(--md-on-surface-variant); font-size: 12px; }
.mono { font-family: "Roboto Mono", ui-monospace, monospace; }
.readings { display: flex; flex-wrap: wrap; gap: 6px; }
.rd { background: var(--md-surface-container); border-radius: 6px; padding: 2px 8px; font-size: 13px; white-space: nowrap; }
.rd b { font-weight: 500; }
.bars { display: inline-flex; gap: 2px; align-items: flex-end; height: 14px; margin-right: 6px; vertical-align: middle; }
.bars i { width: 4px; background: var(--md-outline-variant); border-radius: 1px; }
.bars i.on { background: var(--md-primary); }
.empty { text-align: center; padding: 32px; color: var(--md-on-surface-variant); }
.events { font-size: 13px; max-height: 320px; overflow-y: auto; }
.events div { padding: 4px 0; border-bottom: 1px solid var(--md-outline-variant); }
.err { color: var(--md-error); }
</style>
</head>
<body>
<header class="top-app-bar">
  <h1>Radio Scan</h1>
  <?php $ipList = fn($a) => $a ? htmlspecialchars(implode(', ', $a)) : 'non connesso'; ?>
  <span class="chip net" id="ipEth" data-s="<?= $net['eth'] ? 'ok' : 'err' ?>"><span class="dot"></span>Ethernet <b class="mono"><?= $ipList($net['eth']) ?></b></span>
  <span class="chip net" id="ipWifi" data-s="<?= $net['wifi'] ? 'ok' : 'err' ?>"><span class="dot"></span>Wi-Fi<?= $net['ssid'] ? ' ' . htmlspecialchars($net['ssid']) : '' ?> <b class="mono"><?= $ipList($net['wifi']) ?></b><?= $net['rssi'] !== null ? ' <span class="mono">' . $net['rssi'] . ' dBm</span>' : '' ?></span>
  <a class="chip" href="sensori.php" style="color:inherit;text-decoration:none">Sensori</a>
  <span class="chip" id="status" data-s="warn"><span class="dot"></span><span id="statusText">Connessione…</span></span>
</header>
<main>
  <section class="stats">
    <div class="card stat hero"><div class="label">Dispositivi trovati</div><div class="value" id="sTotal">–</div></div>
    <div class="card stat"><div class="label">Attivi (ultimi 5 min)</div><div class="value" id="sActive">–</div></div>
    <div class="card stat"><div class="label">Pacchetti ricevuti</div><div class="value" id="sPackets">–</div></div>
    <div class="card stat"><div class="label">Frequenza</div><div class="value" id="sFreq">–</div></div>
  </section>

  <section class="card">
    <div class="toolbar">
      <h2>Dispositivi</h2>
      <input type="search" id="filter" placeholder="Filtra per modello, ID, valore…">
      <div class="segmented" id="window" role="group" aria-label="Periodo">
        <button data-w="300">5 min</button>
        <button data-w="3600">1 h</button>
        <button data-w="86400" aria-pressed="true">24 h</button>
        <button data-w="0">Tutti</button>
      </div>
    </div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Dispositivo</th><th>Ultimi valori</th><th>Segnale</th><th>Pacchetti</th><th>Ultima ricezione</th><th>Prima ricezione</th></tr></thead>
        <tbody id="rows"><tr><td colspan="6" class="empty">Caricamento…</td></tr></tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <div class="toolbar"><h2>Ultimi pacchetti</h2></div>
    <div class="events mono" id="events"></div>
  </section>
</main>
<script>
const LABELS = {
  temperature_C: ['Temp', v => v.toFixed(1) + ' °C'],
  temperature_F: ['Temp', v => ((v - 32) / 1.8).toFixed(1) + ' °C'],
  humidity: ['Umidità', v => v + ' %'],
  battery_ok: ['Batteria', v => v ? 'OK' : 'bassa'],
  pressure_hPa: ['Pressione', v => v.toFixed(1) + ' hPa'],
  wind_avg_km_h: ['Vento', v => v.toFixed(1) + ' km/h'],
  wind_avg_m_s: ['Vento', v => (v * 3.6).toFixed(1) + ' km/h'],
  wind_max_km_h: ['Raffica', v => v.toFixed(1) + ' km/h'],
  wind_max_m_s: ['Raffica', v => (v * 3.6).toFixed(1) + ' km/h'],
  wind_dir_deg: ['Direzione', v => v + '°'],
  rain_mm: ['Pioggia', v => v.toFixed(1) + ' mm'],
  light_lux: ['Luce', v => v + ' lx'],
  uv: ['UV', v => v],
  moisture: ['Umidità suolo', v => v + ' %'],
};
const IDENT_LABELS = { id: 'ID', channel: 'Canale', subtype: 'Tipo', house_id: 'Casa', address: 'Indirizzo', unit: 'Unità' };

let data = null, win = 86400;
const $ = id => document.getElementById(id);
const esc = s => String(s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));

function ago(sec) {
  sec = Math.max(0, Math.round(sec));
  if (sec < 60) return sec + ' s fa';
  if (sec < 3600) return Math.floor(sec / 60) + ' min fa';
  if (sec < 86400) return Math.floor(sec / 3600) + ' h ' + Math.floor(sec % 3600 / 60) + ' min fa';
  return Math.floor(sec / 86400) + ' g fa';
}
const clock = t => new Date(t * 1000).toLocaleString('it-IT', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });

function fmtReading(k, v) {
  const l = LABELS[k];
  if (l && typeof v !== 'object') {
    try { return `<span class="rd">${esc(l[0])} <b>${esc(l[1](v))}</b></span>`; } catch (e) {}
  }
  if (typeof v === 'object') v = JSON.stringify(v);
  return `<span class="rd">${esc(k)} <b>${esc(v)}</b></span>`;
}

function bars(snr) {
  // SNR in dB -> 0..4 bars
  const n = snr == null ? 0 : snr >= 20 ? 4 : snr >= 14 ? 3 : snr >= 9 ? 2 : snr > 0 ? 1 : 0;
  return '<span class="bars">' + [6, 9, 12, 14].map((h, i) => `<i style="height:${h}px" class="${i < n ? 'on' : ''}"></i>`).join('') + '</span>';
}

function render() {
  if (!data) return;
  const now = data.now;
  const q = $('filter').value.trim().toLowerCase();
  const all = Object.entries(data.devices || {});
  const list = all
    .filter(([, d]) => !win || now - d.last_seen <= win)
    .filter(([k, d]) => !q || (k + ' ' + JSON.stringify(d.readings)).toLowerCase().includes(q))
    .sort((a, b) => b[1].last_seen - a[1].last_seen);

  $('sTotal').textContent = all.length;
  $('sActive').textContent = all.filter(([, d]) => now - d.last_seen <= 300).length;
  $('sPackets').textContent = all.reduce((s, [, d]) => s + d.count, 0);
  $('sFreq').textContent = (data.frequency || '').split(/\s+/).filter(Boolean)
    .map(f => f.replace(/M$/, '')).join(' + ') + ' MHz';

  $('rows').innerHTML = list.length ? list.map(([k, d]) => {
    const id = Object.entries(d.ident).filter(([f]) => f !== 'model')
      .map(([f, v]) => `${IDENT_LABELS[f] || f} ${esc(v)}`).join(' · ');
    const rd = Object.entries(d.readings || {}).map(([f, v]) => fmtReading(f, v)).join('');
    const s = d.signal || {};
    const sig = s.rssi != null
      ? `${bars(s.snr)}<span class="mono">${s.rssi.toFixed(1)} dB</span><div class="muted">SNR ${s.snr != null ? s.snr.toFixed(1) : '–'} dB · ${s.freq ? s.freq.toFixed(3) + ' MHz' : s.band ? '~' + esc(s.band.replace(/M$/, '')) + ' MHz' : ''} ${esc(s.mod || '')}</div>`
      : '–';
    const stale = now - d.last_seen > 600 ? 'stale' : '';
    return `<tr class="${stale}">
      <td><div class="model">${esc(d.ident.model)}</div><div class="ident">${id || '—'}${s.protocol ? ' · prot. ' + esc(s.protocol) : ''}</div></td>
      <td><div class="readings">${rd || '<span class="muted">—</span>'}</div></td>
      <td>${sig}</td>
      <td class="mono">${d.count}</td>
      <td>${ago(now - d.last_seen)}<div class="muted">${clock(d.last_seen)}</div></td>
      <td class="muted">${clock(d.first_seen)}</td>
    </tr>`;
  }).join('') : `<tr><td colspan="6" class="empty">${all.length ? 'Nessun dispositivo in questo periodo.' : 'Nessun dispositivo ricevuto finora. In ascolto…'}</td></tr>`;

  $('events').innerHTML = (data.events || []).slice(-40).reverse().map(e =>
    `<div><span class="muted">${clock(e.t)}</span> ${esc(e.model)} ${esc(e.key.split('|').filter(p => !p.startsWith('model=')).join(' '))} — ${esc(Object.entries(e.readings || {}).map(([k, v]) => k + '=' + (typeof v === 'object' ? JSON.stringify(v) : v)).join(' '))}</div>`
  ).join('') || '<div class="muted">Nessun pacchetto.</div>';
}

function setStatus(s, text) { $('status').dataset.s = s; $('statusText').textContent = text; }

async function poll() {
  try {
    const r = await fetch('radioscan.php?format=json', { cache: 'no-store' });
    const j = await r.json();
    if (j.net) {
      const set = (el, label, ips, rssi) => {
        // Dot colour follows the signal when there is one: below -75 dBm the
        // link drops now and then (gateway lost 2-3 min on 2026-12-08 at -76).
        $(el).dataset.s = !ips.length ? 'err' : rssi == null || rssi >= -67 ? 'ok' : rssi >= -75 ? 'warn' : 'err';
        $(el).innerHTML = `<span class="dot"></span>${esc(label)} <b class="mono">${ips.length ? esc(ips.join(', ')) : 'non connesso'}</b>`
          + (rssi != null ? ` <span class="mono">${esc(rssi)} dBm</span>` : '');
      };
      set('ipEth', 'Ethernet', j.net.eth);
      set('ipWifi', 'Wi-Fi' + (j.net.ssid ? ' ' + j.net.ssid : ''), j.net.wifi, j.net.rssi);
    }
    if (j.error) { setStatus('err', j.error); }
    else {
      data = j;
      const age = j.now - j.updated;
      if (j.status !== 'running') setStatus('warn', 'Ricevitore: ' + j.status);
      else if (age > 30) setStatus('err', 'Ricevitore fermo da ' + ago(age).replace(' fa', ''));
      else setStatus('ok', 'In ascolto');
      render();
    }
  } catch (e) { setStatus('err', 'Errore di connessione'); }
}

$('window').addEventListener('click', e => {
  const b = e.target.closest('button'); if (!b) return;
  for (const x of $('window').children) x.setAttribute('aria-pressed', x === b);
  win = +b.dataset.w; render();
});
$('filter').addEventListener('input', render);
poll(); setInterval(poll, 3000);
</script>
</body>
</html>
