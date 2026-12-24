<?php
// Smart plugs (Shelly Plug M Gen3): power, energy and on/off control.
// prese.json lists them (key, name, MQTT prefix, MAC); ?p=<key> picks one.
//
// The history comes from mqtt_receiver.py (PlugLog), which logs the plug's MQTT
// messages to /dev/shm/presa_<key>.db and prunes it to 31 days. tmpfs on purpose:
// nothing here touches the SD card, so a reboot of the Pi starts the history
// again from empty. Live values and commands go straight to the plug.
date_default_timezone_set('Europe/Rome');   // PHP on the Pi defaults to UTC

$plugs = json_decode((string)@file_get_contents(__DIR__ . '/prese.json'), true) ?: [];
$key = (string)($_GET['p'] ?? array_key_first($plugs));
if (!isset($plugs[$key])) send_json(['error' => 'Presa sconosciuta'], 404);
define('PLUG_DB', "/dev/shm/presa_$key.db");
define('PLUG_MAC', $plugs[$key]['mac']);
define('PLUG_HOST', $plugs[$key]['host']);
const MAX_DAYS = 31;
const RANGES = [1, 6, 24, 168, 744];
const BUCKETS = 360;
// Rows come at least every 300 s: a longer silence means the receiver was down.
const GAP = 750;
const ON_MINUTES = [30, 60, 120];
// Profile of the appliance: presa_profilo.py (run by consigli.py) finds the uses
// and writes the state; this page writes which appliance it is and which uses
// to leave out of the average.
define('PROFILE_STATE', "/dev/shm/presa_profilo_$key.json");
const PROFILE_CFG = '/var/www/html/presa_profilo.json';
// Booked cycles: prenota.py (meteo-prenota) decides and writes what it is doing
// in RAM; this page writes its requests to PRENOTA_CMD.
const PRENOTA_RAM = '/dev/shm/prenota.json';
const PRENOTA_CMD = '/var/www/html/prenota_cmd.json';
const PRENOTA_ACTS = ['forza', 'annulla', 'fine', 'attiva', 'disattiva'];

function send_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

// The plug's IP comes from DHCP: look it up by MAC in the Pi's ARP table (it is
// an MQTT client of this Pi, so it is always there), mDNS as fallback.
function plug_host(): string
{
    foreach (@file('/proc/net/arp', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = preg_split('~\s+~', trim($line));
        if (isset($f[3]) && strtolower($f[3]) === PLUG_MAC && $f[2] !== '0x0') return $f[0];
    }
    return PLUG_HOST;
}

/** One RPC call to the plug (POST /rpc); the result, or null on any failure. */
function plug_rpc(string $host, string $method, array $params = []): ?array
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

function plug_status(string $host): ?array
{
    $st = plug_rpc($host, 'Switch.GetStatus', ['id' => 0]);
    if ($st === null || !array_key_exists('output', $st)) return null;
    return [
        'now' => time(),
        'output' => (bool)$st['output'],
        'off_at' => isset($st['timer_started_at'], $st['timer_duration'])
            ? (int)round($st['timer_started_at'] + $st['timer_duration']) : null,
        'power' => $st['apower'] ?? null,
        'voltage' => $st['voltage'] ?? null,
        'current' => $st['current'] ?? null,
        'freq' => $st['freq'] ?? null,
        'energy' => $st['aenergy']['total'] ?? null,
        'temp' => $st['temperature']['tC'] ?? null,
        'errors' => $st['errors'] ?? [],
    ];
}

/** What prenota.py says: the general part plus one plug ($key), or all of them (null). */
function prenota_stato(?string $key): array
{
    $s = json_decode((string)@file_get_contents(PRENOTA_RAM), true);
    if (!is_array($s) || !isset($s['prese'])) return ['errore' => 'La prenotazione non è in funzione sul Raspberry'];
    if (time() - (int)$s['ts'] > 30) return ['errore' => 'La prenotazione è ferma dalle ' . date('H:i', (int)$s['ts'])];
    $prese = $s['prese'];
    foreach ($prese as &$p) unset($p['tagli']);
    unset($p, $s['prese']);
    if ($key === null) return $s + ['now' => time(), 'prese' => $prese];
    return isset($prese[$key]) ? $s + ['now' => time()] + $prese[$key] : ['errore' => 'Presa sconosciuta alla prenotazione'];
}

/** Refuse anything but a POST from this page (same Origin). */
function require_own_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') send_json(['error' => 'Solo POST'], 405);
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
        send_json(['error' => 'Origine non ammessa'], 403);
    }
}

