<?php
declare(strict_types=1);

// Visite: who opens the site and which pages. Rows come from the visite.js
// beacon (visite_beacon.php, see visite_lib.php), plus a one-off import of the
// Apache log before the beacon existed. No IP is stored, a visitor is a hash.
// Password-protected by Apache (.htaccess <Files "visite.php">), so nothing
// here checks a login.
//
// Hidden unless ?all=1: imported log rows whose browser never ran the page
// (bot=1), and bursts of identical one-second visits (>= 5 with the same
// page, device and browser in 10 min, no referrer) -- the same suspect rule
// as steplab.net's live dashboard: bots that do run JavaScript.
//
// While open, the page re-fetches itself every few seconds and swaps the
// [data-live] blocks and the chart data in place (no reload).

date_default_timezone_set('Europe/Rome');
require_once __DIR__ . '/visite_lib.php';
$link = visite_db();
header('X-Robots-Tag: noindex, nofollow');

const RANGES = [7 => '7 giorni', 30 => '30 giorni', 90 => '90 giorni'];
const SESSION_GAP = 1800;   // s: a new visit after 30 min of silence
const ONLINE = 75;
const DEV_ICON = ['mobile' => '📱', 'tablet' => '📲', 'desktop' => '🖥️'];
const DEV_NAME = ['mobile' => 'Telefono', 'tablet' => 'Tablet', 'desktop' => 'Computer'];          // s: heartbeat every 30 s, so seen in the last 75 s = online

const PAGE_NAMES = [
  '/index.php' => 'Home',   // the full dashboard until 2026-12-18, the weather page since
  '/fulldata.php' => 'Tutti i dati',
  '/grafico.php' => 'Grafico',
  '/previsioni.php' => 'Previsioni',
  '/energia_giorni.php' => 'Energia giorno per giorno',
  '/rendimento_classi.php' => 'Rendimento per classe',
  '/crono.php' => 'Cronotermostato',
  '/temp_stats.php' => 'Statistiche temperatura',
  '/dashboard.php' => 'Dashboard (Fluent)',
  '/energia.html' => 'Energia di casa',
  '/meteo.html' => 'Meteo Cesana',
];
const VAR_NAMES = [
  'temperatura' => 'Sole', 'tombra' => 'Ombra', 'tMobile' => 'Interno', 'press' => 'Pressione',
  'humidity' => 'Umidità', 'casa' => 'Consumo casa', 'pvPower' => 'FV', 'portata' => 'Piave',
];

function pageName(string $p): string
{
  $path = strtok($p, '?');
  $name = PAGE_NAMES[$path] ?? ltrim($path, '/');
  parse_str((string) parse_url($p, PHP_URL_QUERY), $q);
  if (isset($q['var'])) $name .= ' · ' . (VAR_NAMES[$q['var']] ?? $q['var']);
  if (isset($q['d'])) $name .= ' · ' . $q['d'];
  return $name;
}

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

$range = (int) ($_GET['r'] ?? 30);
if (!isset(RANGES[$range])) $range = 30;
$showAll = !empty($_GET['all']);
$q = static fn(array $extra = []) => '?' . http_build_query(array_merge(['r' => $range] + ($showAll ? ['all' => 1] : []), $extra));

$now = time();
$today0 = strtotime('today', $now);
$from = min($today0 - ($range - 1) * 86400, $now - 30 * 86400);   // KPIs need 30 days whatever the range
$rangeFrom = $today0 - ($range - 1) * 86400;

$rows = [];
$error = null;
if ($link instanceof mysqli) visite_schema($link);   // model/screen columns may not exist yet
$res = $link instanceof mysqli ? @$link->query(
  'SELECT ts, visitor, page, referrer, device, browser, os, last_ts, src, bot, country, model, screen FROM visite WHERE ts >= ' . (int) $from . ' ORDER BY ts'
) : false;
if ($res) {
  while ($r = $res->fetch_assoc()) {
    $r['ts'] = (int) $r['ts']; $r['last_ts'] = max((int) $r['last_ts'], $r['ts']); $r['bot'] = (int) $r['bot'];
    $r['mdl'] = visite_model_label((string) $r['model'], (string) $r['os'], (string) $r['screen']);
    $rows[] = $r;
  }
} else {
  $error = 'Tabella visite non disponibile';
}

