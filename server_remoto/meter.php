<?php
// Remote view of the emulated Shelly the Venus battery follows (shelly_emu.php
// on the Pi), with its settings. The markup is the local page's.
//
// The Pi stays in charge. Each question goes to fan_remote.py on the Pi
// (casa/meter/req, answer on casa/meter/resp/<id>), which passes on what its own
// shelly_emu.php?data=1 says; "Salva" sends the settings on casa/meter/cmd, and
// so does the recalibration button ("calib": 1 starts it, 0 stops it),
// confirmed on casa/meter/ack/<id>. The Pi checks every value.
//
// Nothing is stored on this server, and no MQTT message is retained.
//
// Login: the same password and cookie as crono.php (crono_secret.php).

declare(strict_types=1);
date_default_timezone_set('Europe/Rome');

require __DIR__ . '/mqtt_lite.php';
require __DIR__ . '/crono_secret.php';  // CRONO_PASS_HASH, CRONO_COOKIE_KEY, CRONO_MQTT_*

const TOPIC_REQ   = 'casa/meter/req';
const TOPIC_RESP  = 'casa/meter/resp/';
const TOPIC_CMD   = 'casa/meter/cmd';
const TOPIC_ACK   = 'casa/meter/ack/';
const REQ_WAIT    = 8.0;
const ACK_WAIT    = 12.0;
const AUTH_COOKIE = 'crono_auth';
const AUTH_DAYS   = 180;
// key => [default, min, max]: same as shelly_emu.php and shelly_emulator.py.
// Only the form is drawn from it; the Pi validates what is saved.
const EMU_PARAMS = [
    'soc_start' => [16, 12, 90],
    'soc_hold' => [18, 12, 100],
    'soc_stop' => [20, 13, 100],
    'charge_w' => [500, 100, 2500],
    'max_grid_w' => [3000, 500, 6000],
    'offset_w' => [0, -500, 500],
    'min_discharge_w' => [150, 0, 1000],
    'night_max_w' => [150, 0, 2500],
    'afternoon_soc' => [70, 0, 100],
    'morning_soc' => [30, 0, 100],
    'solo_free_soc' => [80, 0, 100],
    'calib_days' => [3, 0, 30],
    'recal_w' => [500, 100, 1000],
];
const EMU_NAMES = [
    'soc_hold' => 'Stop scarica', 'soc_start' => 'Inizio carica', 'soc_stop' => 'Fine carica', 'charge_w' => 'Potenza di carica',
    'max_grid_w' => 'Prelievo massimo', 'offset_w' => 'Correzione letture', 'min_discharge_w' => 'Consumo minimo', 'night_max_w' => 'Limite minimo di notte', 'afternoon_soc' => 'Pomeriggio: limite al sole sotto', 'morning_soc' => 'Mattina: niente scarica sotto', 'solo_free_soc' => 'Solo carica: sblocco al', 'calib_days' => 'Calibrazione dopo', 'recal_w' => 'Potenza di ricalibrazione',
];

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
      header('Location: meter.php', true, 303);
      exit;
    }
    sleep(2);
    $err = 'Password errata';
  }
  header('Cache-Control: no-store'); ?>
