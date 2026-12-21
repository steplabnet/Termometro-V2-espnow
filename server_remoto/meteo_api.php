<?php
declare(strict_types=1);

/**
 * meteo_api.php — numeric, read-only JSON for index.php.
 *
 *   GET meteo_api.php                    -> the current reading
 *   GET meteo_api.php?giorno=2026-12-18  -> that day: statistics + 10-min curve
 *   GET meteo_api.php?mese=2026-12       -> that month, day by day
 *   GET meteo_api.php?anno=2026          -> that year, month by month
 *   GET meteo_api.php?pressione=1        -> barometer, last 24 hours
 *
 * A missing value is always null, never 0. The wind, rain and pressure columns
 * of dati_meteo are not used: those sensors have read 0 for months. Pressure
 * comes from the thermostat's barometer (get_setpoint.php), as in index.php.
 */

ini_set('display_errors', '0');
date_default_timezone_set('Europe/Rome');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** API name => column of dati_meteo / dati_instant. */
const CAMPI = ['ombra' => 'tombra', 'sole' => 'temperatura', 'interno' => 'tMobile', 'umidita' => 'hombra', 'piave' => 'portata'];
/** dati_meteo has a row every 10 minutes: a longer hole breaks the line. */
const CURVA_BUCO = 1500;
/** The barometer logs every minute. The river's age counts from its measurement. */
const PRES_VECCHIA = 1800;
const PIAVE_VECCHIO = 10800;
/** A flow measured longer ago than this is still shown, but without a trend. */
const PIAVE_TREND_MAX = 3600;
/**
 * The sensors changed place over the years (monthly means checked against each
 * other on 2026-12-18). From FUORI_DA to FUORI_A the one logged as "tombra" sat
 * somewhere heated while "tMobile" followed the outdoor sun sensor within a
 * degree: in that span the outdoor temperature is taken from tMobile.
 */
const FUORI_DA = '2025-11-28';
const FUORI_A = '2026-07-05';
/** Before this day tMobile was outdoors or stuck: no indoor temperature. */
const INTERNO_DA = '2026-10-03';
/** Until 2026 a missing sun sensor was logged as a plain 0. */
const SOLE_ZERO_FINO = '2026-01-01';
/** A single reading this far (deg C) from the previous one is a glitch. */
const SALTO = 8.0;
/** Station pressure to sea level, same offset as instant_lib.php. */
const PRES_MARE = 29.3;

function out(array $data, int $code = 200): never
{
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}

/** A stored value as a number, or null when it is a sentinel or impossible. */
function valore(string $campo, $v): ?float
{
  if (!is_numeric($v)) {
    return null;
  }
  $v = (float) $v;
  $ok = match ($campo) {
    'umidita' => $v > 0 && $v <= 100,
    'piave' => $v > 0,                     // 0 = the river service gave nothing
    default => $v > -50 && $v < 60,
  };
  return $ok ? $v : null;
}

function riga(array $r): array
{
  $o = [];
  foreach (CAMPI as $k => $col) {
    $o[$k] = valore($k, $r[$col] ?? null);
  }
  return $o;
}

/** Accumulates min/max (with their time) and mean of each field. */
function somma(array &$s, int $ts, array $v): void
{
  foreach ($v as $k => $x) {
    if ($x === null) {
      continue;
    }
    $c = $s[$k] ?? ['min' => $x, 'minTs' => $ts, 'max' => $x, 'maxTs' => $ts, 'tot' => 0.0, 'n' => 0];
    if ($x < $c['min']) {
      $c['min'] = $x;
      $c['minTs'] = $ts;
    }
    if ($x > $c['max']) {
      $c['max'] = $x;
      $c['maxTs'] = $ts;
    }
    $c['tot'] += $x;
    $c['n']++;
    $s[$k] = $c;
  }
}

/** Every field present, null when it has no readings. */
function chiudi(array $s): array
{
  $o = [];
  foreach (array_keys(CAMPI) as $k) {
    $o[$k] = !isset($s[$k]) ? null : [
      'min' => $s[$k]['min'], 'minTs' => $s[$k]['minTs'],
      'max' => $s[$k]['max'], 'maxTs' => $s[$k]['maxTs'],
      'media' => round($s[$k]['tot'] / $s[$k]['n'], 1),
    ];
  }
  return $o;
}

/** Outdoor temperature: the lower of shade and sun, or the only one that answers. */
function fuori(array $v): ?float
{
  $t = array_filter([$v['ombra'], $v['sole']], static fn($x) => $x !== null);
  return $t ? min($t) : null;
}