/** Rows of the same visitor with gaps <= SESSION_GAP form one visit. */
function sessions(array $rows): array
{
  $out = []; $open = [];
  foreach ($rows as $idx => $r) {
    $i = $open[$r['visitor']] ?? null;
    if ($i !== null && $r['ts'] - $out[$i]['end'] <= SESSION_GAP) {
      $out[$i]['end'] = max($out[$i]['end'], $r['last_ts']);
      $out[$i]['pages'][] = $r['page'];
      $out[$i]['rows'][] = $idx;
      if ($out[$i]['mdl'] === '') $out[$i]['mdl'] = $r['mdl'];
    } else {
      $open[$r['visitor']] = count($out);
      $out[] = ['start' => $r['ts'], 'end' => $r['last_ts'], 'visitor' => $r['visitor'], 'pages' => [$r['page']],
        'rows' => [$idx], 'device' => $r['device'], 'os' => $r['os'], 'browser' => $r['browser'],
        'ref' => $r['referrer'], 'src' => $r['src'], 'country' => $r['country'], 'mdl' => $r['mdl']];
    }
  }
  return $out;
}

// Suspects: unverified log rows, and bursts of identical one-second visits.
$hidden = [];
foreach ($rows as $idx => $r) if ($r['bot']) $hidden[$idx] = 1;
$bucket = [];
foreach (sessions($rows) as $s) {
  if (count($s['rows']) !== 1 || $s['end'] - $s['start'] > 5 || $s['ref'] !== '' || $s['src'] !== 'js') continue;
  $bucket[$s['pages'][0] . '|' . $s['country'] . '|' . $s['device'] . '|' . $s['browser'] . '|' . intdiv($s['start'], 600)][] = $s['rows'][0];
}
foreach ($bucket as $ids) if (count($ids) >= 5) foreach ($ids as $idx) $hidden[$idx] = 1;
$hiddenVisitors = count(array_unique(array_map(static fn($i) => $rows[$i]['visitor'], array_keys($hidden))));
if (!$showAll) $rows = array_values(array_diff_key($rows, $hidden));

// Online now: beacon rows whose last heartbeat is recent, newest per visitor.
$online = [];
foreach ($rows as $r) {
  if ($r['src'] === 'js' && $r['last_ts'] >= $now - ONLINE) $online[$r['visitor']] = $r;
}

// ── KPI: oggi, 7, 30 giorni ──────────────────────────────────────────────
function kpi(array $rows, int $from): array
{
  $v = []; $n = 0;
  foreach ($rows as $r) if ($r['ts'] >= $from) { $n++; $v[$r['visitor']] = 1; }
  return ['views' => $n, 'visitors' => count($v)];
}
$k = [
  'Oggi' => kpi($rows, $today0),
  '7 giorni' => kpi($rows, $today0 - 6 * 86400),
  '30 giorni' => kpi($rows, $today0 - 29 * 86400),
];

// ── Per periodo scelto ──────────────────────────────────────────────────
$inRange = array_values(array_filter($rows, static fn($r) => $r['ts'] >= $rangeFrom));

