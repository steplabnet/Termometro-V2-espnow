<?php
// Sensor roles: which 433 MHz id is Sole (main station), Ombra and Interno.
//
// Lists the Fine Offset devices rtl_433 hears (/run/rtl433/devices.json, the
// same filter meteo.py uses) and lets each role be fixed by hand. The choice is
// written to sensor_roles_manual.json; meteo.py reads it within a few seconds
// and keeps that id until it is changed here (no boot scan, no automatic
// switch) -- except for the station: when the chosen id goes silent and a
// station of the same model first heard after that is transmitting, it is the
// same WHx080 back with a new random id, and meteo.py rewrites the file with it
// (entry gets "followed_from"). "Automatico" removes the role from the file and meteo.py goes back
// to picking it by itself. sensor_roles.json (written by meteo.py) says which
// id is actually in use.
const STATE_FILE  = '/run/rtl433/devices.json';
const ROLES_FILE  = '/var/www/html/sensor_roles.json';
const MANUAL_FILE = '/var/www/html/sensor_roles_manual.json';
// role => kind of device it takes (meteo.py reads the station with wind/rain).
const ROLES = ['main' => 'station', 'ombra' => 'sensor', 'mobile' => 'sensor'];

function read_json(string $path): ?array {
    $raw = @file_get_contents($path);
    if ($raw === false) return null;
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

// Plausible Fine Offset devices, as RtlOutdoorWeather in meteo.py sees them.
function weather_devices(): array {
    $state = read_json(STATE_FILE);
    $out = [];
    foreach (($state['devices'] ?? []) as $dev) {
        $ident = $dev['ident'] ?? [];
        $r = $dev['readings'] ?? [];
        if (!str_starts_with((string)($ident['model'] ?? ''), 'Fineoffset-') || !isset($ident['id'])) continue;
        $t = $r['temperature_C'] ?? null;
        if (!is_numeric($t) || $t < -40 || $t > 70) continue;
        $kind = 'sensor';
        foreach ($r as $k => $_) {
            if (str_starts_with($k, 'wind_') || str_starts_with($k, 'rain_')) { $kind = 'station'; break; }
        }
        $key = $kind . ':' . (int)$ident['id'];
        // Same id from two models: keep the fresher one, like meteo.py.
        if (isset($out[$key]) && $out[$key]['last_seen'] >= ($dev['last_seen'] ?? 0)) continue;
        $out[$key] = [
            'kind' => $kind, 'id' => (int)$ident['id'], 'model' => $ident['model'],
            'channel' => $ident['channel'] ?? null,
            'readings' => $r, 'signal' => $dev['signal'] ?? [],
            'count' => $dev['count'] ?? 0,
            'first_seen' => $dev['first_seen'] ?? 0, 'last_seen' => $dev['last_seen'] ?? 0,
        ];
    }
    $list = array_values($out);
    usort($list, fn($a, $b) => $b['last_seen'] <=> $a['last_seen']);
    return [$list, $state !== null];
}

function role_ids(?array $file): array {
    $ids = [];
    foreach (ROLES as $role => $_) {
        $e = $file[$role] ?? null;
        if (is_array($e) && isset($e['id']) && is_int($e['id'])) $ids[$role] = $e;
    }
    return $ids;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $fail = function (string $msg) { http_response_code(400); echo json_encode(['error' => $msg]); exit; };
    $in = json_decode(file_get_contents('php://input'), true);
    $role = $in['role'] ?? null;
    $id = $in['id'] ?? null;
    if (!is_string($role) || !isset(ROLES[$role])) $fail('Ruolo non valido');
    if ($id !== null && (!is_int($id) || $id < 0 || $id > 255)) $fail('ID non valido');

    $manual = role_ids(read_json(MANUAL_FILE));
    if ($id === null) {
        unset($manual[$role]);
    } else {
        [$devices] = weather_devices();
        $known = false;
        foreach ($devices as $d) if ($d['kind'] === ROLES[$role] && $d['id'] === $id) $known = true;
        if (!$known) $fail('ID ' . $id . ' mai ricevuto come ' . (ROLES[$role] === 'station' ? 'stazione' : 'sensore'));
        foreach ($manual as $other => $e) {
            if ($other !== $role && ROLES[$other] === ROLES[$role] && $e['id'] === $id) {
                $fail('ID ' . $id . ' è già assegnato a mano a un altro ruolo');
            }
        }
        $manual[$role] = ['id' => $id, 'set_at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    // Atomic write: meteo.py must never read a half-written file.
    $tmp = MANUAL_FILE . '.tmp';
    $ok = file_put_contents($tmp, json_encode((object)$manual, JSON_PRETTY_PRINT) . "\n") !== false;
    if ($ok) { @chmod($tmp, 0644); $ok = rename($tmp, MANUAL_FILE); }
    if (!$ok) { http_response_code(500); echo json_encode(['error' => 'Scrittura di ' . MANUAL_FILE . ' fallita']); exit; }
    echo json_encode(['ok' => true, 'manual' => (object)$manual]);
    exit;
}

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    [$devices, $haveState] = weather_devices();
    echo json_encode([
        'now' => microtime(true),
        'receiver' => $haveState,
        'devices' => $devices,
        'roles' => (object)role_ids(read_json(ROLES_FILE)),
        'manual' => (object)role_ids(read_json(MANUAL_FILE)),
    ]);
    exit;
}
header('Cache-Control: no-store');
?><!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sensori</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500&family=Roboto+Mono:wght@500&display=swap" rel="stylesheet">
<style>
:root {
  --md-primary: #006a6a; --md-on-primary: #ffffff;
  --md-primary-container: #9cf1f0; --md-on-primary-container: #002020;
  --md-secondary-container: #cce8e7; --md-on-secondary-container: #051f1f;
  --md-error: #ba1a1a;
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
    --md-error: #ffb4ab;
    --md-surface: #0e1514; --md-on-surface: #dde4e3; --md-on-surface-variant: #bec9c8;
    --md-surface-container: #1a2121; --md-surface-container-low: #161d1d;
    --md-outline: #889392; --md-outline-variant: #3f4948;
  }
}
* { box-sizing: border-box; }
body { margin: 0; background: var(--md-surface); color: var(--md-on-surface);
  font-family: Roboto, system-ui, -apple-system, "Segoe UI", sans-serif; }
a { color: var(--md-primary); }
.top-app-bar { height: 64px; padding: 0 16px; display: flex; align-items: center; gap: 12px;
  background: var(--md-surface-container); }
.top-app-bar h1 { font-size: 22px; font-weight: 400; margin: 0; flex: 1; }
main { max-width: 1200px; margin: 0 auto; padding: 16px; display: grid; gap: 16px; }
.card { background: var(--md-surface-container-low); border-radius: 12px; padding: 16px;
  box-shadow: 0 1px 2px rgba(0,0,0,.3), 0 1px 3px 1px rgba(0,0,0,.15); }
.roles { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; }
@media (max-width: 800px) { .roles { grid-template-columns: 1fr; } }
.role h2 { font-size: 18px; font-weight: 500; margin: 0 0 2px; display: flex; align-items: center; gap: 8px; }
.role .sub { font-size: 12px; color: var(--md-on-surface-variant); margin-bottom: 12px; }
.role .now { font-family: "Roboto Mono", ui-monospace, monospace; font-size: 28px; font-weight: 500; }
.role .meta { font-size: 13px; color: var(--md-on-surface-variant); margin: 4px 0 12px; min-height: 18px; }
.role select { width: 100%; height: 40px; padding: 0 8px; border-radius: 8px; border: 1px solid var(--md-outline);
  background: var(--md-surface); color: inherit; font: 14px Roboto, system-ui, sans-serif; }
.role .msg { font-size: 13px; margin-top: 8px; min-height: 18px; }
.badge { display: inline-block; font-size: 11px; font-weight: 500; letter-spacing: .4px; text-transform: uppercase;
  padding: 2px 8px; border-radius: 10px; background: var(--md-surface-container); color: var(--md-on-surface-variant); }
.badge.manual { background: var(--md-primary-container); color: var(--md-on-primary-container); }
.badge.role { background: var(--md-secondary-container); color: var(--md-on-secondary-container); margin-right: 4px; }
.chip { display: inline-flex; align-items: center; gap: 8px; height: 32px; padding: 0 12px;
  border: 1px solid var(--md-outline-variant); border-radius: 8px; font-size: 14px; font-weight: 500; white-space: nowrap; }
.chip .dot { width: 8px; height: 8px; border-radius: 50%; background: var(--md-outline); }
.chip[data-s="ok"] .dot { background: var(--ok); }
.chip[data-s="warn"] .dot { background: var(--warn); }
.chip[data-s="err"] .dot { background: var(--md-error); }
.toolbar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; margin-bottom: 12px; }
.toolbar h2 { font-size: 16px; font-weight: 500; margin: 0; }
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
th { text-align: left; font-size: 12px; font-weight: 500; letter-spacing: .4px; text-transform: uppercase;
  color: var(--md-on-surface-variant); padding: 8px; border-bottom: 1px solid var(--md-outline-variant); white-space: nowrap; }
