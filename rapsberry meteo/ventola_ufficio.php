<?php
// Office fan (Shelly 1 Mini Gen3, MQTT prefix "ventolaufficio"): on time and
// manual control.
//
// The rows come from mqtt_receiver.py (FanLog), which logs every change on the
// ventolaufficio/# topics (plus a heartbeat every 10 min) to
// /dev/shm/ventolaufficio.db and prunes it to 31 days. tmpfs on purpose:
// nothing here touches the SD card, so a reboot of the Pi starts the history
// again from empty.
//
// The relay is in "follow" mode (no script): the wall switch drives it, and an
// on/off sent from here holds until the switch is flipped again.
define('FAN_DB', '/dev/shm/ventolaufficio.db');
define('FAN_MAC', '4c:11:ae:1c:e9:d8');
define('FAN_HOST', 'shelly1minig3-4c11ae1ce9d8.local');
const MAX_DAYS = 31;

if (isset($_GET['data'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $now = time();
    $from = $now - MAX_DAYS * 86400;
    $out = ['now' => $now, 'from' => $from, 'rows' => [], 'prev' => null, 'oldest' => null];
    if (!is_file(FAN_DB)) { $out['error'] = 'nodb'; echo json_encode($out); exit; }
    try {
        $db = new PDO('sqlite:' . FAN_DB, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout = 2000');
        $st = $db->prepare('SELECT ts, input, output, online, temp FROM ventola WHERE ts < ? ORDER BY ts DESC LIMIT 1');
        $st->execute([$from]);
        $out['prev'] = $st->fetch() ?: null;
        $st = $db->prepare('SELECT ts, input, output, online, temp FROM ventola WHERE ts >= ? ORDER BY ts');
        $st->execute([$from]);
        $out['rows'] = $st->fetchAll();
        $o = $db->query('SELECT MIN(ts) FROM ventola')->fetchColumn();
        $out['oldest'] = $o === null || $o === false ? null : (int)$o;
    } catch (Exception $e) {
        $out['error'] = $e->getMessage();
    }
    $num = fn($r) => array_map(fn($v) => $v === null ? null : +$v, $r);
    if ($out['prev']) $out['prev'] = $num($out['prev']);
    $out['rows'] = array_map($num, $out['rows']);
    echo json_encode($out);
    exit;
}

// Office sensor (the Termometro V2 board that crono.php regulates on), logged
// every 30 s by mqtt_receiver.py into the ufficio table of /dev/shm/meteo.db
// with a UTC ISO timestamp. Averaged into buckets so the long views stay small.
define('METEO_DB', '/dev/shm/meteo.db');
const CLIMA_HOURS = [6, 24, 72, 168, 744];
if (isset($_GET['clima'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $hours = (int)($_GET['hours'] ?? 24);
    if (!in_array($hours, CLIMA_HOURS, true)) $hours = 24;
    $bucket = $hours <= 6 ? 60 : ($hours <= 24 ? 180 : ($hours <= 168 ? 600 : 1800));
    $now = time();
    $out = ['now' => $now, 'bucket' => $bucket, 'rows' => [], 'last' => null];
    if (!is_file(METEO_DB)) { $out['error'] = 'nodb'; echo json_encode($out); exit; }
    try {
        $db = new PDO('sqlite:' . METEO_DB, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
        ]);
        $db->exec('PRAGMA busy_timeout = 2000');
        $st = $db->prepare("SELECT (CAST(strftime('%s', timestamp) AS INTEGER) / :b1) * :b2 AS t, AVG(temp), AVG(hum)
            FROM ufficio WHERE timestamp >= :f AND temp IS NOT NULL GROUP BY t ORDER BY t");
        $st->execute([':b1' => $bucket, ':b2' => $bucket, ':f' => gmdate('Y-m-d\TH:i:s\Z', $now - $hours * 3600)]);
        foreach ($st as [$t, $te, $hu]) {
            $out['rows'][] = [(int)$t, round((float)$te, 1), $hu === null ? null : (int)round((float)$hu)];
        }
        $r = $db->query("SELECT CAST(strftime('%s', timestamp) AS INTEGER), temp, hum FROM ufficio
            WHERE temp IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch();
        if ($r) $out['last'] = ['ts' => (int)$r[0], 'temp' => (float)$r[1], 'hum' => $r[2] === null ? null : (int)round((float)$r[2])];
    } catch (Exception $e) {
        $out['error'] = $e->getMessage();
    }
    echo json_encode($out);
    exit;
}

// The Shelly's IP comes from DHCP: look it up by MAC in the Pi's ARP table
// (it is an MQTT client of this Pi, so it is always there), mDNS as fallback.
function fan_host(): string
{
    foreach (@file('/proc/net/arp', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = preg_split('~\s+~', trim($line));
        if (isset($f[3]) && strtolower($f[3]) === FAN_MAC && $f[2] !== '0x0') return $f[0];
    }
    return FAN_HOST;
}

/** One RPC call to the Shelly (POST /rpc); the result, or null on any failure. */
function fan_rpc(string $host, string $method, array $params = []): ?array
{
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 4, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\n",
        'content' => json_encode(['id' => 1, 'method' => $method, 'params' => (object)$params]),
    ]]);
    $raw = @file_get_contents("http://$host/rpc", false, $ctx);
    $j = $raw === false ? null : json_decode($raw, true);
    return is_array($j) && array_key_exists('result', $j) ? (array)$j['result'] : null;
}

/** Relay state straight from the Shelly, with the end of a running timer. */
function fan_status(string $host): ?array
{
    $st = fan_rpc($host, 'Switch.GetStatus', ['id' => 0]);
    if ($st === null || !array_key_exists('output', $st)) return null;
    $end = isset($st['timer_started_at'], $st['timer_duration']) ? (int)round($st['timer_started_at'] + $st['timer_duration']) : null;
    return [
        'output' => (bool)$st['output'],
        'off_at' => $end,
        'source' => $st['source'] ?? null,
        'temp' => $st['temperature']['tC'] ?? null,
    ];
}

if (isset($_GET['live'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $st = fan_status(fan_host());
    echo json_encode($st === null ? ['error' => 'Shelly non raggiungibile'] : $st + ['now' => time()]);
    exit;
}

// Manual control: Switch.Set on switch:0, POST from this page only (same
// Origin), so a link or another site can't do it. "on" may carry
// toggle_after: the Shelly itself turns the fan off when the time is up, even
// if the Pi is down.
const FAN_MINUTES = [0, 30, 60, 120, 240];   // 0 = no limit
if (isset($_GET['setfan'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $fail = function (string $msg, int $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; };
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail('Solo POST', 405);
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
        $fail('Origine non ammessa', 403);
    }
    $act = (string)($_POST['act'] ?? '');
    $min = (int)($_POST['min'] ?? 0);
    if ($act === 'on' && in_array($min, FAN_MINUTES, true)) {
        $params = ['id' => 0, 'on' => true] + ($min ? ['toggle_after' => $min * 60] : []);
    } elseif ($act === 'off') {
        $params = ['id' => 0, 'on' => false];
    } else {
        $fail('Comando non valido');
    }
    $host = fan_host();
    if (fan_rpc($host, 'Switch.Set', $params) === null) $fail('Shelly non raggiungibile', 502);
    echo json_encode(['ok' => true] + (fan_status($host) ?? []));
    exit;
}
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Ufficio — Ventola</title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    body {
      font-family: system-ui, sans-serif;
      background: #f1f5f9;
      color: #1e293b;
      min-height: 100vh;
      padding: 1.5rem;
    }

    header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: .75rem;
      margin-bottom: 1.5rem;
    }

    header h1 { font-size: 1.4rem; font-weight: 600; letter-spacing: .02em; }
    header h1 svg { width: 1.5rem; height: 1.5rem; vertical-align: -.25rem; margin-right: .4rem; color: #0284c7; }

    .header-meta { display: flex; align-items: center; gap: 1rem; flex-wrap: wrap; }
    .header-link { font-size: .85rem; color: #0284c7; text-decoration: none; }
    .header-link:hover { text-decoration: underline; }
    #last-update { font-size: .8rem; color: #64748b; }

    .cards {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
      gap: .75rem;
      margin-bottom: 1.5rem;
    }

    .card {
      background: #fff;
      border-radius: .75rem;
      padding: .9rem 1rem;
      display: flex;
      flex-direction: column;
      gap: .25rem;
      box-shadow: 0 1px 3px rgba(0, 0, 0, .08);
    }

    .card .label { font-size: .7rem; text-transform: uppercase; color: #94a3b8; letter-spacing: .05em; }
    .card .value { font-size: 1.5rem; font-weight: 700; }
    .card .sub { font-size: .72rem; color: #94a3b8; }

    .c-on { color: #0284c7; }
    .c-sw { color: #ca8a04; }
    .c-off { color: #475569; }
    .c-ok { color: #16a34a; }
    .c-bad { color: #dc2626; }
    .c-temp { color: #ea580c; }
    .c-temp small { font-size: .9rem; font-weight: 600; color: #6366f1; margin-left: .35rem; }

    .panel {
      background: #fff;
      border-radius: .75rem;
      padding: 1rem 1.2rem;
      box-shadow: 0 1px 3px rgba(0, 0, 0, .08);
      margin-bottom: 1rem;
    }

    .panel-head {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: .5rem;
      margin-bottom: .75rem;
    }

    .panel-head h2 { font-size: .95rem; font-weight: 600; }
    .info { font-size: .8rem; color: #64748b; }
    .info.err { color: #dc2626; }

    .ranges { display: flex; gap: .3rem; flex-wrap: wrap; }
    .ranges button {
      border: 1px solid #cbd5e1;
      background: #fff;
      color: #334155;
      border-radius: .4rem;
      padding: .25rem .6rem;
      font-size: .8rem;
      cursor: pointer;
    }
    .ranges button.active { background: #0284c7; border-color: #0284c7; color: #fff; }

    .chart-wrap { position: relative; height: 220px; }
    .chart-wrap.tall { height: 240px; }

    .legend { display: flex; gap: 1.2rem; flex-wrap: wrap; font-size: .75rem; color: #64748b; margin-top: .6rem; }
    .legend i { display: inline-block; width: .8rem; height: .8rem; border-radius: .15rem; vertical-align: -.1rem; margin-right: .3rem; }

    .fan-btns { display: flex; gap: .5rem; flex-wrap: wrap; }
    .fan-btns button { border: 1px solid #0284c7; border-radius: .5rem; padding: .55rem 1rem; font: inherit; font-size: .9rem; font-weight: 600; cursor: pointer; }
    .fan-btns .fan-on { background: #0284c7; color: #fff; }
    .fan-btns .fan-off { background: #fff; color: #475569; border-color: #cbd5e1; }
    .fan-btns button:disabled { opacity: .5; cursor: default; }

    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: .85rem; font-variant-numeric: tabular-nums; }
    th, td { padding: .45rem .6rem; text-align: right; white-space: nowrap; border-bottom: 1px solid #f1f5f9; }
    thead th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: #94a3b8; font-weight: 600; }
    tbody th { text-align: left; font-weight: 600; }
    tbody tr:last-child th, tbody tr:last-child td { border-bottom: 0; }
    .partial { display: block; font-size: .7rem; font-weight: 400; color: #94a3b8; }

    .note { font-size: .75rem; color: #94a3b8; margin-top: .9rem; }
    @media (max-width: 640px) {
      body { padding: .75rem; }
      header { margin-bottom: 1rem; }
      .panel { padding: .85rem .9rem; }
      .fan-btns button { flex: 1 1 auto; }
    }
    .warn { background: #fef2f2; color: #991b1b; border-radius: .5rem; padding: .6rem .8rem; font-size: .85rem; margin-bottom: 1rem; display: none; }
  </style>
</head>

<body>
  <header>
    <h1>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
        stroke-linejoin="round" aria-hidden="true">
        <path d="M12 12c-2-3-1.5-7 1-8 2.5-1 4 2 2 4.5L12 12z" />
        <path d="M12 12c3.5.5 6 3.5 5 6-1 2.4-4.3 1.6-5-1.5L12 12z" />
        <path d="M12 12c-1.5 3.3-5.3 4.7-7 2.6-1.6-2 .6-4.6 3.7-4L12 12z" />
        <circle cx="12" cy="12" r="1.5" />
      </svg>
      Ufficio — Ventola
    </h1>
    <div class="header-meta">
      <a class="header-link" href="index.php">Dashboard</a>
      <a class="header-link" href="bagno.php">Ventola bagno</a>
      <span id="last-update">Caricamento…</span>
    </div>
  </header>

  <div class="warn" id="warn"></div>

  <div class="cards">
    <div class="card"><span class="label">Ventola</span><span class="value" id="c-out">—</span><span class="sub" id="c-out-sub"></span></div>
    <div class="card"><span class="label">Accesa da</span><span class="value c-on" id="c-run">—</span><span class="sub" id="c-run-sub"></span></div>
    <div class="card"><span class="label">Accesa oggi</span><span class="value c-on" id="c-today">—</span><span class="sub" id="c-today-sub"></span></div>
    <div class="card"><span class="label">Interruttore</span><span class="value" id="c-in">—</span><span class="sub" id="c-in-sub"></span></div>
    <div class="card"><span class="label">Shelly</span><span class="value" id="c-online">—</span><span class="sub" id="c-online-sub"></span></div>
    <div class="card"><span class="label">Ufficio</span><span class="value c-temp" id="c-clima">—</span><span class="sub" id="c-clima-sub"></span></div>
    <div class="card"><span class="label">Temp. Shelly</span><span class="value" id="c-temp">—</span><span class="sub">°C</span></div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Comando ventola</h2><span class="info" id="fan-msg"></span></div>
    <div class="fan-btns">
      <button type="button" class="fan-on" data-act="on" data-min="0">Accendi</button>
      <button type="button" class="fan-on" data-act="on" data-min="30">30 min</button>
      <button type="button" class="fan-on" data-act="on" data-min="60">1 h</button>
      <button type="button" class="fan-on" data-act="on" data-min="120">2 h</button>
      <button type="button" class="fan-on" data-act="on" data-min="240">4 h</button>
      <button type="button" class="fan-off" data-act="off">Spegni</button>
    </div>
    <p class="note">Il relè segue l&#39;interruttore a muro: un comando da qui vale fino al prossimo azionamento dell&#39;interruttore.
      Con una durata è lo Shelly stesso a spegnere la ventola allo scadere, anche se il Raspberry è fermo.</p>
  </div>

  <div class="panel">
    <div class="panel-head">
      <h2>Ventola e interruttore</h2>
      <div class="ranges" id="ranges">
        <button data-h="6">6 h</button>
        <button data-h="24">24 h</button>
        <button data-h="72">3 g</button>
        <button data-h="168">7 g</button>
        <button data-h="744">31 g</button>
      </div>
    </div>
    <div class="chart-wrap"><canvas id="chart"></canvas></div>
    <div class="legend">
      <span><i style="background:#0284c7"></i>Ventola (relè)</span>
      <span><i style="background:#ca8a04"></i>Interruttore</span>
      <span><i style="background:rgba(220,38,38,.15)"></i>Shelly offline</span>
      <span><i style="background:rgba(148,163,184,.25)"></i>Nessun dato</span>
    </div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Temperatura e umidità ufficio</h2><span class="info" id="clima-info"></span></div>
    <div class="chart-wrap"><canvas id="chart-c"></canvas></div>
    <div class="legend">
      <span><i style="background:#ea580c"></i>Temperatura (°C)</span>
      <span><i style="background:#6366f1"></i>Umidità (%)</span>
      <span><i style="background:rgba(2,132,199,.15)"></i>Ventola accesa</span>
    </div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Tempo di accensione al giorno</h2><span class="info" id="days-info"></span></div>
    <div class="chart-wrap tall"><canvas id="chart-d"></canvas></div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Riepilogo</h2></div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th></th><th>Ventola accesa</th><th title="Sul tempo con dati (Shelly online)">% acceso</th>
            <th>Accensioni</th><th>Accensione più lunga</th><th>Offline</th><th title="Tempo coperto da dati sul periodo">Copertura</th>
          </tr>
        </thead>
        <tbody id="sum-body"></tbody>
      </table>
    </div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Ultime accensioni</h2></div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Accesa</th><th>Spenta</th><th>Durata</th></tr></thead>
        <tbody id="runs-body"></tbody>
      </table>
    </div>
  </div>

  <p class="note">Storico in RAM (/dev/shm/ventolaufficio.db), ultimi 31 giorni: si azzera al riavvio del Raspberry.</p>

  <script>
    // Rows are logged on change plus a 10-minute heartbeat: a longer silence
    // while "online" means the receiver itself was not logging.
    const HEARTBEAT = 600, GAP = HEARTBEAT * 2.5;
    // Lane layout on the y axis: relay 0..1, switch 1.5..2.5.
    const OUT_LO = 0, OUT_HI = 1, IN_LO = 1.5, IN_HI = 2.5;
    const RANGES = [6, 24, 72, 168, 744];

    let hours = +(localStorage.getItem('ventolaUfficioHours') || 24);
    if (!RANGES.includes(hours)) hours = 24;

    const hm = ts => new Date(ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
    const fmtFull = ms => new Date(ms).toLocaleString('it-IT', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    const fmtTime = ms => {
      const d = new Date(ms);
      const t = d.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
      return hours > 24 ? d.toLocaleDateString('it-IT', { weekday: 'short', day: 'numeric' }) + (hours > 168 ? '' : ' ' + t) : t;
    };
    const fmtDur = s => {
      s = Math.round(s);
      if (s < 60) return s + ' s';
      const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
      return h ? `${h} h ${String(m).padStart(2, '0')} min` : `${m} min`;
    };
    const ago = s => s < 90 ? 'adesso' : fmtDur(s) + ' fa';
    const sameDay = (a, b) => new Date(a * 1000).toDateString() === new Date(b * 1000).toDateString();
    const when = (ts, now) => sameDay(ts, now) ? hm(ts) : fmtFull(ts * 1000);

    // Shade offline / no-data spans behind the lines.
    const shadePlugin = {
      id: 'shade',
      beforeDatasetsDraw(c) {
        const { ctx, chartArea: a, scales: { x } } = c;
        ctx.save();
        for (const s of c.$spans || []) {
          const x0 = Math.max(a.left, x.getPixelForValue(s.from * 1000));
          const x1 = Math.min(a.right, x.getPixelForValue(s.to * 1000));
          if (x1 <= x0) continue;
          ctx.fillStyle = s.kind === 'offline' ? 'rgba(220,38,38,.15)' : 'rgba(148,163,184,.25)';
          ctx.fillRect(x0, a.top, x1 - x0, a.bottom - a.top);
        }
        ctx.restore();
      }
    };

    // The log as intervals of known state: [{from, to, input, output}] for
    // online time, and the offline / no-data spans between them.
    function intervals(w) {
      const rows = w.prev ? [{ ...w.prev, ts: Math.max(w.prev.ts, w.from) }, ...w.rows] : w.rows;
      const known = [], spans = [];
      for (let i = 0; i < rows.length; i++) {
        const r = rows[i];
        const next = i + 1 < rows.length ? rows[i + 1].ts : w.now;
        const live = r.online !== 0;
        // Trust a row for one heartbeat past a longer silence (receiver down);
        // not an offline row: the Shelly's LWT holds until it reconnects.
        const end = (live && next - r.ts > GAP) ? r.ts + HEARTBEAT : next;
        if (live && (r.output !== null || r.input !== null)) known.push({ from: r.ts, to: end, input: r.input, output: r.output });
        else spans.push({ kind: live ? 'nodata' : 'offline', from: r.ts, to: end });
        if (end < next) spans.push({ kind: 'nodata', from: end, to: next });
      }
      const first = rows.length ? rows[0].ts : w.now;
      if (first > w.from) spans.push({ kind: 'nodata', from: w.from, to: first });
      return { known, spans };
    }

    // ON periods of the relay: {on, off, lost}; off null while still on, lost
    // when the Shelly went offline (or data stopped) before reporting OFF.
    function runs(iv, now) {
      const out = [];
      let cur = null;
      for (const k of iv.known) {
        if (cur && k.from > cur.lastTo + 1) { cur.off = cur.lastTo; cur.lost = true; out.push(cur); cur = null; }
        if (k.output === 1) {
          if (!cur) cur = { on: k.from, off: null, lost: false, lastTo: k.to };
          else cur.lastTo = k.to;
        } else if (cur) { cur.off = k.from; out.push(cur); cur = null; }
      }
      if (cur) {
        if (cur.lastTo >= now - 1) out.push(cur);
        else { cur.off = cur.lastTo; cur.lost = true; out.push(cur); }
      }
      return out;
    }

    const overlap = (a0, a1, b0, b1) => Math.max(0, Math.min(a1, b1) - Math.max(a0, b0));

    function stats(iv, rs, from, to) {
      let onSec = 0, longest = 0;
      for (const k of iv.known) if (k.output === 1) onSec += overlap(k.from, k.to, from, to);
      const starts = rs.filter(r => r.on >= from && r.on < to).length;
      for (const r of rs) longest = Math.max(longest, overlap(r.on, r.off ?? to, from, to));
      const sec = kind => iv.spans.filter(s => s.kind === kind).reduce((t, s) => t + overlap(s.from, s.to, from, to), 0);
      return { onSec, starts, longest, offSec: sec('offline'), noSec: sec('nodata') };
    }

    const charts = {};

    function drawStates(w, iv) {
      const from = Math.max(w.now - hours * 3600, w.from);
      const pIn = [], pOut = [];
      for (const k of iv.known) {
        if (k.to < from) continue;
        const a = Math.max(k.from, from) * 1000, b = k.to * 1000;
        const yo = k.output === null ? null : (k.output ? OUT_HI : OUT_LO);
        const yi = k.input === null ? null : (k.input ? IN_HI : IN_LO);
        pOut.push({ x: a, y: yo }, { x: b, y: yo });
        pIn.push({ x: a, y: yi }, { x: b, y: yi });
        // Break the line where the next interval does not follow on.
        pOut.push({ x: b + 1, y: null }); pIn.push({ x: b + 1, y: null });
      }
      const min = from * 1000, max = w.now * 1000;
      fanOn = iv.known.filter(k => k.output === 1 && k.to >= from).map(k => ({ from: Math.max(k.from, from), to: k.to }));
      xRange = { min, max };
      let c = charts.states;
      if (c) {
        c.data.datasets[0].data = pOut; c.data.datasets[1].data = pIn;
        c.options.scales.x.min = min; c.options.scales.x.max = max;
        c.$spans = iv.spans; c.update('none');
        return;
      }
      const yLabel = v => ({ [OUT_LO]: 'Vent. OFF', [OUT_HI]: 'Vent. ON', [IN_LO]: 'Interr. OFF', [IN_HI]: 'Interr. ON' }[v] ?? '');
      c = charts.states = new Chart(document.getElementById('chart'), {
        type: 'line',
        data: {
          datasets: [
            { label: 'Ventola', data: pOut, borderColor: '#0284c7', backgroundColor: 'rgba(2,132,199,.18)', fill: { value: OUT_LO } },
            { label: 'Interruttore', data: pIn, borderColor: '#ca8a04', backgroundColor: 'rgba(202,138,4,.18)', fill: { value: IN_LO } },
          ].map(x => ({ ...x, stepped: true, borderWidth: 2, pointRadius: 0, spanGaps: false })),
        },
        plugins: [shadePlugin],
        options: {
          animation: false, maintainAspectRatio: false, parsing: false,
          interaction: { mode: 'nearest', axis: 'x', intersect: false },
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                title: it => it.length ? fmtFull(it[0].parsed.x) : '',
                label: it => `${it.dataset.label}: ${it.parsed.y === OUT_HI || it.parsed.y === IN_HI ? 'ON' : 'OFF'}`,
              }
            }
          },
          scales: {
            x: { type: 'linear', min, max, ticks: { callback: v => fmtTime(v), maxRotation: 0, autoSkipPadding: 20 }, grid: { color: '#f1f5f9' } },
            y: {
              min: -0.2, max: 2.7,
              afterBuildTicks: ax => { ax.ticks = [OUT_LO, OUT_HI, IN_LO, IN_HI].map(v => ({ value: v })); },
              ticks: { callback: yLabel, font: { size: 11 } }, grid: { color: '#f1f5f9' },
            }
          }
        }
      });
      c.$spans = iv.spans; c.update('none');
    }

    // Local-midnight day boundaries from `oldest` (or 31 days ago) to today.
    function days(w) {
      const out = [];
      const start = new Date(Math.max(w.from, w.oldest ?? w.now) * 1000);
      start.setHours(0, 0, 0, 0);
      for (let d = new Date(start); d.getTime() / 1000 < w.now; d.setDate(d.getDate() + 1)) {
        const e = new Date(d); e.setDate(e.getDate() + 1);
        out.push([d.getTime() / 1000, Math.min(e.getTime() / 1000, w.now)]);
      }
      return out;
    }

    function drawDays(w, iv, rs) {
      const ds = days(w);
      const labels = ds.map(([a]) => new Date(a * 1000).toLocaleDateString('it-IT', { weekday: 'short', day: 'numeric' }));
      const st = ds.map(([a, b]) => stats(iv, rs, a, b));
      const vals = st.map(s => +(s.onSec / 3600).toFixed(2));
      document.getElementById('days-info').textContent = ds.length ? `${ds.length} giorn${ds.length > 1 ? 'i' : 'o'} · ore al giorno` : '';
      let c = charts.days;
      if (c) {
        c.data.labels = labels; c.data.datasets[0].data = vals; c.$st = st; c.update('none');
        return;
      }
      c = charts.days = new Chart(document.getElementById('chart-d'), {
        type: 'bar',
        data: { labels, datasets: [{ label: 'Accesa', data: vals, backgroundColor: '#0284c7', borderRadius: 3, maxBarThickness: 36 }] },
        options: {
          animation: false, maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                label: it => {
                  const s = c.$st[it.dataIndex];
                  return `Accesa ${fmtDur(s.onSec)} · ${s.starts} accension${s.starts === 1 ? 'e' : 'i'}`;
                }
              }
            }
          },
          scales: {
            x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 8 } },
            y: { beginAtZero: true, suggestedMax: 1, ticks: { callback: v => v + ' h' }, grid: { color: '#f1f5f9' } },
          }
        }
      });
      c.$st = st;
    }

    function renderSummary(w, iv, rs) {
      const today = new Date(w.now * 1000); today.setHours(0, 0, 0, 0);
      const t0 = today.getTime() / 1000;
      const y0 = (() => { const d = new Date(today); d.setDate(d.getDate() - 1); return d.getTime() / 1000; })();
      const rowsDef = [
        ['Oggi', t0, w.now], ['Ieri', y0, t0],
        ['Ultime 24 ore', w.now - 86400, w.now], ['Ultimi 7 giorni', w.now - 7 * 86400, w.now],
        ['Ultimi 31 giorni', w.now - 31 * 86400, w.now],
      ];
      const pct = (s, span) => span > 0 ? Math.round(100 * s / span) + '%' : '—';
      document.getElementById('sum-body').innerHTML = rowsDef.map(([name, a, b]) => {
        // Before the history starts the time is unknown, not "off".
        const from = Math.max(a, w.oldest ?? b);
        const partial = from > a + 60;
        if (from >= b) return `<tr><th>${name}</th><td colspan="6" style="text-align:left;color:#94a3b8">nessun dato</td></tr>`;
        const s = stats(iv, rs, from, b), span = b - from;
        const known = Math.max(0, span - s.offSec - s.noSec);
        return `<tr><th>${name}${partial ? `<span class="partial">dal ${fmtFull(from * 1000)}</span>` : ''}</th>
          <td class="c-on">${fmtDur(s.onSec)}</td><td>${pct(s.onSec, known)}</td><td>${s.starts}</td>
          <td>${s.longest ? fmtDur(s.longest) : '—'}</td>
          <td class="${s.offSec > 0 ? 'c-bad' : ''}">${s.offSec > 0 ? fmtDur(s.offSec) : '—'}</td>
          <td>${pct(known, span)}</td></tr>`;
      }).join('');
      const s = stats(iv, rs, Math.max(t0, w.oldest ?? w.now), w.now);
      document.getElementById('c-today').textContent = fmtDur(s.onSec);
      document.getElementById('c-today-sub').textContent = `${s.starts} accension${s.starts === 1 ? 'e' : 'i'}`;

      document.getElementById('runs-body').innerHTML = rs.length ? rs.slice(-15).reverse().map(r => `<tr>
          <th>${fmtFull(r.on * 1000)}</th>
          <td>${r.off === null ? '<span class="c-on">in corso</span>' : when(r.off, r.on) + (r.lost ? ' <span class="partial">(poi offline / senza dati)</span>' : '')}</td>
          <td class="c-on">${fmtDur((r.off ?? w.now) - r.on)}</td></tr>`).join('')
        : '<tr><td colspan="3" style="text-align:left;color:#94a3b8">Nessuna accensione registrata</td></tr>';
      return rs;
    }

    function setCard(id, text, cls, sub) {
      const el = document.getElementById(id);
      el.textContent = text;
      el.className = 'value ' + (cls || '');
      if (sub !== undefined) document.getElementById(id + '-sub').textContent = sub;
    }

    let live = null;   // last Switch.GetStatus from the Shelly

    // Office sensor (the one crono.php uses), on the same x range as the fan
    // chart, with the fan's ON time shaded behind it. Fetched at most once a
    // minute: it is a bucketed average.
    let xRange = null, fanOn = [], climaAt = 0, climaHours = null;
    const fanShade = {
      id: 'fanShade',
      beforeDatasetsDraw(c) {
        const { ctx, chartArea: a, scales: { x } } = c;
        ctx.save();
        ctx.fillStyle = 'rgba(2,132,199,.15)';
        for (const s of fanOn) {
          const x0 = Math.max(a.left, x.getPixelForValue(s.from * 1000)), x1 = Math.min(a.right, x.getPixelForValue(s.to * 1000));
          if (x1 > x0) ctx.fillRect(x0, a.top, x1 - x0, a.bottom - a.top);
        }
        ctx.restore();
      }
    };

    async function loadClima() {
      let c;
      try {
        c = await (await fetch(`ventola_ufficio.php?clima=1&hours=${hours}`, { cache: 'no-store' })).json();
      } catch (e) { return; }
      climaAt = Date.now(); climaHours = hours;
      const info = document.getElementById('clima-info'), el = document.getElementById('c-clima');
      const l = c.last;
      if (l) {
        el.innerHTML = `${l.temp.toFixed(1)}°` + (l.hum !== null ? `<small>${l.hum}%</small>` : '');
        const age = c.now - l.ts;
        document.getElementById('c-clima-sub').textContent = 'sensore crono · ' + (age < 90 ? 'adesso' : fmtDur(age) + ' fa');
        info.textContent = `ora ${l.temp.toFixed(1)} °C` + (l.hum !== null ? ` · ${l.hum}%` : '');
      } else {
        el.textContent = '—';
        document.getElementById('c-clima-sub').textContent = 'sensore non ricevuto';
        info.textContent = c.error ? (c.error === 'nodb' ? 'meteo.db non trovato' : 'Errore: ' + c.error) : '';
      }
      const pT = [], pH = [];
      let prev = null;
      for (const [t, te, hu] of c.rows) {
        if (prev !== null && t - prev > c.bucket * 2.5) { pT.push({ x: (prev + c.bucket) * 1000, y: null }); pH.push({ x: (prev + c.bucket) * 1000, y: null }); }
        pT.push({ x: t * 1000, y: te }); pH.push({ x: t * 1000, y: hu });
        prev = t;
      }
      const r = xRange || { min: (c.now - hours * 3600) * 1000, max: c.now * 1000 };
      let ch = charts.clima;
      if (ch) {
        ch.data.datasets[0].data = pT; ch.data.datasets[1].data = pH;
        ch.options.scales.x.min = r.min; ch.options.scales.x.max = r.max;
        ch.update('none');
        return;
      }
      charts.clima = new Chart(document.getElementById('chart-c'), {
        type: 'line',
        data: {
          datasets: [
            { label: 'Temperatura', data: pT, yAxisID: 'y', borderColor: '#ea580c', backgroundColor: '#ea580c' },
            { label: 'Umidità', data: pH, yAxisID: 'y1', borderColor: '#6366f1', backgroundColor: '#6366f1' },
          ].map(x => ({ ...x, borderWidth: 2, pointRadius: 0, tension: 0.25, spanGaps: false })),
        },
        plugins: [fanShade],
        options: {
          animation: false, maintainAspectRatio: false, parsing: false,
          interaction: { mode: 'nearest', axis: 'x', intersect: false },
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                title: it => it.length ? fmtFull(it[0].parsed.x) : '',
                label: it => it.datasetIndex === 0 ? `Temperatura: ${it.parsed.y.toFixed(1)} °C` : `Umidità: ${it.parsed.y} %`,
              }
            }
          },
          scales: {
            x: { type: 'linear', min: r.min, max: r.max, ticks: { callback: v => fmtTime(v), maxRotation: 0, autoSkipPadding: 20 }, grid: { color: '#f1f5f9' } },
            y: { position: 'left', grace: '10%', ticks: { callback: v => v + '°', color: '#ea580c' }, grid: { color: '#f1f5f9' } },
            y1: { position: 'right', grace: '10%', ticks: { callback: v => v + '%', color: '#6366f1' }, grid: { display: false } },
          }
        }
      });
    }

    async function load() {
      let w;
      try {
        w = await (await fetch('ventola_ufficio.php?data=1', { cache: 'no-store' })).json();
      } catch (e) {
        document.getElementById('last-update').textContent = 'Errore di rete';
        return;
      }
      const warn = document.getElementById('warn');
      if (w.error) {
        warn.textContent = w.error === 'nodb'
          ? 'Nessun dato ancora: /dev/shm/ventolaufficio.db non esiste (mqtt_receiver.py non ha ricevuto nulla da ventolaufficio/# dopo l\'ultimo riavvio).'
          : 'Errore database: ' + w.error;
        warn.style.display = 'block';
      } else warn.style.display = 'none';

      const iv = intervals(w);
      const rs = runs(iv, w.now);
      drawStates(w, iv);
      drawDays(w, iv, rs);
      renderSummary(w, iv, rs);

      const all = w.prev ? [w.prev, ...w.rows] : w.rows;
      const last = all[all.length - 1] || null;
      const onOff = v => v === null || v === undefined ? ['—', 'c-off'] : v ? ['ON', 'c-on'] : ['OFF', 'c-off'];
      // The relay card prefers the live answer of the Shelly (it also knows a
      // running timer); the log is the fallback.
      const out = live && !live.error ? (live.output ? 1 : 0) : last?.output;
      let [t, c] = onOff(out);
      let sub = live && !live.error ? (live.output && live.off_at ? 'si spegne alle ' + hm(live.off_at) : 'stato dallo Shelly')
        : (last?.online === 0 ? 'ultimo stato noto' : '');
      setCard('c-out', t, c, sub);
      if (last) {
        [t, c] = onOff(last.input); setCard('c-in', t, c === 'c-on' ? 'c-sw' : c, last.online === 0 ? 'ultimo stato noto' : '');
        setCard('c-online', last.online === 0 ? 'Offline' : 'Online', last.online === 0 ? 'c-bad' : 'c-ok', 'ultimo messaggio ' + ago(w.now - last.ts));
      }
      const cur = rs.length && rs[rs.length - 1].off === null ? rs[rs.length - 1] : null;
      const lastRun = rs[rs.length - 1];
      if (cur) setCard('c-run', fmtDur(w.now - cur.on), 'c-on', 'dalle ' + when(cur.on, w.now));
      else setCard('c-run', '—', 'c-off', lastRun ? `spenta da ${fmtDur(w.now - lastRun.off)} · ultima ${fmtDur(lastRun.off - lastRun.on)}` : 'spenta');
      const temp = live && live.temp != null ? live.temp : [...all].reverse().find(r => r.temp !== null)?.temp;
      document.getElementById('c-temp').textContent = temp != null ? (+temp).toFixed(1) : '—';

      document.getElementById('last-update').textContent = 'Aggiornato ' + new Date().toLocaleTimeString('it-IT') +
        (w.oldest ? ' · dati dal ' + fmtFull(w.oldest * 1000) : '');
    }

    async function loadLive() {
      try {
        live = await (await fetch('ventola_ufficio.php?live=1', { cache: 'no-store' })).json();
      } catch (e) { live = null; }
    }

    document.querySelectorAll('.fan-btns button').forEach(btn => btn.addEventListener('click', async () => {
      const msg = document.getElementById('fan-msg');
      const all = document.querySelectorAll('.fan-btns button');
      all.forEach(b => b.disabled = true);
      msg.className = 'info'; msg.textContent = 'Invio allo Shelly…';
      try {
        const body = new URLSearchParams({ act: btn.dataset.act, min: btn.dataset.min || '0' });
        const r = await (await fetch('ventola_ufficio.php?setfan=1', { method: 'POST', body, cache: 'no-store' })).json();
        if (r.error) throw new Error(r.error);
        msg.textContent = r.output ? 'Ventola accesa' + (r.off_at ? `, si spegne alle ${hm(r.off_at)}` : '')
          : r.output === false ? 'Ventola spenta' : 'Comando inviato';
        live = r;
      } catch (e) {
        msg.className = 'info err'; msg.textContent = 'Errore: ' + e.message;
      } finally {
        all.forEach(b => b.disabled = false);
        // The relay change reaches the history over MQTT a moment later.
        setTimeout(tick, 1500);
      }
    }));

    document.querySelectorAll('#ranges button').forEach(btn => {
      if (+btn.dataset.h === hours) btn.classList.add('active');
      btn.addEventListener('click', () => {
        hours = +btn.dataset.h;
        localStorage.setItem('ventolaUfficioHours', hours);
        document.querySelectorAll('#ranges button').forEach(x => x.classList.toggle('active', x === btn));
        load().then(loadClima);
      });
    });

    let timer = null;
    async function tick() {
      clearTimeout(timer);
      await loadLive();
      await load();
      if (climaHours !== hours || Date.now() - climaAt > 55000) await loadClima();
      timer = setTimeout(tick, document.hidden ? 60000 : 15000);
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
    tick();
  </script>
</body>

</html>