$days = [];   // Y-m-d => [views, visitors set]
for ($t = $rangeFrom; $t <= $now; $t += 86400) $days[date('Y-m-d', $t)] = [0, []];
$pages = []; $refs = []; $dev = []; $brw = []; $oss = []; $ctr = []; $mdl = []; $hours = array_fill(0, 24, 0);
foreach ($inRange as $r) {
  $d = date('Y-m-d', $r['ts']);
  if (isset($days[$d])) { $days[$d][0]++; $days[$d][1][$r['visitor']] = 1; }
  $pages[$r['page']]['v'] = ($pages[$r['page']]['v'] ?? 0) + 1;
  $pages[$r['page']]['u'][$r['visitor']] = 1;
  if ($r['src'] === 'js') {   // time on page: only the beacon knows it
    $pages[$r['page']]['t'] = ($pages[$r['page']]['t'] ?? 0) + ($r['last_ts'] - $r['ts']);
    $pages[$r['page']]['n'] = ($pages[$r['page']]['n'] ?? 0) + 1;
  }
  $ref = $r['referrer'];
  if ($ref === '' || $ref[0] !== '/') {   // internal navigation is not a source
    $refs[$ref === '' ? 'Diretto / app' : $ref][$r['visitor']] = 1;
  }
  $dev[$r['device']][$r['visitor']] = 1;
  $brw[$r['browser']][$r['visitor']] = 1;
  $oss[$r['os']][$r['visitor']] = 1;
  $ctr[$r['country']][$r['visitor']] = 1;
  // Phones and tablets seen by the new beacon (it always sends the screen).
  if (($r['device'] !== 'desktop' || $r['model'] === 'iPad') && $r['screen'] !== '') $mdl[$r['mdl']][$r['visitor']] = 1;
  $hours[(int) date('G', $r['ts'])]++;
}
uasort($pages, static fn($a, $b) => $b['v'] <=> $a['v']);
$countSort = static function (array $a): array {
  $a = array_map('count', $a);
  arsort($a);
  return $a;
};
$refs = $countSort($refs); $dev = $countSort($dev); $brw = $countSort($brw); $oss = $countSort($oss);
$mdlVisitors = [];
foreach ($mdl as $set) $mdlVisitors += $set;
$mdlVisitors = count($mdlVisitors);
$ctr = $countSort($ctr); $mdl = $countSort($mdl);
$ctrNames = [];
foreach (array_keys($ctr) as $cc) $ctrNames[$cc] = visite_flag((string) $cc) . ' ' . visite_country_name((string) $cc);
$rangeVisitors = count(array_unique(array_column($inRange, 'visitor')));

// ── Ultime visite ──────────────────────────────────────────────────────
$sessions = array_slice(array_reverse(sessions($rows)), 0, 25);

function dur(int $s): string
{
  if ($s < 60) return $s . ' s';
  if ($s < 3600) return round($s / 60) . ' min';
  return floor($s / 3600) . ' h ' . str_pad((string) round(($s % 3600) / 60), 2, '0', STR_PAD_LEFT);
}


function bars(array $counts, int $total, ?array $names = null): string
{
  $out = '';
  $max = $counts ? max($counts) : 0;
  foreach (array_slice($counts, 0, 8, true) as $k => $n) {
    $label = $names[$k] ?? ($k === '' ? '—' : $k);
    $out .= '<div class="bar-row"><span class="bar-k">' . h((string) $label) . '</span>'
      . '<span class="bar-track"><span class="bar-fill" style="width:' . ($max ? round($n / $max * 100) : 0) . '%"></span></span>'
      . '<span class="bar-v">' . $n . ($total ? ' <small>' . round($n / $total * 100) . '%</small>' : '') . '</span></div>';
  }
  return $out ?: '<p class="empty">Nessun dato</p>';
}

