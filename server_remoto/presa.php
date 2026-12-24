<?php
// Remote view of the Shelly smart plugs, with on/off control. ?p=<key> picks one;
// the Pi knows which there are (prese.json) and sends the list with each profile.
//
// The Pi stays in charge: the plugs are only reachable from the house network.
// Each question here goes to fan_remote.py on the Pi (request on
// casa/presa/req, answer on casa/presa/resp/<id>), which passes on what its own
// presa.php says. A button sends a command on casa/presa/cmd, confirmed on
// casa/presa/ack/<id>.
//
// Nothing about the plugs is stored on this server: no database, no file, no
// session, and no retained MQTT message.
//
// Login: the same password and cookie as crono.php (crono_secret.php).

declare(strict_types=1);
date_default_timezone_set('Europe/Rome');

require __DIR__ . '/mqtt_lite.php';
require __DIR__ . '/crono_secret.php';  // CRONO_PASS_HASH, CRONO_COOKIE_KEY, CRONO_MQTT_*

const TOPIC_REQ    = 'casa/presa/req';
const TOPIC_RESP   = 'casa/presa/resp/';
const TOPIC_CMD    = 'casa/presa/cmd';
const TOPIC_ACK    = 'casa/presa/ack/';
const REQ_WAIT     = 8.0;    // seconds to wait for the Pi's answer
const ACK_WAIT     = 15.0;   // seconds to wait for the Pi to confirm a command
const AUTH_COOKIE  = 'crono_auth';
const AUTH_DAYS    = 180;
const RANGES       = [1, 6, 24, 168, 744];   // hours, as in the Pi's presa.php
const ON_MINUTES   = [0, 30, 60, 120];       // 0 = no time limit
// Makes the page installable as an app, on the login form too.
const APP_HEAD     = '<link rel="manifest" href="presa.webmanifest">'
                   . '<link rel="icon" type="image/png" sizes="192x192" href="presa-icona-192.png">'
                   . '<link rel="apple-touch-icon" href="presa-icona-180.png">';

function auth_ok(): bool {
  $c = (string)($_COOKIE[AUTH_COOKIE] ?? '');
  if (!preg_match('/^(\d+)\.([0-9a-f]{64})$/', $c, $m)) return false;
  return (int)$m[1] > time() && hash_equals(hash_hmac('sha256', $m[1], CRONO_COOKIE_KEY), $m[2]);
}

function set_auth_cookie(): void {
  $exp = (string)(time() + AUTH_DAYS * 86400);
  setcookie(AUTH_COOKIE, $exp . '.' . hash_hmac('sha256', $exp, CRONO_COOKIE_KEY), [
    'expires' => (int)$exp, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
  ]);
}

function json_out(array $v, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json');
  header('Cache-Control: no-store');
  echo json_encode($v);
  exit;
}

if (!auth_ok()) {
  if (($_GET['api'] ?? '') !== '') json_out(['error' => 'login'], 401);
  $err = '';
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
    if (password_verify((string)$_POST['password'], CRONO_PASS_HASH)) {
      set_auth_cookie();
      header('Location: presa.php', true, 303);
      exit;
    }
    sleep(2);
    $err = 'Password errata';
  }
  header('Cache-Control: no-store'); ?>
