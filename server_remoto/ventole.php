<?php
// Remote view of the two fans (bagno and ufficio), with manual control.
//
// The Pi stays in charge: the Shellys are only reachable from the house
// network. Every status call here asks fan_remote.py on the Pi for a snapshot
// (state and the last 48 h of each fan's log): request on casa/ventole/req,
// answer on casa/ventole/resp/<id>. A button sends a command on
// casa/ventole/cmd, which the Pi replays as the same POST its own page sends,
// and confirms on casa/ventole/ack/<id>.
//
// Nothing about the fans is stored on this server: no database, no file, no
// session, and no retained MQTT message (the broker could persist it). The
// data exists only in this request's memory and in the visitor's browser.
//
// Login: the same password and cookie as crono.php (crono_secret.php).

declare(strict_types=1);
date_default_timezone_set('Europe/Rome');

require __DIR__ . '/mqtt_lite.php';
require __DIR__ . '/crono_secret.php';  // CRONO_PASS_HASH, CRONO_COOKIE_KEY, CRONO_MQTT_*

const TOPIC_REQ    = 'casa/ventole/req';
const TOPIC_RESP   = 'casa/ventole/resp/';
const TOPIC_CMD    = 'casa/ventole/cmd';
const TOPIC_ACK    = 'casa/ventole/ack/';
const REQ_WAIT     = 5.0;    // seconds to wait for the Pi's snapshot
const ACK_WAIT     = 15.0;   // seconds to wait for the Pi to confirm a command
const AUTH_COOKIE  = 'crono_auth';
const AUTH_DAYS    = 180;
// Makes the page installable as an app, on the login form too.
const APP_HEAD     = '<link rel="manifest" href="ventole.webmanifest">'
                   . '<link rel="icon" type="image/png" sizes="192x192" href="ventole-icona-192.png">'
                   . '<link rel="apple-touch-icon" href="ventole-icona-180.png">';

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
      header('Location: ventole.php', true, 303);
      exit;
    }
    sleep(2);
    $err = 'Password errata';
  }
  header('Cache-Control: no-store'); ?>