td { padding: 10px 8px; border-bottom: 1px solid var(--md-outline-variant); vertical-align: top; }
tr.stale td { opacity: .55; }
.mono { font-family: "Roboto Mono", ui-monospace, monospace; }
.muted { color: var(--md-on-surface-variant); font-size: 12px; }
.ok { color: var(--ok); } .warn { color: var(--warn); } .err { color: var(--md-error); }
.empty { text-align: center; padding: 32px; color: var(--md-on-surface-variant); }
label.toggle { font-size: 14px; display: inline-flex; gap: 6px; align-items: center; }
.help { font-size: 13px; color: var(--md-on-surface-variant); line-height: 1.5; margin: 0; }
</style>
</head>
<body>
<header class="top-app-bar">
  <h1>Sensori</h1>
  <a class="chip" href="radioscan.php">Radio Scan</a>
  <span class="chip" id="status" data-s="warn"><span class="dot"></span><span id="statusText">Connessione…</span></span>
</header>
<main>
  <section class="roles" id="roles"></section>

  <section class="card">
    <div class="toolbar">
      <h2>Dispositivi che trasmettono</h2>
      <label class="toggle"><input type="checkbox" id="showAll"> Mostra anche quelli fermi da più di 24 h</label>
    </div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>ID</th><th>Tipo</th><th>Ultimi valori</th><th>Segnale</th><th>Ultima ricezione</th><th>Prima ricezione</th><th>Ruolo</th></tr></thead>
        <tbody id="rows"><tr><td colspan="7" class="empty">Caricamento…</td></tr></tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <p class="help">Scegli un ID per fissare il ruolo: meteo.py lo usa entro pochi secondi e lo tiene finché non lo cambi qui,
    anche dopo un riavvio o se il sensore smette di trasmettere. Con <b>Automatico</b> il ruolo torna a essere scelto da meteo.py
    (all'avvio e quando l'ID in uso non si sente più). Il Sole è la stazione (temperatura, vento, pioggia); Ombra e Interno sono sensori
    di sola temperatura e umidità. Dopo un cambio pile un sensore trasmette con un ID nuovo: compare in alto nella tabella.
    Per il Sole c'è un'eccezione: se l'ID scelto tace da 20 minuti e compare una stazione dello stesso modello mai sentita prima,
    è la stessa stazione ripartita con un ID nuovo, e meteo.py la segue da solo (il ruolo resta Manuale, con il nuovo ID).</p>
  </section>