<!DOCTYPE html>
<html lang="it"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><title>Presa</title>
<?= APP_HEAD, PHP_EOL ?>
<style>
  :root { --bg:#f1f5f9; --card:#fff; --text:#1e293b; --accent:#16a34a; --hot:#dc2626; --line:#e2e8f0; }
  @media (prefers-color-scheme: dark) { :root { --bg:#0f172a; --card:#1e293b; --text:#f1f5f9; --accent:#22c55e; --hot:#f87171; --line:#334155; } }
  body { font-family: system-ui, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 14vh 16px; }
  form { max-width: 360px; margin: 0 auto; background: var(--card); border-radius: 18px; padding: 24px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
  h1 { font-size: 1.15rem; margin: 0 0 16px; }
  input { width: 100%; box-sizing: border-box; font-size: 1.1rem; padding: 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--bg); color: var(--text); }
  button { width: 100%; margin-top: 14px; min-height: 52px; border: 0; border-radius: 14px; background: var(--accent); color: #fff; font-size: 1.05rem; font-weight: 700; }
  p { color: var(--hot); margin: 12px 0 0; font-size: .9rem; }
</style></head>
<body><form method="post">
  <h1>Presa Shelly</h1>
  <input type="password" name="password" placeholder="Password" autocomplete="current-password" autofocus required>
  <button type="submit">Entra</button>
  <?php if ($err): ?><p><?= htmlspecialchars($err) ?></p><?php endif; ?>
</form><script src="visite.js?v=2" defer></script>
</body></html>
<?php
  exit;
}

function broker(): MqttLite {
  $m = new MqttLite(CRONO_MQTT_HOST, CRONO_MQTT_PORT, CRONO_MQTT_USER, CRONO_MQTT_PASS);
  $m->connect();
  return $m;
}

/** Send $msg on $topic and wait for the Pi's answer on $reply<id>; null if none came. */
function ask_pi(string $topic, string $reply, array $msg, float $wait): ?array {
  $id = bin2hex(random_bytes(12));
  $m = broker();
  $m->subscribe([$reply . $id]);   // before asking, so the answer can't slip past
  $m->publish($topic, json_encode(['id' => $id, 'ts' => time()] + $msg));
  $got = $m->collect([$reply . $id], $wait, fn($g) => $g !== []);
  $m->close();
  $v = json_decode($got[$reply . $id] ?? '', true);
  return is_array($v) ? $v : null;
}

$api = (string)($_GET['api'] ?? '');
$key = (string)($_GET['p'] ?? '');
if (!preg_match('/^[a-z0-9_-]{1,30}$/', $key)) $key = '';   // '' = the first one

if (in_array($api, ['live', 'data', 'profilo', 'prenote'], true)) {
  $hours = (int)($_GET['hours'] ?? 24);
  if (!in_array($hours, RANGES, true)) $hours = 24;
  try {
    $r = ask_pi(TOPIC_REQ, TOPIC_RESP, ['presa' => $key, 'what' => $api, 'hours' => $hours], REQ_WAIT);
  } catch (Throwable $e) {
    json_out(['error' => 'Broker MQTT non raggiungibile: ' . $e->getMessage()]);
  }
  json_out($r ?? ['error' => 'Il Raspberry non risponde']);
}

if ($api === 'cmd') {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'msg' => 'Solo POST'], 405);
  $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
  if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== ($_SERVER['HTTP_HOST'] ?? '')) {
    json_out(['ok' => false, 'msg' => 'Origine non ammessa'], 403);
  }
  $act = (string)($_POST['act'] ?? '');
  $min = (int)($_POST['min'] ?? 0);
  if (in_array($act, ['on', 'off'], true) && in_array($min, ON_MINUTES, true)) {
    $msg = ['act' => $act, 'min' => $min];
  } elseif ($act === 'apparecchio') {      // the Pi checks the name
    $msg = ['act' => $act, 'nome' => mb_substr((string)($_POST['nome'] ?? ''), 0, 60)];
  } elseif (in_array($act, ['forza', 'annulla', 'fine', 'attiva', 'disattiva'], true)) {   // booked cycle
    $msg = ['act' => $act];
  } elseif ($act === 'scarta' || $act === 'riprendi') {
    $msg = ['act' => $act, 'uso' => substr((string)($_POST['id'] ?? ''), 0, 60)];
  } else {
    json_out(['ok' => false, 'msg' => 'Comando non valido'], 400);
  }
  try {
    $r = ask_pi(TOPIC_CMD, TOPIC_ACK, ['presa' => $key] + $msg, ACK_WAIT);
  } catch (Throwable $e) {
    json_out(['ok' => false, 'msg' => 'Errore: ' . $e->getMessage()]);
  }
  json_out($r ?? ['ok' => false, 'msg' => 'Il Pi non ha risposto: comando non confermato (controlla che sia in linea).']);
}

