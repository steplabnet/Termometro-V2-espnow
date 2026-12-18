<?php
/* Rendimento per classe di potenza, classe per classe: l'istogramma dei
 * rendimenti misurati in ogni classe (passo 1 %), dalle stesse tabelle in
 * /dev/shm delle due card di index.php (BATT_CURVES in trend_store.php).
 * La barra della card e' la media dell'istogramma, qui tratteggiata.
 *
 *   ?t=dis   scarica, AC / DC per AC erogata  (classi da 50 W, 0-800 W)
 *   ?t=chg   carica,  DC / AC per AC prelevata (classi da 100 W, 0-2000 W)
 *
 * Ogni istogramma ha l'asse x sulla sola zona con misure della sua classe,
 * con sopra la gaussiana della stessa media e deviazione standard.
 *
 * In tempo reale: la pagina richiama se stessa con &frag=1 ogni LIVE_MS e
 * rimpiazza il blocco #live (nota + istogrammi) se e' cambiato. Con frag=1
 * il PHP manda solo quel blocco.
 *
 * Filtro 3 sigma (batt_curve_clip in trend_store.php): le misure oltre 3
 * sigma dalla media della classe non vengono memorizzate, e a ogni scrittura
 * le colonne gia' salvate oltre 3 sigma vengono tolte.
 *
 * Azzerare una colonna: clic sulla colonna, conferma, POST action=clear con
 * classe e % (batt_curve_clear in trend_store.php). Serve a togliere le
 * misure isolate fuori dalla media. Solo con l'accesso di crono.php: lo
 * stesso cookie firmato crono_auth (SameSite=Lax, quindi niente POST da
 * altri siti).
 */
error_reporting(E_ALL);
ini_set('display_errors', true);
date_default_timezone_set('Europe/Rome');

require_once __DIR__ . '/trend_store.php';
require_once __DIR__ . '/crono_secret.php';   // CRONO_COOKIE_KEY, per il cookie di crono.php

/** Lo stesso controllo di auth_ok() in crono.php. */
function crono_logged_in(): bool
{
  $c = (string) ($_COOKIE['crono_auth'] ?? '');
  if (!preg_match('/^(\d+)\.([0-9a-f]{64})$/', $c, $m)) {
    return false;
  }
  return (int) $m[1] > time() && hash_equals(hash_hmac('sha256', $m[1], CRONO_COOKIE_KEY), $m[2]);
}

$tipi = [
  'dis' => ['name' => 'eff_dis', 'title' => 'Rendimento scarica per potenza erogata',
    'note' => 'W erogati in AC · rendimento AC / DC', 'color' => '#f59e0b'],
  'chg' => ['name' => 'eff_chg', 'title' => 'Rendimento carica per potenza prelevata',
    'note' => 'W prelevati in AC · rendimento DC / AC', 'color' => '#16a34a'],
];
$t = isset($tipi[$_GET['t'] ?? '']) ? $_GET['t'] : 'dis';
$cfg = $tipi[$t];

// Azzeramento di una colonna (vedi in testa). Risposta JSON.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear') {
  header('Content-Type: application/json');
  header('Cache-Control: no-store');
  if (!crono_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'login']);
    exit;
  }
  $ct = $_POST['t'] ?? '';
  $ok = isset($tipi[$ct]) && ctype_digit((string) ($_POST['i'] ?? '')) && ctype_digit((string) ($_POST['p'] ?? ''))
    && batt_curve_clear($tipi[$ct]['name'], (int) $_POST['i'], (int) $_POST['p']);
  if (!$ok) {
    http_response_code(409);
  }
  echo json_encode(['ok' => $ok]);
  exit;
}
$frag = isset($_GET['frag']);
if ($frag) {
  header('Cache-Control: no-store');
  ob_start();   // tutto quello che precede #live viene buttato
}
$step = BATT_CURVES[$cfg['name']]['step'];
$bins = batt_curve($cfg['name']);

$filled = count(array_filter($bins, 'is_array'));

// La classe che sta ricevendo misure: l'ultima aggiornata, se da meno di
// LIVE_CLASS_S secondi. Ha il pallino lampeggiante accanto al grafico.
const LIVE_CLASS_S = 120;
$liveIdx = -1;
$liveT = 0;
foreach ($bins as $i => $b) {
  if (is_array($b) && $b['t'] > $liveT) {
    $liveT = $b['t'];
    $liveIdx = $i;
  }
}
if (time() - $liveT > LIVE_CLASS_S) {
  $liveIdx = -1;
}