</main>
<script>
const ROLES = [
  { key: 'main',   name: 'Sole',    kind: 'station', sub: 'Stazione: temperatura, umidità, vento, pioggia' },
  { key: 'ombra',  name: 'Ombra',   kind: 'sensor',  sub: 'Sensore: temperatura e umidità' },
  { key: 'mobile', name: 'Interno', kind: 'sensor',  sub: 'Sensore: temperatura e umidità' },
];
const ONLINE = 1200; // seconds, ONLINE_THRESHOLD in meteo.py

let data = null;
const busy = {};      // role -> true while a save is in flight
const msgs = {};      // role -> [class, text]
const $ = id => document.getElementById(id);
const esc = s => String(s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));

function ago(sec) {
  sec = Math.max(0, Math.round(sec));
  if (sec < 60) return sec + ' s fa';
  if (sec < 3600) return Math.floor(sec / 60) + ' min fa';
  if (sec < 86400) return Math.floor(sec / 3600) + ' h ' + Math.floor(sec % 3600 / 60) + ' min fa';
  return Math.floor(sec / 86400) + ' g fa';
}
const clock = t => new Date(t * 1000).toLocaleString('it-IT', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });

function summary(d) {
  const r = d.readings || {}, p = [];
  if (r.temperature_C != null) p.push(r.temperature_C.toFixed(1) + ' °C');
  if (r.humidity != null) p.push(r.humidity + ' %');
  const w = r.wind_avg_m_s != null ? r.wind_avg_m_s * 3.6 : r.wind_avg_km_h;
  if (w != null) p.push('vento ' + w.toFixed(1) + ' km/h');
  if (r.rain_mm != null) p.push('pioggia ' + r.rain_mm.toFixed(1) + ' mm');
  if (r.battery_ok === 0) p.push('batteria bassa');
  return p.join(' · ');
}
const find = (kind, id) => (data.devices || []).find(d => d.kind === kind && d.id === id);