function righe(mysqli $link, int $t0, int $t1): Generator
{
  $cols = implode(', ', array_unique(array_values(CAMPI)));
  $res = $link->query("SELECT data, {$cols} FROM dati_meteo WHERE data >= {$t0} AND data < {$t1} ORDER BY data", MYSQLI_USE_RESULT);
  [$fDa, $fA, $iDa, $sFino] = array_map(strtotime(...), [FUORI_DA, FUORI_A, INTERNO_DA, SOLE_ZERO_FINO]);
  $prev = [];
  while ($r = $res->fetch_assoc()) {
    $t = (int) $r['data'];
    $v = riga($r);
    if ($t >= $fDa && $t < $fA) {
      $v['ombra'] = $v['interno'];
      $v['umidita'] = null;       // same misplaced sensor
    }
    if ($t < $iDa) {
      $v['interno'] = null;
    }
    if ($t < $sFino && $v['sole'] === 0.0) {
      $v['sole'] = null;
    }
    // Drop a lone jump; the next reading confirms it if it was real.
    foreach (['ombra', 'sole', 'interno'] as $k) {
      if ($v[$k] === null) {
        continue;
      }
      $x = $v[$k];
      if (isset($prev[$k]) && $t - $prev[$k][0] <= 1800 && abs($x - $prev[$k][1]) > SALTO) {
        $v[$k] = null;
      }
      if ($v[$k] === null && !$prev[$k][2]) {
        $prev[$k][2] = true;      // keep the old reference once
      } else {
        $prev[$k] = [$t, $x, false];
      }
    }
    yield $t => $v;
  }
  $res->free();
}

/** The stored row closest to $ts, at most $max seconds away. */
function vicina(mysqli $link, int $ts, int $max = 1200): ?array
{
  $best = null;
  foreach (righe($link, $ts - $max, $ts + $max) as $t => $v) {
    if ($best === null || abs($t - $ts) < abs($best[0] - $ts)) {
      $best = [$t, $v];
    }
  }
  return $best[1] ?? null;
}

/** The barometer log as [ts, hPa], oldest first. */
function barometro(): array
{
  $o = [];
  foreach (@file(INSTANT_PRES_HISTORY_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
    $p = explode(',', $l);
    if (count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1]) && (float) $p[1] > 800 && (float) $p[1] < 1100) {
      $o[] = [(int) $p[0], (float) $p[1]];
    }
  }
  return $o;
}

/** Median around an instant: single spikes do not move it. */
function mediana(array $hist, int $ts, int $mezza): ?float
{
  $v = [];
  foreach ($hist as [$t, $p]) {
    if (abs($t - $ts) <= $mezza) {
      $v[] = $p;
    }
  }
  if (!$v) {
    return null;
  }
  sort($v);
  return $v[intdiv(count($v), 2)];
}

function adesso(mysqli $link): array
{
  $now = time();
  $r = $link->query('SELECT * FROM dati_instant WHERE id = 1')->fetch_assoc() ?: [];
  $v = riga($r);

  $portata = json_decode((string) @file_get_contents('/dev/shm/thermo_data/portata.json'), true);
  $piaveTs = is_array($portata) ? (int) ($portata['misura'] ?? 0) : 0;
  if ($now - $piaveTs > PIAVE_VECCHIO) {
    $v['piave'] = null;
  }

  $hist = barometro();
  $ult = $hist ? end($hist) : null;
  $pres = ($ult !== null && $now - $ult[0] <= PRES_VECCHIA) ? $ult[1] : null;
  $pOra = mediana($hist, $now, 1200);
  $pTre = mediana($hist, $now - 10800, 1800);

  // Midnight can be more than 24 hours ago on the day summer time ends.
  $oggi = $ult24 = $fuori24 = [];
  $piaveRiga = null;   // last stored flow: [ts, m3/s]
  $mezzanotte = mktime(0, 0, 0);
  $da24 = $now - 86400;
  foreach (righe($link, min($mezzanotte, $da24), $now + 1) as $t => $x) {
    if ($t >= $mezzanotte) {
      somma($oggi, $t, $x);
    }
    if ($t >= $da24) {
      somma($ult24, $t, $x);
      somma($fuori24, $t, ['fuori' => fuori($x)]);
    }
    if ($x['piave'] !== null) {
      $piaveRiga = [$t, $x['piave']];
    }
  }
  if ($now - (int) ($r['data'] ?? 0) <= 600) {
    somma($oggi, (int) $r['data'], $v);
    somma($ult24, (int) $r['data'], $v);
    somma($fuori24, (int) $r['data'], ['fuori' => fuori($v)]);
  }

  // Change of the flow (m3/s) over 20 minutes, one and two hours. Counted back from the last
  // stored row, not from now: the flow only moves every 10 minutes, and a moving
  // reference would change the trend while the river reading stands still.
  $piaveDa = static function (int $s) use ($link, $now, $v, $piaveTs, $piaveRiga): ?float {
    if ($v['piave'] === null || $piaveRiga === null || $now - $piaveTs > PIAVE_TREND_MAX || $now - $piaveRiga[0] > 1800) {
      return null;
    }
    $x = vicina($link, $piaveRiga[0] - $s, min(1200, intdiv($s, 3)))['piave'] ?? null;
    return $x === null ? null : round($piaveRiga[1] - $x, 1);
  };

  return [
    'ora' => $now,
    'ts' => (int) ($r['data'] ?? 0),
    'valori' => $v,
    'unOraFa' => vicina($link, $now - 3600),
    'ieri' => vicina($link, (int) strtotime('-1 day', $now)),
    'oggi' => chiudi($oggi),
    'ultime24' => chiudi($ult24) + ['fuori' => isset($fuori24['fuori']) ? ['min' => $fuori24['fuori']['min'], 'max' => $fuori24['fuori']['max']] : null],
    'piaveTs' => $piaveTs ?: null,
    'piaveTrend' => ['venti' => $piaveDa(1200), 'ora' => $piaveDa(3600), 'dueOre' => $piaveDa(7200)],
    'pressione' => [
      'ts' => $ult[0] ?? null,
      'valore' => $pres,
      'mare' => $pres === null ? null : round($pres + PRES_MARE, 1),
      'treOre' => ($pOra === null || $pTre === null) ? null : round($pOra - $pTre, 1),
    ],
    // Clear-sky model of the panels: above zero means the sun is up.
    'giorno' => pvClearSkyW((float) $now) > 0,
  ];
}