header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Presa Shelly</title>
  <meta name="theme-color" content="#16a34a">
  <?= APP_HEAD, PHP_EOL ?>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
  <style>
    :root {
      --bg: #f1f5f9; --card: #fff; --text: #1e293b; --muted: #64748b; --line: #e2e8f0; --border: #cbd5e1;
      --accent: #0284c7; --btn: #0284c7; --ok: #16a34a; --bad: #dc2626;
    }
    @media (prefers-color-scheme: dark) {
      :root {
        --bg: #0f172a; --card: #1e293b; --text: #f1f5f9; --muted: #94a3b8; --line: #334155; --border: #475569;
        --accent: #38bdf8; --btn: #0284c7; --ok: #4ade80; --bad: #f87171;
      }
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: system-ui, sans-serif; background: var(--bg); color: var(--text); min-height: 100vh; padding: 1.5rem; }
    header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .75rem; margin-bottom: 1.5rem; }
    header h1 { font-size: 1.4rem; font-weight: 600; letter-spacing: .02em; }
    header h1 svg { width: 1.5rem; height: 1.5rem; vertical-align: -.25rem; margin-right: .4rem; color: var(--accent); }
    .header-meta { display: flex; align-items: center; gap: 1rem; flex-wrap: wrap; }
    .header-link { font-size: .85rem; color: var(--accent); text-decoration: none; }
    .header-link:hover { text-decoration: underline; }
    #last-update { font-size: .8rem; color: var(--muted); }

    .cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .75rem; margin-bottom: 1.5rem; }
    .card { background: var(--card); border-radius: .75rem; padding: .9rem 1rem; display: flex; flex-direction: column; gap: .25rem; box-shadow: 0 1px 3px rgba(0, 0, 0, .08); }
    .card .label { font-size: .7rem; text-transform: uppercase; color: var(--muted); letter-spacing: .05em; }
    .card .value { font-size: 1.5rem; font-weight: 700; }
    .card .sub { font-size: .72rem; color: var(--muted); }
    .value.on { color: var(--ok); }
    .value.off { color: var(--muted); }
    .value.bad { color: var(--bad); }

    .panel { background: var(--card); border-radius: .75rem; padding: 1rem 1.2rem; box-shadow: 0 1px 3px rgba(0, 0, 0, .08); margin-bottom: 1rem; }
    .panel-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: .5rem; margin-bottom: .75rem; }
    .panel-head h2 { font-size: .95rem; font-weight: 600; }
    .info { font-size: .8rem; color: var(--muted); }
    .info.err { color: var(--bad); }
    .ranges { display: flex; gap: .3rem; flex-wrap: wrap; }
    .ranges button, .ranges a { text-decoration: none; border: 1px solid var(--border); background: var(--card); color: var(--text); border-radius: .4rem; padding: .25rem .6rem; font-size: .8rem; cursor: pointer; }
    .ranges .active { background: var(--btn); border-color: var(--btn); color: #fff; }
    .chart-wrap { position: relative; height: 240px; }
    .legend { display: flex; gap: 1.2rem; flex-wrap: wrap; font-size: .75rem; color: var(--muted); margin-top: .6rem; }
    .legend i { display: inline-block; width: .8rem; height: .8rem; border-radius: .15rem; vertical-align: -.1rem; margin-right: .3rem; }

    #p-nome { font: inherit; padding: .3rem .4rem; border-radius: .4rem; border: 1px solid var(--border); background: var(--card); color: var(--text); }
    .table-wrap { overflow-x: auto; margin-top: .8rem; }
    table { width: 100%; border-collapse: collapse; font-size: .85rem; font-variant-numeric: tabular-nums; }
    th, td { padding: .45rem .5rem; text-align: right; white-space: nowrap; border-bottom: 1px solid var(--line); }
    thead th { font-size: .7rem; text-transform: uppercase; color: var(--muted); }
    th:first-child { text-align: left; font-weight: 600; }
    tbody tr { cursor: pointer; }
    tbody tr.sel th { color: #ea580c; }
    tbody tr.fuori th, tbody tr.fuori td { opacity: .55; }
    td button { border: 1px solid var(--border); background: none; color: inherit; border-radius: .4rem; padding: .2rem .5rem; font: inherit; font-size: .78rem; cursor: pointer; }

    .btns { display: flex; gap: .5rem; flex-wrap: wrap; }
    .btns button { border: 1px solid var(--accent); border-radius: .5rem; padding: .55rem 1rem; font: inherit; font-size: .9rem; font-weight: 600; cursor: pointer; background: var(--card); color: var(--accent); }
    .btns .main { background: var(--btn); color: #fff; }
    .btns .stop { color: var(--bad); border-color: var(--bad); }
    .btns button:disabled { opacity: .5; cursor: default; }
    .pr-stato { font-size: .95rem; line-height: 1.4; margin-bottom: .3rem; }
    .note { font-size: .75rem; color: var(--muted); margin-top: .9rem; }
    .warn { background: #fef2f2; color: #991b1b; border-radius: .5rem; padding: .6rem .8rem; font-size: .85rem; margin-bottom: 1rem; }
    .warn:empty { display: none; }
    @media (max-width: 640px) {
      body { padding: .75rem; }
      .panel { padding: .85rem .9rem; }
      .btns button { flex: 1 1 auto; }
    }
  </style>
</head>

<body>
  <header>
    <h1>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M9 2v6M15 2v6M6 8h12v3a6 6 0 0 1-12 0zM12 17v5" />
      </svg>
      <span id="nome">Presa</span>
    </h1>
    <div class="header-meta">
      <nav class="ranges" id="prese"></nav>
      <a class="header-link" href="casa.php">Casa</a>
      <a class="header-link" href="index.php">Meteo</a>
      <span id="last-update">Caricamento…</span>
    </div>
  </header>

  <div class="warn" id="warn-live"></div>
  <div class="warn" id="warn-data"></div>

  <div class="cards">
    <div class="card"><span class="label">Presa</span><span class="value" id="c-out">—</span><span class="sub" id="c-out-sub"></span></div>
    <div class="card"><span class="label">Potenza</span><span class="value" id="c-power">—</span><span class="sub">adesso</span></div>
    <div class="card"><span class="label">Energia oggi</span><span class="value" id="c-today">—</span><span class="sub" id="c-today-sub"></span></div>
    <div class="card"><span class="label">Energia totale</span><span class="value" id="c-total">—</span><span class="sub">contatore della presa</span></div>
    <div class="card"><span class="label">Tensione</span><span class="value" id="c-volt">—</span><span class="sub" id="c-freq"></span></div>
    <div class="card"><span class="label">Corrente</span><span class="value" id="c-amp">—</span></div>
    <div class="card"><span class="label">Temp. presa</span><span class="value" id="c-temp">—</span><span class="sub">interna</span></div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Comando</h2><span class="info" id="msg" role="status"></span></div>
    <div class="btns" id="btns">
      <button type="button" class="main" data-act="on">Accendi</button>
      <button type="button" data-act="on" data-min="30">Accendi per 30 min</button>
      <button type="button" data-act="on" data-min="60">Accendi per 1 h</button>
      <button type="button" data-act="on" data-min="120">Accendi per 2 h</button>
      <button type="button" class="stop" data-act="off">Spegni</button>
    </div>
    <p class="note">Con un tempo impostato è la presa stessa a spegnersi alla scadenza, anche se il Raspberry è fermo.
      I comandi passano dal Raspberry di casa: se non è in linea non hanno effetto.</p>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Ciclo prenotato</h2><label class="info"><input type="checkbox" id="pr-on" disabled> Prenota da sola</label></div>
    <p class="pr-stato" id="pr-stato">—</p>
    <p class="info" id="pr-sole"></p>
    <div class="btns" id="pr-btns" style="margin-top:.75rem">
      <button type="button" class="main" data-pr="forza" hidden>Avvia adesso</button>
      <button type="button" class="stop" data-pr="annulla" hidden>Annulla prenotazione</button>
      <button type="button" data-pr="fine" hidden>Ciclo finito</button>
    </div>
    <p class="info" id="pr-msg" role="status"></p>
    <p class="note">Quando avvii l&#39;elettrodomestico la presa si spegne dopo 10 secondi: il ciclo resta prenotato. Parte quando il sole dà almeno 1 kW
      più di quanto consuma la casa, per 5 minuti, con la batteria almeno al 25%. Se il sole previsto per il resto della giornata non basta a riempire la batteria, tra alba e tramonto bastano 5 minuti di surplus, anche piccolo. Se no parte alle 11:00, quelle del giorno dopo se prenoti la sera.
      Da lì la presa resta accesa: dopo 4 ore un nuovo avvio si prenota di nuovo. &quot;Annulla prenotazione&quot; riaccende la presa, pronta per un nuovo avvio. Due cicli partono da soli ad almeno 30 minuti l&#39;uno dall&#39;altro, e mai mentre l&#39;altra presa assorbe più di 100 W (sta scaldando l&#39;acqua).</p>
  </div>

  <div class="panel">
    <div class="panel-head">
      <h2>Potenza assorbita</h2>
      <div class="ranges" id="ranges">
        <button type="button" data-h="1">1 h</button>
        <button type="button" data-h="6">6 h</button>
        <button type="button" data-h="24">24 h</button>
        <button type="button" data-h="168">7 g</button>
        <button type="button" data-h="744">31 g</button>
      </div>
    </div>
    <div class="chart-wrap"><canvas id="chart-p"></canvas></div>
    <div class="legend">
      <span><i style="background:var(--accent)"></i>Potenza media (W)</span>
      <span><i style="background:rgba(148,163,184,.3)"></i>Presa spenta</span>
      <span><i style="background:rgba(220,38,38,.12)"></i>Offline o senza dati</span>
    </div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Energia al giorno</h2></div>
    <div class="chart-wrap"><canvas id="chart-d"></canvas></div>
  </div>

  <div class="panel">
    <div class="panel-head">
      <h2>Profilo dell&#39;elettrodomestico</h2>
      <label class="info">Collegato alla presa: <select id="p-nome"></select></label>
    </div>
    <p class="info" id="p-info" role="status"></p>
    <div id="p-box" hidden>
      <div class="chart-wrap" style="margin-top:.8rem"><canvas id="chart-u"></canvas></div>
      <div class="legend">
        <span><i style="background:var(--accent)"></i>Media, ogni 15 minuti (W)</span>
        <span><i style="background:#ea580c"></i><span id="p-quale">Ultimo ciclo</span> (W)</span>
      </div>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Ciclo</th><th>Durata</th><th>Energia</th><th>Picco</th><th></th></tr></thead>
          <tbody id="p-cicli"></tbody>
        </table>
      </div>
    </div>
    <p class="note">Un ciclo parte sopra i 5 W e finisce dopo 15 minuti sotto. La media usa gli ultimi 10 cicli: scarta quelli anomali.
      Tocca un ciclo per vederlo nel grafico.</p>
  </div>

  <p class="note">Storico in RAM, ultimi 31 giorni: si azzera al riavvio del Raspberry. I cicli registrati restano salvati. Il contatore totale resta invece nella presa.</p>

  <script>
    const $ = id => document.getElementById(id);
    const RANGES = <?= json_encode(RANGES) ?>;
    const PAGE = 'presa.php?p=<?= $key ?>';
    let hours = +(localStorage.getItem('presaHours') || 24);
    if (!RANGES.includes(hours)) hours = 24;
    let live = null, busy = false;
    const css = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
    Chart.defaults.color = css('--muted');

    async function getJson(url, opt = {}) {
      const r = await fetch(url, { cache: 'no-store', ...opt });
      if (r.status === 401) { location.reload(); throw new Error('sessione scaduta'); }
      return r.json();
    }

    const num = (v, d) => v.toLocaleString('it-IT', { minimumFractionDigits: d, maximumFractionDigits: d });
    const watt = v => num(v, v < 100 ? 1 : 0) + ' W';
    const energy = wh => wh < 1000 ? num(wh, wh < 10 ? 1 : 0) + ' Wh' : num(wh / 1000, 2) + ' kWh';
    const hm = ts => new Date(ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
    const full = ms => new Date(ms).toLocaleString('it-IT', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    const axis = ms => hours > 24 ? new Date(ms).toLocaleDateString('it-IT', { weekday: 'short', day: 'numeric' }) : hm(ms / 1000);

    function showLive() {
      const ok = live && !live.error;
      $('warn-live').textContent = ok ? (live.errors.length ? 'La presa segnala: ' + live.errors.join(', ') : '')
        : (live?.error || 'Errore di rete') + ': valori attuali non disponibili.';
      $('c-out').textContent = ok ? (live.output ? 'Accesa' : 'Spenta') : '—';
      $('c-out').className = 'value ' + (ok ? (live.output ? 'on' : 'off') : 'off');
      $('c-out-sub').textContent = ok && live.output && live.off_at ? 'si spegne alle ' + hm(live.off_at) : '';
      const set = (id, v, f) => { $(id).textContent = ok && v != null ? f(v) : '—'; };
      set('c-power', live?.power, watt);
      set('c-total', live?.energy, energy);
      set('c-volt', live?.voltage, v => num(v, 1) + ' V');
      set('c-amp', live?.current, v => num(v, 2) + ' A');
      set('c-temp', live?.temp, v => num(v, 1) + ' °C');
      $('c-freq').textContent = ok && live.freq != null ? num(live.freq, 1) + ' Hz' : '';
      if (ok) $('last-update').textContent = 'Aggiornato ' + new Date().toLocaleTimeString('it-IT');
    }

    async function loadLive() {
      if (busy) return;
      let r;
      try { r = await getJson(PAGE + '&api=live'); } catch (e) { r = null; }
      if (busy) return;   // a command started meanwhile: its answer is newer
      live = r;
      showLive();
      showPrenota(r?.prenota || { errore: 'Raspberry non raggiungibile' });
    }

    // Shade the buckets where the plug was off or there is no data.
    const shade = {
      id: 'shade',
      beforeDatasetsDraw(c) {
        const { ctx, chartArea: a, scales: { x } } = c, w = c.$w;
        if (!w) return;
        ctx.save();
        for (const [t, avg, , off] of w.points) {
          if (avg !== null && !off) continue;
          const x0 = Math.max(a.left, x.getPixelForValue(t * 1000)), x1 = Math.min(a.right, x.getPixelForValue((t + w.size) * 1000));
          ctx.fillStyle = avg === null ? 'rgba(220,38,38,.12)' : 'rgba(148,163,184,.3)';
          if (x1 > x0) ctx.fillRect(x0, a.top, x1 - x0, a.bottom - a.top);
        }
        ctx.restore();
      }
    };

    const chartP = new Chart($('chart-p'), {
      type: 'line',
      data: { datasets: [{ data: [], borderColor: css('--accent'), backgroundColor: css('--accent') + '26', fill: 'origin', stepped: true, borderWidth: 2, pointRadius: 0, spanGaps: false }] },
      plugins: [shade],
      options: {
        animation: false, maintainAspectRatio: false, parsing: false,
        interaction: { mode: 'nearest', axis: 'x', intersect: false },
        plugins: {
          legend: { display: false },
          tooltip: {
            displayColors: false,
            callbacks: {
              title: it => it.length ? full(it[0].parsed.x) : '',
              label: it => [`Media: ${watt(it.raw.y)}`, `Picco: ${watt(it.raw.max)}`],
            }
          }
        },
        scales: {
          x: { type: 'linear', ticks: { callback: axis, maxRotation: 0, autoSkipPadding: 20 }, grid: { color: css('--line') } },
          y: { beginAtZero: true, suggestedMax: 10, ticks: { callback: v => v + ' W' }, grid: { color: css('--line') } },
        }
      }
    });
    const chartD = new Chart($('chart-d'), {
      type: 'bar',
      data: { labels: [], datasets: [{ data: [], backgroundColor: css('--accent'), borderRadius: 3, maxBarThickness: 36 }] },
      options: {
        animation: false, maintainAspectRatio: false,
        plugins: { legend: { display: false }, tooltip: { displayColors: false, callbacks: { label: it => energy(it.parsed.y * 1000) } } },
        scales: {
          x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 8 } },
          y: { beginAtZero: true, suggestedMax: 0.1, ticks: { callback: v => num(v, 2) + ' kWh' }, grid: { color: css('--line') } },
        }
      }
    });

    async function loadData() {
      const asked = hours;
      let w;
      try { w = await getJson(PAGE + '&api=data&hours=' + asked); }
      catch (e) { $('warn-data').textContent = 'Storico non disponibile: errore di rete.'; return; }
      if (asked !== hours) return;
      $('warn-data').textContent = !w.error ? '' : w.error === 'nodb'
        ? 'Nessuno storico ancora: il Raspberry non ha ricevuto messaggi dalla presa.' : 'Storico non disponibile: ' + w.error;
      if (w.error) return;
      chartP.$w = w;
      chartP.data.datasets[0].data = w.points.map(([t, y, max]) => ({ x: t * 1000, y, max }));
      chartP.options.scales.x.min = w.from * 1000;
      chartP.options.scales.x.max = w.now * 1000;
      chartP.update('none');
      chartD.data.labels = w.days.map(([d]) => new Date(d + 'T12:00').toLocaleDateString('it-IT', { weekday: 'short', day: 'numeric' }));
      chartD.data.datasets[0].data = w.days.map(([, wh]) => wh / 1000);
      chartD.update('none');
      $('c-today').textContent = w.oldest ? energy(w.today) : '—';
      // A history that starts today misses what was used before it.
      const partial = w.oldest && new Date(w.oldest * 1000).toDateString() === new Date(w.now * 1000).toDateString();
      $('c-today-sub').textContent = partial ? 'dalle ' + hm(w.oldest) : '';
    }

    document.querySelectorAll('#btns button').forEach(btn => btn.addEventListener('click', async () => {
      const off = btn.dataset.act === 'off', msg = $('msg'), all = document.querySelectorAll('#btns button');
      if (off && live?.power > 5 && !confirm(`La presa sta erogando ${watt(live.power)}. Spegnere?`)) return;
      busy = true;
      all.forEach(b => b.disabled = true);
      msg.className = 'info'; msg.textContent = 'Invio al Raspberry…';
      try {
        const body = new URLSearchParams({ act: btn.dataset.act, min: btn.dataset.min || 0 });
        const r = await getJson(PAGE + '&api=cmd', { method: 'POST', body });
        if (!r.ok) throw new Error(r.msg || 'comando non riuscito');
        if (r.live) { live = r.live; showLive(); }
        msg.textContent = r.msg;
      } catch (e) {
        msg.className = 'info err'; msg.textContent = 'Errore: ' + e.message;
      } finally {
        busy = false;
        all.forEach(b => b.disabled = false);
        setTimeout(loadData, 1500);   // the change reaches the history over MQTT
      }
    }));

    // ── Profile of the appliance ──
    const dur = m => { m = Math.round(m); return m < 60 ? m + ' min' : `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')}`; };
    // ── Booked cycle (prenota.py on the Pi) ──
    const COME = { sole: 'partito col sole', surplus: 'partito col surplus, in un giorno di poco sole', ora: 'partito all\'ora fissata', forzata: 'avviato dalla pagina', manuale: 'presa accesa a mano', pomeriggio: 'partito subito, prenotato di pomeriggio', lavastoviglie: 'partito dopo il terzo riscaldamento della lavastoviglie' };
    const giorno = (ts, now) => {
      const d = Math.round((new Date(new Date(ts * 1000).toDateString()) - new Date(new Date(now * 1000).toDateString())) / 864e5);
      return d === 0 ? 'oggi' : d === 1 ? 'domani' : d === -1 ? 'ieri' : new Date(ts * 1000).toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric' });
    };
    let pren = null;
    function showPrenota(s) {
      if (!s) return;
      pren = s;
      const on = $('pr-on'), b = [];
      let t, sole = '';
      if (s.errore) t = s.errore;
      else if (!s.attiva) t = 'Prenotazione spenta: l\'elettrodomestico parte appena lo avvii.';
      else if (s.stato === 'prenotata') {
        t = s.avvio ? 'Avvio in corso…' : `Prenotato ${giorno(s.da, s.now)} alle ${hm(s.da)}. Parte con il sole o al più tardi ${giorno(s.partenza || s.entro, s.now)} alle ${hm(s.partenza || s.entro)}.`;
        if (s.dopoCaldo && !s.avvio) t = `Prenotato ${giorno(s.da, s.now)} alle ${hm(s.da)}. Parte 10 secondi dopo il ${s.dopoCaldo.n}° riscaldamento di ${s.dopoCaldo.nome} (finiti ${s.dopoCaldo.fatti}), verso le ${hm(s.dopoCaldo.stima)}.`;
        else if (s.aspetta && !s.avvio) t += ` Adesso aspetta: ${s.aspetta} sta scaldando l'acqua.`;
        sole = s.avanzo == null ? 'Dati del sole non disponibili.' : `Adesso il sole dà ${watt(Math.max(0, s.avanzo))} oltre i consumi della casa` +
          (s.soc == null ? '.' : `, batteria al ${num(s.soc, 0)}%.`) + (s.sopraDa ? ` Condizioni buone da ${dur((s.now - s.sopraDa) / 60)}.` : s.surplusDa ? ` Surplus in un giorno di poco sole da ${dur((s.now - s.surplusDa) / 60)}.` : '');
        b.push('forza', 'annulla');
      } else if (s.stato === 'attiva') {
        t = `In funzione dalle ${hm(s.partita)}, ${COME[s.come] || s.come}. La presa resta accesa fino alle ${hm(s.fine)}.`;
        b.push('fine');
      } else t = s.online === false ? 'La presa non è in linea.' : s.output === false ? 'La presa è spenta: accendila, così un avvio viene prenotato.'
        : 'Pronta: avvia l\'elettrodomestico e il ciclo si prenota da solo.';
      $('pr-stato').textContent = t;
      $('pr-sole').textContent = sole;
      on.disabled = !!s.errore;
      if (!s.errore && document.activeElement !== on) on.checked = s.attiva;
      document.querySelectorAll('#pr-btns button').forEach(x => { x.hidden = !b.includes(x.dataset.pr); });
    }
    async function prenota(act) {
      const msg = $('pr-msg'), all = document.querySelectorAll('#pr-btns button, #pr-on');
      all.forEach(x => x.disabled = true);
      msg.className = 'info'; msg.textContent = 'Invio…';
      try {
        const r = await prPost(new URLSearchParams({ act }));
        if (!r.ok) throw new Error(r.msg || r.error || 'non riuscito');
        msg.textContent = '';
        showPrenota(r.prenota);
      } catch (e) {
        msg.className = 'info err'; msg.textContent = 'Errore: ' + e.message;
      } finally {
        all.forEach(x => x.disabled = false);
        if (pren) showPrenota(pren);
      }
    }
    document.querySelectorAll('#pr-btns button').forEach(x => x.addEventListener('click', () => {
      if (x.dataset.pr === 'annulla' && !confirm('Annullare la prenotazione? La presa si riaccende: il prossimo avvio prenota un nuovo ciclo. Se l\'elettrodomestico riprende da solo il programma, si prenota subito di nuovo.')) return;
      prenota(x.dataset.pr);
    }));
    $('pr-on').addEventListener('change', e => prenota(e.target.checked ? 'attiva' : 'disattiva'));
    const prPost = body => getJson(PAGE + '&api=cmd', { method: 'POST', body });

    const chartU = new Chart($('chart-u'), {
      type: 'line',
      data: {
        datasets: [
          { label: 'Media', data: [], borderColor: css('--accent'), backgroundColor: css('--accent') + '26', fill: 'origin', stepped: true },
          { label: 'Ciclo', data: [], borderColor: '#ea580c' },
        ].map(d => ({ ...d, borderWidth: 2, pointRadius: 0 }))
      },
      options: {
        animation: false, maintainAspectRatio: false, parsing: false,
        interaction: { mode: 'nearest', axis: 'x', intersect: false },
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: { title: it => it.length ? 'Dopo ' + dur(it[0].parsed.x) : '', label: it => `${it.dataset.label}: ${watt(it.parsed.y)}` } }
        },
        scales: {
          x: { type: 'linear', min: 0, ticks: { callback: v => dur(v), maxRotation: 0, autoSkipPadding: 20 }, grid: { color: css('--line') } },
          y: { beginAtZero: true, ticks: { callback: v => v + ' W' }, grid: { color: css('--line') } },
        }
      }
    });
    let prof = null, chosen = null;

    function showProfile() {
      const s = prof, sel = $('p-nome');
      if (document.activeElement !== sel) {
        const names = s.scelte.includes(s.apparecchio) || !s.apparecchio ? s.scelte : [...s.scelte, s.apparecchio];
        sel.replaceChildren(new Option('da indicare', ''), ...names.map(n => new Option(n, n)), new Option('Altro…', '*'));
        sel.value = s.apparecchio;
      }
      const t = [];
      if (s.now - s.ts > 180) t.push('Registrazione ferma dalle ' + hm(s.ts) + '.');
      if (s.corso) t.push(`Ciclo in corso dalle ${hm(s.corso.da)}: ${energy(s.corso.wh)} finora` + (s.corso.fermoDa ? `, senza consumo dalle ${hm(s.corso.fermoDa)}.` : '.'));
      if (s.media) t.push(`Profilo su ${s.media.cicli} cicl${s.media.cicli === 1 ? 'o' : 'i'}: ${dur(s.media.minuti)}, ${energy(s.media.wh)}.` +
        (s.neiConsigli ? ' È usato nei consigli al posto dei valori tipici.' : ''));
      else if (!s.corso) t.push('Nessun ciclo da usare ancora: il primo si registra da solo quando usi l\'elettrodomestico.');
      if (!s.apparecchio) t.push('Indica che cosa è collegato.');
      $('p-info').textContent = t.join(' ');

      $('p-box').hidden = !s.cicli.length;
      if (!s.cicli.length) return;
      const u = s.cicli.find(c => c.id === chosen) || s.cicli[0];
      $('p-quale').textContent = u === s.cicli[0] ? 'Ultimo ciclo' : 'Ciclo del ' + full(u.da * 1000);
      // Stepped line: repeat the last value to draw the last step too.
      const m = s.media ? s.media.curva : [];
      chartU.data.datasets[0].data = [...m, ...m.slice(-1)].map((y, i) => ({ x: i * s.media.passo, y }));
      chartU.data.datasets[1].data = u.curva.map((y, i) => ({ x: i * u.passo, y }));
      chartU.update('none');
      $('p-cicli').replaceChildren(...s.cicli.map(c => {
        const tr = document.createElement('tr'), b = document.createElement('button');
        const cell = (tag, text) => { const e = document.createElement(tag); e.textContent = text; tr.append(e); return e; };
        tr.className = (c === u ? 'sel ' : '') + (c.scartato || c.interrotto ? 'fuori' : '');
        cell('th', full(c.da * 1000));
        cell('td', dur((c.a - c.da) / 60));
        cell('td', energy(c.wh));
        cell('td', watt(c.picco));
        if (c.interrotto) cell('td', 'interrotto');
        else {
          b.type = 'button';
          b.textContent = c.scartato ? 'Riprendi' : 'Scarta';
          b.addEventListener('click', e => { e.stopPropagation(); b.disabled = true; setProfile({ act: c.scartato ? 'riprendi' : 'scarta', id: c.id }); });
          cell('td', '').append(b);
        }
        tr.addEventListener('click', () => { chosen = c.id; showProfile(); });
        return tr;
      }));
    }

    async function loadProfile() {
      let s;
      try { s = await getJson(PAGE + '&api=profilo'); } catch (e) { s = { error: 'errore di rete' }; }
      if (s.prese) {
        $('nome').textContent = document.title = 'Presa ' + s.prese[s.presa];
        $('prese').replaceChildren(...Object.entries(s.prese).map(([k, name]) => {
          const a = document.createElement('a');
          a.href = 'presa.php?p=' + encodeURIComponent(k);
          a.textContent = name;
          if (k === s.presa) { a.className = 'active'; a.setAttribute('aria-current', 'page'); }
          return a;
        }));
      }
      if (s.error) { $('p-info').textContent = s.error; return; }
      prof = s;
      showProfile();
    }

    async function setProfile(fields) {
      $('p-info').textContent = 'Salvataggio…';
      try {
        const body = new URLSearchParams(fields);
        const r = await getJson(PAGE + '&api=cmd', { method: 'POST', body });
        if (r.error || r.ok === false) throw new Error(r.error || r.msg);
        $('p-info').textContent = 'Salvato, aggiorno tra qualche secondo…';
      } catch (e) {
        $('p-info').textContent = 'Errore: ' + e.message;
      }
      setTimeout(loadProfile, 13000);   // the Pi reads the choice every 10 s
    }

    $('p-nome').addEventListener('change', e => {
      let v = e.target.value;
      e.target.blur();
      if (v === '*') v = (prompt('Nome dell\'elettrodomestico') || '').trim();
      if (!v && e.target.value === '*') { if (prof) showProfile(); return; }
      setProfile({ act: 'apparecchio', nome: v });
    });

    const mark = () => document.querySelectorAll('#ranges button').forEach(b => b.classList.toggle('active', +b.dataset.h === hours));
    document.querySelectorAll('#ranges button').forEach(b => b.addEventListener('click', () => {
      hours = +b.dataset.h;
      localStorage.setItem('presaHours', hours);
      mark();
      loadData();
    }));
    mark();

    // Live values every 10 s, history every 60 s, nothing while in background.
    (async function liveLoop() { if (!document.hidden) await loadLive(); setTimeout(liveLoop, 10000); })();
    (async function dataLoop() { if (!document.hidden) await Promise.all([loadData(), loadProfile()]); setTimeout(dataLoop, 60000); })();
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { loadLive(); loadData(); loadProfile(); } });
  </script>
  <script src="visite.js?v=2" defer></script>
</body>

</html>