function renderRoles() {
  const now = data.now;
  $('roles').innerHTML = ROLES.map(role => {
    const inUse = data.roles[role.key]?.id;
    const manual = data.manual[role.key];
    const dev = inUse != null ? find(role.kind, inUse) : null;
    const age = dev ? now - dev.last_seen : null;
    const health = !dev ? ['err', 'mai ricevuto'] : age > ONLINE ? ['err', 'fermo da ' + ago(age).replace(' fa', '')] : ['ok', ago(age)];
    const pending = manual && manual.id !== inUse;
    const opts = (data.devices || []).filter(d => d.kind === role.kind).map(d => {
      const taken = ROLES.filter(o => o.key !== role.key && o.kind === role.kind && data.roles[o.key]?.id === d.id).map(o => o.name);
      return `<option value="${d.id}" ${manual && manual.id === d.id ? 'selected' : ''}>ID ${d.id} · ${esc(summary(d))} · ${ago(now - d.last_seen)}${taken.length ? ' · ora ' + taken.join(', ') : ''}</option>`;
    });
    // A hand-picked id that is no longer in the receiver's list still has to show as selected.
    if (manual && !find(role.kind, manual.id)) opts.push(`<option value="${manual.id}" selected>ID ${manual.id} · non ricevuto</option>`);
    const followed = manual && manual.followed_from != null
      ? ['ok', 'ID ' + manual.followed_from + ' ha smesso di trasmettere ed è tornata come ID ' + manual.id + ': cambiato da solo il ' + clock(Date.parse(manual.set_at) / 1000)] : ['', ''];
    const msg = msgs[role.key] || (pending ? ['warn', 'In applicazione: meteo.py usa ancora ID ' + inUse + '…'] : followed);
    return `<div class="card role">
      <h2>${esc(role.name)} <span class="badge ${manual ? 'manual' : ''}">${manual ? 'Manuale' : 'Automatico'}</span></h2>
      <div class="sub">${esc(role.sub)}</div>
      <div class="now">${inUse != null ? 'ID ' + inUse : '—'}</div>
      <div class="meta">${dev ? esc(summary(dev)) + ' · ' : ''}<span class="${health[0]}">${esc(health[1])}</span></div>
      <select data-role="${role.key}" ${busy[role.key] ? 'disabled' : ''}>
        <option value="" ${manual ? '' : 'selected'}>Automatico</option>
        ${opts.join('')}
      </select>
      <div class="msg ${msg[0]}">${esc(msg[1])}</div>
    </div>`;
  }).join('');
}

function renderTable() {
  const now = data.now;
  const list = (data.devices || []).filter(d => $('showAll').checked || now - d.last_seen <= 86400);
  $('rows').innerHTML = list.length ? list.map(d => {
    const uses = ROLES.filter(r => r.kind === d.kind && data.roles[r.key]?.id === d.id)
      .map(r => `<span class="badge role">${esc(r.name)}${data.manual[r.key]?.id === d.id ? ' 🔒' : ''}</span>`).join('');
    const s = d.signal || {};
    return `<tr class="${now - d.last_seen > ONLINE ? 'stale' : ''}">
      <td class="mono">${d.id}</td>
      <td>${d.kind === 'station' ? 'Stazione' : 'Sensore'}<div class="muted">${esc(d.model)}${d.channel != null ? ' · canale ' + esc(d.channel) : ''}</div></td>
      <td>${esc(summary(d))}</td>
      <td class="mono">${s.snr != null ? 'SNR ' + s.snr.toFixed(1) + ' dB' : '–'}<div class="muted">${d.count} pacchetti</div></td>
      <td>${ago(now - d.last_seen)}<div class="muted">${clock(d.last_seen)}</div></td>
      <td class="muted">${clock(d.first_seen)}</td>
      <td>${uses || '<span class="muted">—</span>'}</td>
    </tr>`;
  }).join('') : `<tr><td colspan="7" class="empty">Nessun sensore meteo ricevuto${$('showAll').checked ? '' : ' nelle ultime 24 h'}.</td></tr>`;
}

function render() {
  if (!data) return;
  // Do not rebuild a role card while its dropdown is open / focused.
  const focused = document.activeElement?.dataset?.role;
  if (!focused) renderRoles();
  renderTable();
}

function setStatus(s, text) { $('status').dataset.s = s; $('statusText').textContent = text; }

async function poll() {
  try {
    const r = await fetch('sensori.php?format=json', { cache: 'no-store' });
    data = await r.json();
    if (!data.receiver) setStatus('err', 'Nessun dato: rtl433-collector non attivo?');
    else setStatus('ok', 'In ascolto');
    render();
  } catch (e) { setStatus('err', 'Errore di connessione'); }
}

$('roles').addEventListener('change', async e => {
  const sel = e.target.closest('select'); if (!sel) return;
  const role = sel.dataset.role, id = sel.value === '' ? null : +sel.value;
  busy[role] = true; msgs[role] = ['', 'Salvataggio…'];
  sel.blur(); render();
  try {
    const r = await fetch('sensori.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ role, id }) });
    const j = await r.json();
    if (!r.ok) throw new Error(j.error || r.status);
    msgs[role] = ['ok', id == null ? 'Tornato automatico' : 'Salvato: ID ' + id + ' fisso'];
    setTimeout(() => { delete msgs[role]; render(); }, 4000);
  } catch (err) {
    msgs[role] = ['err', 'Errore: ' + err.message];
  }
  busy[role] = false;
  await poll();
});
$('showAll').addEventListener('change', render);
poll(); setInterval(poll, 3000);
</script>
</body>
</html>
