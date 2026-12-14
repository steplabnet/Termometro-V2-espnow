<?php
declare(strict_types=1);

// Visite: who opens the site and which pages. Rows come from
// visite_collect.php (root cron, from Apache's access log, every 10 min); no
// IP is stored, a visitor is a hash. Password-protected by Apache (.htaccess
// <Files "visite.php">), so nothing here checks a login.

date_default_timezone_set('Europe/Rome');
require_once 'connessione.php';   // $link
header('X-Robots-Tag: noindex, nofollow');

const RANGES = [7 => '7 giorni', 30 => '30 giorni', 90 => '90 giorni'];
const SESSION_GAP = 1800;   // s: a new visit after 30 min of silence

const PAGE_NAMES = [
  '/index.php' => 'Dashboard',
  '/grafico.php' => 'Grafico',
  '/previsioni.php' => 'Previsioni',
  '/energia_giorni.php' => 'Energia giorno per giorno',
  '/rendimento_classi.php' => 'Rendimento per classe',
  '/crono.php' => 'Cronotermostato',
  '/temp_stats.php' => 'Statistiche temperatura',
  '/dashboard.php' => 'Dashboard (Fluent)',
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

$now = time();
$today0 = strtotime('today', $now);
$from = min($today0 - ($range - 1) * 86400, $now - 30 * 86400);   // KPIs need 30 days whatever the range
$rangeFrom = $today0 - ($range - 1) * 86400;

$rows = [];
$error = null;
$res = $link instanceof mysqli ? @$link->query(
  'SELECT ts, visitor, page, referrer, device, browser, os FROM visite WHERE ts >= ' . (int) $from . ' ORDER BY ts'
) : false;
if ($res) {
  while ($r = $res->fetch_assoc()) { $r['ts'] = (int) $r['ts']; $rows[] = $r; }
} else {
  $error = 'Tabella visite non disponibile (il raccoglitore non ha ancora girato?)';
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
$pages = []; $refs = []; $dev = []; $brw = []; $oss = []; $hours = array_fill(0, 24, 0);
foreach ($inRange as $r) {
  $d = date('Y-m-d', $r['ts']);
  if (isset($days[$d])) { $days[$d][0]++; $days[$d][1][$r['visitor']] = 1; }
  $pages[$r['page']]['v'] = ($pages[$r['page']]['v'] ?? 0) + 1;
  $pages[$r['page']]['u'][$r['visitor']] = 1;
  $ref = $r['referrer'];
  if ($ref === '' || $ref[0] !== '/') {   // internal navigation is not a source
    $refs[$ref === '' ? 'Diretto / app' : $ref][$r['visitor']] = 1;
  }
  $dev[$r['device']][$r['visitor']] = 1;
  $brw[$r['browser']][$r['visitor']] = 1;
  $oss[$r['os']][$r['visitor']] = 1;
  $hours[(int) date('G', $r['ts'])]++;
}
uasort($pages, static fn($a, $b) => $b['v'] <=> $a['v']);
$countSort = static function (array $a): array {
  $a = array_map('count', $a);
  arsort($a);
  return $a;
};
$refs = $countSort($refs); $dev = $countSort($dev); $brw = $countSort($brw); $oss = $countSort($oss);
$rangeVisitors = count(array_unique(array_column($inRange, 'visitor')));

// ── Ultime visite: righe dello stesso visitatore entro 30 min = una visita ──
$sessions = [];
$open = [];   // visitor => index in $sessions
foreach ($rows as $r) {
  $i = $open[$r['visitor']] ?? null;
  if ($i !== null && $r['ts'] - $sessions[$i]['end'] <= SESSION_GAP) {
    $sessions[$i]['end'] = $r['ts'];
    $sessions[$i]['pages'][] = $r['page'];
  } else {
    $open[$r['visitor']] = count($sessions);
    $sessions[] = ['start' => $r['ts'], 'end' => $r['ts'], 'visitor' => $r['visitor'], 'pages' => [$r['page']],
      'device' => $r['device'], 'os' => $r['os'], 'browser' => $r['browser'], 'ref' => $r['referrer']];
  }
}
$sessions = array_slice(array_reverse($sessions), 0, 25);

$devIcon = ['mobile' => '📱', 'tablet' => '📲', 'desktop' => '🖥️'];
$devName = ['mobile' => 'Telefono', 'tablet' => 'Tablet', 'desktop' => 'Computer'];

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
      <a class="icon-btn" href="index.php" aria-label="Torna alla dashboard">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M19 12H5M12 19l-7-7 7-7" />
        </svg>
      </a>
      <h1>Visite</h1>
    </header>

    <?php if ($error): ?>
      <div class="card"><p class="empty"><?php echo h($error); ?></p></div>
    <?php endif; ?>

    <div class="kpis">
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
        <a href="?r=<?php echo $r; ?>" class="<?php echo $r === $range ? 'on' : ''; ?>"><?php echo $name; ?></a>
      <?php endforeach; ?>
    </nav>

    <section class="card">
      <h2>Visitatori e pagine al giorno</h2>
      <div class="chart"><canvas id="c-days"></canvas></div>
    </section>

    <div class="grid2">
      <section class="card">
        <h2>Pagine più viste <small>· <?php echo RANGES[$range]; ?></small></h2>
        <?php if ($pages): ?>
          <table>
            <thead><tr><th>Pagina</th><th>Viste</th><th>Visitatori</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($pages, 0, 15, true) as $p => $s): ?>
                <tr><td class="pg"><?php echo h(pageName($p)); ?></td><td><?php echo $s['v']; ?></td><td><?php echo count($s['u']); ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php else: ?><p class="empty">Nessuna visita</p><?php endif; ?>
      </section>

      <section class="card">
        <h2>Provenienza <small>· visitatori</small></h2>
        <?php echo bars($refs, $rangeVisitors); ?>
      </section>
    </div>

    <div class="grid2">
      <section class="card">
        <h2>Dispositivi</h2>
        <?php echo bars($dev, $rangeVisitors, $devName); ?>
        <h2 style="margin-top:14px">Sistema</h2>
        <?php echo bars($oss, $rangeVisitors); ?>
        <h2 style="margin-top:14px">Browser</h2>
        <?php echo bars($brw, $rangeVisitors); ?>
      </section>

      <section class="card">
        <h2>Ore del giorno <small>· pagine viste</small></h2>
        <div class="chart small"><canvas id="c-hours"></canvas></div>
      </section>
    </div>

    <section class="card">
      <h2>Ultime visite</h2>
      <?php if (!$sessions): ?><p class="empty">Nessuna visita</p><?php endif; ?>
      <?php foreach ($sessions as $s): ?>
        <div class="visit">
          <div class="visit-head">
            <span><?php echo $devIcon[$s['device']] ?? ''; ?> <b><?php echo ago($s['start'], $now, $today0); ?></b>
              <?php if ($s['end'] - $s['start'] >= 60): ?><span class="visit-meta"> · <?php echo round(($s['end'] - $s['start']) / 60); ?> min</span><?php endif; ?></span>
            <span class="visit-meta"><?php echo h($s['os'] . ' · ' . $s['browser']); ?> <span class="who">#<?php echo substr($s['visitor'], 0, 4); ?></span></span>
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

    <p class="note">Dai log del server, aggiornati ogni 10 minuti. Bot, dispositivi e richieste automatiche esclusi;
      nessun indirizzo IP salvato (un visitatore è un codice anonimo).</p>
  </div>

  <script>
    (function () {
      var days = <?php echo json_encode(array_map(static fn($d, $v) => ['d' => $d, 'views' => $v[0], 'visitors' => count($v[1])], array_keys($days), $days)); ?>;
      var hours = <?php echo json_encode($hours); ?>;
      var grid = { color: 'rgba(196,198,208,.45)' }, tick = { color: '#44474e' };
      var dayLabel = function (s) {
        var p = s.split('-'), d = new Date(+p[0], +p[1] - 1, +p[2]);
        return d.toLocaleDateString('it-IT', days.length > 31 ? { day: 'numeric', month: 'numeric' } : { weekday: 'short', day: 'numeric' });
      };
      new Chart(document.getElementById('c-days'), {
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
      new Chart(document.getElementById('c-hours'), {
        type: 'bar',
        data: { labels: hours.map(function (_, i) { return i; }), datasets: [{ data: hours, backgroundColor: '#415f91', borderRadius: 3 }] },
        options: {
          maintainAspectRatio: false, animation: false,
          plugins: { legend: { display: false }, tooltip: { callbacks: { title: function (it) { return it[0].label + ':00–' + it[0].label + ':59'; } } } },
          scales: { x: { grid: { display: false }, ticks: Object.assign({ maxRotation: 0, autoSkip: true, autoSkipPadding: 4 }, tick) }, y: { beginAtZero: true, grid: grid, ticks: Object.assign({ precision: 0 }, tick) } }
        }
      });
    })();
  </script>
</body>

</html>
