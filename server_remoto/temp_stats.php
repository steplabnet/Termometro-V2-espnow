<?php
declare(strict_types=1);

// Statistiche di una temperatura (Sole / Ombra / Interno): le carte
// temperatura di index.php portano qui.
//
//   - confronto con ieri alla stessa ora: valore attuale, e min / max / media
//     da mezzanotte contro la stessa finestra di ieri (00:00 -> stessa ora);
//   - min (con quando), max, media di ultime 24 ore, ultimi 7 giorni, mese in
//     corso e mese precedente;
//   - grafico delle ultime 24 ore sovrapposto alle 24 precedenti.
//
// Una sola query su dati_meteo (indice su `data`) dall'inizio del mese scorso:
// ~9000 righe al massimo, il resto si calcola qui.

date_default_timezone_set('Europe/Rome');   // il PHP del server e' in UTC
require_once 'connessione.php';             // $link

const SENSORS = [
  'temperatura' => ['label' => 'Sole',    'title' => 'Temperatura Sole',    'color' => '#ef4444'],
  'tombra'      => ['label' => 'Ombra',   'title' => 'Temperatura Ombra',   'color' => '#14b8a6'],
  'tMobile'     => ['label' => 'Interno', 'title' => 'Temperatura Interno', 'color' => '#f59e0b'],
];
const GAP = 1500;   // s: righe ogni 10 min, oltre 25 min il grafico si interrompe

$var = $_GET['var'] ?? 'temperatura';
if (!isset(SENSORS[$var])) $var = 'temperatura';
$S = SENSORS[$var];

$now = time();
$today0 = strtotime('today', $now);
$yest0 = strtotime('yesterday', $now);
$month0 = strtotime(date('Y-m-01', $now));
$prevMonth0 = strtotime('first day of previous month 00:00', $now);

// ── dati ──────────────────────────────────────────────────────────────────
$rows = [];   // [ts, value] in ordine di tempo
if ($link instanceof mysqli) {
  // $var e' una delle chiavi di SENSORS, mai l'input grezzo.
  $sql = "SELECT data, `$var` AS v FROM dati_meteo WHERE data >= " . (int) $prevMonth0 . " ORDER BY data";
  if ($res = $link->query($sql)) {
    while ($r = $res->fetch_row()) {
      if (!is_numeric($r[1])) continue;
      $v = (float) $r[1];
      if ($v < -50) continue;   // valore sentinella del sensore
      $rows[] = [(int) $r[0], $v];
    }
    $res->free();
  }
}

/** min / max (con l'ora) e media delle righe con $from <= ts < $to. */
function stats(array $rows, int $from, int $to): ?array
{
  $n = 0; $sum = 0.0; $min = null; $max = null;
  foreach ($rows as [$t, $v]) {
    if ($t < $from || $t >= $to) continue;
    $n++; $sum += $v;
    if ($min === null || $v < $min[1]) $min = [$t, $v];
    if ($max === null || $v > $max[1]) $max = [$t, $v];
  }
  return $n ? ['n' => $n, 'min' => $min, 'max' => $max, 'avg' => $sum / $n] : null;
}

/** La riga piu' vicina a $t entro $tol secondi, o null. */
function nearest(array $rows, int $t, int $tol = 900): ?array
{
  $best = null;
  foreach ($rows as $r) {
    $d = abs($r[0] - $t);
    if ($d <= $tol && ($best === null || $d < abs($best[0] - $t))) $best = $r;
  }
  return $best;
}

$last = $rows ? $rows[count($rows) - 1] : null;
// "adesso" e' l'ultima lettura: il confronto con ieri si fa alla SUA ora,
// non a quella della pagina, cosi' un ritardo di upload non sposta tutto.
$ref = $last ? $last[0] : $now;
$yestSame = nearest($rows, $ref - 86400);

$todaySoFar = stats($rows, $today0, $ref + 1);
$yestSoFar = stats($rows, $yest0, $ref - 86400 + 1);