<!DOCTYPE html>
<html lang="it"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><title>Shelly simulato</title>
<style>
  :root { --bg:#f8f9ff; --card:#f2f3fa; --text:#191c20; --accent:#0061a4; --hot:#ba1a1a; --line:#73777f; }
  @media (prefers-color-scheme: dark) { :root { --bg:#111418; --card:#191c20; --text:#e1e2e8; --accent:#9ecaff; --hot:#ffb4ab; --line:#8d9199; } }
  body { font-family: Roboto, system-ui, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 14vh 16px; }
  form { max-width: 360px; margin: 0 auto; background: var(--card); border-radius: 12px; padding: 24px; }
  h1 { font-size: 1.375rem; font-weight: 400; margin: 0 0 16px; }
  input { width: 100%; box-sizing: border-box; font-size: 1rem; height: 56px; padding: 0 16px; border: 1px solid var(--line); border-radius: 4px; background: transparent; color: var(--text); }
  button { width: 100%; margin-top: 16px; height: 48px; border: 0; border-radius: 24px; background: var(--accent); color: var(--bg); font-size: .875rem; font-weight: 500; }
  p { color: var(--hot); margin: 12px 0 0; font-size: .875rem; }
</style></head>
<body><form method="post">
  <h1>Shelly simulato</h1>
  <input type="password" name="password" placeholder="Password" autocomplete="current-password" autofocus required>
  <button type="submit">Entra</button>
  <?php if ($err): ?><p><?= htmlspecialchars($err) ?></p><?php endif; ?>
</form><script src="visite.js?v=2" defer></script>
</body></html>
<?php
  exit;
}

/** Send $msg on $topic and wait for the Pi's answer on $reply<id>; null if none came. */
function ask_pi(string $topic, string $reply, array $msg, float $wait): ?array {
  $id = bin2hex(random_bytes(12));
  $m = new MqttLite(CRONO_MQTT_HOST, CRONO_MQTT_PORT, CRONO_MQTT_USER, CRONO_MQTT_PASS);
  $m->connect();
  $m->subscribe([$reply . $id]);   // before asking, so the answer can't slip past
  $m->publish($topic, json_encode(['id' => $id, 'ts' => time()] + $msg));
  $got = $m->collect([$reply . $id], $wait, fn($g) => $g !== []);
  $m->close();
  $v = json_decode($got[$reply . $id] ?? '', true);
  return is_array($v) ? $v : null;
}

$api = (string)($_GET['api'] ?? '');

if ($api === 'data') {
  try {
    $r = ask_pi(TOPIC_REQ, TOPIC_RESP, [], REQ_WAIT);
  } catch (Throwable $e) {
    json_out(['error' => 'Broker MQTT non raggiungibile: ' . $e->getMessage()]);
  }
  json_out($r ?? ['error' => 'Il Raspberry non risponde']);
}

if ($api === 'set' || $api === 'calib') {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'msg' => 'Solo POST'], 405);
  $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
  if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== ($_SERVER['HTTP_HOST'] ?? '')) {
    json_out(['ok' => false, 'msg' => 'Origine non ammessa'], 403);
  }
  if ($api === 'calib') {
    $cmd = ['calib' => ($_POST['on'] ?? '') === '1' ? 1 : 0];
  } else {
    $cmd = ['cfg' => ['mode' => substr((string)($_POST['mode'] ?? ''), 0, 10)]];
    foreach (EMU_PARAMS as $k => $_) $cmd['cfg'][$k] = substr((string)($_POST[$k] ?? ''), 0, 10);
  }
  try {
    $r = ask_pi(TOPIC_CMD, TOPIC_ACK, $cmd, ACK_WAIT);
  } catch (Throwable $e) {
    json_out(['ok' => false, 'msg' => 'Errore: ' . $e->getMessage()]);
  }
  json_out($r ?? ['ok' => false, 'msg' => $api === 'calib' ? 'Il Raspberry non ha risposto: guarda lo stato prima di riprovare.' : 'Il Raspberry non ha risposto: impostazioni non salvate.']);
}