if (isset($_GET['profilo'])) {
    $s = json_decode((string)@file_get_contents(PROFILE_STATE), true);
    // The remote page learns from here which plugs there are.
    $list = ['now' => time(), 'presa' => $key, 'prese' => array_map(fn($p) => $p['nome'], $plugs)];
    if (!is_array($s)) send_json(['error' => 'Profilo non disponibile: consigli.py non è in funzione'] + $list);
    send_json($list + $s);
}

if (isset($_GET['setprofilo'])) {
    require_own_post();
    $cfg = json_decode((string)@file_get_contents(PROFILE_CFG), true);
    $cfg = (is_array($cfg) ? $cfg : []) + ['apparecchi' => [], 'scartati' => []];
    $act = (string)($_POST['act'] ?? '');
    if ($act === 'apparecchio') {
        $name = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['nome'] ?? '')));
        if (!preg_match('/^[\p{L}\p{N} .\'-]{0,30}$/u', $name)) send_json(['error' => 'Nome non valido: al massimo 30 lettere o numeri'], 400);
        $cfg['apparecchi'][$key] = $name;
    } elseif (($act === 'scarta' || $act === 'riprendi') && preg_match('/^[a-z0-9_-]+:\d+$/', (string)($_POST['id'] ?? ''))) {
        $id = $_POST['id'];     // <plug>:<start>
        $cfg['scartati'] = array_values(array_diff($cfg['scartati'], [$id]));
        if ($act === 'scarta') $cfg['scartati'][] = $id;
    } else {
        send_json(['error' => 'Comando non valido'], 400);
    }
    $tmp = PROFILE_CFG . '.' . getmypid();
    if (@file_put_contents($tmp, json_encode($cfg, JSON_UNESCAPED_UNICODE)) === false || !@rename($tmp, PROFILE_CFG)) {
        send_json(['error' => 'Impossibile salvare la scelta'], 500);
    }
    send_json(['ok' => true]);
}

if (isset($_GET['live'])) {
    send_json((plug_status(plug_host()) ?? ['error' => 'Presa non raggiungibile']) + ['prenota' => prenota_stato($key)]);
}

// All the plugs' bookings at once (cesana energia.html, through fan_remote.py).
if (isset($_GET['prenote'])) {
    send_json(prenota_stato(null));
}

// A request to prenota.py: start now, cancel, cycle over, automatic on/off.
// It reads the file within a second; the answer waits for it to say so.
if (isset($_GET['setprenota'])) {
    require_own_post();
    $act = (string)($_POST['act'] ?? '');
    if (!in_array($act, PRENOTA_ACTS, true)) send_json(['error' => 'Comando non valido'], 400);
    $fh = @fopen(PRENOTA_CMD, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) send_json(['error' => 'Impossibile salvare la richiesta'], 500);
    $all = json_decode((string)stream_get_contents($fh), true);
    $all = is_array($all) ? $all : [];
    $c = is_array($all[$key] ?? null) ? $all[$key] : [];
    $ts = microtime(true);
    if ($act === 'attiva' || $act === 'disattiva') $c['attiva'] = $act === 'attiva';
    else { $c['cmd'] = $act; $c['cmdTs'] = $ts; }
    $all[$key] = $c;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($all));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    $until = microtime(true) + 4;
    do {
        usleep(250000);
        $st = prenota_stato($key);
        $done = isset($st['stato']) && ($act === 'attiva' || $act === 'disattiva'
            ? $st['attiva'] === ($act === 'attiva') : ($st['cmdTs'] ?? 0) >= $ts);
    } while (!$done && microtime(true) < $until);
    if (!$done) send_json(['error' => $st['errore'] ?? 'Il Raspberry non ha confermato la richiesta']);
    send_json(['ok' => true, 'prenota' => $st]);
}

// Control: POST from this page only (same Origin), so a link or another site
// can't switch the plug. A timed "on" uses toggle_after: the plug itself turns
// off when the time is up, even if the Pi is down.
if (isset($_GET['set'])) {
    require_own_post();
    $act = (string)($_POST['act'] ?? '');
    $min = (int)($_POST['min'] ?? 0);
    if ($act === 'on' && $min === 0) {
        $params = ['id' => 0, 'on' => true];
    } elseif ($act === 'on' && in_array($min, ON_MINUTES, true)) {
        $params = ['id' => 0, 'on' => true, 'toggle_after' => $min * 60];
    } elseif ($act === 'off') {
        $params = ['id' => 0, 'on' => false];
    } else {
        send_json(['error' => 'Comando non valido'], 400);
    }
    $host = plug_host();
    if (plug_rpc($host, 'Switch.Set', $params) === null) send_json(['error' => 'Presa non raggiungibile'], 502);
    send_json(plug_status($host) ?? ['error' => 'Comando inviato, ma la presa non ha confermato lo stato']);
}