$periods = [
  // Nomi corti: su un telefono da 360 px la prima colonna non deve andare a
  // capo. L'anno compare solo quando il mese scorso e' in un altro anno.
  ['24 ore',   stats($rows, $now - 86400, $now + 1),  'd'],
  ['7 giorni', stats($rows, $now - 7 * 86400, $now + 1), 'w'],
  [ucfirst(itMonth($month0, false)), stats($rows, $month0, $now + 1), 'm'],
  [ucfirst(itMonth($prevMonth0, date('Y', $prevMonth0) !== date('Y', $now))), stats($rows, $prevMonth0, $month0), 'm'],
];

function itMonth(int $ts, bool $year): string
{
  static $m = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio',
    'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
  return $m[(int) date('n', $ts) - 1] . ($year ? ' ' . date('Y', $ts) : '');
}

// ── formattazione ────────────────────────────────────────────────────────
function t1(?float $v): string { return $v === null ? '—' : number_format($v, 1, ',', '') . '°'; }

function delta(?float $a, ?float $b): string
{
  if ($a === null || $b === null) return '<span class="d0">—</span>';
  $d = round($a - $b, 1);
  if ($d == 0) return '<span class="d0">=</span>';
  $cls = $d > 0 ? 'dup' : 'ddn';
  return '<span class="' . $cls . '">' . ($d > 0 ? '▲ +' : '▼ ') . number_format($d, 1, ',', '') . '°</span>';
}