/** The answer shared by day, month and year. $key(ts) picks the slot. */
function periodo(mysqli $link, int $t0, int $t1, array $keys, ?callable $key): array
{
  $min = $link->query('SELECT MIN(data) FROM dati_meteo WHERE data > 0')->fetch_row()[0];
  $tot = [];
  $by = [];
  $curva = [];
  $prev = null;
  foreach (righe($link, $t0, $t1) as $t => $v) {
    somma($tot, $t, $v);
    if ($key !== null) {
      $k = $key($t);
      $by[$k] ??= [];
      somma($by[$k], $t, $v);
      continue;
    }
    if ($prev !== null && $t - $prev > CURVA_BUCO) {
      $curva[] = array_merge([$prev + 1], array_fill(0, count($v), null));
    }
    $curva[] = array_merge([$t], array_values($v));
    $prev = $t;
  }
  $o = [
    'da' => $t0,
    'a' => $t1,
    'primo' => $min === null ? null : date('Y-m-d', (int) $min),
    'totale' => chiudi($tot),
    'altroSensore' => $tot && $t0 < strtotime(FUORI_A) && $t1 > strtotime(FUORI_DA),
  ];
  if ($key === null) {
    $o['curva'] = $curva;   // [ts, ombra, sole, interno, umidita, piave]
  } else {
    $o['voci'] = array_map(static fn($k) => ['k' => $k] + chiudi($by[$k] ?? []), $keys);
  }
  return $o;
}

try {
  require_once __DIR__ . '/instant_lib.php';
  $link = meteo_db();
  if (!$link) {
    out(['errore' => 'archivio non raggiungibile'], 503);
  }

  // The last 24 hours, in the same shape as a day.
  if (isset($_GET['ore24'])) {
    $now = time();
    out(periodo($link, $now - 86400, $now + 1, [], null));
  }

  if (isset($_GET['giorno'])) {
    $d = $_GET['giorno'];
    if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
      out(['errore' => 'giorno non valido'], 400);
    }
    out(periodo($link, mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]),
      mktime(0, 0, 0, (int) $m[2], (int) $m[3] + 1, (int) $m[1]), [], null));
  }

  if (isset($_GET['mese'])) {
    $d = $_GET['mese'];
    if (!is_string($d) || !preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $d, $m)) {
      out(['errore' => 'mese non valido'], 400);
    }
    $t0 = mktime(0, 0, 0, (int) $m[2], 1, (int) $m[1]);
    out(periodo($link, $t0, mktime(0, 0, 0, (int) $m[2] + 1, 1, (int) $m[1]),
      range(1, (int) date('t', $t0)), static fn(int $t) => (int) date('j', $t)));
  }

  if (isset($_GET['anno'])) {
    $d = $_GET['anno'];
    if (!is_string($d) || !preg_match('/^20\d{2}$/', $d)) {
      out(['errore' => 'anno non valido'], 400);
    }
    out(periodo($link, mktime(0, 0, 0, 1, 1, (int) $d), mktime(0, 0, 0, 1, 1, (int) $d + 1),
      range(1, 12), static fn(int $t) => (int) date('n', $t)));
  }

  if (isset($_GET['pressione'])) {
    $now = time();
    $curva = [];
    $prev = 0;
    foreach (barometro() as [$t, $p]) {
      if ($t < $now - 86400 || $t - $prev < 590) {
        continue;   // one point every 10 minutes is enough for a day
      }
      if ($prev && $t - $prev > CURVA_BUCO) {
        $curva[] = [$prev + 1, null];
      }
      $curva[] = [$t, round($p + PRES_MARE, 1)];
      $prev = $t;
    }
    out(['da' => $now - 86400, 'a' => $now, 'curva' => $curva]);
  }

  out(adesso($link));
} catch (Throwable $e) {
  error_log('meteo_api: ' . $e->getMessage());
  out(['errore' => 'dati non disponibili'], 503);
}