function ago(int $t, int $now, int $today0): string
{
  if ($t >= $today0) return 'oggi ' . date('H:i', $t);
  if ($t >= $today0 - 86400) return 'ieri ' . date('H:i', $t);
  return date('j/n H:i', $t);
}
?>
<!doctype html>
<html lang="it">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="robots" content="noindex, nofollow">
  <meta name="theme-color" content="#f9f9ff">
  <title>Visite · Stazione Meteo Cesana</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Roboto+Flex:opsz,wght@8..144,400..700&display=swap" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
  <style>
    :root {
      --md-primary: #415f91;
      --md-primary-container: #d6e3ff;
      --md-secondary-container: #dae2f9;
      --md-on-secondary-container: #3e4759;
      --md-surface: #f9f9ff;
      --md-surface-container-lowest: #ffffff;
      --md-surface-container: #ededf4;
      --md-on-surface: #191c20;
      --md-on-surface-variant: #44474e;
      --md-outline: #74777f;
      --md-outline-variant: #c4c6d0;
    }

    * { box-sizing: border-box; margin: 0; padding: 0; }

    body {
      font-family: 'Roboto Flex', Roboto, system-ui, sans-serif;
      background: var(--md-surface);
      color: var(--md-on-surface);
      padding: 0 16px 32px;
      padding-left: max(16px, env(safe-area-inset-left));
      padding-right: max(16px, env(safe-area-inset-right));
      -webkit-font-smoothing: antialiased;
    }

    .wrap { max-width: 980px; margin: 0 auto; }

    header {
      position: sticky; top: 0; z-index: 5;
      display: flex; align-items: center; gap: 4px;
      margin: 0 -16px 8px; padding: 8px;
      padding-top: max(8px, env(safe-area-inset-top));
      background: var(--md-surface);
    }

    .icon-btn {
      width: 48px; height: 48px; display: inline-flex; align-items: center; justify-content: center;
      border-radius: 50%; color: var(--md-on-surface); text-decoration: none;
    }
    .icon-btn:active { background: rgba(25, 28, 32, .1); }
    .icon-btn svg { width: 24px; height: 24px; }
    header h1 { font-size: 1.375rem; font-weight: 400; line-height: 1.75rem; }

    .kpis { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 12px; }

    .kpi {
      background: var(--md-primary-container);
      border-radius: 16px;
      padding: 12px;
    }

    .kpi-label { font-size: .75rem; font-weight: 500; color: var(--md-on-surface-variant); }
    .kpi-val { font-size: 1.75rem; font-weight: 400; line-height: 1.2; font-variant-numeric: tabular-nums; }
    .kpi-sub { font-size: .75rem; color: var(--md-on-surface-variant); }

    .seg {
      display: flex; margin: 4px 0 12px;
      border: 1px solid var(--md-outline); border-radius: 20px; overflow: hidden;
    }
    .seg a {
      flex: 1; height: 40px; display: flex; align-items: center; justify-content: center; gap: 6px;
      font-size: .875rem; font-weight: 500; color: var(--md-on-surface); text-decoration: none;
    }
    .seg a + a { border-left: 1px solid var(--md-outline); }
    .seg a.on { background: var(--md-secondary-container); color: var(--md-on-secondary-container); }
    .seg a.on::before { content: '✓'; }

    .card {
      background: var(--md-surface-container-lowest);
      border: 1px solid color-mix(in srgb, var(--md-outline-variant) 60%, transparent);
      border-radius: 16px;
      padding: 16px;
      margin-bottom: 12px;
      min-width: 0;
    }

    .card h2 { font-size: .875rem; font-weight: 500; color: var(--md-on-surface-variant); margin-bottom: 10px; }
    .card h2 small { font-weight: 400; }

    .chart { position: relative; height: 220px; }
    .chart.small { height: 150px; }

    table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
    th, td { padding: 8px 4px; text-align: right; border-bottom: 1px solid color-mix(in srgb, var(--md-outline-variant) 60%, transparent); font-size: .875rem; }
    tr:last-child td, tr:last-child th { border-bottom: 0; }
    thead th { font-size: .6875rem; font-weight: 500; color: var(--md-on-surface-variant); padding-top: 0; }
    td:first-child, th:first-child { text-align: left; }
    td.pg { overflow-wrap: anywhere; }

    .bar-row { display: grid; grid-template-columns: minmax(0, 7.5em) 1fr auto; align-items: center; gap: 8px; padding: 4px 0; font-size: .875rem; }
    .bar-k { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .bar-track { height: 8px; border-radius: 4px; background: var(--md-surface-container); overflow: hidden; }
    .bar-fill { display: block; height: 100%; border-radius: 4px; background: var(--md-primary); }
    .bar-v { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
    .bar-v small { color: var(--md-on-surface-variant); }

    .visit { padding: 10px 0; border-bottom: 1px solid color-mix(in srgb, var(--md-outline-variant) 60%, transparent); }
    .visit:last-child { border-bottom: 0; }
    .visit-head { display: flex; justify-content: space-between; gap: 8px; font-size: .875rem; }
    .visit-head b { font-weight: 500; }
    .visit-meta { font-size: .75rem; color: var(--md-on-surface-variant); white-space: nowrap; }
    .visit-pages { margin-top: 4px; display: flex; flex-wrap: wrap; gap: 4px; }
    .chip {
      font-size: .75rem; padding: 2px 8px; border-radius: 8px;
      border: 1px solid var(--md-outline-variant); color: var(--md-on-surface-variant);
    }
    .who { font-family: ui-monospace, monospace; font-size: .75rem; color: var(--md-outline); }

    .empty { color: var(--md-on-surface-variant); font-size: .875rem; }
    .note a { color: var(--md-primary); }

    .online h2 { display: flex; align-items: center; gap: 8px; }
    .dot { width: 10px; height: 10px; border-radius: 50%; background: var(--md-outline-variant); }
    .dot.on { background: #16a34a; box-shadow: 0 0 0 0 rgba(22, 163, 74, .45); animation: live 2s infinite; }
    @keyframes live { 70% { box-shadow: 0 0 0 8px rgba(22, 163, 74, 0); } 100% { box-shadow: 0 0 0 0 rgba(22, 163, 74, 0); } }
    .online-row { display: flex; justify-content: space-between; gap: 8px; padding: 6px 0; font-size: .875rem; flex-wrap: wrap; }
    .note { font-size: .75rem; color: var(--md-on-surface-variant); margin-top: 12px; text-align: center; }

    @media (min-width: 760px) {
      .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
      .grid2 > .card { margin-bottom: 0; }
      .grid2 { margin-bottom: 12px; }
    }
  </style>
</head>

<body>
  <div class="wrap">
    <header>
      <a class="icon-btn" href="fulldata.php" aria-label="Torna alla dashboard">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M19 12H5M12 19l-7-7 7-7" />
        </svg>
      </a>
      <h1>Visite</h1>
    </header>

    <?php if ($error): ?>
      <div class="card"><p class="empty"><?php echo h($error); ?></p></div>
    <?php endif; ?>

    <section class="card online" id="l-online" data-live>
      <h2><span class="dot<?php echo $online ? ' on' : ''; ?>"></span> Online adesso · <?php echo count($online); ?></h2>
      <?php if (!$online): ?>
        <p class="empty">Nessuno in questo momento.</p>
      <?php else: foreach ($online as $o): ?>
        <div class="online-row">
          <span><?php echo visite_flag($o['country']); ?> <?php echo DEV_ICON[$o['device']] ?? ''; ?> <?php echo h(pageName($o['page'])); ?></span>
          <span class="visit-meta"><?php echo h(($o['mdl'] !== '' ? $o['mdl'] . ' · ' : '') . $o['os'] . ' · ' . $o['browser']); ?> · da <?php echo dur($now - $o['ts']); ?></span>
        </div>
      <?php endforeach; endif; ?>
    </section>

    <div class="kpis" id="l-kpis" data-live>
      <?php foreach ($k as $label => $v): ?>
        <div class="kpi">
          <div class="kpi-label"><?php echo $label; ?></div>
          <div class="kpi-val"><?php echo $v['visitors']; ?></div>
          <div class="kpi-sub"><?php echo $v['visitors'] === 1 ? 'visitatore' : 'visitatori'; ?> · <?php echo $v['views']; ?> pagine</div>
        </div>
      <?php endforeach; ?>
    </div>

    <nav class="seg" aria-label="Periodo">
      <?php foreach (RANGES as $r => $name): ?>
        <a href="<?php echo h($q(['r' => $r])); ?>" class="<?php echo $r === $range ? 'on' : ''; ?>"><?php echo $name; ?></a>
      <?php endforeach; ?>
    </nav>

    <section class="card">
      <h2>Visitatori e pagine al giorno</h2>
      <div class="chart"><canvas id="c-days"></canvas></div>
    </section>

    <div class="grid2">
      <section class="card" id="l-pages" data-live>
        <h2>Pagine più viste <small>· <?php echo RANGES[$range]; ?></small></h2>
        <?php if ($pages): ?>
          <table>
            <thead><tr><th>Pagina</th><th>Viste</th><th>Visitatori</th><th>Tempo medio</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($pages, 0, 15, true) as $p => $s): ?>
                <tr><td class="pg"><?php echo h(pageName($p)); ?></td><td><?php echo $s['v']; ?></td><td><?php echo count($s['u']); ?></td>
                  <td><?php echo !empty($s['n']) ? dur((int) round($s['t'] / $s['n'])) : '—'; ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php else: ?><p class="empty">Nessuna visita</p><?php endif; ?>
      </section>

      <section class="card" id="l-refs" data-live>
        <h2>Provenienza <small>· visitatori</small></h2>
        <?php echo bars($refs, $rangeVisitors); ?>
        <h2 style="margin-top:14px">Nazioni <small>· visitatori</small></h2>
        <?php echo bars($ctr, $rangeVisitors, $ctrNames); ?>
      </section>
    </div>

    <div class="grid2">
      <section class="card" id="l-dev" data-live>
        <h2>Dispositivi</h2>
        <?php echo bars($dev, $rangeVisitors, DEV_NAME); ?>
        <h2 style="margin-top:14px">Sistema</h2>
        <?php echo bars($oss, $rangeVisitors); ?>
        <h2 style="margin-top:14px">Browser</h2>
        <?php echo bars($brw, $rangeVisitors); ?>
        <h2 style="margin-top:14px">Modelli <small>· telefoni e tablet</small></h2>
        <?php echo bars($mdl, $mdlVisitors, ['' => 'Non rilevabile']); ?>
      </section>

      <section class="card">
        <h2>Ore del giorno <small>· pagine viste</small></h2>
        <div class="chart small"><canvas id="c-hours"></canvas></div>
      </section>
    </div>

    <section class="card" id="l-visits" data-live>
      <h2>Ultime visite</h2>
      <?php if (!$sessions): ?><p class="empty">Nessuna visita</p><?php endif; ?>
      <?php foreach ($sessions as $s): ?>
        <div class="visit">
          <div class="visit-head">
            <span><?php echo visite_flag($s['country']); ?> <?php echo DEV_ICON[$s['device']] ?? ''; ?> <b><?php echo ago($s['start'], $now, $today0); ?></b>
              <?php if ($s['end'] > $s['start']): ?><span class="visit-meta"> · <?php echo dur($s['end'] - $s['start']); ?></span><?php endif; ?></span>
            <span class="visit-meta"><?php
              // iPadOS Safari poses as a Mac: the model says it is a tablet.
              $devName = str_starts_with($s['mdl'], 'iPad') ? DEV_NAME['tablet'] : (DEV_NAME[$s['device']] ?? $s['device']);
              echo h($devName . ' · ' . ($s['mdl'] !== '' ? $s['mdl'] . ' · ' : '') . $s['os'] . ' · ' . $s['browser']);
            ?> <span class="who">#<?php echo substr($s['visitor'], 0, 4); ?></span></span>
          </div>
          <div class="visit-pages">
            <?php
              // Consecutive repeats (reloads) shown once, with a count.
              $seq = [];
              foreach ($s['pages'] as $p) {
                $last = count($seq) - 1;
                if ($last >= 0 && $seq[$last][0] === $p) $seq[$last][1]++; else $seq[] = [$p, 1];
              }
              foreach (array_slice($seq, 0, 12) as [$p, $n]):
            ?>
              <span class="chip"><?php echo h(pageName($p)) . ($n > 1 ? ' ×' . $n : ''); ?></span>
            <?php endforeach; ?>
            <?php if ($s['ref'] !== '' && $s['ref'][0] !== '/'): ?><span class="chip">da <?php echo h($s['ref']); ?></span><?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </section>

    <p class="note" id="l-note" data-live>
      Contati solo i browser che eseguono la pagina (come su steplab.net): i bot che scaricano l'HTML non arrivano qui.
      Nessun cookie e nessun indirizzo IP salvato (un visitatore è un codice anonimo).
      Prima del <?php echo date('j/n', VISITE_JS_SINCE); ?> i dati vengono dai log del server.
      Nazione da <a href="https://db-ip.com" rel="noopener">IP Geolocation by DB-IP</a> (CC BY 4.0).
      Aggiornata in tempo reale.<br>
      <?php if ($showAll): ?>
        <a href="<?php echo h('?r=' . $range); ?>">Nascondi i non verificati</a>
      <?php elseif ($hiddenVisitors): ?>
        <a href="<?php echo h($q(['all' => 1])); ?>">Mostra anche <?php echo $hiddenVisitors; ?> visitatori non verificati (probabili bot)</a>
      <?php endif; ?>
    </p>
  </div>

  <script type="application/json" id="chart-data"><?php echo json_encode([
    'days' => array_map(static fn($d, $v) => ['d' => $d, 'views' => $v[0], 'visitors' => count($v[1])], array_keys($days), $days),
    'hours' => $hours,
  ], JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
  <script>
    (function () {
      var cd = JSON.parse(document.getElementById('chart-data').textContent);
      var days = cd.days, hours = cd.hours;
      var grid = { color: 'rgba(196,198,208,.45)' }, tick = { color: '#44474e' };
      var dayLabel = function (s) {
        var p = s.split('-'), d = new Date(+p[0], +p[1] - 1, +p[2]);
        return d.toLocaleDateString('it-IT', days.length > 31 ? { day: 'numeric', month: 'numeric' } : { weekday: 'short', day: 'numeric' });
      };
      var cDays = new Chart(document.getElementById('c-days'), {
        data: {
          labels: days.map(function (x) { return dayLabel(x.d); }),
          datasets: [
            { type: 'bar', label: 'Pagine', data: days.map(function (x) { return x.views; }), backgroundColor: '#d6e3ff', borderRadius: 4, order: 2 },
            { type: 'line', label: 'Visitatori', data: days.map(function (x) { return x.visitors; }), borderColor: '#415f91', backgroundColor: '#415f91', borderWidth: 2, pointRadius: days.length > 31 ? 0 : 2, tension: 0.25, order: 1 }
          ]
        },
        options: {
          maintainAspectRatio: false, animation: false,
          interaction: { mode: 'index', intersect: false },
          plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, color: '#44474e' } } },
          scales: { x: { grid: { display: false }, ticks: Object.assign({ maxRotation: 0, autoSkipPadding: 8 }, tick) }, y: { beginAtZero: true, grid: grid, ticks: Object.assign({ precision: 0 }, tick) } }
        }
      });
      var cHours = new Chart(document.getElementById('c-hours'), {
        type: 'bar',
        data: { labels: hours.map(function (_, i) { return i; }), datasets: [{ data: hours, backgroundColor: '#415f91', borderRadius: 3 }] },
        options: {
          maintainAspectRatio: false, animation: false,
          plugins: { legend: { display: false }, tooltip: { callbacks: { title: function (it) { return it[0].label + ':00–' + it[0].label + ':59'; } } } },
          scales: { x: { grid: { display: false }, ticks: Object.assign({ maxRotation: 0, autoSkip: true, autoSkipPadding: 4 }, tick) }, y: { beginAtZero: true, grid: grid, ticks: Object.assign({ precision: 0 }, tick) } }
        }
      });

      // Live: re-fetch this page and swap the [data-live] blocks and chart data.
      var LIVE_MS = 5000, busy = false;
      function refresh() {
        if (busy || document.hidden) return;
        busy = true;
        fetch(location.href, { cache: 'no-store', credentials: 'same-origin' })
          .then(function (r) { return r.ok ? r.text() : Promise.reject(r.status); })
          .then(function (html) {
            var doc = new DOMParser().parseFromString(html, 'text/html');
            document.querySelectorAll('[data-live]').forEach(function (el) {
              var nu = doc.getElementById(el.id);
              if (nu && nu.innerHTML !== el.innerHTML) el.innerHTML = nu.innerHTML;
            });
            var nd = doc.getElementById('chart-data');
            if (nd) {
              var d = JSON.parse(nd.textContent);
              cDays.data.labels = d.days.map(function (x) { return dayLabel(x.d); });
              cDays.data.datasets[0].data = d.days.map(function (x) { return x.views; });
              cDays.data.datasets[1].data = d.days.map(function (x) { return x.visitors; });
              cDays.update('none');
              cHours.data.datasets[0].data = d.hours;
              cHours.update('none');
            }
          })
          .catch(function () {})
          .then(function () { busy = false; });
      }
      setInterval(refresh, LIVE_MS);
      document.addEventListener('visibilitychange', refresh);
    })();
  </script>
</body>

</html>