header('Cache-Control: no-store');
$cfg = ['mode' => 'estate'];
foreach (EMU_PARAMS as $k => [$def]) $cfg[$k] = $def;
function emu_input(string $k, string $unit, string $help): void
{
    global $cfg;
    [, $min, $max] = EMU_PARAMS[$k];
    // No numeric keypad where a minus sign may be needed: iPhones lack it there.
    $pad = $min < 0 ? '' : ' inputmode="numeric"';
    echo '<label class="field"><div class="box"><span>' . EMU_NAMES[$k] . "</span><input type=\"number\"$pad form=\"form\" name=\"$k\" min=\"$min\" max=\"$max\" step=\"1\" value=\"{$cfg[$k]}\" required><em>$unit</em></div><small>$help</small></label>\n";
}
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="color-scheme" content="light dark">
  <meta name="theme-color" content="#f8f9ff" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#111418" media="(prefers-color-scheme: dark)">
  <title>Shelly simulato</title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js" defer></script>
  <script src="visite.js?v=2" defer></script>
  <style>
    /* Material 3 colour roles. Written by hand: the page must work without internet. */
    :root {
      color-scheme: light dark;
      --primary: #0061a4; --on-primary: #fff; --primary-c: #d1e4ff; --on-primary-c: #001d36;
      --secondary-c: #d7e3f7; --on-secondary-c: #101c2b;
      --tertiary: #9a4600; --error-c: #ffdad6; --on-error-c: #410002; --error: #ba1a1a;
      --surface: #f8f9ff; --surface-low: #f2f3fa; --surface-c: #eceef4; --surface-high: #e6e8ee; --surface-highest: #e1e2e8;
      --on-surface: #191c20; --on-surface-v: #43474e; --outline: #73777f; --outline-v: #c3c7cf;
      --inv-surface: #2e3135; --inv-on-surface: #eff0f7;
    }
    @media (prefers-color-scheme: dark) {
      :root {
        --primary: #9ecaff; --on-primary: #003258; --primary-c: #00497d; --on-primary-c: #d1e4ff;
        --secondary-c: #3b4858; --on-secondary-c: #d7e3f7;
        --tertiary: #ffb68b; --error-c: #93000a; --on-error-c: #ffdad6; --error: #ffb4ab;
        --surface: #111418; --surface-low: #191c20; --surface-c: #1d2024; --surface-high: #272a2f; --surface-highest: #32353a;
        --on-surface: #e1e2e8; --on-surface-v: #c3c7cf; --outline: #8d9199; --outline-v: #43474e;
        --inv-surface: #e1e2e8; --inv-on-surface: #2e3135;
      }
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font: 400 1rem/1.5 Roboto, system-ui, sans-serif; background: var(--surface); color: var(--on-surface); min-height: 100vh; -webkit-text-size-adjust: 100%; }
    svg { width: 24px; height: 24px; fill: currentColor; flex: none; }
    :focus-visible { outline: 3px solid var(--primary); outline-offset: 2px; }

    .bar { position: sticky; top: 0; z-index: 2; display: flex; align-items: center; gap: .25rem; min-height: 64px; padding: 0 .25rem; padding-top: env(safe-area-inset-top); background: var(--surface); }
    .bar h1 { flex: 1; font-size: 1.375rem; font-weight: 400; line-height: 1.75rem; }
    .bar a { width: 48px; height: 48px; border-radius: 50%; display: grid; place-items: center; color: var(--on-surface-v); }
    .bar a:hover { background: var(--surface-high); }

    main { max-width: 1040px; margin: 0 auto; padding: .25rem 1rem calc(7rem + env(safe-area-inset-bottom)); display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); }
    .card { background: var(--surface-low); border-radius: 12px; padding: 1rem; }
    h2 { font-size: 1rem; font-weight: 500; line-height: 1.5rem; letter-spacing: .009em; }
    .body { font-size: .875rem; line-height: 1.25rem; color: var(--on-surface-v); }

    #status { display: flex; align-items: center; gap: 1rem; background: var(--secondary-c); color: var(--on-secondary-c); border-radius: 16px; }
    #status.active { background: var(--primary-c); color: var(--on-primary-c); }
    #status.bad { background: var(--error-c); color: var(--on-error-c); }
    #status b { display: block; font-weight: 500; }
    #status .body { color: inherit; }

    .tiles { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .5rem; }
    .tile { background: var(--surface-c); border-radius: 12px; padding: .75rem 1rem; }
    .tile .l { font-size: .75rem; line-height: 1rem; font-weight: 500; color: var(--on-surface-v); }
    .tile .v { font-size: 1.75rem; line-height: 2.25rem; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .tile .s { font-size: .75rem; line-height: 1rem; min-height: 1rem; color: var(--on-surface-v); }

    .tile:last-child { grid-column: 1 / -1; }

    .level { position: relative; height: 16px; border-radius: 8px; background: var(--surface-highest); margin: .75rem 0 .5rem; overflow: hidden; }
    .level i { position: absolute; inset: 0 auto 0 0; background: var(--primary); }
    [hidden] { display: none !important; }
    .level u { position: absolute; top: 0; bottom: 0; width: 3px; margin-left: -1px; background: var(--on-surface); border: solid var(--surface-low); border-width: 0 1px; box-sizing: content-box; }
    .level-text { font-variant-numeric: tabular-nums; }

    form { display: grid; gap: 1rem; }
    fieldset { border: 0; min-width: 0; }
    legend { font-size: 1rem; font-weight: 500; line-height: 1.5rem; float: left; width: 100%; margin-bottom: .75rem; }
    legend + * { clear: both; }
    .modes { display: grid; gap: .5rem; }
    .mode { display: flex; gap: 1rem; align-items: flex-start; padding: 1rem; border: 1px solid var(--outline-v); border-radius: 12px; cursor: pointer; }
    .mode:hover { background: var(--surface-c); }
    .mode:has(input:checked) { background: var(--secondary-c); color: var(--on-secondary-c); border-color: transparent; }
    .mode:has(input:checked) .body { color: inherit; }
    .mode:has(input:focus-visible) { outline: 3px solid var(--primary); outline-offset: 2px; }
    .mode input { appearance: none; -webkit-appearance: none; outline: 0; flex: none; width: 20px; height: 20px; margin-top: 2px; border: 2px solid var(--on-surface-v); border-radius: 50%; display: grid; place-items: center; }
    .mode input:checked { border-color: var(--primary); }
    .mode input:checked::after { content: ""; width: 10px; height: 10px; border-radius: 50%; background: var(--primary); }
    .mode b, .mode .body { display: block; }
    .mode b { font-weight: 500; }

    .fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 1fr)); gap: 1rem; padding-top: .5rem; }
    .field { display: block; }
    .box { position: relative; display: flex; align-items: center; height: 56px; border: 1px solid var(--outline); border-radius: 4px; padding: 0 1rem; }
    .box:focus-within { border: 2px solid var(--primary); padding: 0 calc(1rem - 1px); }
    .box:has(input:invalid) { border-color: var(--error); }
    .box span { position: absolute; top: -.55rem; left: .75rem; padding: 0 .25rem; background: var(--surface-low); font-size: .75rem; line-height: 1rem; color: var(--on-surface-v); }
    .box:focus-within span { color: var(--primary); left: calc(.75rem - 1px); }
    .box input { flex: 1; min-width: 0; height: 100%; border: 0; outline: 0; background: none; color: inherit; font: inherit; font-variant-numeric: tabular-nums; appearance: textfield; -moz-appearance: textfield; }
    .box input::-webkit-inner-spin-button { display: none; }
    .box em { font-style: normal; color: var(--on-surface-v); }
    .field small { display: block; font-size: .75rem; line-height: 1rem; color: var(--on-surface-v); padding: .25rem 1rem 0; }

    .chart-wrap { position: relative; height: 240px; margin: .75rem 0 .5rem; }

    /* Stays off screen, and out of the tab order, until something is edited. */
    .actions { position: fixed; z-index: 3; left: 0; right: 0; bottom: 0; display: flex; justify-content: flex-end; align-items: center; gap: .5rem; padding: .75rem 1rem calc(.75rem + env(safe-area-inset-bottom)); background: var(--surface-high); visibility: hidden; transform: translateY(100%); transition: transform .2s, visibility .2s; }
    .dirty .actions { visibility: visible; transform: none; }
    .actions span { flex: 1; font-size: .875rem; color: var(--on-surface-v); }
    button { height: 48px; padding: 0 1.5rem; border: 0; border-radius: 24px; font: 500 .875rem/1 Roboto, system-ui, sans-serif; letter-spacing: .007em; cursor: pointer; }
    .filled { background: var(--primary); color: var(--on-primary); }
    .text { background: none; color: var(--primary); padding: 0 .75rem; }
    .recal { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; }
    .recal > div { flex: 1 1 260px; }
    .recal .field { flex: 0 1 230px; }
    .outlined { background: none; color: var(--primary); border: 1px solid var(--outline); }
    button:disabled { opacity: .4; cursor: default; }

    #snack { position: fixed; z-index: 4; left: 1rem; right: 1rem; bottom: calc(5.5rem + env(safe-area-inset-bottom)); max-width: 560px; margin: 0 auto; padding: .875rem 1rem; border-radius: 4px; background: var(--inv-surface); color: var(--inv-on-surface); font-size: .875rem; line-height: 1.25rem; box-shadow: 0 3px 8px rgba(0, 0, 0, .3); opacity: 0; visibility: hidden; transition: opacity .2s, visibility .2s; }
    #snack.show { opacity: 1; visibility: visible; }

    @media (min-width: 600px) {
      .tiles { grid-template-columns: repeat(3, minmax(0, 1fr)); }
      .tile:last-child { grid-column: auto; }
      .modes { grid-template-columns: 1fr 1fr; }
      main { padding-left: 1.5rem; padding-right: 1.5rem; }
      .bar { padding-left: .75rem; padding-right: .75rem; }
    }
    @media (max-width: 359px) { .tile { padding: .75rem; } .tile .v { font-size: 1.375rem; } }
    @media (prefers-reduced-motion: reduce) { * { transition: none !important; } }
  </style>