/** Deviazione standard di un istogramma (della popolazione), null se vuoto. */
function hist_sigma(array $h): ?float
{
  return batt_curve_sigma(['h' => $h]);
}

/** Istogramma di una classe in SVG. Asse x sulla sola zona con misure
 * (dal minimo al massimo della classe, +-1 %), la media tratteggiata e la
 * gaussiana con la stessa media e deviazione standard, scalata sul numero di
 * misure (conteggio atteso per colonna da 1 %). Niente gaussiana se tutte le
 * misure hanno lo stesso valore. */
function hist(array $h, int $cls, string $color, string $aria): string
{
  $W = 600; $H = 120; $top = 14; $bot = 18; $L = 4; $R = 4;
  $pw = $W - $L - $R; $ph = $H - $top - $bot;
  $keys = array_keys($h);
  $lo = max(0, min($keys) - 1);
  $hi = min(100, max($keys) + 1);
  $n = $hi - $lo + 1;
  $bw = $pw / $n;
  $tot = array_sum($h);
  $mean = batt_curve_mean(['h' => $h]);
  $sigma = hist_sigma($h);
  $gauss = ($sigma !== null && $sigma > 0)
    ? static fn(float $v): float => $tot / ($sigma * sqrt(2 * M_PI)) * exp(-(($v - $mean) ** 2) / (2 * $sigma ** 2))
    : null;
  $maxCnt = max(1, ...array_values($h));
  // La scala in y tiene anche il picco della gaussiana, che puo' superare le barre.
  $yMax = max($maxCnt, $gauss ? $gauss($mean) : 0);
  $xOf = static fn(float $v): float => $L + ($v - $lo + 0.5) * $bw;   // centro della colonna $v
  $yOf = static fn(float $c): float => $top + $ph - $c / $yMax * $ph;

  $o = "<svg class=\"hist\" viewBox=\"0 0 {$W} {$H}\" role=\"img\" aria-label=\"" . htmlspecialchars($aria) . '">';
  $o .= sprintf('<line class="base" x1="%d" y1="%d" x2="%d" y2="%d"/>', $L, $top + $ph, $W - $R, $top + $ph);
  foreach ($h as $pct => $cnt) {
    $bh = max(1.5, $cnt / $yMax * $ph);
    $x = $L + ($pct - $lo) * $bw;
    $o .= sprintf('<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="1" fill="%s"><title>%d %% · %d %s</title></rect>',
      $x + 0.5, $top + $ph - $bh, max(1, $bw - 1), $bh, $color, $pct, $cnt, $cnt === 1 ? 'misura' : 'misure');
    if ($cnt === $maxCnt) {
      $o .= sprintf('<text x="%.1f" y="%.1f" text-anchor="middle">%d</text>', $x + $bw / 2, $top + $ph - $bh - 3, $cnt);
    }
  }
  // Zone di clic, una per colonna e alte quanto il grafico: anche le colonne
  // da una misura sola, bassissime, si prendono facilmente.
  foreach ($h as $pct => $cnt) {
    $o .= sprintf('<rect class="hit" x="%.1f" y="%d" width="%.1f" height="%d" data-i="%d" data-p="%d" data-n="%d">'
      . '<title>%d %% · %d %s · clic per azzerare</title></rect>',
      $L + ($pct - $lo) * $bw, $top, $bw, $ph, $cls, $pct, $cnt, $pct, $cnt, $cnt === 1 ? 'misura' : 'misure');
  }
  if ($gauss) {
    $pts = [];
    $steps = 160;
    for ($k = 0; $k <= $steps; $k++) {
      $v = ($lo - 0.5) + ($n * $k / $steps);
      $pts[] = sprintf('%.1f,%.1f', $xOf($v), $yOf($gauss($v)));
    }
    $o .= '<polyline class="gauss" fill="none" stroke="#ef4444" stroke-width="2" stroke-linejoin="round" points="' . implode(' ', $pts) . '"><title>gaussiana: media '
      . number_format($mean, 1, ',', '') . ' %, sigma ' . number_format($sigma, 1, ',', '') . ' %</title></polyline>';
  }
  // Tacche: passo scelto per averne al piu' una decina.
  $tick = 1;
  foreach ([1, 2, 5, 10, 20] as $tk) {
    $tick = $tk;
    if ($n / $tk <= 10) {
      break;
    }
  }
  for ($p = (int) ceil($lo / $tick) * $tick; $p <= $hi; $p += $tick) {
    // Le etichette ai bordi restano dentro il grafico.
    $o .= sprintf('<text class="ax" x="%.1f" y="%d" text-anchor="middle">%d%%</text>',
      min(max($xOf($p), $L + 14), $W - $R - 16), $H - 4, $p);
  }
  $mx = $xOf($mean);
  $o .= sprintf('<line class="mean" x1="%.1f" y1="%d" x2="%.1f" y2="%d"/>', $mx, $top - 4, $mx, $top + $ph);
  return $o . '</svg>';
}
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?php echo $cfg['title']; ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg-color: #f0f2f5;
      --card-bg: #ffffff;
      --text-main: #1f2937;
      --text-muted: #6b7280;
      --border: #e5e7eb;
      --accent-blue: #3b82f6;
      --shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
    }

    body {
      font-family: 'Inter', sans-serif;
      background-color: var(--bg-color);
      color: var(--text-main);
      margin: 0;
      padding: 20px 16px 40px;
    }

    .wrap {
      max-width: 760px;
      margin: 0 auto;
    }

    header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      margin-bottom: 16px;
    }

    h1 {
      font-size: 1.3rem;
      font-weight: 800;
      margin: 0;
    }

    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-height: 40px;
      padding: 0 14px;
      border-radius: 999px;
      border: 1px solid var(--border);
      background: var(--card-bg);
      color: var(--text-main);
      font: 600 0.9rem 'Inter', sans-serif;
      text-decoration: none;
      box-shadow: var(--shadow);
      white-space: nowrap;
    }

    .btn:hover {
      border-color: var(--accent-blue);
      color: var(--accent-blue);
    }

    .btn.on {
      background: var(--text-main);
      border-color: var(--text-main);
      color: #fff;
    }

    .nav {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
      margin-bottom: 12px;
    }

    .note {
      font-size: 0.8rem;
      color: var(--text-muted);
      margin: 0 0 16px;
    }

    .card {
      background: var(--card-bg);
      border-radius: 16px;
      box-shadow: var(--shadow);
      padding: 14px 16px 8px;
      margin-bottom: 12px;
      border-top: 4px solid <?php echo $cfg['color']; ?>;
    }

    .card.empty {
      padding: 10px 16px;
      border-top-width: 2px;
      opacity: 0.6;
    }

    .card h2 {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      gap: 8px;
      font-size: 0.85rem;
      font-weight: 600;
      color: var(--text-muted);
      margin: 0 0 4px;
    }

    .card h2 b {
      color: var(--text-main);
      font-size: 1rem;
    }

    .hist {
      width: 100%;
      height: auto;
      display: block;
    }

    .hist text {
      font-size: 11px;
      fill: var(--text-muted);
    }

    .hist .base {
      stroke: var(--text-muted);
      stroke-width: 1;
    }

    /* Pallino della classe che sta ricevendo misure. */
    .live-dot {
      display: inline-block;
      width: 9px;
      height: 9px;
      margin-right: 6px;
      border-radius: 50%;
      background: #ef4444;
      vertical-align: middle;
      animation: live-blink 1s ease-in-out infinite;
    }

    @keyframes live-blink {
      50% {
        opacity: 0.15;
      }
    }

    .hist .hit {
      fill: transparent;
      cursor: pointer;
    }

    /* Disegnati sopra le zone di clic: non devono intercettarlo. */
    .hist text,
    .hist .gauss,
    .hist .mean {
      pointer-events: none;
    }

    .hist .hit:hover {
      fill: rgba(239, 68, 68, 0.15);
    }

    .hist .gauss {
      fill: none;
      stroke: #ef4444;
      stroke-width: 2;
      stroke-linejoin: round;
      opacity: 0.85;
    }

    .hist .mean {
      stroke: var(--text-main);
      stroke-width: 1.5;
      stroke-dasharray: 4 3;
    }
  </style>
