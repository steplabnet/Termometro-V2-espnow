<?php
// Bagno fan: wall switch (Shelly input:0) and fan relay (switch:0) over time.
//
// The rows come from mqtt_receiver.py, which logs every change on the
// bagno/# topics (plus a heartbeat every 10 min) to /dev/shm/bagno.db and
// prunes it to 7 days. tmpfs on purpose: nothing here touches the SD card, so
// a reboot of the Pi starts the history again from empty.
define('BAGNO_DB', '/dev/shm/bagno.db');
const RANGES = [6, 24, 72, 168];   // hours offered on the page

if (isset($_GET['data'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $hours = (int)($_GET['hours'] ?? 24);
    if (!in_array($hours, RANGES, true)) $hours = 24;
    $now = time();
    $from = $now - $hours * 3600;
    $out = ['now' => $now, 'from' => $from, 'rows' => [], 'prev' => null];
    if (!is_file(BAGNO_DB)) { $out['error'] = 'nodb'; echo json_encode($out); exit; }
    try {
        $db = new PDO('sqlite:' . BAGNO_DB, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout = 2000');
        // The last row before the window gives the state at its left edge.
        $st = $db->prepare('SELECT ts, input, output, online, temp FROM bagno WHERE ts < ? ORDER BY ts DESC LIMIT 1');
        $st->execute([$from]);
        $out['prev'] = $st->fetch() ?: null;
        $st = $db->prepare('SELECT ts, input, output, online, temp FROM bagno WHERE ts >= ? ORDER BY ts');
        $st->execute([$from]);
        $out['rows'] = $st->fetchAll();
        $out['oldest'] = $db->query('SELECT MIN(ts) FROM bagno')->fetchColumn();
        $out['oldest'] = $out['oldest'] === null ? null : (int)$out['oldest'];
    } catch (Exception $e) {
        $out['error'] = $e->getMessage();
    }
    foreach (['prev'] as $k) if ($out[$k]) $out[$k] = array_map(fn($v) => $v === null ? null : +$v, $out[$k]);
    $out['rows'] = array_map(fn($r) => array_map(fn($v) => $v === null ? null : +$v, $r), $out['rows']);
    echo json_encode($out);
    exit;
}

// Interior sensor (the "Temperatura Interno" of the dashboards: tMobile /
// hMobile), logged once a minute by meteo.py into /dev/shm/meteo.db with a UTC
// ISO timestamp. Averaged into buckets so the 7-day view stays small;
// sentinels (tMobile <= -99, hMobile < 0) mean "sensor not heard".
define('METEO_DB', '/dev/shm/meteo.db');
if (isset($_GET['clima'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $hours = (int)($_GET['hours'] ?? 24);
    if (!in_array($hours, RANGES, true)) $hours = 24;
    $bucket = $hours <= 6 ? 60 : ($hours <= 24 ? 180 : 600);
    $now = time();
    $out = ['now' => $now, 'bucket' => $bucket, 'rows' => [], 'last' => null];
    if (!is_file(METEO_DB)) { $out['error'] = 'nodb'; echo json_encode($out); exit; }
    try {
        $db = new PDO('sqlite:' . METEO_DB, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
        ]);
        $db->exec('PRAGMA busy_timeout = 2000');
        $st = $db->prepare("SELECT (CAST(strftime('%s', timestamp) AS INTEGER) / :b1) * :b2 AS t,
              AVG(CASE WHEN tMobile > -99 THEN tMobile END), AVG(CASE WHEN hMobile >= 0 THEN hMobile END)
            FROM meteo WHERE timestamp >= :f GROUP BY t ORDER BY t");
        $st->execute([':b1' => $bucket, ':b2' => $bucket, ':f' => gmdate('Y-m-d\TH:i:s\Z', $now - $hours * 3600)]);
        foreach ($st as [$t, $te, $hu]) {
            $out['rows'][] = [(int)$t, $te === null ? null : round((float)$te, 1), $hu === null ? null : (int)round((float)$hu)];
        }
        $r = $db->query("SELECT CAST(strftime('%s', timestamp) AS INTEGER), tMobile, hMobile FROM meteo
            WHERE tMobile > -99 ORDER BY id DESC LIMIT 1")->fetch();
        if ($r) $out['last'] = ['ts' => (int)$r[0], 'temp' => (float)$r[1], 'hum' => $r[2] === null || $r[2] < 0 ? null : (int)$r[2]];
    } catch (Exception $e) {
        $out['error'] = $e->getMessage();
    }
    echo json_encode($out);
    exit;
}

// Scripts on the Shelly (Script.List over HTTP), to show which one is driving
// the fan. Its IP comes from DHCP, so it is looked up by MAC in the Pi's ARP
// table (the Shelly is an MQTT client of this Pi, so it is always there),
// falling back to its mDNS name. Cached 60 s in RAM: the page asks every
// minute and the Shelly's Wi-Fi is weak; a stale copy is served if it fails.
define('BAGNO_MAC', '4c:11:ae:1d:ca:98');
define('BAGNO_HOST', 'shelly1minig3-4c11ae1dca98.local');
define('BAGNO_SCRIPT_CACHE', '/dev/shm/bagno_scripts.json');
function bagno_host(): string
{
    foreach (@file('/proc/net/arp', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = preg_split('~\s+~', trim($line));
        if (isset($f[3]) && strtolower($f[3]) === BAGNO_MAC && $f[2] !== '0x0') return $f[0];
    }
    return BAGNO_HOST;
}

/** One RPC call to the Shelly (POST /rpc); the result, or null on any failure. */
function bagno_rpc(string $host, string $method, array $params = []): ?array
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

/** Script.List, normalised and written to the cache; null if the Shelly does not answer. */
function bagno_scripts(string $host): ?array
{
    $list = bagno_rpc($host, 'Script.List');
    if (!isset($list['scripts'])) return null;
    $out = ['ts' => time(), 'scripts' => array_map(fn($s) => [
        'id' => (int)$s['id'], 'name' => (string)($s['name'] ?? ''), 'enable' => !empty($s['enable']), 'running' => !empty($s['running']),
    ], $list['scripts'])];
    @file_put_contents(BAGNO_SCRIPT_CACHE, json_encode($out), LOCK_EX);
    return $out;
}

if (isset($_GET['script'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $cached = is_file(BAGNO_SCRIPT_CACHE) ? json_decode((string)@file_get_contents(BAGNO_SCRIPT_CACHE), true) : null;
    if ($cached && time() - ($cached['ts'] ?? 0) < 60) { echo json_encode($cached); exit; }
    $out = bagno_scripts(bagno_host());
    if ($out === null) {
        $out = $cached ?: ['scripts' => []];
        $out['error'] = 'Shelly non raggiungibile';
        $out['stale'] = (bool)$cached;
    }
    echo json_encode($out);
    exit;
}

/** Write endpoints: JSON error and exit unless this is a same-origin POST. */
function bagno_fail(string $msg, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}
function bagno_post_only(): void
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bagno_fail('Solo POST', 405);
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
        bagno_fail('Origine non ammessa', 403);
    }
}

// Forced run on humidity: bagno_humidity.py (service meteo-bagno-hum) does
// the work in the background; the page only sets its thresholds (a JSON on
// the SD, changed rarely) and shows the state it writes to RAM.
define('HUM_CFG', '/var/www/html/bagno_hum.json');
define('HUM_STATE', '/dev/shm/bagno_hum_state.json');
define('HUM_CMD', '/dev/shm/bagno_hum_cmd.json');
const HUM_DEFAULT = ['enabled' => false, 'h_max' => 75, 'h_min' => 65, 'max_min' => 180];
function hum_cfg(): array
{
    $c = is_file(HUM_CFG) ? json_decode((string)@file_get_contents(HUM_CFG), true) : null;
    return array_merge(HUM_DEFAULT, is_array($c) ? $c : []);
}
function hum_write(string $path, array $v): bool
{
    $tmp = $path . '.tmp';
    return @file_put_contents($tmp, json_encode($v), LOCK_EX) !== false && @rename($tmp, $path);
}

if (isset($_GET['hum'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $st = is_file(HUM_STATE) ? json_decode((string)@file_get_contents(HUM_STATE), true) : null;
    echo json_encode(['now' => time(), 'cfg' => hum_cfg(), 'state' => $st]);
    exit;
}

if (isset($_GET['sethum'])) {
    bagno_post_only();
    $c = [
        'enabled' => ($_POST['enabled'] ?? '') === '1',
        'h_max' => (int)($_POST['h_max'] ?? 0),
        'h_min' => (int)($_POST['h_min'] ?? 0),
        'max_min' => (int)($_POST['max_min'] ?? 0),
    ];
    if ($c['h_max'] < 31 || $c['h_max'] > 95) bagno_fail('Soglia massima fuori intervallo (31–95 %)');
    if ($c['h_min'] < 30 || $c['h_min'] > $c['h_max'] - 3) bagno_fail('La soglia minima deve stare tra 30 % e 3 punti sotto la massima');
    if ($c['max_min'] < 30 || $c['max_min'] > 480) bagno_fail('Durata massima fuori intervallo (30–480 min)');
    if (!hum_write(HUM_CFG, $c)) bagno_fail('Impossibile salvare la configurazione', 500);
    echo json_encode(['ok' => true, 'cfg' => $c]);
    exit;
}

// Manual fan control: Switch.Set on switch:0. "on" always carries
// toggle_after, so the Shelly itself turns the fan off when the time is up
// (the running script adopts an external change as its own state and would
// otherwise keep it on, cut only by its 50-min-per-hour limit).
const FAN_MINUTES = [10, 20, 30];
const FAN_MANUAL = '/dev/shm/bagno_manual.json';
if (isset($_GET['setfan'])) {
    bagno_post_only();
    $act = (string)($_POST['act'] ?? '');
    $min = (int)($_POST['min'] ?? 0);
    if ($act === 'on' && in_array($min, FAN_MINUTES, true)) $params = ['id' => 0, 'on' => true, 'toggle_after' => $min * 60];
    elseif ($act === 'off') $params = ['id' => 0, 'on' => false];
    else bagno_fail('Comando non valido');
    $host = bagno_host();
    if (bagno_rpc($host, 'Switch.Set', $params) === null) bagno_fail('Shelly non raggiungibile', 502);
    // Remember manual starts: fan_remote.py tells the remote page why the fan
    // came on, and nothing else records that it was a button.
    if ($act === 'on') {
        $man = is_file(FAN_MANUAL) ? json_decode((string)@file_get_contents(FAN_MANUAL), true) : null;
        $list = is_array($man['starts'] ?? null) ? $man['starts'] : [];
        array_unshift($list, ['ts' => time(), 'min' => $min]);
        hum_write(FAN_MANUAL, ['starts' => array_slice($list, 0, 50)]);
    }
    // A manual off also ends a forced humidity run (until the humidity has
    // gone back under the threshold), or the service would restart the fan.
    if ($act === 'off') hum_write(HUM_CMD, ['cancel_at' => time()]);
    $st = bagno_rpc($host, 'Switch.GetStatus', ['id' => 0]) ?? [];
    $end = isset($st['timer_started_at'], $st['timer_duration']) ? (int)round($st['timer_started_at'] + $st['timer_duration']) : null;
    echo json_encode(['ok' => true, 'output' => $st['output'] ?? null, 'off_at' => $end]);
    exit;
}

// Switch the active script: stop and disable every other one, then enable
// (so it also starts after a reboot) and start the chosen one. POST only, and
// only from this page (same Origin), so a link or another site can't do it.
if (isset($_GET['setscript'])) {
    bagno_post_only();
    $fail = 'bagno_fail';
    $id = (int)($_POST['id'] ?? -1);
    $host = bagno_host();
    $cur = bagno_scripts($host);
    if ($cur === null) $fail('Shelly non raggiungibile', 502);
    $ids = array_column($cur['scripts'], 'id');
    if (!in_array($id, $ids, true)) $fail('Script inesistente');
    $steps = [];
    foreach ($cur['scripts'] as $s) {
        if ($s['id'] === $id) continue;
        if ($s['running']) $steps[] = ['Script.Stop', ['id' => $s['id']]];
        if ($s['enable']) $steps[] = ['Script.SetConfig', ['id' => $s['id'], 'config' => ['enable' => false]]];
    }
    $steps[] = ['Script.SetConfig', ['id' => $id, 'config' => ['enable' => true]]];
    $target = current(array_filter($cur['scripts'], fn($s) => $s['id'] === $id));
    if (!$target['running']) $steps[] = ['Script.Start', ['id' => $id]];
    foreach ($steps as [$m, $p]) {
        if (bagno_rpc($host, $m, $p) === null) $fail("Fallito $m (id {$p['id']})", 502);
    }
    $out = bagno_scripts($host) ?? $cur;
    $out['ok'] = true;
    echo json_encode($out);
    exit;
}
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Bagno — Ventola</title>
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
    .card .value.small { font-size: 1rem; line-height: 1.3; }

    .c-on { color: #0284c7; }
    .c-sw { color: #ca8a04; }
    .c-off { color: #475569; }
    .c-ok { color: #16a34a; }
    .c-bad { color: #dc2626; }
    .c-temp-in { color: #ea580c; }
    .c-temp-in small { font-size: .9rem; font-weight: 600; color: #6366f1; margin-left: .35rem; }

    .panel {
      background: #fff;
      border-radius: .75rem;
      padding: 1rem 1.2rem;
      box-shadow: 0 1px 3px rgba(0, 0, 0, .08);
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

    .ranges { display: flex; gap: .3rem; }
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

    .chart-wrap { position: relative; height: 260px; }
    .chart-wrap.short { height: 200px; }

    .sess { margin-bottom: 1rem; }
    .sess-info { font-size: .8rem; color: #64748b; }
    .live {
      display: inline-block; margin-left: .5rem; padding: .05rem .4rem; border-radius: .3rem;
      background: #dc2626; color: #fff; font-size: .65rem; font-weight: 700; letter-spacing: .06em;
      vertical-align: .1rem; animation: pulse 1.6s ease-in-out infinite;
    }
    @keyframes pulse { 50% { opacity: .45; } }
    .sess-stats { display: flex; gap: .4rem 1.4rem; flex-wrap: wrap; font-size: .8rem; color: #475569; margin-top: .6rem; }
    .sess-stats b { font-weight: 600; }
    .sess-sum { margin: .9rem 0 0; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); }
    .sess-sum .card { background: #f8fafc; box-shadow: none; border: 1px solid #e2e8f0; }

    .legend { display: flex; gap: 1.2rem; flex-wrap: wrap; font-size: .75rem; color: #64748b; margin-top: .6rem; }
    .legend i { display: inline-block; width: .8rem; height: .8rem; border-radius: .15rem; vertical-align: -.1rem; margin-right: .3rem; }

    .act { margin-top: 1rem; }
    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: .85rem; font-variant-numeric: tabular-nums; }
    th, td { padding: .45rem .6rem; text-align: right; white-space: nowrap; border-bottom: 1px solid #f1f5f9; }
    thead th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: #94a3b8; font-weight: 600; }
    tbody th { text-align: left; font-weight: 600; }
    tbody tr:last-child th, tbody tr:last-child td { border-bottom: 0; }
    .partial { display: block; font-size: .7rem; font-weight: 400; color: #94a3b8; }

    .fan-btns { display: flex; gap: .5rem; flex-wrap: wrap; }
    .fan-btns button { border: 1px solid #0284c7; border-radius: .5rem; padding: .55rem 1rem; font: inherit; font-size: .9rem; font-weight: 600; cursor: pointer; }
    .fan-btns .fan-on { background: #0284c7; color: #fff; }
    .fan-btns .fan-off { background: #fff; color: #475569; border-color: #cbd5e1; }
    .fan-btns button:disabled { opacity: .5; cursor: default; }
    #fan-msg.err { color: #dc2626; }

    .hum-state { font-size: .9rem; margin-bottom: .8rem; }
    .hum-state b { font-weight: 700; }
    .hum-set { display: flex; align-items: center; gap: .6rem 1.2rem; flex-wrap: wrap; font-size: .85rem; }
    .hum-set label { display: flex; align-items: center; gap: .35rem; }
    .hum-set input[type=number] { width: 4.2rem; padding: .3rem .4rem; border: 1px solid #cbd5e1; border-radius: .4rem; font: inherit; }
    .hum-set button { border: 1px solid #0284c7; background: #0284c7; color: #fff; border-radius: .4rem; padding: .3rem .8rem; font: inherit; cursor: pointer; }
    .hum-set button:disabled { opacity: .5; cursor: default; }
    #hum-msg { color: #64748b; }
    #hum-msg.err { color: #dc2626; }
    .hum-log { list-style: none; margin-top: .8rem; font-size: .78rem; color: #64748b; display: grid; gap: .15rem; }
    .hum-log time { font-variant-numeric: tabular-nums; color: #94a3b8; margin-right: .5rem; }

    table.scripts th, table.scripts td { text-align: left; }
    table.scripts tr.run td { color: #0284c7; font-weight: 600; }
    .sc-set { display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; margin-top: .9rem; font-size: .85rem; }
    .sc-set select { padding: .3rem .4rem; border: 1px solid #cbd5e1; border-radius: .4rem; font: inherit; max-width: 100%; }
    .sc-set button { border: 1px solid #0284c7; background: #0284c7; color: #fff; border-radius: .4rem; padding: .3rem .8rem; font: inherit; cursor: pointer; }
    .sc-set button:disabled { opacity: .5; cursor: default; }
    #sc-msg { color: #64748b; }
    #sc-msg.err { color: #dc2626; }

    .note { font-size: .75rem; color: #94a3b8; margin-top: 1rem; }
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
      Bagno — Ventola
    </h1>
    <div class="header-meta">
      <a class="header-link" href="index.php">Dashboard</a>
      <span id="last-update">Caricamento…</span>
    </div>
  </header>

  <div class="warn" id="warn"></div>

  <div class="cards">
    <div class="card"><span class="label">Ventola (relè)</span><span class="value" id="c-out">—</span><span class="sub" id="c-out-sub"></span></div>
    <div class="card"><span class="label">Interruttore</span><span class="value" id="c-in">—</span><span class="sub" id="c-in-sub"></span></div>
    <div class="card"><span class="label">Shelly</span><span class="value" id="c-online">—</span><span class="sub" id="c-online-sub"></span></div>
    <div class="card"><span class="label">Ventola accesa</span><span class="value c-on" id="c-ontime">—</span><span class="sub" id="c-ontime-sub"></span></div>
    <div class="card"><span class="label">Accensioni</span><span class="value" id="c-starts">—</span><span class="sub" id="c-starts-sub"></span></div>
    <div class="card"><span class="label">Temp. Shelly</span><span class="value" id="c-temp">—</span><span class="sub">°C, ultimo valore</span></div>
    <div class="card"><span class="label">Script attivo</span><span class="value small" id="c-script">—</span><span class="sub" id="c-script-sub"></span></div>
    <div class="card"><span class="label">Interno</span><span class="value c-temp-in" id="c-int">—</span><span class="sub" id="c-int-sub"></span></div>
  </div>

  <div class="panel sess">
    <div class="panel-head"><h2>Comando manuale ventola</h2><span class="sess-info" id="fan-msg"></span></div>
    <div class="fan-btns">
      <button type="button" class="fan-on" data-act="on" data-min="10">10 min</button>
      <button type="button" class="fan-on" data-act="on" data-min="20">20 min</button>
      <button type="button" class="fan-on" data-act="on" data-min="30">30 min</button>
      <button type="button" class="fan-off" data-act="off">Spegni</button>
    </div>
  </div>

  <div class="panel sess">
    <div class="panel-head"><h2>Avvio forzato per umidità</h2><span class="sess-info" id="hum-info"></span></div>
    <div class="hum-state" id="hum-state">Caricamento…</div>
    <form class="hum-set" id="hum-form">
      <label><input type="checkbox" id="hum-en"> Abilitato</label>
      <label>Accendi da <input type="number" id="hum-max" min="31" max="95" required> %</label>
      <label>Spegni a <input type="number" id="hum-min" min="30" max="92" required> %</label>
      <label>Durata massima <input type="number" id="hum-dur" min="30" max="480" step="10" required> min</label>
      <button type="submit" id="hum-save">Salva</button>
      <span id="hum-msg"></span>
    </form>
    <ul class="hum-log" id="hum-log"></ul>
    <p class="note">Gira sul Raspberry (servizio meteo-bagno-hum) anche a pagina chiusa, sull&#39;umidità del sensore interno.
      Interviene solo con la ventola spenta: se è già accesa (interruttore, script, comando manuale) aspetta.
      Accende con spegnimento automatico dello Shelly a 15 min, rinnovato finché serve: se il Raspberry si ferma, la ventola si spegne da sola.
      &laquo;Spegni&raquo; qui sopra interrompe l&#39;avvio forzato fino a quando l&#39;umidità non scende sotto la soglia di accensione.</p>
  </div>

  <div class="panel sess">
    <div class="panel-head">
      <h2>Ultima accensione interruttore<span class="live" id="s-live" style="display:none">LIVE</span></h2>
      <span class="sess-info" id="s-info"></span>
    </div>
    <div class="chart-wrap short" id="s-wrap"><canvas id="chart-s"></canvas></div>
    <div class="sess-stats" id="s-stats"></div>
    <div class="cards sess-sum">
      <div class="card"><span class="label">Durata ultima accensione interruttore</span><span class="value c-sw" id="r-sw">—</span><span class="sub" id="r-sw-sub"></span></div>
      <div class="card"><span class="label">Durata ultima accensione ventola</span><span class="value c-on" id="r-fan">—</span><span class="sub" id="r-fan-sub"></span></div>
      <div class="card"><span class="label">Tempo dall&#39;ultima accensione ventola</span><span class="value" id="r-since">—</span><span class="sub" id="r-since-sub"></span></div>
    </div>
  </div>

  <div class="panel">
    <div class="panel-head">
      <h2>Interruttore e relè</h2>
      <div class="ranges" id="ranges">
        <button data-h="6">6 h</button>
        <button data-h="24">24 h</button>
        <button data-h="72">3 g</button>
        <button data-h="168">7 g</button>
      </div>
    </div>
    <div class="chart-wrap"><canvas id="chart"></canvas></div>
    <div class="legend">
      <span><i style="background:#ca8a04"></i>Interruttore</span>
      <span><i style="background:#0284c7"></i>Relè ventola</span>
      <span><i style="background:rgba(220,38,38,.15)"></i>Shelly offline</span>
      <span><i style="background:rgba(148,163,184,.25)"></i>Nessun dato</span>
    </div>
  </div>

  <div class="panel act">
    <div class="panel-head"><h2>Temperatura e umidità interno</h2><span class="sess-info" id="clima-info"></span></div>
    <div class="chart-wrap short"><canvas id="chart-c"></canvas></div>
    <div class="legend">
      <span><i style="background:#ea580c"></i>Temperatura (°C)</span>
      <span><i style="background:#6366f1"></i>Umidità (%)</span>
      <span><i style="background:rgba(220,38,38,.6)"></i>Soglia accensione forzata</span>
      <span><i style="background:rgba(22,163,74,.6)"></i>Soglia spegnimento</span>
    </div>
  </div>

  <div class="panel act">
    <div class="panel-head"><h2>Attività</h2></div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th></th>
            <th>Ventola accesa</th><th title="Sul tempo con dati (Shelly online)">% acceso</th><th>Accensioni</th>
            <th>Interruttore ON</th><th>Azionamenti</th>
            <th>Offline</th><th title="Tempo coperto da dati sul periodo">Copertura</th>
          </tr>
        </thead>
        <tbody id="act-body"></tbody>
      </table>
    </div>
  </div>

  <div class="panel act">
    <div class="panel-head"><h2>Script Shelly</h2><span class="sess-info" id="sc-info"></span></div>
    <div class="table-wrap">
      <table class="scripts">
        <thead><tr><th>ID</th><th>Nome</th><th>Abilitato</th><th>Stato</th></tr></thead>
        <tbody id="sc-body"><tr><td colspan="4">Caricamento…</td></tr></tbody>
      </table>
    </div>
    <div class="sc-set">
      <label for="sc-select">Cambia script attivo</label>
      <select id="sc-select"></select>
      <button id="sc-apply" type="button">Attiva</button>
      <span id="sc-msg"></span>
    </div>
  </div>

  <p class="note">Storico in RAM (/dev/shm/bagno.db), ultimi 7 giorni: si azzera al riavvio del Raspberry.</p>

  <script>
    // Rows are logged on change plus a 10-minute heartbeat: a longer silence
    // while "online" means the receiver itself was not logging.
    const HEARTBEAT = 600, GAP = HEARTBEAT * 2.5;
    // Lane layout on the y axis: relay 0..1, switch 1.5..2.5.
    const OUT_LO = 0, OUT_HI = 1, IN_LO = 1.5, IN_HI = 2.5;

    let hours = +(localStorage.getItem('bagnoHours') || 24);

    const fmtTime = ms => {
      const d = new Date(ms);
      const hm = d.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
      return hours > 24 ? d.toLocaleDateString('it-IT', { weekday: 'short', day: 'numeric' }) + ' ' + hm : hm;
    };
    const fmtFull = ms => new Date(ms).toLocaleString('it-IT', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit' });
    const fmtDur = s => {
      s = Math.round(s);
      if (s < 60) return s + ' s';
      const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
      return h ? `${h} h ${String(m).padStart(2, '0')} min` : `${m} min`;
    };
    const ago = s => s < 90 ? 'adesso' : 'da ' + fmtDur(s);

    // Shade offline / no-data spans behind the lines.
    const shadePlugin = {
      id: 'shade',
      beforeDatasetsDraw(c) {
        const spans = c.$spans || [];
        const { ctx, chartArea: a, scales: { x } } = c;
        ctx.save();
        for (const s of spans) {
          const x0 = Math.max(a.left, x.getPixelForValue(s.from * 1000));
          const x1 = Math.min(a.right, x.getPixelForValue(s.to * 1000));
          if (x1 <= x0) continue;
          ctx.fillStyle = s.kind === 'offline' ? 'rgba(220,38,38,.15)' : 'rgba(148,163,184,.25)';
          ctx.fillRect(x0, a.top, x1 - x0, a.bottom - a.top);
        }
        ctx.restore();
      },
      // Dashed "now" marker (session chart, while its hour is running).
      afterDatasetsDraw(c) {
        if (!c.$now) return;
        const { ctx, chartArea: a, scales: { x } } = c;
        const px = x.getPixelForValue(c.$now * 1000);
        if (px < a.left || px > a.right) return;
        ctx.save();
        ctx.strokeStyle = '#dc2626';
        ctx.lineWidth = 1.5;
        ctx.setLineDash([4, 3]);
        ctx.beginPath(); ctx.moveTo(px, a.top); ctx.lineTo(px, a.bottom); ctx.stroke();
        ctx.restore();
      }
    };

    // Turn the change log into step series, gap spans and statistics.
    function build(d) {
      const rows = d.prev ? [{ ...d.prev, ts: d.from }, ...d.rows] : d.rows.slice();
      const ptsIn = [], ptsOut = [], spans = [];
      let onSec = 0, starts = 0, swSec = 0, swStarts = 0;
      let prevOut = null, prevIn = null;
      for (let i = 0; i < rows.length; i++) {
        const r = rows[i];
        const next = i + 1 < rows.length ? rows[i + 1].ts : d.now;
        const live = r.online !== 0;
        // The receiver re-logs the state every HEARTBEAT on its own timer, so a
        // longer silence means it was not running: trust a row for one
        // heartbeat past it. Not an offline row: the Shelly's LWT holds until
        // it reconnects.
        const end = (live && next - r.ts > GAP) ? r.ts + HEARTBEAT : next;
        if (live && (r.output !== null || r.input !== null)) {
          ptsOut.push({ x: r.ts * 1000, y: r.output === null ? null : (r.output ? OUT_HI : OUT_LO) });
          ptsIn.push({ x: r.ts * 1000, y: r.input === null ? null : (r.input ? IN_HI : IN_LO) });
          ptsOut.push({ x: end * 1000, y: r.output === null ? null : (r.output ? OUT_HI : OUT_LO) });
          ptsIn.push({ x: end * 1000, y: r.input === null ? null : (r.input ? IN_HI : IN_LO) });
          if (r.output) onSec += end - Math.max(r.ts, d.from);
          if (r.input) swSec += end - Math.max(r.ts, d.from);
          if (r.output === 1 && prevOut === 0 && r.ts >= d.from) starts++;
          if (r.input === 1 && prevIn === 0 && r.ts >= d.from) swStarts++;
        } else {
          spans.push({ kind: live ? 'nodata' : 'offline', from: r.ts, to: end });
        }
        if (end < next) spans.push({ kind: 'nodata', from: end, to: next });
        // Break the line between segments so offline time is not bridged.
        ptsOut.push({ x: end * 1000 + 1, y: null });
        ptsIn.push({ x: end * 1000 + 1, y: null });
        if (live && r.output !== null) prevOut = r.output;
        if (live && r.input !== null) prevIn = r.input;
      }
      if (!rows.length) spans.push({ kind: 'nodata', from: d.from, to: d.now });
      else if (rows[0].ts > d.from) spans.push({ kind: 'nodata', from: d.from, to: rows[0].ts });
      const secOf = kind => spans.filter(s => s.kind === kind)
        .reduce((t, s) => t + Math.max(0, Math.min(s.to, d.now) - Math.max(s.from, d.from)), 0);
      return {
        ptsIn, ptsOut, spans, onSec, swSec, starts, swStarts,
        offSec: secOf('offline'), noSec: secOf('nodata'), last: rows[rows.length - 1] || null
      };
    }

    // One window of the week's log: the rows from `hours` ago, the state at
    // its left edge, and the axis start clamped to the first row when the
    // history (tmpfs: it restarts with the Pi) is younger than the window.
    function slice(w, hours) {
      const from = w.now - hours * 3600;
      const all = w.prev ? [w.prev, ...w.rows] : w.rows;
      let prev = null;
      const rows = [];
      for (const r of all) (r.ts < from ? (prev = r) : rows.push(r));
      const d = { now: w.now, from, prev, rows, oldest: w.oldest, partial: false };
      if (!prev && rows.length) {
        d.from = Math.max(from, Math.min(rows[0].ts, w.now - 600));
        d.partial = d.from > from + 60;
      }
      return d;
    }

    const TABLE_WINDOWS = [[8, 'Ultime 8 ore'], [24, 'Ultime 24 ore'], [48, 'Ultime 48 ore'], [168, 'Ultimi 7 giorni']];

    function renderTable(w) {
      const pct = (s, span) => span > 0 ? Math.round(100 * s / span) + '%' : '—';
      document.getElementById('act-body').innerHTML = TABLE_WINDOWS.map(([h, name]) => {
        const d = slice(w, h);
        const b = build(d);
        const span = d.now - d.from;
        const known = Math.max(0, span - b.offSec - b.noSec);
        return `<tr>
          <th>${name}${d.partial ? `<span class="partial">dal ${fmtFull(d.from * 1000)}</span>` : ''}</th>
          <td class="c-on">${fmtDur(b.onSec)}</td><td>${pct(b.onSec, known)}</td><td>${b.starts}</td>
          <td class="c-sw">${fmtDur(b.swSec)}</td><td>${b.swStarts}</td>
          <td class="${b.offSec > 0 ? 'c-bad' : ''}">${b.offSec > 0 ? fmtDur(b.offSec) : '—'}</td>
          <td>${pct(known, span)}</td>
        </tr>`;
      }).join('');
    }

    // Last 0 -> 1 of the wall switch (online rows only) in the week's log.
    function lastSwitchOn(w) {
      const all = w.prev ? [w.prev, ...w.rows] : w.rows;
      let prevIn = null, on = null;
      for (const r of all) {
        if (r.online === 0 || r.input === null) continue;
        if (r.input === 1 && prevIn === 0) on = r.ts;
        prevIn = r.input;
      }
      return on;
    }

    const SESSION = 3600;   // the session chart shows the hour after the switch-on

    function sessionSlice(w, on) {
      const now = Math.min(w.now, on + SESSION);
      const all = w.prev ? [w.prev, ...w.rows] : w.rows;
      let prev = null;
      const rows = [];
      for (const r of all) {
        if (r.ts < on) prev = r;
        else if (r.ts <= now) rows.push(r);
      }
      return { now, from: on, prev, rows };
    }

    // Last ON period of `key` ('input' or 'output') in the week's log:
    // { on, off } with off null while it is still on, cut short (lost: true)
    // when the Shelly went offline before reporting OFF.
    function lastOnPeriod(w, key) {
      const all = w.prev ? [w.prev, ...w.rows] : w.rows;
      let prev = null, p = null;
      for (const r of all) {
        if (r.online === 0) { if (p && p.off === null) { p.off = r.ts; p.lost = true; } prev = null; continue; }
        const v = r[key];
        if (v === null) continue;
        if (v === 1 && prev === 0) p = { on: r.ts, off: null, lost: false };
        else if (v === 0 && p && p.off === null) p.off = r.ts;
        prev = v;
      }
      return p;
    }

    function renderSummary(w) {
      const hm = ts => new Date(ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
      const day = ts => new Date(ts * 1000).toDateString() === new Date(w.now * 1000).toDateString()
        ? hm(ts) : fmtFull(ts * 1000).replace(/:\d\d$/, '');
      const period = (id, p) => {
        const v = document.getElementById(id), s = document.getElementById(id + '-sub');
        if (!p) { v.textContent = '—'; s.textContent = 'nessuna negli ultimi 7 giorni'; return; }
        v.textContent = fmtDur((p.off ?? w.now) - p.on);
        s.textContent = p.off === null ? `dalle ${day(p.on)} · in corso`
          : `${day(p.on)} → ${hm(p.off)}${p.lost ? ' (poi offline)' : ''}`;
      };
      period('r-sw', lastOnPeriod(w, 'input'));
      const fan = lastOnPeriod(w, 'output');
      period('r-fan', fan);
      document.getElementById('r-since').textContent = fan ? fmtDur(w.now - fan.on) : '—';
      document.getElementById('r-since-sub').textContent = fan
        ? (fan.off === null ? 'ventola ancora accesa' : `spenta da ${fmtDur(w.now - fan.off)}`) : '';
    }

    let liveSession = false;

    function renderSession(w) {
      renderSummary(w);
      const on = lastSwitchOn(w);
      const info = document.getElementById('s-info'), stats = document.getElementById('s-stats');
      liveSession = on !== null && w.now < on + SESSION;
      document.getElementById('s-live').style.display = liveSession ? '' : 'none';
      if (on === null) {
        document.getElementById('s-wrap').style.display = 'none';
        info.textContent = 'Nessuna accensione registrata negli ultimi 7 giorni';
        stats.innerHTML = '';
        return;
      }
      document.getElementById('s-wrap').style.display = '';
      const d = sessionSlice(w, on), b = build(d);
      draw('chart-s', d, b, {
        min: on, max: on + SESSION, now: liveSession ? w.now : null, step: 600,
        tick: v => new Date(v).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' }),
      });

      const hms = ts => new Date(ts * 1000).toLocaleTimeString('it-IT');
      const ok = r => r.online !== 0;
      const relayOn = d.prev && ok(d.prev) && d.prev.output === 1 ? on
        : d.rows.find(r => ok(r) && r.output === 1)?.ts;
      const relayOff = relayOn === undefined ? undefined
        : d.rows.find(r => r.ts > relayOn && ok(r) && r.output === 0)?.ts;
      const swOff = d.rows.find(r => ok(r) && r.input === 0)?.ts;

      info.textContent = fmtFull(on * 1000) + (liveSession ? ` · ${fmtDur(w.now - on)} fa` : '');
      const p = [];
      p.push(relayOn === undefined ? 'Relè: <b>mai acceso</b>'
        : `Relè ON <b>${hms(relayOn)}</b>` + (relayOn > on ? ` (dopo ${fmtDur(relayOn - on)})` : ''));
      if (relayOff !== undefined) p.push(`Relè OFF <b>${hms(relayOff)}</b> (acceso ${fmtDur(relayOff - relayOn)})`);
      p.push(swOff === undefined ? `Interruttore <b>ancora ON</b>`
        : `Interruttore OFF <b>${hms(swOff)}</b> (dopo ${fmtDur(swOff - on)})`);
      p.push(`Ventola accesa <b>${fmtDur(b.onSec)}</b>${liveSession ? ' finora' : ' nell\'ora'}`);
      if (b.offSec > 0) p.push(`<span class="c-bad">Offline ${fmtDur(b.offSec)}</span>`);
      stats.innerHTML = p.map(x => `<span>${x}</span>`).join('');
    }

    const charts = {};

    // opt: x range {min, max} in s, tick formatter, optional tick step (s)
    // and "now" marker (s).
    function draw(id, d, b, opt) {
      const yLabel = v => ({ [OUT_LO]: 'Relè OFF', [OUT_HI]: 'Relè ON', [IN_LO]: 'Interr. OFF', [IN_HI]: 'Interr. ON' }[v] ?? '');
      const ds = [
        { label: 'Interruttore', data: b.ptsIn, borderColor: '#ca8a04', backgroundColor: 'rgba(202,138,4,.18)', fill: { value: IN_LO } },
        { label: 'Relè ventola', data: b.ptsOut, borderColor: '#0284c7', backgroundColor: 'rgba(2,132,199,.18)', fill: { value: OUT_LO } },
      ].map(x => ({ ...x, stepped: true, borderWidth: 2, pointRadius: 0, spanGaps: false }));
      let chart = charts[id];
      if (chart) {
        chart.data.datasets.forEach((x, i) => x.data = ds[i].data);
        chart.options.scales.x.min = opt.min * 1000;
        chart.options.scales.x.max = opt.max * 1000;
        chart.$spans = b.spans;
        chart.$now = opt.now;
        chart.update('none');
        return;
      }
      chart = charts[id] = new Chart(document.getElementById(id), {
        type: 'line',
        data: { datasets: ds },
        plugins: [shadePlugin],
        options: {
          animation: false,
          maintainAspectRatio: false,
          parsing: false,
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
            x: {
              type: 'linear', min: opt.min * 1000, max: opt.max * 1000,
              ticks: {
                callback: v => opt.tick(v), maxRotation: 0, autoSkipPadding: 20,
                ...(opt.step ? { stepSize: opt.step * 1000 } : {}),
              },
              grid: { color: '#f1f5f9' },
            },
            y: {
              min: -0.2, max: 2.7,
              afterBuildTicks: ax => { ax.ticks = [OUT_LO, OUT_HI, IN_LO, IN_HI].map(v => ({ value: v })); },
              ticks: { callback: yLabel, font: { size: 11 } },
              grid: { color: '#f1f5f9' },
            }
          }
        }
      });
      chart.$spans = b.spans;
      chart.$now = opt.now;
      chart.update('none');
    }

    function setCard(id, text, cls, sub) {
      const el = document.getElementById(id);
      el.textContent = text;
      el.className = 'value ' + (cls || '');
      if (sub !== undefined) document.getElementById(id + '-sub').textContent = sub;
    }

    async function load() {
      // Always the whole week (a few hundred rows): the chart window and the
      // activity table are both cut from it.
      let w;
      try {
        w = await (await fetch('bagno.php?data=1&hours=168', { cache: 'no-store' })).json();
      } catch (e) {
        document.getElementById('last-update').textContent = 'Errore di rete';
        return;
      }
      const warn = document.getElementById('warn');
      if (w.error) {
        warn.textContent = w.error === 'nodb'
          ? 'Nessun dato ancora: /dev/shm/bagno.db non esiste (mqtt_receiver.py non ha ricevuto nulla da bagno/# dopo l\'ultimo riavvio).'
          : 'Errore database: ' + w.error;
        warn.style.display = 'block';
      } else warn.style.display = 'none';

      const d = slice(w, hours);
      const b = build(d);
      draw('chart', d, b, { min: d.from, max: d.now, tick: fmtTime });
      renderSession(w);
      renderTable(w);

      const last = b.last;
      const lastRow = d.rows.length ? d.rows[d.rows.length - 1] : d.prev;
      const age = lastRow ? d.now - lastRow.ts : null;
      const onOff = v => v === null || v === undefined ? ['—', 'c-off'] : v ? ['ON', 'c-on'] : ['OFF', 'c-off'];
      if (last) {
        let [t, c] = onOff(last.output); setCard('c-out', t, c, last.online === 0 ? 'ultimo stato noto' : '');
        [t, c] = onOff(last.input); setCard('c-in', t, c === 'c-on' ? 'c-sw' : c, last.online === 0 ? 'ultimo stato noto' : '');
        setCard('c-online', last.online === 0 ? 'Offline' : 'Online', last.online === 0 ? 'c-bad' : 'c-ok',
          age !== null ? 'ultimo messaggio ' + ago(age) : '');
      }
      const span = d.now - d.from;
      setCard('c-ontime', fmtDur(b.onSec), 'c-on', `${Math.round(100 * b.onSec / span)}% · interr. ${fmtDur(b.swSec)}`);
      setCard('c-starts', String(b.starts), '', d.partial
        ? 'dal ' + fmtFull(d.from * 1000)
        : `nelle ultime ${hours > 24 ? hours / 24 + ' giornate' : hours + ' ore'}`);
      const temps = [...d.rows].reverse().find(r => r.temp !== null);
      document.getElementById('c-temp').textContent = temps ? temps.temp.toFixed(1) : '—';

      document.getElementById('last-update').textContent = 'Aggiornato ' + new Date().toLocaleTimeString('it-IT') +
        (d.oldest ? ' · dati dal ' + fmtFull(d.oldest * 1000) : '');
      xRange = { min: d.from, max: d.now };
    }

    // Interior sensor (tMobile / hMobile from meteo.db): a reading a minute,
    // so it is fetched at most once a minute, on the main chart's x range.
    let xRange = null, climaAt = 0, climaHours = null, climaChart = null;

    async function loadClima() {
      let c;
      try {
        c = await (await fetch(`bagno.php?clima=1&hours=${hours}`, { cache: 'no-store' })).json();
      } catch (e) { return; }
      climaAt = Date.now(); climaHours = hours;
      const info = document.getElementById('clima-info');
      if (c.error) info.textContent = c.error === 'nodb' ? 'meteo.db non trovato' : 'Errore: ' + c.error;

      const l = c.last;
      const el = document.getElementById('c-int');
      if (l) {
        el.innerHTML = `${l.temp.toFixed(1)}°` + (l.hum !== null ? `<small>${l.hum}%</small>` : '');
        document.getElementById('c-int-sub').textContent = 'temp. · umidità, ' + (c.now - l.ts < 90 ? 'adesso' : fmtDur(c.now - l.ts) + ' fa');
        if (!c.error) info.textContent = `ora ${l.temp.toFixed(1)} °C` + (l.hum !== null ? ` · ${l.hum}%` : '');
      } else {
        el.textContent = '—';
        document.getElementById('c-int-sub').textContent = 'sensore non ricevuto';
      }

      // Break the lines where readings are missing for more than ~2 buckets.
      const pT = [], pH = [];
      let prevT = null;
      for (const [t, te, hu] of c.rows) {
        if (prevT !== null && t - prevT > c.bucket * 2.5) { pT.push({ x: (prevT + c.bucket) * 1000, y: null }); pH.push({ x: (prevT + c.bucket) * 1000, y: null }); }
        pT.push({ x: t * 1000, y: te });
        pH.push({ x: t * 1000, y: hu });
        prevT = t;
      }
      const r = xRange || { min: c.now - hours * 3600, max: c.now };
      // Forced-run thresholds, dashed on the humidity axis (when enabled).
      const level = v => humCfg && humCfg.enabled ? [{ x: r.min * 1000, y: v }, { x: r.max * 1000, y: v }] : [];
      const pMax = level(humCfg?.h_max), pMin = level(humCfg?.h_min);
      if (climaChart) {
        climaChart.data.datasets[0].data = pT;
        climaChart.data.datasets[1].data = pH;
        climaChart.data.datasets[2].data = pMax;
        climaChart.data.datasets[3].data = pMin;
        climaChart.options.scales.x.min = r.min * 1000;
        climaChart.options.scales.x.max = r.max * 1000;
        climaChart.update('none');
        return;
      }
      climaChart = new Chart(document.getElementById('chart-c'), {
        type: 'line',
        data: {
          datasets: [
            { label: 'Temperatura', data: pT, yAxisID: 'y', borderColor: '#ea580c', backgroundColor: '#ea580c' },
            { label: 'Umidità', data: pH, yAxisID: 'y1', borderColor: '#6366f1', backgroundColor: '#6366f1' },
          ].map(x => ({ ...x, borderWidth: 2, pointRadius: 0, tension: 0.25, spanGaps: false })).concat([
            { label: 'Accensione forzata', data: pMax, borderColor: 'rgba(220,38,38,.6)' },
            { label: 'Spegnimento', data: pMin, borderColor: 'rgba(22,163,74,.6)' },
          ].map(x => ({ ...x, yAxisID: 'y1', borderWidth: 1.5, borderDash: [5, 4], pointRadius: 0 }))),
        },
        options: {
          animation: false, maintainAspectRatio: false, parsing: false,
          interaction: { mode: 'nearest', axis: 'x', intersect: false },
          plugins: {
            legend: { display: false },
            tooltip: {
              filter: it => it.datasetIndex < 2,
              callbacks: {
                title: it => it.length ? fmtFull(it[0].parsed.x) : '',
                label: it => it.datasetIndex === 0 ? `Temperatura: ${it.parsed.y.toFixed(1)} °C` : `Umidità: ${it.parsed.y} %`,
              }
            }
          },
          scales: {
            x: {
              type: 'linear', min: r.min * 1000, max: r.max * 1000,
              ticks: { callback: v => fmtTime(v), maxRotation: 0, autoSkipPadding: 20 },
              grid: { color: '#f1f5f9' },
            },
            y: { position: 'left', grace: '10%', ticks: { callback: v => v + '°', color: '#ea580c' }, grid: { color: '#f1f5f9' } },
            y1: { position: 'right', grace: '10%', ticks: { callback: v => v + '%', color: '#6366f1' }, grid: { display: false } },
          }
        }
      });
    }

    // Which Shelly script is running (the server caches Script.List for 60 s).
    let scriptAt = 0;
    async function loadScript() {
      let s;
      try {
        s = await (await fetch('bagno.php?script=1', { cache: 'no-store' })).json();
      } catch (e) { return; }
      scriptAt = Date.now();
      const el = document.getElementById('c-script'), sub = document.getElementById('c-script-sub');
      const run = (s.scripts || []).filter(x => x.running);
      el.className = 'value small ' + (run.length ? 'c-on' : 'c-off');
      el.textContent = run.length ? run.map(x => x.name || `Script ${x.id}`).join(', ') : (s.error && !s.stale ? '—' : 'Nessuno');
      const parts = [];
      if (run.length) parts.push(run.map(x => 'id ' + x.id).join(', ') + ' · in esecuzione');
      const off = (s.scripts || []).filter(x => x.enable && !x.running);
      if (off.length) parts.push(`${off.length} abilitat${off.length > 1 ? 'i' : 'o'} ma ferm${off.length > 1 ? 'i' : 'o'}`);
      if (s.error) parts.push(s.stale ? 'Shelly non raggiungibile, dato del ' + new Date(s.ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' }) : s.error);
      sub.textContent = parts.join(' · ');
      renderScripts(s);
    }

    // Script panel: the list, and a select to switch the active one.
    let scList = [];
    const esc = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const scName = x => x.name || `Script ${x.id}`;

    function renderScripts(s) {
      scList = s.scripts || [];
      document.getElementById('sc-body').innerHTML = scList.length ? scList.map(x => `<tr class="${x.running ? 'run' : ''}">
          <td>${x.id}</td><td>${esc(scName(x))}</td><td>${x.enable ? 'sì' : 'no'}</td>
          <td>${x.running ? 'in esecuzione' : 'fermo'}</td></tr>`).join('')
        : `<tr><td colspan="4">${esc(s.error || 'Nessuno script sullo Shelly')}</td></tr>`;
      document.getElementById('sc-info').textContent = s.ts
        ? 'letto alle ' + new Date(s.ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' }) + (s.stale ? ' (Shelly non raggiungibile)' : '')
        : '';
      // Rebuild the options only when the list changes, keeping the user's pick.
      const sel = document.getElementById('sc-select');
      const sig = scList.map(x => x.id + ':' + x.name).join('|');
      if (sel.dataset.sig !== sig) {
        const keep = sel.value;
        sel.innerHTML = scList.map(x => `<option value="${x.id}">${x.id} · ${esc(scName(x))}</option>`).join('');
        sel.dataset.sig = sig;
        const run = scList.find(x => x.running);
        sel.value = keep && scList.some(x => String(x.id) === keep) ? keep : (run ? String(run.id) : sel.value);
      }
      document.getElementById('sc-apply').disabled = !scList.length || (s.error && !s.stale);
    }

    document.getElementById('sc-apply').addEventListener('click', async () => {
      const sel = document.getElementById('sc-select'), msg = document.getElementById('sc-msg');
      const target = scList.find(x => String(x.id) === sel.value);
      if (!target) return;
      const running = scList.filter(x => x.running && x.id !== target.id);
      if (target.running && !running.length) { msg.className = ''; msg.textContent = `"${scName(target)}" è già quello attivo.`; return; }
      const text = (running.length ? `Fermare "${running.map(scName).join('", "')}" e attivare` : 'Attivare') +
        ` "${scName(target)}"?\n\nGli altri script vengono disabilitati e quello scelto resta attivo anche dopo un riavvio dello Shelly. ` +
        'I timer in corso dello script attuale vanno persi.';
      if (!confirm(text)) return;
      const btn = document.getElementById('sc-apply');
      btn.disabled = true; msg.className = ''; msg.textContent = 'Invio allo Shelly…';
      try {
        const body = new URLSearchParams({ id: target.id });
        const r = await (await fetch('bagno.php?setscript=1', { method: 'POST', body, cache: 'no-store' })).json();
        if (r.error) throw new Error(r.error);
        const now = (r.scripts || []).find(x => x.running);
        msg.textContent = now && now.id === target.id ? `Attivo: "${scName(now)}".` : 'Comando inviato, ma lo script scelto non risulta in esecuzione.';
        if (!now || now.id !== target.id) msg.className = 'err';
        r.ts = r.ts || Math.floor(Date.now() / 1000);
        scriptAt = Date.now();
        const el = document.getElementById('c-script');
        el.textContent = now ? scName(now) : 'Nessuno';
        document.getElementById('c-script-sub').textContent = now ? `id ${now.id} · in esecuzione` : '';
        renderScripts(r);
      } catch (e) {
        msg.className = 'err'; msg.textContent = 'Errore: ' + e.message;
      } finally {
        btn.disabled = false;
      }
    });

    // Forced run on humidity: the config and the service's state. The form
    // is filled from the server only while the user is not editing it.
    let humCfg = null, humDirty = false;
    const hmOf = ts => new Date(ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });

    function fillHumForm(c) {
      document.getElementById('hum-en').checked = !!c.enabled;
      document.getElementById('hum-max').value = c.h_max;
      document.getElementById('hum-min').value = c.h_min;
      document.getElementById('hum-dur').value = c.max_min;
      humDirty = false;
    }

    async function loadHum() {
      let h;
      try {
        h = await (await fetch('bagno.php?hum=1', { cache: 'no-store' })).json();
      } catch (e) { return; }
      humCfg = h.cfg;
      if (!humDirty) fillHumForm(h.cfg);
      const s = h.state, el = document.getElementById('hum-state');
      const c = h.cfg;
      document.getElementById('hum-info').textContent = c.enabled ? `accende da ${c.h_max}% · spegne a ${c.h_min}%` : 'disabilitato';
      if (!s || h.now - s.ts > 120) {
        el.innerHTML = '<b class="c-bad">Servizio non attivo</b>' + (s ? ` · ultimo segnale ${fmtDur(h.now - s.ts)} fa` : '');
      } else {
        const hum = s.hum !== null && s.hum_ts !== null && h.now - s.hum_ts < 300 ? ` · umidità <b>${Math.round(s.hum)}%</b>` : '';
        let txt = esc(s.status);
        if (s.forced && s.since) txt += ` dalle ${hmOf(s.since)} (${fmtDur(h.now - s.since)})`;
        if (s.cool_until) txt += ` fino alle ${hmOf(s.cool_until)}`;
        el.innerHTML = `<b class="${s.forced ? 'c-on' : (c.enabled ? '' : 'c-off')}">${txt}</b>${hum}`;
      }
      const ev = (s && s.events) || [];
      document.getElementById('hum-log').innerHTML = ev.slice(0, 6).map(e => {
        const d = new Date(e.ts * 1000);
        const when = d.toDateString() === new Date().toDateString() ? hmOf(e.ts) : fmtFull(e.ts * 1000).replace(/:\d\d$/, '');
        return `<li><time>${when}</time>${esc(e.msg)}</li>`;
      }).join('');
    }

    document.getElementById('hum-form').addEventListener('input', () => { humDirty = true; });
    document.getElementById('hum-form').addEventListener('submit', async ev => {
      ev.preventDefault();
      const msg = document.getElementById('hum-msg'), btn = document.getElementById('hum-save');
      const v = id => document.getElementById(id).value;
      if (+v('hum-min') > +v('hum-max') - 3) { msg.className = 'err'; msg.textContent = 'La soglia di spegnimento deve stare almeno 3 punti sotto quella di accensione.'; return; }
      btn.disabled = true; msg.className = ''; msg.textContent = 'Salvataggio…';
      try {
        const body = new URLSearchParams({
          enabled: document.getElementById('hum-en').checked ? '1' : '0',
          h_max: v('hum-max'), h_min: v('hum-min'), max_min: v('hum-dur'),
        });
        const r = await (await fetch('bagno.php?sethum=1', { method: 'POST', body, cache: 'no-store' })).json();
        if (r.error) throw new Error(r.error);
        fillHumForm(r.cfg);
        humCfg = r.cfg;
        msg.textContent = 'Salvato: il servizio lo applica entro 30 s.';
        climaAt = 0;    // redraw the threshold lines
        setTimeout(tick, 1000);
      } catch (e) {
        msg.className = 'err'; msg.textContent = 'Errore: ' + e.message;
      } finally {
        btn.disabled = false;
      }
    });

    // Manual fan buttons: the Shelly answers at once; the relay change reaches
    // the history over MQTT a moment later, so the page reloads shortly after.
    document.querySelectorAll('.fan-btns button').forEach(btn => btn.addEventListener('click', async () => {
      const msg = document.getElementById('fan-msg');
      const all = document.querySelectorAll('.fan-btns button');
      all.forEach(b => b.disabled = true);
      msg.className = 'sess-info'; msg.textContent = 'Invio allo Shelly…';
      try {
        const body = new URLSearchParams({ act: btn.dataset.act, min: btn.dataset.min || '' });
        const r = await (await fetch('bagno.php?setfan=1', { method: 'POST', body, cache: 'no-store' })).json();
        if (r.error) throw new Error(r.error);
        const hm = ts => new Date(ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
        msg.textContent = r.output ? 'Ventola accesa' + (r.off_at ? `, si spegne alle ${hm(r.off_at)}` : '')
          : r.output === false ? 'Ventola spenta' : 'Comando inviato';
      } catch (e) {
        msg.className = 'sess-info err'; msg.textContent = 'Errore: ' + e.message;
      } finally {
        all.forEach(b => b.disabled = false);
        setTimeout(tick, 1500);
      }
    }));

    document.querySelectorAll('#ranges button').forEach(btn => {
      if (+btn.dataset.h === hours) btn.classList.add('active');
      btn.addEventListener('click', () => {
        hours = +btn.dataset.h;
        localStorage.setItem('bagnoHours', hours);
        document.querySelectorAll('#ranges button').forEach(x => x.classList.toggle('active', x === btn));
        tick();
      });
    });
    if (!document.querySelector('#ranges button.active')) { hours = 24; document.querySelector('#ranges [data-h="24"]').classList.add('active'); }

    // Every 5 s while the session hour is running (and the tab is visible),
    // so a new switch-on or relay change shows up almost at once; 30 s otherwise.
    let timer = null;
    async function tick() {
      clearTimeout(timer);
      await load();
      await loadHum();
      if (climaHours !== hours || Date.now() - climaAt > 55000) await loadClima();
      if (Date.now() - scriptAt > 55000) await loadScript();
      timer = setTimeout(tick, liveSession && !document.hidden ? 5000 : 30000);
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
    tick();
  </script>
</body>

</html>