/** Quando: ora sola se oggi, "ieri HH:MM", altrimenti giorno e ora. */
function when(int $t, int $today0, string $kind): string
{
  if ($t >= $today0) return date('H:i', $t);
  if ($t >= $today0 - 86400) return 'ieri ' . date('H:i', $t);
  static $g = ['dom', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab'];
  return ($kind === 'w' ? $g[(int) date('w', $t)] . ' ' : '') . date('j/n H:i', $t);
}

// ── serie del grafico: ultime 24 ore e le 24 prima, spostate di un giorno ──
function series(array $rows, int $from, int $to, int $shift): array
{
  $out = []; $prev = null;
  foreach ($rows as [$t, $v]) {
    if ($t < $from || $t > $to) continue;
    if ($prev !== null && $t - $prev > GAP) $out[] = ['x' => ($prev + 1 + $shift) * 1000, 'y' => null];
    $out[] = ['x' => ($t + $shift) * 1000, 'y' => $v];
    $prev = $t;
  }
  return $out;
}
$serToday = series($rows, $now - 86400, $now, 0);
$serYest = series($rows, $now - 2 * 86400, $now - 86400, 86400);
?>
<!doctype html>
<html lang="it">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#f9f9ff">
  <title><?php echo $S['title']; ?> · Statistiche</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Roboto+Flex:opsz,wght@8..144,400..700&display=swap" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
  <style>
    /* Stessi token Material 3 del layout telefono di index.php. */
    :root {
      --md-primary: #415f91;
      --md-secondary-container: #dae2f9;
      --md-on-secondary-container: #3e4759;
      --md-surface: #f9f9ff;
      --md-surface-container-lowest: #ffffff;
      --md-surface-container: #ededf4;
      --md-on-surface: #191c20;
      --md-on-surface-variant: #44474e;
      --md-outline: #74777f;
      --md-outline-variant: #c4c6d0;
      --c: <?php echo $S['color']; ?>;
      --up: #dc2626;
      --down: #2563eb;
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

    .wrap { max-width: 860px; margin: 0 auto; }

    /* Top app bar con freccia indietro. */
    header {
      position: sticky;
      top: 0;
      z-index: 5;
      display: flex;
      align-items: center;
      gap: 4px;
      margin: 0 -16px 8px;
      padding: 8px 8px;
      padding-top: max(8px, env(safe-area-inset-top));
      background: var(--md-surface);
    }

    .icon-btn {
      width: 48px;
      height: 48px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      border-radius: 50%;
      color: var(--md-on-surface);
      text-decoration: none;
    }

    .icon-btn:active { background: rgba(25, 28, 32, .1); }
    .icon-btn svg { width: 24px; height: 24px; }

    header h1 { font-size: 1.375rem; font-weight: 400; line-height: 1.75rem; }

    /* Segmented button: Sole / Ombra / Interno. */
    .seg {
      display: flex;
      margin: 4px 0 16px;
      border: 1px solid var(--md-outline);
      border-radius: 20px;
      overflow: hidden;
    }

    .seg a {
      flex: 1;
      height: 40px;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      font-size: .875rem;
      font-weight: 500;
      color: var(--md-on-surface);
      text-decoration: none;
    }

    .seg a + a { border-left: 1px solid var(--md-outline); }
    .seg a.on { background: var(--md-secondary-container); color: var(--md-on-secondary-container); }
    .seg a.on::before { content: '✓'; font-size: .9rem; }

    .card {
      background: color-mix(in srgb, var(--c) 7%, var(--md-surface-container-lowest));
      border-radius: 16px;
      padding: 16px;
      margin-bottom: 12px;
    }

    .card h2 {
      font-size: .875rem;
      font-weight: 500;
      color: var(--md-on-surface-variant);
      letter-spacing: .01em;
      margin-bottom: 10px;
    }

    /* Adesso, in grande, con ieri alla stessa ora accanto. */
    .now {
      display: flex;
      align-items: flex-end;
      flex-wrap: wrap;
      gap: 6px 20px;
      margin-bottom: 12px;
    }

    .now-val { font-size: 3.5rem; line-height: 1; font-weight: 400; letter-spacing: -.02em; font-variant-numeric: tabular-nums; }
    .now-sub { font-size: .8125rem; color: var(--md-on-surface-variant); line-height: 1.4; padding-bottom: 4px; }
    .now-sub b { font-weight: 500; color: var(--md-on-surface); }

    table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }

    th, td { padding: 9px 6px; text-align: right; border-bottom: 1px solid color-mix(in srgb, var(--md-outline-variant) 70%, transparent); }
    tr:last-child th, tr:last-child td { border-bottom: 0; }

    thead th {
      font-size: .6875rem;
      font-weight: 500;
      letter-spacing: .03em;
      color: var(--md-on-surface-variant);
      padding-top: 0;
    }

    tbody th { text-align: left; font-weight: 500; font-size: .875rem; white-space: nowrap; }
    td { font-size: .9375rem; }

    .min { color: var(--down); }
    .max { color: var(--up); }
    .at { display: block; font-size: .6875rem; color: var(--md-on-surface-variant); margin-top: 1px; white-space: nowrap; }

    .dup { color: var(--up); font-weight: 500; white-space: nowrap; }
    .ddn { color: var(--down); font-weight: 500; white-space: nowrap; }
    .d0 { color: var(--md-outline); }

    .chart { position: relative; height: 280px; }

    .legend { display: flex; gap: 16px; justify-content: center; font-size: .75rem; color: var(--md-on-surface-variant); margin-top: 8px; }
    .legend i { display: inline-block; width: 14px; height: 3px; border-radius: 2px; vertical-align: 3px; margin-right: 5px; }

    .actions { text-align: center; margin-top: 8px; }

    .btn {
      display: inline-flex;
      align-items: center;
      height: 40px;
      padding: 0 24px;
      border-radius: 20px;
      background: var(--md-secondary-container);
      color: var(--md-on-secondary-container);
      font-size: .875rem;
      font-weight: 500;
      text-decoration: none;
    }

    .empty { color: var(--md-on-surface-variant); font-size: .875rem; }

    @media (min-width: 700px) {
      .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
      .grid2 .card { margin-bottom: 0; }
      .grid2 + .card { margin-top: 12px; }
    }
  </style>
</head>

<body>
  <div class="wrap">
    <header>
      <a class="icon-btn" href="fulldata.php" title="Dashboard" aria-label="Torna alla dashboard">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M19 12H5M12 19l-7-7 7-7" />
        </svg>
      </a>
      <h1><?php echo $S['title']; ?></h1>
    </header>

    <nav class="seg" aria-label="Sensore">
      <?php foreach (SENSORS as $k => $s): ?>
        <a href="?var=<?php echo $k; ?>" class="<?php echo $k === $var ? 'on' : ''; ?>"><?php echo $s['label']; ?></a>
      <?php endforeach; ?>
    </nav>

    <?php if (!$rows): ?>
      <div class="card"><p class="empty">Nessun dato disponibile.</p></div>
    <?php else: ?>

    <div class="grid2">
      <!-- Confronto con ieri alla stessa ora -->
      <section class="card">
        <h2>Confronto con ieri alla stessa ora</h2>
        <div class="now">
          <span class="now-val"><?php echo t1($last[1]); ?></span>
          <span class="now-sub">
            alle <b><?php echo date('H:i', $last[0]); ?></b><br>
            ieri <b><?php echo $yestSame ? t1($yestSame[1]) : '—'; ?></b> &nbsp;<?php echo delta($last[1], $yestSame[1] ?? null); ?>
          </span>
        </div>
        <table>
          <thead>
            <tr><th></th><th>Oggi</th><th>Ieri</th><th>Diff.</th></tr>
          </thead>
          <tbody>
            <tr>
              <th>Adesso</th>
              <td><?php echo t1($last[1]); ?></td>
              <td><?php echo $yestSame ? t1($yestSame[1]) : '—'; ?></td>
              <td><?php echo delta($last[1], $yestSame[1] ?? null); ?></td>
            </tr>
            <tr>
              <th>Minima</th>
              <td class="min"><?php echo t1($todaySoFar['min'][1] ?? null); ?><span class="at"><?php echo $todaySoFar ? date('H:i', $todaySoFar['min'][0]) : ''; ?></span></td>
              <td class="min"><?php echo t1($yestSoFar['min'][1] ?? null); ?><span class="at"><?php echo $yestSoFar ? date('H:i', $yestSoFar['min'][0]) : ''; ?></span></td>
              <td><?php echo delta($todaySoFar['min'][1] ?? null, $yestSoFar['min'][1] ?? null); ?></td>
            </tr>
            <tr>
              <th>Massima</th>
              <td class="max"><?php echo t1($todaySoFar['max'][1] ?? null); ?><span class="at"><?php echo $todaySoFar ? date('H:i', $todaySoFar['max'][0]) : ''; ?></span></td>
              <td class="max"><?php echo t1($yestSoFar['max'][1] ?? null); ?><span class="at"><?php echo $yestSoFar ? date('H:i', $yestSoFar['max'][0]) : ''; ?></span></td>
              <td><?php echo delta($todaySoFar['max'][1] ?? null, $yestSoFar['max'][1] ?? null); ?></td>
            </tr>
            <tr>
              <th>Media</th>
              <td><?php echo t1($todaySoFar['avg'] ?? null); ?></td>
              <td><?php echo t1($yestSoFar['avg'] ?? null); ?></td>
              <td><?php echo delta($todaySoFar['avg'] ?? null, $yestSoFar['avg'] ?? null); ?></td>
            </tr>
          </tbody>
        </table>
        <p class="at" style="margin-top:8px">Min, max e media da mezzanotte alle <?php echo date('H:i', $ref); ?>, oggi e ieri.</p>
      </section>

      <!-- Statistiche per periodo -->
      <section class="card">
        <h2>Statistiche</h2>
        <table>
          <thead>
            <tr><th></th><th>Minima</th><th>Massima</th><th>Media</th></tr>
          </thead>
          <tbody>
            <?php foreach ($periods as [$name, $st, $kind]): ?>
              <tr>
                <th><?php echo $name; ?></th>
                <?php if ($st): ?>
                  <td class="min"><?php echo t1($st['min'][1]); ?><span class="at"><?php echo when($st['min'][0], $today0, $kind); ?></span></td>
                  <td class="max"><?php echo t1($st['max'][1]); ?><span class="at"><?php echo when($st['max'][0], $today0, $kind); ?></span></td>
                  <td><?php echo t1($st['avg']); ?></td>
                <?php else: ?>
                  <td class="d0">—</td><td class="d0">—</td><td class="d0">—</td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </section>
    </div>

    <!-- Ultime 24 ore contro le 24 precedenti -->
    <section class="card">
      <h2>Ultime 24 ore e ieri</h2>
      <div class="chart"><canvas id="chart"></canvas></div>
      <div class="legend">
        <span><i style="background:var(--c)"></i>Ultime 24 ore</span>
        <span><i style="background:repeating-linear-gradient(90deg,var(--md-outline) 0 4px,transparent 4px 7px)"></i>Ieri</span>
      </div>
    </section>

    <div class="actions">
      <a class="btn" href="grafico.php?var=<?php echo $var; ?>">Grafico completo</a>
    </div>

    <?php endif; ?>
  </div>

  <?php if ($rows): ?>
  <script>
    (function () {
      var FROM = <?php echo ($now - 86400) * 1000; ?>, TO = <?php echo $now * 1000; ?>;
      var hm = function (ms) {
        return new Date(ms).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Rome' });
      };
      var color = getComputedStyle(document.documentElement).getPropertyValue('--c').trim();
      new Chart(document.getElementById('chart'), {
        type: 'line',
        data: {
          datasets: [
            {
              label: 'Ultime 24 ore', data: <?php echo json_encode($serToday); ?>,
              borderColor: color, backgroundColor: color + '22', fill: 'start',
              borderWidth: 2, pointRadius: 0, tension: 0.25, spanGaps: false, order: 1
            },
            {
              label: 'Ieri', data: <?php echo json_encode($serYest); ?>,
              borderColor: '#74777f', borderDash: [5, 4], borderWidth: 1.5,
              pointRadius: 0, tension: 0.25, spanGaps: false, order: 2
            }
          ]
        },
        options: {
          animation: false,
          maintainAspectRatio: false,
          parsing: false,
          interaction: { mode: 'index', axis: 'x', intersect: false },
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                title: function (it) { return it.length ? hm(it[0].parsed.x) : ''; },
                label: function (it) {
                  return (it.datasetIndex ? 'Ieri' : 'Oggi') + ': '
                    + (it.parsed.y === null ? '—' : it.parsed.y.toFixed(1).replace('.', ',') + '°');
                }
              }
            }
          },
          scales: {
            x: {
              type: 'linear', min: FROM, max: TO,
              ticks: { stepSize: 3 * 3600000, callback: function (v) { return hm(v); }, maxRotation: 0, autoSkipPadding: 12, color: '#44474e' },
              grid: { color: 'rgba(196,198,208,.45)' },
              afterBuildTicks: function (ax) {
                // A tick on every round 3 hours of local time.
                var t = [], step = 3 * 3600000, d = new Date(FROM);
                d.setMinutes(0, 0, 0);
                while (d.getHours() % 3) d.setHours(d.getHours() + 1);
                for (var x = d.getTime(); x <= TO; x += step) if (x >= FROM) t.push({ value: x });
                ax.ticks = t;
              }
            },
            y: {
              ticks: { callback: function (v) { return v + '°'; }, color: '#44474e' },
              grid: { color: 'rgba(196,198,208,.45)' }
            }
          }
        }
      });
    })();
  </script>
  <?php endif; ?>
<script src="visite.js?v=2" defer></script>
</body>

</html>