</head>

<body>
  <div class="wrap">
    <header>
      <h1><?php echo $cfg['title']; ?></h1>
      <a class="btn" href="fulldata.php">Home</a>
    </header>

    <div class="nav">
      <a class="btn <?php echo $t === 'dis' ? 'on' : ''; ?>" href="?t=dis">Scarica</a>
      <a class="btn <?php echo $t === 'chg' ? 'on' : ''; ?>" href="?t=chg">Carica</a>
    </div>

    <div id="live">
    <?php if ($frag) { ob_end_clean(); } ?>
    <p class="note"><?php echo $cfg['note']; ?>, istogramma a passo 1 % per ogni classe di
      <?php echo $step; ?> W; la linea tratteggiata e' la media (il valore della barra in home), la curva rossa la gaussiana con la stessa media e sigma.
      Le misure oltre <?php echo (int) BATT_CURVE_CLIP_K; ?> sigma dalla media della classe vengono scartate
      (con almeno <?php echo BATT_CURVE_CLIP_MIN; ?> misure nella classe, sigma minima <?php echo (int) BATT_CURVE_CLIP_SIGMA_MIN; ?> %).
      <?php echo $filled; ?> classi su <?php echo count($bins); ?> con misure.
      Clic su una colonna per azzerarla (serve l'accesso di <a href="crono.php">crono</a>).</p>

    <?php foreach ($bins as $i => $b):
      $range = ($i * $step) . '-' . (($i + 1) * $step) . ' W';
      if (!is_array($b)): ?>
        <div class="card empty">
          <h2><span><?php echo $range; ?></span><span>nessuna misura</span></h2>
        </div>
      <?php continue; endif;
      $nMis = array_sum($b['h']);
      $mean = batt_curve_mean($b); ?>
      <div class="card">
        <h2>
          <span><?php if ($i === $liveIdx): ?><i class="live-dot" title="Classe in aggiornamento: ultima misura alle <?php echo date('H:i:s', $liveT); ?>"></i><?php endif; ?><?php echo $range; ?> · <?php echo $nMis . ($nMis === 1 ? ' misura' : ' misure'); ?></span>
          <span>min <b><?php echo min(array_keys($b['h'])); ?> %</b>
            · media <b><?php echo number_format($mean, 1, ',', ''); ?> %</b>
            · max <b><?php echo max(array_keys($b['h'])); ?> %</b>
            · σ <b><?php echo number_format(hist_sigma($b['h']), 1, ',', ''); ?> %</b></span>
        </h2>
        <?php echo hist($b['h'], $i, $cfg['color'], "Istogramma rendimento {$range}"); ?>
      </div>
    <?php endforeach; ?>
    <?php if ($frag) { exit; } ?>
    </div>
    <p class="note" id="live-state"></p>
  </div>
  <script>
    /* Istogrammi in tempo reale: stesso URL con frag=1, il blocco #live
     * rimpiazzato solo se e' cambiato; fermo con la scheda nascosta. */
    (function () {
      var LIVE_MS = 5000;
      var box = document.getElementById('live');
      var state = document.getElementById('live-state');
      var url = '?t=<?php echo $t; ?>&frag=1';
      function load() {
        fetch(url, { cache: 'no-store' })
          .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
          .then(function (html) {
            if (html.trim() !== box.innerHTML.trim()) box.innerHTML = html;
            state.textContent = 'Aggiornato alle ' + new Date().toLocaleTimeString('it-IT');
          })
          .catch(function () { state.textContent = 'Aggiornamento non riuscito, riprovo...'; });
      }
      setInterval(function () { if (!document.hidden) load(); }, LIVE_MS);

      // Clic su una colonna: conferma, azzera, ridisegna.
      box.addEventListener('click', function (ev) {
        var hit = ev.target.closest('.hit');
        if (!hit) return;
        var card = hit.closest('.card');
        var range = card ? card.querySelector('h2 span').textContent.split('·')[0].trim() : '';
        var n = hit.getAttribute('data-n');
        if (!confirm('Azzerare la colonna ' + hit.getAttribute('data-p') + ' % della classe ' + range
          + ' (' + n + (n === '1' ? ' misura' : ' misure') + ')?')) return;
        var body = new URLSearchParams({ action: 'clear', t: '<?php echo $t; ?>',
          i: hit.getAttribute('data-i'), p: hit.getAttribute('data-p') });
        fetch('rendimento_classi.php', { method: 'POST', body: body, cache: 'no-store' })
          .then(function (r) {
            if (r.status === 401) { alert("Serve l'accesso: apri crono.php, entra con la password e riprova."); return; }
            if (!r.ok) { alert('Colonna non azzerata (già vuota o errore): ricarico.'); }
            load();
          })
          .catch(function () { alert('Azzeramento non riuscito: rete?'); });
      });
      document.addEventListener('visibilitychange', function () { if (!document.hidden) load(); });
    })();
  </script>
<script src="visite.js?v=2" defer></script>
</body>

</html>