if (isset($_GET['data'])) {
    $hours = (int)($_GET['hours'] ?? 24);
    if (!in_array($hours, RANGES, true)) $hours = 24;
    $now = time();
    $size = intdiv($hours * 3600, BUCKETS);
    $from = $now - $hours * 3600;
    $out = ['now' => $now, 'from' => $from, 'size' => $size, 'points' => [], 'days' => [], 'oldest' => null, 'last' => null];
    if (!is_file(PLUG_DB)) send_json(['error' => 'nodb'] + $out);

    // One pass over the log. Each row holds until the next one: power goes into
    // time-weighted buckets for the chart, the energy counter into local days.
    $sum = $dur = $max = $off = $days = [];
    try {
        $db = new PDO('sqlite:' . PLUG_DB, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
        ]);
        $db->exec('PRAGMA busy_timeout = 2000');
        $st = $db->prepare('SELECT ts, output, online, power, energy FROM presa WHERE ts >= ? ORDER BY ts, rowid');
        $st->execute([$now - MAX_DAYS * 86400]);

        $hold = function (array $r, int $to) use (&$sum, &$dur, &$max, &$off, $from, $size) {
            [$ts, $output, $online, $power] = $r;
            if ($to - $ts > GAP || $online === 0 || $power === null) return;
            for ($a = max($ts, $from); $a < $to; $a = $b) {
                $i = intdiv($a - $from, $size);
                $b = min($to, $from + ($i + 1) * $size);
                $sum[$i] = ($sum[$i] ?? 0) + $power * ($b - $a);
                $dur[$i] = ($dur[$i] ?? 0) + $b - $a;
                $max[$i] = max($max[$i] ?? 0, $power);
                if ($output === 0) $off[$i] = ($off[$i] ?? 0) + $b - $a;
            }
        };
        $prev = null;
        $eTs = $eWh = null;
        foreach ($st as $r) {
            $out['oldest'] ??= $r[0];
            if ($prev) $hold($prev, $r[0]);
            $prev = $r;
            if ($r[4] === null) continue;
            if ($eTs === null) $days[date('Y-m-d', $r[0])] = 0;
            // The counter keeps running while the plug is off the network, so a
            // gap is spread over its duration. A drop means it was reset.
            elseif ($r[0] > $eTs) {
                $wh = $r[4] >= $eWh ? $r[4] - $eWh : $r[4];
                for ($a = $eTs; $a < $r[0]; $a = $b) {
                    $b = min($r[0], strtotime('tomorrow', $a));
                    $d = date('Y-m-d', $a);
                    $days[$d] = ($days[$d] ?? 0) + $wh * ($b - $a) / ($r[0] - $eTs);
                }
            }
            [$eTs, $eWh] = [$r[0], $r[4]];
        }
        if ($prev) {
            $hold($prev, $now);
            $out['last'] = ['ts' => $prev[0], 'online' => $prev[2], 'output' => $prev[1]];
        }
    } catch (Exception $e) {
        send_json(['error' => $e->getMessage()] + $out);
    }
    // [start, average W, peak W, off for most of the bucket]; null = no data.
    for ($i = 0; $i < BUCKETS; $i++) {
        $out['points'][] = isset($dur[$i])
            ? [$from + $i * $size, round($sum[$i] / $dur[$i], 1), round($max[$i], 1), ($off[$i] ?? 0) > $dur[$i] / 2]
            : [$from + $i * $size, null, null, false];
    }
    foreach ($days as $d => $wh) $out['days'][] = [$d, round($wh, 2)];
    $out['today'] = round($days[date('Y-m-d', $now)] ?? 0, 2);
    send_json($out);
}
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Presa <?= htmlspecialchars($plugs[$key]['nome']) ?></title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: system-ui, sans-serif; background: #f1f5f9; color: #1e293b; min-height: 100vh; padding: 1.5rem; }
    header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .75rem; margin-bottom: 1.5rem; }
    header h1 { font-size: 1.4rem; font-weight: 600; letter-spacing: .02em; }
    header h1 svg { width: 1.5rem; height: 1.5rem; vertical-align: -.25rem; margin-right: .4rem; color: #0284c7; }
    .header-meta { display: flex; align-items: center; gap: 1rem; flex-wrap: wrap; }
    .header-link { font-size: .85rem; color: #0284c7; text-decoration: none; }
    .header-link:hover { text-decoration: underline; }
    #last-update { font-size: .8rem; color: #64748b; }

    .cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .75rem; margin-bottom: 1.5rem; }
    .card { background: #fff; border-radius: .75rem; padding: .9rem 1rem; display: flex; flex-direction: column; gap: .25rem; box-shadow: 0 1px 3px rgba(0, 0, 0, .08); }
    .card .label { font-size: .7rem; text-transform: uppercase; color: #64748b; letter-spacing: .05em; }
    .card .value { font-size: 1.5rem; font-weight: 700; }
    .card .sub { font-size: .72rem; color: #64748b; }
    .value.on { color: #16a34a; }
    .value.off { color: #475569; }
    .value.bad { color: #dc2626; }

    .panel { background: #fff; border-radius: .75rem; padding: 1rem 1.2rem; box-shadow: 0 1px 3px rgba(0, 0, 0, .08); margin-bottom: 1rem; }
    .panel-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: .5rem; margin-bottom: .75rem; }
    .panel-head h2 { font-size: .95rem; font-weight: 600; }
    .info { font-size: .8rem; color: #64748b; }
    .info.err { color: #dc2626; }
    .ranges { display: flex; gap: .3rem; flex-wrap: wrap; }
    .ranges button, .ranges a { text-decoration: none; border: 1px solid #cbd5e1; background: #fff; color: #334155; border-radius: .4rem; padding: .25rem .6rem; font-size: .8rem; cursor: pointer; }
    .ranges .active { background: #0284c7; border-color: #0284c7; color: #fff; }
    .chart-wrap { position: relative; height: 240px; }
    .legend { display: flex; gap: 1.2rem; flex-wrap: wrap; font-size: .75rem; color: #64748b; margin-top: .6rem; }
    .legend i { display: inline-block; width: .8rem; height: .8rem; border-radius: .15rem; vertical-align: -.1rem; margin-right: .3rem; }

    #p-nome { font: inherit; padding: .3rem .4rem; border-radius: .4rem; border: 1px solid #cbd5e1; background: #fff; color: #334155; }
    .table-wrap { overflow-x: auto; margin-top: .8rem; }
    table { width: 100%; border-collapse: collapse; font-size: .85rem; font-variant-numeric: tabular-nums; }
    th, td { padding: .45rem .5rem; text-align: right; white-space: nowrap; border-bottom: 1px solid #f1f5f9; }
    thead th { font-size: .7rem; text-transform: uppercase; color: #64748b; }
    th:first-child { text-align: left; font-weight: 600; }
    tbody tr { cursor: pointer; }
    tbody tr.sel th { color: #ea580c; }
    tbody tr.fuori th, tbody tr.fuori td { opacity: .55; }
    td button { border: 1px solid #cbd5e1; background: none; color: inherit; border-radius: .4rem; padding: .2rem .5rem; font: inherit; font-size: .78rem; cursor: pointer; }

    .btns { display: flex; gap: .5rem; flex-wrap: wrap; }
    .btns button { border: 1px solid #0284c7; border-radius: .5rem; padding: .55rem 1rem; font: inherit; font-size: .9rem; font-weight: 600; cursor: pointer; background: #fff; color: #0284c7; }
    .btns .main { background: #0284c7; color: #fff; }
    .btns .stop { color: #dc2626; border-color: #dc2626; }
    .btns button:disabled { opacity: .5; cursor: default; }
    .pr-stato { font-size: .95rem; line-height: 1.4; margin-bottom: .3rem; }
    .note { font-size: .75rem; color: #64748b; margin-top: .9rem; }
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
      Presa <?= htmlspecialchars($plugs[$key]['nome']) ?>
    </h1>
    <div class="header-meta">
      <nav class="ranges">
        <?php foreach ($plugs as $k => $p): ?>
          <a href="presa.php?p=<?= urlencode($k) ?>"<?= $k === $key ? ' class="active" aria-current="page"' : '' ?>><?= htmlspecialchars($p['nome']) ?></a>
        <?php endforeach; ?>
      </nav>
      <a class="header-link" href="index.php">Dashboard</a>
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
    <p class="note">Con un tempo impostato è la presa stessa a spegnersi alla scadenza, anche se il Raspberry è fermo.</p>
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
      <span><i style="background:#0284c7"></i>Potenza media (W)</span>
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
        <span><i style="background:#0284c7"></i>Media, ogni 15 minuti (W)</span>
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
    const PAGE = 'presa.php?p=<?= urlencode($key) ?>';
    let hours = +(localStorage.getItem('presaHours') || 24);
    if (!RANGES.includes(hours)) hours = 24;
    let live = null, busy = false;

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
      $('c-out').textContent = ok ? (live.output ? 'Accesa' : 'Spenta') : 'Offline';
      $('c-out').className = 'value ' + (ok ? (live.output ? 'on' : 'off') : 'bad');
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
      try { r = await (await fetch(PAGE + '&live=1', { cache: 'no-store' })).json(); } catch (e) { r = null; }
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
      data: { datasets: [{ data: [], borderColor: '#0284c7', backgroundColor: 'rgba(2,132,199,.15)', fill: 'origin', stepped: true, borderWidth: 2, pointRadius: 0, spanGaps: false }] },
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
          x: { type: 'linear', ticks: { callback: axis, maxRotation: 0, autoSkipPadding: 20 }, grid: { color: '#f1f5f9' } },
          y: { beginAtZero: true, suggestedMax: 10, ticks: { callback: v => v + ' W' }, grid: { color: '#f1f5f9' } },
        }
      }
    });
    const chartD = new Chart($('chart-d'), {
      type: 'bar',
      data: { labels: [], datasets: [{ data: [], backgroundColor: '#0284c7', borderRadius: 3, maxBarThickness: 36 }] },
      options: {
        animation: false, maintainAspectRatio: false,
        plugins: { legend: { display: false }, tooltip: { displayColors: false, callbacks: { label: it => energy(it.parsed.y * 1000) } } },
        scales: {
          x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 8 } },
          y: { beginAtZero: true, suggestedMax: 0.1, ticks: { callback: v => num(v, 2) + ' kWh' }, grid: { color: '#f1f5f9' } },
        }
      }
    });

    async function loadData() {
      const asked = hours;
      let w;
      try { w = await (await fetch(PAGE + '&data=1&hours=' + asked, { cache: 'no-store' })).json(); }
      catch (e) { $('warn-data').textContent = 'Storico non disponibile: errore di rete.'; return; }
      if (asked !== hours) return;
      $('warn-data').textContent = !w.error ? '' : w.error === 'nodb'
        ? 'Nessuno storico ancora: mqtt_receiver.py non ha ricevuto messaggi dalla presa.' : 'Errore database: ' + w.error;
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
      msg.className = 'info'; msg.textContent = 'Invio alla presa…';
      try {
        const body = new URLSearchParams({ act: btn.dataset.act, min: btn.dataset.min || 0 });
        const r = await (await fetch(PAGE + '&set=1', { method: 'POST', body, cache: 'no-store' })).json();
        if (r.error) throw new Error(r.error);
        live = r;
        showLive();
        msg.textContent = r.output ? 'Presa accesa' + (r.off_at ? `, si spegne alle ${hm(r.off_at)}` : '') : 'Presa spenta';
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
    const prPost = async body => { const r = await (await fetch(PAGE + '&setprenota=1', { method: 'POST', body, cache: 'no-store' })).json(); return r.error ? { ok: false, msg: r.error } : r; };

    const chartU = new Chart($('chart-u'), {
      type: 'line',
      data: {
        datasets: [
          { label: 'Media', data: [], borderColor: '#0284c7', backgroundColor: 'rgba(2,132,199,.15)', fill: 'origin', stepped: true },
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
          x: { type: 'linear', min: 0, ticks: { callback: v => dur(v), maxRotation: 0, autoSkipPadding: 20 }, grid: { color: '#f1f5f9' } },
          y: { beginAtZero: true, ticks: { callback: v => v + ' W' }, grid: { color: '#f1f5f9' } },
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
      try { s = await (await fetch(PAGE + '&profilo=1', { cache: 'no-store' })).json(); } catch (e) { s = { error: 'errore di rete' }; }
      if (s.error) { $('p-info').textContent = s.error; return; }
      prof = s;
      showProfile();
    }

    async function setProfile(fields) {
      $('p-info').textContent = 'Salvataggio…';
      try {
        const body = new URLSearchParams(fields);
        const r = await (await fetch(PAGE + '&setprofilo=1', { method: 'POST', body, cache: 'no-store' })).json();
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

    // Live values every 5 s, history every 30 s, nothing while in background.
    (async function liveLoop() { if (!document.hidden) await loadLive(); setTimeout(liveLoop, 5000); })();
    (async function dataLoop() { if (!document.hidden) await Promise.all([loadData(), loadProfile()]); setTimeout(dataLoop, 30000); })();
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { loadLive(); loadData(); loadProfile(); } });
  </script>
</body>

</html>