</head>

<body>
  <header class="bar">
    <a href="energia.html" aria-label="Torna all'energia"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11H7.8l5.6-5.6L12 4l-8 8 8 8 1.4-1.4L7.8 13H20z"/></svg></a>
    <h1>Shelly simulato</h1>
    <a href="index.php" aria-label="Dashboard"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></svg></a>
  </header>

  <main>
    <div class="card" id="status">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path id="st-icon" d=""/></svg>
      <div role="status"><b id="st-title">Caricamento…</b><span class="body" id="st-text"></span></div>
    </div>

    <div class="tiles">
      <div class="tile"><div class="l">Rete reale</div><div class="v" id="real">–</div><div class="s" id="real-sub"></div></div>
      <div class="tile"><div class="l">Inviata</div><div class="v" id="sent">–</div><div class="s" id="sent-sub"></div></div>
      <div class="tile"><div class="l">Batteria</div><div class="v" id="charge">–</div><div class="s" id="charge-sub"></div></div>
    </div>

    <section class="card">
      <h2>Livello batteria <span class="level-text" id="soc"></span></h2>
      <div class="level" aria-hidden="true"><i id="lv"></i><u id="t-start" hidden></u><u id="t-hold" hidden></u><u id="t-stop" hidden></u></div>
      <p class="body" id="lv-text"></p>
    </section>

    <section class="card recal">
      <div><h2>Ricalibrazione</h2>
        <p class="body" id="rc-text">Carica la batteria dalla rete a <?= $cfg['recal_w'] ?> W fino al 100% senza mai scaricarla, poi torna alle regole normali. Sopra 2000 W di prelievo si sospende, riprende sotto 1000 W.</p></div>
      <?php emu_input('recal_w', 'W', 'Da 100 a 1000. Vale anche a ricalibrazione in corso. Sopra 900, dopo una sospensione riprende un po\' più in basso: a 1000 W, sotto 900 W di prelievo'); ?>
      <button type="button" class="outlined" id="rc" disabled>Avvia ricalibrazione</button>
    </section>

    <form id="form">
      <fieldset class="card">
        <legend>Modalità</legend>
        <div class="modes">
          <label class="mode"><input type="radio" name="mode" value="estate" <?= $cfg['mode'] === 'estate' ? 'checked' : '' ?>>
            <span><b>Estate</b><span class="body">La batteria riceve sempre le letture reali.</span></span></label>
          <label class="mode"><input type="radio" name="mode" value="inverno" <?= $cfg['mode'] === 'inverno' ? 'checked' : '' ?>>
            <span><b>Inverno</b><span class="body">Ferma la scarica alla soglia di stop. Se la batteria scende ancora, la ricarica dalla rete.</span></span></label>
        </div>
      </fieldset>

      <fieldset class="card">
        <legend>Soglie invernali</legend>
        <div class="fields">
          <?php
          emu_input('soc_hold', '%', 'Da qui in giù la batteria non scarica. Riprende 1 punto sopra');
          emu_input('soc_start', '%', 'Se scende fino a qui, parte la carica dalla rete');
          emu_input('soc_stop', '%', 'Qui la carica dalla rete finisce');
          emu_input('charge_w', 'W', 'Il surplus fotovoltaico può farla salire');
          emu_input('max_grid_w', 'W', 'Se la casa consuma molto, la carica si riduce');
          emu_input('night_max_w', 'W', 'Dal tramonto all\'alba la batteria cede al massimo la sua carica meno 1 kWh, divisa per le ore che mancano alle 9. Il limite non scende mai sotto questo valore. 0: nessun limite');
          emu_input('afternoon_soc', '%', 'Dalle 12 al tramonto, sotto questa carica, la batteria non cede più di quanto produce il fotovoltaico; con il sole sotto il consumo minimo non cede nulla. 0: mai');
          emu_input('morning_soc', '%', 'Da quando il fotovoltaico inizia a produrre fino alle 12, sotto questa carica, la batteria non cede nulla e si carica solo con il surplus del fotovoltaico. 0: mai');
          ?>
        </div>
      </fieldset>

      <fieldset class="card">
        <legend>Letture reali</legend>
        <div class="fields">
          <?php
          emu_input('offset_w', 'W', 'Positiva: scarica di più. Negativa: carica di più. 0: nessuna modifica');
          emu_input('min_discharge_w', 'W', 'Se la casa chiede meno, la batteria non scarica, salvo se è al 99% o più. 0: scarica sempre');
          emu_input('solo_free_soc', '%', 'Se all\'alba il sole previsto non basta a riempire la batteria, fino al tramonto non scarica e si carica solo col sole; a questa carica si sblocca per il resto del giorno. Estate e inverno. 0: regola spenta');
          emu_input('calib_days', 'giorni', 'Se la batteria non arriva al 100% da più di questi giorni, non scarica più, né di giorno né di notte, e si carica solo col sole finché non arriva al 100%: serve a ricalibrare la carica. Estate e inverno. 0: mai');
          ?>
        </div>
      </fieldset>

      <div class="actions"><span>Modifiche non salvate</span><button type="button" class="text" id="undo">Annulla</button><button class="filled" id="save" disabled>Salva</button></div>
    </form>

    <section class="card">
      <h2>Ultimi 15 minuti</h2>
      <div class="chart-wrap"><canvas id="chart" role="img" aria-label="Rete reale, lettura inviata e potenza della batteria negli ultimi 15 minuti"></canvas></div>
      <p class="body">Rete: positivo prelievo, negativo immissione. Batteria: positivo carica, negativo scarica.</p>
    </section>
  </main>
  <div id="snack" role="alert"></div>

  <script>
    const $ = id => document.getElementById(id);
    const W = v => v == null ? '–' : (Math.round(v) || 0) + ' W';
    const kWh = v => v == null ? '–' : (v / 1000).toFixed(1).replace('.', ',') + ' kWh';
    const hhmm = ts => new Date(ts * 1000).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' });
    const ICON = {
      ok: 'M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z',
      charge: 'M11 21h-1l1-7H7.5c-.9 0-.6-.7-.3-1.2L13 3h1l-1 7h3.5c.5 0 .6.3.4.7z',
      hold: 'M6 19h4V5H6zm8-14v14h4V5z',
      bad: 'M1 21h22L12 2zm12-3h-2v-2h2zm0-4h-2v-4h2z'
    };
    const form = $('form');
    let chart = null, lastHist = [], snackTimer, filled = false;

    // The settings live on the Pi: the form starts from the defaults and takes
    // the real values from the first answer, unless someone is already typing.
    function fill(cfg) {
      for (const el of form.elements) {
        if (el.type === 'radio') el.checked = el.defaultChecked = el.value === cfg.mode;
        else if (el.type === 'number' && el.name in cfg) el.value = el.defaultValue = cfg[el.name];
      }
      filled = true;
      $('save').disabled = false;
    }

    function snack(text) {
      $('snack').textContent = text;
      $('snack').classList.add('show');
      clearTimeout(snackTimer);
      snackTimer = setTimeout(() => $('snack').classList.remove('show'), 5000);
    }

    function draw(hist) {
      lastHist = hist;
      if (!window.Chart || !hist.length) return;      // no internet: the page works without it
      const css = getComputedStyle(document.documentElement), c = n => css.getPropertyValue(n).trim();
      const set = (label, i, color, dash) => ({
        label, data: hist.map(h => h[i]), borderColor: color, backgroundColor: color,
        borderWidth: 2, borderDash: dash || [], pointRadius: 0, tension: 0
      });
      const data = {
        labels: hist.map(h => hhmm(h[0])),
        datasets: [set('Inviata', 2, c('--tertiary'), [6, 4]), set('Rete reale', 1, c('--on-surface-v')), set('Batteria', 3, c('--primary'))]
      };
      const text = c('--on-surface-v'), grid = c('--outline-v');
      const options = {
        animation: false, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
        plugins: { legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'line' } }, tooltip: { callbacks: { label: t => `${t.dataset.label}: ${W(t.parsed.y)}` } } },
        scales: {
          x: { ticks: { color: text, maxTicksLimit: 5, maxRotation: 0 }, grid: { display: false }, border: { color: grid } },
          y: { ticks: { color: text, maxTicksLimit: 6, callback: v => v + ' W' }, grid: { color: grid }, border: { display: false } }
        }
      };
      if (chart) { chart.data = data; chart.options = options; chart.update('none'); }
      else chart = new Chart($('chart'), { type: 'line', data, options });
    }

    let standbyNote = '', recalOn = false, recalBusy = false;
    function status(kind, title, text) {
      if (kind === 'hold' && standbyNote) text += '. ' + standbyNote;
      $('st-icon').setAttribute('d', ICON[kind]);
      // Only on change, or a screen reader repeats it at every refresh.
      if ($('st-title').textContent !== title) $('st-title').textContent = title;
      if ($('st-text').textContent !== text) $('st-text').textContent = text;
      $('status').classList.toggle('bad', kind === 'bad');
      $('status').classList.toggle('active', kind === 'charge' || kind === 'hold');
    }

    function show(d) {
      if (d.error) { status('bad', 'Raspberry non raggiungibile', d.error); return; }
      if (!filled && !document.body.classList.contains('dirty')) fill(d.cfg);
      const s = d.state, c = d.cfg, now = d.now;
      if (!s || now - s.ts > 15) {
        status('bad', 'Servizio fermo', 'meteo-shelly-emu non risponde: la batteria è senza contatore.');
        return;
      }
      // The battery is the client that is not this Pi's own test query.
      const ages = Object.entries(s.clients).filter(([ip]) => ip !== '127.0.0.1').map(e => e[1]);
      const age = ages.length ? Math.min(...ages) : null;
      const battOk = s.battery_ts && now - s.battery_ts <= 60;
      const active = s.charging && s.note === 'carica', hold = s.note === 'blocco scarica';
      // Sent its few W of grid charge, so it leaves Charge at 0 W for Standby.
      standbyNote = s.standby ? `Prende ${W(s.charge)} dalla rete a vuoto: le si mandano, così passa in Standby` : '';
      if (age === null || age > 30) status('bad', 'Batteria non collegata', 'Non sta interrogando lo Shelly simulato: controlla il contatore scelto nell\'app Marstek.');
      else if (s.sent_ts === null || now - s.sent_ts > 15) status('bad', 'Shelly vero non raggiungibile', 'Alla batteria non viene inviato nulla.');
      else if (s.forced) status('charge', 'Ricalibrazione', `Carica dalla rete a ${c.recal_w} W fino al 100%, avviata ${new Date(s.forced * 1000).toLocaleDateString('it-IT', { day: 'numeric', month: 'long' })} alle ${hhmm(s.forced)}` + (s.paused ? '; adesso sospesa: il prelievo ha superato 2000 W, riprende sotto 1000 W' : ''));
      else if (active) status('charge', `Carica dalla rete fino al ${c.soc_stop}%`, `Iniziata alle ${hhmm(s.since)}` + (s.limited ? ', ridotta per il prelievo massimo' : ''));
      else if (hold) status('hold', 'Scarica bloccata', `La carica dalla rete parte al ${c.soc_start}%`);
      else if (s.mode === 'inverno' && s.note !== 'letture reali') status(battOk ? 'ok' : 'bad', 'Inverno', s.note);
      else if (s.small) status('hold', 'Consumo basso', `Sotto ${c.min_discharge_w} W la batteria non scarica (fino al 99%)`);
      else if (s.capped && s.cap_why === 'calibrazione') status('hold', 'Calibrazione', `Non arriva al 100% dal ${new Date(s.full_ts * 1000).toLocaleDateString('it-IT', { day: 'numeric', month: 'long' })} alle ${hhmm(s.full_ts)}: non cede nulla, giorno e notte, finché il sole non la riempie`);
      else if (s.capped && s.cap_why === 'riserva') { const r = s.reserve || {}, sun = r.previsto_wh == null ? 'manca la previsione del sole per il giorno dopo' : `il sole previsto per il giorno dopo (${kWh(r.previsto_wh)}) non supera 4 kWh`; status('hold', 'Carica tenuta fino all\'alba', (r.floor ? `È scesa al ${r.floor}%` : `Al tramonto era al ${Math.round(r.soc)}%, sotto l'80%`) + ` e ${sun}: fino all'alba non cede nulla`); }
      else if (s.capped) status('hold', s.cap_why === 'solo carica' ? 'Solo carica fino al tramonto' : 'Scarica limitata', s.cap_why === 'solo carica' ? `Oggi il sole previsto (${kWh(s.solo && s.solo.previsto_wh)}) non basta a riempire la batteria (mancano ${kWh(s.solo && s.solo.manca_wh)}): fino al tramonto non cede nulla e si carica solo con il surplus del sole; si sblocca al ${c.solo_free_soc}%` : s.cap_why === 'mattina' ? `Sotto il ${c.morning_soc}% al mattino, con il sole, la batteria non cede nulla: si carica solo con il surplus del sole` : s.cap_why === 'pomeriggio' ? s.cap_w ? `Sotto il ${c.afternoon_soc}% nel pomeriggio la batteria cede al massimo quanto produce il sole (${W(s.cap_w)})` : `Sotto il ${c.afternoon_soc}% nel pomeriggio, con il sole sotto ${c.min_discharge_w} W, la batteria non cede nulla` : `Di notte la batteria cede al massimo ${W(s.cap_w)}, per arrivare alle 9 con ${s.reserve && s.reserve.floor ? `il ${s.reserve.floor}%, perché il giorno dopo è previsto poco sole` : '1 kWh'} (limite minimo ${c.night_max_w} W)`);
      else if (s.mode === 'inverno') status('ok', 'Inverno, letture reali', `Scarica bloccata dal ${c.soc_hold}%` + (s.night && s.night_cap_w ? `, adesso al massimo ${W(s.night_cap_w)}` : ''));
      else status('ok', 'Estate, letture reali', c.offset_w ? `Corrette di ${c.offset_w} W` : 'Nessuna modifica');

      $('real').textContent = W(s.real);
      $('real-sub').textContent = s.real == null ? '' : s.real >= 0 ? 'prelievo' : 'immissione';
      $('sent').textContent = W(s.sent);
      $('sent-sub').textContent = active || hold || s.small || s.capped || s.guard ? 'alterata' : c.offset_w ? 'corretta' : 'uguale alla reale';
      $('charge').textContent = s.charge == null ? '–' : W(Math.abs(s.charge));
      $('charge-sub').textContent = !battOk ? 'dato vecchio' : s.standby ? 'a vuoto dalla rete' : s.charge > 5 ? 'in carica' : s.charge < -5 ? 'in scarica' : 'ferma';
      $('soc').textContent = s.soc == null ? '–' : s.soc.toLocaleString('it-IT') + '%';
      $('lv').style.width = (s.soc || 0) + '%';
      const left = s.soc == null ? null : (100 - s.soc) * 51.2;      // Wh of its 5.12 kWh
      recalOn = !!s.forced;
      $('rc').textContent = recalOn ? 'Interrompi ricalibrazione' : 'Avvia ricalibrazione';
      $('rc').disabled = recalBusy || (!recalOn && (left === null || left <= 0));
      $('rc-text').textContent = `Carica la batteria dalla rete a ${c.recal_w} W fino al 100% senza mai scaricarla, poi torna alle regole normali. Sopra 2000 W di prelievo si sospende, riprende sotto 1000 W.` +
        (left > 0 ? ` Mancano ${kWh(left)}: almeno ${Math.max(1, Math.round(left / c.recal_w))} h.` : left === null ? '' : ' È già al 100%.') +
        (s.full_ts ? ` Ultimo 100%: ${new Date(s.full_ts * 1000).toLocaleDateString('it-IT', { day: 'numeric', month: 'long' })} alle ${hhmm(s.full_ts)}.` : '');
      const winter = s.mode === 'inverno';
      for (const k of ['start', 'hold', 'stop']) { $('t-' + k).hidden = !winter; $('t-' + k).style.left = c['soc_' + k] + '%'; }
      $('lv-text').textContent = (battOk ? '' : 'Dato vecchio. ') + (winter ? `Inizio carica ${c.soc_start}%, stop scarica ${c.soc_hold}%, fine carica ${c.soc_stop}%` : 'In Estate le soglie non sono attive');
      draw(s.history);
    }

    async function load() {
      if (document.hidden) return;
      try {
        const r = await fetch('meter.php?api=data', { cache: 'no-store', credentials: 'same-origin' });
        if (r.status === 401) { location.reload(); return; }   // login expired
        show(await r.json());
      }
      catch (e) { status('bad', 'Raspberry non raggiungibile', 'Riprovo tra poco.'); }
    }

    form.addEventListener('submit', async ev => {
      ev.preventDefault();
      $('save').disabled = true;
      try {
        const r = await (await fetch('meter.php?api=set', { method: 'POST', body: new FormData(form), credentials: 'same-origin' })).json();
        if (!r.ok) throw new Error(r.msg || 'Non salvato');
        // What was just saved becomes what "Annulla" goes back to.
        for (const el of form.elements) {
          if (el.type === 'radio') el.defaultChecked = el.value === r.cfg.mode;
          else if (el.type === 'number') el.defaultValue = r.cfg[el.name];
        }
        form.reset();
        document.body.classList.remove('dirty');
        filled = true;
        snack(r.msg);
        setTimeout(load, 2500);
      } catch (e) { snack(e instanceof TypeError ? 'Non salvato: server non raggiungibile' : e.message); }
      $('save').disabled = !filled;
    });
    $('rc').addEventListener('click', async () => {
      recalBusy = $('rc').disabled = true;
      try {
        const body = new FormData();
        body.append('on', recalOn ? '0' : '1');
        const r = await (await fetch('meter.php?api=calib', { method: 'POST', body, credentials: 'same-origin' })).json();
        if (!r.ok) throw new Error(r.msg || 'Non riuscito');
        snack(r.msg);
      } catch (e) { snack(e instanceof TypeError ? 'Non riuscito: server non raggiungibile' : e.message); }
      setTimeout(() => { recalBusy = false; load(); }, 2500);
    });
    // On the page, not the form: the recalibration power sits outside it.
    document.addEventListener('input', () => document.body.classList.add('dirty'));
    $('undo').addEventListener('click', () => { form.reset(); document.body.classList.remove('dirty'); });
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => draw(lastHist));
    document.addEventListener('visibilitychange', load);
    addEventListener('load', () => draw(lastHist));   // Chart.js may arrive after the data
    load();
    setInterval(load, 3000);
  </script>
</body>

</html>