<!DOCTYPE html>
<html lang="it"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><title>Ventole</title>
<?= APP_HEAD, PHP_EOL ?>
<style>
  :root { --bg:#f1f5f9; --card:#fff; --text:#1e293b; --accent:#0284c7; --hot:#dc2626; --line:#e2e8f0; }
  @media (prefers-color-scheme: dark) { :root { --bg:#0f172a; --card:#1e293b; --text:#f1f5f9; --accent:#38bdf8; --hot:#f87171; --line:#334155; } }
  body { font-family: system-ui, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 14vh 16px; }
  form { max-width: 360px; margin: 0 auto; background: var(--card); border-radius: 18px; padding: 24px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
  h1 { font-size: 1.15rem; margin: 0 0 16px; }
  input { width: 100%; box-sizing: border-box; font-size: 1.1rem; padding: 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--bg); color: var(--text); }
  button { width: 100%; margin-top: 14px; min-height: 52px; border: 0; border-radius: 14px; background: var(--accent); color: #fff; font-size: 1.05rem; font-weight: 700; }
  p { color: var(--hot); margin: 12px 0 0; font-size: .9rem; }
</style></head>
<body><form method="post">
  <h1>Ventole bagno e ufficio</h1>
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

// ── JSON status: ask the Pi for its snapshot and pass it on ─────────────────
if (($_GET['api'] ?? '') === 'status') {
  $id = bin2hex(random_bytes(12));
  try {
    $m = broker();
    $m->subscribe([TOPIC_RESP . $id]);   // before asking, so the answer can't slip past
    $m->publish(TOPIC_REQ, json_encode(['id' => $id, 'ts' => time()]));
    $got = $m->collect([TOPIC_RESP . $id], REQ_WAIT, fn($g) => $g !== []);
    $m->close();
  } catch (Throwable $e) {
    json_out(['error' => 'Broker MQTT non raggiungibile: ' . $e->getMessage()]);
  }
  $snap = json_decode($got[TOPIC_RESP . $id] ?? '', true);
  if (!is_array($snap)) json_out(['offline' => true, 'error' => 'Il Raspberry non risponde: nessun dato disponibile.']);
  $snap['now'] = time();
  json_out($snap);
}

// ── Command: send it to the Pi and wait for its answer ──────────────────────
if (($_GET['api'] ?? '') === 'cmd') {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'msg' => 'Solo POST'], 405);
  $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
  if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== ($_SERVER['HTTP_HOST'] ?? '')) {
    json_out(['ok' => false, 'msg' => 'Origine non ammessa'], 403);
  }
  $fan = (string)($_POST['fan'] ?? '');
  $act = (string)($_POST['act'] ?? '');
  if (!in_array($fan, ['bagno', 'ufficio'], true) || !in_array($act, ['on', 'off'], true)) {
    json_out(['ok' => false, 'msg' => 'Comando non valido'], 400);
  }
  $id = bin2hex(random_bytes(12));
  $cmd = ['id' => $id, 'ts' => time(), 'fan' => $fan, 'act' => $act];
  if ($act === 'on') $cmd['min'] = (int)($_POST['min'] ?? -1);   // the Pi checks the value
  try {
    $m = broker();
    $m->subscribe([TOPIC_ACK . $id]);   // before publishing, so the ack can't slip past
    $m->publish(TOPIC_CMD, json_encode($cmd));
    $got = $m->collect([TOPIC_ACK . $id], ACK_WAIT, fn($g) => $g !== []);
    $m->close();
  } catch (Throwable $e) {
    json_out(['ok' => false, 'msg' => 'Errore: ' . $e->getMessage()]);
  }
  $ack = json_decode($got[TOPIC_ACK . $id] ?? '', true);
  json_out(is_array($ack)
    ? ['ok' => (bool)($ack['ok'] ?? false), 'msg' => (string)($ack['msg'] ?? '')]
    : ['ok' => false, 'msg' => 'Il Pi non ha risposto: comando non confermato (controlla che sia in linea).']);
}

header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Ventole — Bagno e Ufficio</title>
  <meta name="theme-color" content="#0284c7">
  <?= APP_HEAD, PHP_EOL ?>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
  <style>
    :root {
      --bg: #f1f5f9; --card: #fff; --text: #1e293b; --muted: #64748b; --faint: #94a3b8; --line: #e2e8f0;
      --on: #0284c7; --sw: #ca8a04; --ok: #16a34a; --bad: #dc2626; --btn-off: #fff;
    }
    @media (prefers-color-scheme: dark) {
      :root {
        --bg: #0f172a; --card: #1e293b; --text: #f1f5f9; --muted: #94a3b8; --faint: #64748b; --line: #334155;
        --on: #38bdf8; --sw: #facc15; --ok: #4ade80; --bad: #f87171; --btn-off: #1e293b;
      }
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: system-ui, sans-serif; background: var(--bg); color: var(--text); padding: 1.2rem; }
    header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .6rem; margin-bottom: 1.2rem; }
    header h1 { font-size: 1.35rem; font-weight: 600; }
    header a { font-size: .85rem; color: var(--on); text-decoration: none; margin-right: .8rem; }
    #upd { font-size: .8rem; color: var(--muted); }
    .warn { background: #fef2f2; color: #991b1b; border-radius: .5rem; padding: .6rem .8rem; font-size: .85rem; margin-bottom: 1rem; display: none; }

    .fans { display: grid; grid-template-columns: repeat(auto-fit, minmax(330px, 1fr)); gap: 1rem; }
    .fan { background: var(--card); border-radius: .9rem; padding: 1rem 1.1rem; box-shadow: 0 1px 3px rgba(0, 0, 0, .08); }
    .fan h2 { font-size: 1.05rem; font-weight: 600; display: flex; align-items: center; gap: .5rem; margin-bottom: .8rem; }
    .fan h2 svg { width: 1.3rem; height: 1.3rem; color: var(--on); }
    .fan h2 svg.spin { animation: spin 1.2s linear infinite; }
    @keyframes spin { to { transform: rotate(360deg); } }
    .state { margin-left: auto; font-size: .8rem; font-weight: 700; padding: .15rem .55rem; border-radius: 1rem; background: var(--line); color: var(--muted); }
    .state.on { background: var(--on); color: #fff; }

    .stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: .5rem; margin-bottom: .9rem; }
    .stat { background: var(--bg); border-radius: .6rem; padding: .55rem .65rem; }
    .stat .l { font-size: .65rem; text-transform: uppercase; letter-spacing: .05em; color: var(--faint); }
    .stat .v { font-size: 1.1rem; font-weight: 700; margin-top: .1rem; }
    .stat .s { font-size: .7rem; color: var(--faint); }
    .c-on { color: var(--on); }
    .c-ok { color: var(--ok); }
    .c-bad { color: var(--bad); }

    .extra { font-size: .82rem; color: var(--muted); margin-bottom: .8rem; display: grid; gap: .2rem; }
    .extra b { color: var(--text); font-weight: 600; }
    .age::before { content: ''; display: inline-block; width: .6rem; height: .6rem; border-radius: 50%; margin: 0 .3rem 0 .4rem; background: var(--ok); }
    .age.old::before { background: var(--sw); }
    .age.stale::before { background: var(--bad); }

    .chart-wrap { position: relative; height: 120px; margin-bottom: .8rem; }

    .btns { display: flex; gap: .45rem; flex-wrap: wrap; }
    .btns button { border: 1px solid var(--on); border-radius: .55rem; padding: .6rem .9rem; font: inherit; font-size: .9rem; font-weight: 600; cursor: pointer; background: var(--on); color: #fff; }
    .btns button.off { background: var(--btn-off); color: var(--text); border-color: var(--line); }
    .btns button:disabled { opacity: .5; cursor: default; }
    .msg { font-size: .8rem; color: var(--muted); margin-top: .55rem; min-height: 1em; }
    .msg.err { color: var(--bad); }
    .note { font-size: .75rem; color: var(--faint); margin-top: 1rem; }
  </style>
</head>

<body>
  <header>
    <h1>Ventole</h1>
    <div><a href="casa.php">Casa</a><a href="index.php">Meteo</a><a href="crono.php">Crono</a><span id="upd">Caricamento…</span></div>
  </header>
  <div class="warn" id="warn"></div>

  <div class="fans">
    <section class="fan" data-fan="bagno">
      <h2><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M12 12c-2-3-1.5-7 1-8 2.5-1 4 2 2 4.5L12 12z" /><path d="M12 12c3.5.5 6 3.5 5 6-1 2.4-4.3 1.6-5-1.5L12 12z" />
          <path d="M12 12c-1.5 3.3-5.3 4.7-7 2.6-1.6-2 .6-4.6 3.7-4L12 12z" /><circle cx="12" cy="12" r="1.5" /></svg>
        Bagno <span class="state">—</span></h2>
      <div class="stats"></div>
      <div class="extra"></div>
      <div class="chart-wrap"><canvas></canvas></div>
      <div class="btns">
        <button data-act="on" data-min="10">10 min</button>
        <button data-act="on" data-min="20">20 min</button>
        <button data-act="on" data-min="30">30 min</button>
        <button data-act="off" class="off">Spegni</button>
      </div>
      <div class="msg"></div>
    </section>

    <section class="fan" data-fan="ufficio">
      <h2><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M12 12c-2-3-1.5-7 1-8 2.5-1 4 2 2 4.5L12 12z" /><path d="M12 12c3.5.5 6 3.5 5 6-1 2.4-4.3 1.6-5-1.5L12 12z" />
          <path d="M12 12c-1.5 3.3-5.3 4.7-7 2.6-1.6-2 .6-4.6 3.7-4L12 12z" /><circle cx="12" cy="12" r="1.5" /></svg>
        Ufficio <span class="state">—</span></h2>
      <div class="stats"></div>
      <div class="extra"></div>
      <div class="chart-wrap"><canvas></canvas></div>
      <div class="btns">
        <button data-act="on" data-min="10">10 min</button>
        <button data-act="on" data-min="20">20 min</button>
        <button data-act="on" data-min="30">30 min</button>
        <button data-act="off" class="off">Spegni</button>
      </div>
      <div class="msg"></div>
    </section>
  </div>

  <p class="note">Dati e comandi passano dal Raspberry di casa: se non è in linea i pulsanti non hanno effetto.
    Grafico: ultime 24 ore (blu ventola, giallo interruttore; grigio = nessun dato, rosso = Shelly offline).
    Ogni accensione da qui si spegne da sola allo scadere del tempo (lo fa lo Shelly).
    Ufficio: il relè segue anche l&#39;interruttore a muro.</p>

  <script>
    const HEARTBEAT = 600, GAP = HEARTBEAT * 2.5, DAY = 86400;
    const OUT_LO = 0, OUT_HI = 1, IN_LO = 1.5, IN_HI = 2.5;
    const css = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
    const esc = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const hm = ts => new Date(ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
    const fmtFull = ts => new Date(ts * 1000).toLocaleString('it-IT', { weekday: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    const when = (ts, now) => new Date(ts * 1000).toDateString() === new Date(now * 1000).toDateString() ? hm(ts) : fmtFull(ts);
    const fmtDur = s => {
      s = Math.round(s);
      if (s < 60) return s + ' s';
      const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
      return h ? `${h} h ${String(m).padStart(2, '0')}` : `${m} min`;
    };
    const overlap = (a0, a1, b0, b1) => Math.max(0, Math.min(a1, b1) - Math.max(a0, b0));

    // Log rows [ts, input, output, online] -> known-state intervals and
    // offline / no-data spans (same rules as the Pi's pages).
    function intervals(f, now) {
      const from = now - 2 * DAY;
      const rows = (f.prev ? [[from, ...f.prev.slice(1)], ...f.rows] : f.rows)
        .map(([ts, input, output, online]) => ({ ts, input, output, online }));
      const known = [], spans = [];
      for (let i = 0; i < rows.length; i++) {
        const r = rows[i], next = i + 1 < rows.length ? rows[i + 1].ts : now, live = r.online !== 0;
        const end = (live && next - r.ts > GAP) ? r.ts + HEARTBEAT : next;
        if (live && (r.output !== null || r.input !== null)) known.push({ from: r.ts, to: end, input: r.input, output: r.output });
        else spans.push({ kind: live ? 'nodata' : 'offline', from: r.ts, to: end });
        if (end < next) spans.push({ kind: 'nodata', from: end, to: next });
      }
      const first = rows.length ? rows[0].ts : now;
      if (first > from) spans.push({ kind: 'nodata', from, to: first });
      return { known, spans, last: rows[rows.length - 1] || null };
    }

    function runs(iv, now) {
      const out = [];
      let cur = null;
      for (const k of iv.known) {
        if (cur && k.from > cur.lastTo + 1) { cur.off = cur.lastTo; out.push(cur); cur = null; }
        if (k.output === 1) { if (!cur) cur = { on: k.from, off: null, lastTo: k.to }; else cur.lastTo = k.to; }
        else if (cur) { cur.off = k.from; out.push(cur); cur = null; }
      }
      if (cur) { if (cur.lastTo < now - 1) cur.off = cur.lastTo; out.push(cur); }
      return out;
    }

    const onTime = (iv, a, b) => iv.known.reduce((t, k) => t + (k.output === 1 ? overlap(k.from, k.to, a, b) : 0), 0);

    const shade = {
      id: 'shade',
      beforeDatasetsDraw(c) {
        const { ctx, chartArea: a, scales: { x } } = c;
        ctx.save();
        for (const s of c.$spans || []) {
          const x0 = Math.max(a.left, x.getPixelForValue(s.from * 1000)), x1 = Math.min(a.right, x.getPixelForValue(s.to * 1000));
          if (x1 <= x0) continue;
          ctx.fillStyle = s.kind === 'offline' ? 'rgba(220,38,38,.18)' : 'rgba(148,163,184,.25)';
          ctx.fillRect(x0, a.top, x1 - x0, a.bottom - a.top);
        }
        ctx.restore();
      }
    };
    const charts = {};

    function drawChart(key, canvas, iv, now) {
      const from = now - DAY, pIn = [], pOut = [];
      for (const k of iv.known) {
        if (k.to < from) continue;
        const a = Math.max(k.from, from) * 1000, b = k.to * 1000;
        const yo = k.output === null ? null : (k.output ? OUT_HI : OUT_LO), yi = k.input === null ? null : (k.input ? IN_HI : IN_LO);
        pOut.push({ x: a, y: yo }, { x: b, y: yo }, { x: b + 1, y: null });
        pIn.push({ x: a, y: yi }, { x: b, y: yi }, { x: b + 1, y: null });
      }
      let c = charts[key];
      if (c) {
        c.data.datasets[0].data = pOut; c.data.datasets[1].data = pIn;
        c.options.scales.x.min = from * 1000; c.options.scales.x.max = now * 1000;
        c.$spans = iv.spans; c.update('none');
        return;
      }
      const on = css('--on'), sw = css('--sw'), grid = css('--line'), tick = css('--muted');
      c = charts[key] = new Chart(canvas, {
        type: 'line',
        data: {
          datasets: [
            { label: 'Ventola', data: pOut, borderColor: on, backgroundColor: on + '33', fill: { value: OUT_LO } },
            { label: 'Interruttore', data: pIn, borderColor: sw, backgroundColor: sw + '33', fill: { value: IN_LO } },
          ].map(x => ({ ...x, stepped: true, borderWidth: 2, pointRadius: 0, spanGaps: false })),
        },
        plugins: [shade],
        options: {
          animation: false, maintainAspectRatio: false, parsing: false,
          interaction: { mode: 'nearest', axis: 'x', intersect: false },
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                title: it => it.length ? fmtFull(it[0].parsed.x / 1000) : '',
                label: it => `${it.dataset.label}: ${it.parsed.y === OUT_HI || it.parsed.y === IN_HI ? 'ON' : 'OFF'}`,
              }
            }
          },
          scales: {
            x: { type: 'linear', min: from * 1000, max: now * 1000, ticks: { callback: v => hm(v / 1000), maxRotation: 0, autoSkipPadding: 18, color: tick }, grid: { color: grid } },
            y: {
              min: -0.2, max: 2.7, afterBuildTicks: ax => { ax.ticks = [OUT_LO, OUT_HI, IN_LO, IN_HI].map(v => ({ value: v })); },
              ticks: { callback: v => ({ [OUT_LO]: 'Vent.', [IN_LO]: 'Interr.' }[v] ?? ''), color: tick, font: { size: 10 } }, grid: { color: grid },
            }
          }
        }
      });
      c.$spans = iv.spans; c.update('none');
    }

    const stat = (l, v, s, cls = '') => `<div class="stat"><div class="l">${l}</div><div class="v ${cls}">${v}</div><div class="s">${s}</div></div>`;

    // Dot next to a sensor reading: green up to 3 min old, yellow up to 10, then
    // red. It keeps ageing between refreshes and while the Pi does not answer.
    let skew = 0;   // server clock - browser clock, s
    const ageDot = ts => `<span class="age" data-ts="${+ts}"></span>`;
    function paintDots() {
      document.querySelectorAll('.age').forEach(el => {
        const age = Math.max(0, Date.now() / 1000 + skew - el.dataset.ts);
        el.className = 'age' + (age > 600 ? ' stale' : age > 180 ? ' old' : '');
        el.textContent = age > 180 ? fmtDur(age) + ' fa' : '';
        el.title = 'Ultimo dato ricevuto ' + fmtDur(age) + ' fa';
      });
    }
    setInterval(paintDots, 5000);

    function renderFan(key, f, snap) {
      const el = document.querySelector(`.fan[data-fan="${key}"]`);
      const now = snap.now;
      if (!f || f.error) {
        el.querySelector('.stats').innerHTML = '';
        el.querySelector('.extra').textContent = f ? 'Errore: ' + f.error : 'Nessun log sul Pi (ricevitore appena riavviato?)';
        return;
      }
      const iv = intervals(f, now), rs = runs(iv, now), last = iv.last;
      const midnight = new Date(now * 1000); midnight.setHours(0, 0, 0, 0);
      const t0 = Math.max(midnight.getTime() / 1000, f.oldest ?? now);
      const cur = rs.length && rs[rs.length - 1].off === null ? rs[rs.length - 1] : null;
      const prevRun = [...rs].reverse().find(r => r.off !== null);
      const isOn = last && last.online !== 0 && last.output === 1;
      const offline = last && last.online === 0;

      const st = el.querySelector('.state');
      st.textContent = offline ? 'OFFLINE' : last && last.output !== null ? (isOn ? 'ACCESA' : 'SPENTA') : '—';
      st.className = 'state' + (isOn ? ' on' : '');
      el.querySelector('h2 svg').classList.toggle('spin', !!isOn);

      const todayOn = onTime(iv, t0, now), todayStarts = rs.filter(r => r.on >= t0).length;
      const dayOn = onTime(iv, Math.max(now - DAY, f.oldest ?? now), now);
      el.querySelector('.stats').innerHTML =
        (cur ? stat('Accesa da', fmtDur(now - cur.on), 'dalle ' + when(cur.on, now), 'c-on')
          : stat('Spenta da', prevRun ? fmtDur(now - prevRun.off) : '—', prevRun ? `ultima ${fmtDur(prevRun.off - prevRun.on)}` : '')) +
        stat('Oggi', fmtDur(todayOn), `${todayStarts} accension${todayStarts === 1 ? 'e' : 'i'}`, 'c-on') +
        stat('Ultime 24 h', fmtDur(dayOn), offline ? '<span class="c-bad">Shelly offline</span>'
          : `interr. ${last && last.input !== null ? (last.input ? 'ON' : 'OFF') : '—'}`);

      const ex = [];
      if (key === 'bagno') {
        // Why the fan came on, worked out on the Pi (fan_remote.py, start_reasons).
        const run = cur || prevRun;
        const why = run && [...(f.starts || [])].reverse().find(x => x[0] <= run.on + 1);
        if (why) ex.push(`${cur ? 'Accesa per' : 'Ultima accensione per'}: <b>${esc(why[1])}</b>`);
        const h = f.hum || {};
        if (h.enabled) {
          const alive = h.ts && now - h.ts < 120;
          ex.push(`Avvio per umidità: <b class="${h.forced ? 'c-on' : ''}">${alive ? esc(h.status || '—') : 'servizio non attivo'}</b>` +
            (h.forced && h.since ? ` dalle ${hm(h.since)}` : '') + ` · soglie ${h.h_max}% / ${h.h_min}%`);
        } else ex.push('Avvio per umidità: <b>disabilitato</b>');
        if (snap.interior) {
          const i = snap.interior;
          ex.push(`Interno: <b>${(+i.temp).toFixed(1)} °C</b>` + (i.hum !== null ? ` · <b>${i.hum}%</b>` : '') + ageDot(i.seen ?? i.ts));
        }
        if (f.script && f.script.length) ex.push(`Script Shelly: <b>${esc(f.script.join(', '))}</b>`);
      }
      if (key === 'ufficio' && snap.office) {
        // Same sensor crono.php regulates on.
        const o = snap.office;
        ex.push(`Ufficio: <b>${(+o.temp).toFixed(1)} °C</b>` + (o.hum !== null ? ` · <b>${o.hum}%</b>` : '') +
          ageDot(o.ts));
      }
      if (f.temp != null) ex.push(`Temperatura Shelly: ${(+f.temp).toFixed(1)} °C`);
      el.querySelector('.extra').innerHTML = ex.map(x => `<div>${x}</div>`).join('');

      drawChart(key, el.querySelector('canvas'), iv, now);
    }

    async function load() {
      let s;
      try {
        const r = await fetch('ventole.php?api=status', { cache: 'no-store' });
        if (r.status === 401) { location.reload(); return; }
        s = await r.json();
      } catch (e) { document.getElementById('upd').textContent = 'Errore di rete'; return; }
      const warn = document.getElementById('warn');
      if (s.error) {
        warn.textContent = s.error + (s.offline ? ' I comandi non verranno applicati finché non torna in linea.' : '');
        warn.style.display = 'block';
        document.getElementById('upd').textContent = 'Ultimo tentativo ' + new Date().toLocaleTimeString('it-IT');
        return;
      }
      warn.style.display = 'none';
      renderFan('bagno', s.fans.bagno, s);
      renderFan('ufficio', s.fans.ufficio, s);
      skew = s.now - Date.now() / 1000;
      paintDots();
      document.getElementById('upd').textContent = 'Aggiornato ' + new Date().toLocaleTimeString('it-IT') + ' · dati delle ' + new Date(s.ts * 1000).toLocaleTimeString('it-IT');
    }

    document.querySelectorAll('.fan').forEach(sec => sec.querySelectorAll('.btns button').forEach(btn => btn.addEventListener('click', async () => {
      const msg = sec.querySelector('.msg'), all = sec.querySelectorAll('.btns button');
      all.forEach(b => b.disabled = true);
      msg.className = 'msg'; msg.textContent = 'Invio al Raspberry…';
      try {
        const body = new URLSearchParams({ fan: sec.dataset.fan, act: btn.dataset.act, min: btn.dataset.min || '' });
        const r = await (await fetch('ventole.php?api=cmd', { method: 'POST', body, cache: 'no-store' })).json();
        msg.className = 'msg' + (r.ok ? '' : ' err');
        msg.textContent = r.msg || (r.ok ? 'Fatto' : 'Errore');
      } catch (e) {
        msg.className = 'msg err'; msg.textContent = 'Errore: ' + e.message;
      } finally {
        all.forEach(b => b.disabled = false);
        tick();
      }
    })));

    let timer = null;
    async function tick() {
      clearTimeout(timer);
      await load();
      timer = setTimeout(tick, document.hidden ? 60000 : 15000);
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
    tick();
  </script>
  <script src="visite.js?v=2" defer></script>
</body>

</html>
