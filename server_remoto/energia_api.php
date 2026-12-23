<?php
declare(strict_types=1);

/**
 * energia_api.php — numeric, read-only JSON for energia.html.
 *
 * live.php answers with strings already formatted for index.php; this page
 * needs plain numbers, and days/months/years that live.php does not carry.
 *
 *   GET energia_api.php                    -> the current reading
 *   GET energia_api.php?giorno=2026-12-18  -> that day: 24 hours + power curve
 *   GET energia_api.php?mese=2026-12       -> that month, day by day
 *   GET energia_api.php?anno=2026          -> that year, month by month
 *   GET energia_api.php?carica=1           -> battery charge, last 24 hours
 *   GET energia_api.php?previsione=1       -> solar forecast, today and 6 days
 *
 * A missing value is always null, never 0. Energies in Wh, powers in W.
 * Same rules and signs as instant_lib.php (grid > 0 = bought) and the same
 * `energia_oraria` rows as energia_giorni.php, so the pages agree.
 */

ini_set('display_errors', '0');
date_default_timezone_set('Europe/Rome');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** Hourly energy before this moment was rebuilt from 10-minute readings. */
const STIMA_FINO = '2026-10-18 14:00:00';
/** Open-Meteo is asked again after this many seconds; on failure an older
 * answer is used up to PREV_VECCHIA. */
const PREV_OGNI = 900;
const PREV_VECCHIA = 6 * 3600;

/** dati_meteo has a row every 10 minutes: a longer hole breaks the line. */
const CURVA_BUCO = 1500;

const CANALI = ['pv', 'casa', 'batt', 'casa_pv', 'casa_batt', 'casa_grid', 'export', 'batt_grid'];
/** Channels counted only from ENERGY_PV_FROM, like energyTotals(). */
const CANALI_FV = ['pv', 'batt', 'export', 'pv_casa', 'pv_batt', 'pv_rete'];

function out(array $data, int $code = 200): never
{
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}

function num($v): ?float
{
  return is_numeric($v) ? (float) $v : null;
}

/** The current reading, from the single row the station keeps updating. */
function adesso(mysqli $link): array
{
  $now = time();
  $r = $link->query('SELECT * FROM dati_instant WHERE id = 1')->fetch_assoc() ?: [];

  $pv = num($r['pvPower'] ?? null);
  if ($pv !== null && $pv < PV_ZERO_THRESHOLD) {
    $pv = 0.0;
  }
  $grid = num($r['gridPower'] ?? null);

  // The battery has its own clock: past BATT_MAX_AGE it counts as disconnected.
  $battTs = num($r['battTs'] ?? null);
  $battOk = $battTs !== null && $now - $battTs <= BATT_MAX_AGE;
  $b = static fn(string $k): ?float => $battOk ? num($r[$k] ?? null) : null;
  $dc = $b('battPower');
  $ac = $b('battAcW');
  // AC side, house sign: > 0 charging, < 0 giving energy to the house.
  $batt = ($ac !== null) ? -$ac : $dc;
  $soc = $b('battSoc');

  $casa = ($pv === null || $grid === null) ? null : max(0.0, $pv + $grid - ($batt ?? 0.0));

  return [
    'ora' => $now,
    'ts' => (int) ($r['data'] ?? 0),
    'sole' => $pv,
    'soleMax' => round(pvClearSkyW((float) $now)),
    'rete' => $grid,
    'casa' => $casa,
    'batteria' => [
      'ok' => $battOk,
      'ts' => $battTs,
      'carica' => $soc,
      'potenza' => $batt,
      'kwh' => $soc === null ? null : round($soc / 100 * BATT_CAPACITY_KWH, 2),
      'capienza' => BATT_CAPACITY_KWH,
      'riserva' => BATT_RESERVE_SOC,
      'temp' => $b('battTemp'),
      'caricataOggi' => $b('battChgDay'),
      'resaOggi' => $b('battDisDay'),
      'caricataMese' => $b('battChgMon'),
      'resaMese' => $b('battDisMon'),
      'caricataTot' => $b('battChgTot'),
      'resaTot' => $b('battDisTot'),
      'cicli' => $b('battCycles'),
      'volt' => $b('battVolt'),
      'ampere' => $b('battCurr'),
      'cellaMax' => $b('battCellVMax'),
      'cellaMin' => $b('battCellVMin'),
      'tempInt' => $b('battTempInt'),
    ],
    'linea' => [
      'volt' => num($r['emGridV'] ?? null),
      'hz' => num($r['emHz'] ?? null),
      'ampere' => num($r['emGridA'] ?? null),
    ],
  ];
}

/** Rows of energia_oraria in [$t0, $t1), summed by $key(ts). Absent key = no data. */
function somme(mysqli $link, int $t0, int $t1, callable $key): array
{
  $cols = implode(', ', array_map(static fn($c) => "{$c}_wh AS {$c}", CANALI));
  $res = $link->query("SELECT ora, {$cols} FROM energia_oraria WHERE ora >= {$t0} AND ora < {$t1} ORDER BY ora");
  $pvFrom = (int) strtotime(ENERGY_PV_FROM);
  $out = [];
  while ($r = $res->fetch_assoc()) {
    $ts = (int) $r['ora'];
    $v = array_map('floatval', array_intersect_key($r, array_flip(CANALI)));
    // Where the panels' energy went. The part given away is capped at what the
    // house left: at night the battery leaks a few watts that are not solar.
    $v['pv_casa'] = $v['casa_pv'];
    $v['pv_rete'] = min($v['export'], max(0.0, $v['pv'] - $v['casa_pv']));
    $v['pv_batt'] = max(0.0, $v['pv'] - $v['casa_pv'] - $v['pv_rete']);
    $k = $key($ts);
    $out[$k] ??= array_fill_keys(array_keys($v), null);
    foreach ($v as $c => $wh) {
      if ($ts < $pvFrom && in_array($c, CANALI_FV, true)) {
        continue;
      }
      $out[$k][$c] = ($out[$k][$c] ?? 0.0) + $wh;
    }
  }
  return $out;
}

/** The answer shared by day, month and year. $keys lists every slot in order. */
function periodo(mysqli $link, int $t0, int $t1, array $keys, callable $key): array
{
  $by = somme($link, $t0, $t1, $key);
  $tot = null;
  foreach ($by as $v) {
    foreach ($v as $c => $wh) {
      $tot[$c] = ($wh === null) ? ($tot[$c] ?? null) : ($tot[$c] ?? 0.0) + $wh;
    }
  }
  $r1 = static fn(?array $v): ?array => $v === null ? null
    : array_map(static fn($x) => $x === null ? null : round($x, 1), $v);
  $min = $link->query('SELECT MIN(ora) FROM energia_oraria')->fetch_row()[0];
  return [
    'da' => $t0,
    'primo' => $min === null ? null : date('Y-m-d', (int) $min),
    'oggi' => date('Y-m-d'),
    'soleDal' => (int) strtotime(ENERGY_PV_FROM),
    'stima' => $tot !== null && $t0 < strtotime(STIMA_FINO),
    'totale' => $r1($tot),
    'voci' => array_map(static fn($k) => ['k' => $k] + ($r1($by[$k] ?? null) ?? []), $keys),
  ];
}

/** Ten-minute rows as [[ts, v, ...], ...], with a null row wherever data stops. */
function curva(mysqli $link, string $cols, int $t0, int $t1, callable $row): array
{
  $res = $link->query("SELECT data, {$cols} FROM dati_meteo WHERE data >= {$t0} AND data < {$t1} ORDER BY data");
  $out = [];
  $prev = null;
  while ($r = $res->fetch_assoc()) {
    $ts = (int) $r['data'];
    $vals = $row($r);
    if ($prev !== null && $ts - $prev > CURVA_BUCO) {
      $out[] = array_merge([$prev + 1], array_fill(0, count($vals), null));
    }
    $out[] = array_merge([$ts], $vals);
    $prev = $ts;
  }
  return $out;
}

/**
 * Hourly irradiance on the panels' plane (Open-Meteo global_tilted_irradiance,
 * as fulldata.php and pv_learn.php): [end of the hour (unix) => W/m2], the mean
 * of the hour that ENDS there. Cached next to pv_learn's database.
 */
function irraggiamento(int $now): array
{
  $cache = dirname(PV_LEARN_DB) . '/energia_previsione.json';
  $c = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
  if (is_array($c) && $now - (int) ($c['ts'] ?? 0) < PREV_OGNI) {
    return $c;
  }
  $url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
    'latitude' => PV_SITE_LAT, 'longitude' => PV_SITE_LON,
    'hourly' => 'global_tilted_irradiance', 'tilt' => PV_TILT, 'azimuth' => PV_AZIMUTH,
    'forecast_days' => 8, 'timezone' => 'UTC', 'timeformat' => 'unixtime',
  ]);
  $ctx = stream_context_create(['http' => ['timeout' => 8, 'user_agent' => 'meteo-energia']]);
  $om = json_decode((string) @file_get_contents($url, false, $ctx), true);
  $t = $om['hourly']['time'] ?? null;
  $g = $om['hourly']['global_tilted_irradiance'] ?? null;
  if (is_array($t) && is_array($g) && count($t) === count($g)) {
    $c = ['ts' => $now, 'gti' => array_combine(array_map('strval', $t), $g)];
    @file_put_contents($cache . '.tmp', json_encode($c));
    @rename($cache . '.tmp', $cache);
    return $c;
  }
  return (is_array($c) && $now - (int) ($c['ts'] ?? 0) < PREV_VECCHIA) ? $c : ['ts' => null, 'gti' => []];
}

/**
 * Solar forecast: GTI x kWp x the efficiency learnt for that local hour
 * (pv_learn_lib.php; PV_PR until it has learnt), the same numbers as
 * fulldata.php. Today hour by hour, with what was measured (energia_oraria,
 * the hour running included) and what is still expected; then the days.
 */
function previsione(mysqli $link): array
{
  require_once __DIR__ . '/pv_learn_lib.php';
  $now = time();
  $m = pvLearnModel();
  $pr = static function (int $ts) use ($m): float {
    $v = $m['prHour'][(int) date('G', $ts)] ?? null;
    return is_numeric($v) ? (float) $v : ($m['prAll'] ?? PV_PR);
  };
  $c = irraggiamento($now);
  $t0 = mktime(0, 0, 0);
  $ore = array_fill_keys(range(0, 23), ['prodotto' => null, 'previsto' => null, 'picco' => null]);
  $giorni = $domani = [];
  $dom = date('Y-m-d', mktime(0, 0, 0, (int) date('n'), (int) date('j') + 1));
  foreach ($c['gti'] as $fine => $g) {
    $fine = (int) $fine;
    $da = $fine - 3600;
    if (!is_numeric($g) || $fine <= $now) {
      continue;                                   // over: the measure counts
    }
    $wh = (float) $g * PV_KWP * $pr($da) * ($da < $now ? ($fine - $now) / 3600 : 1);
    $giorno = date('Y-m-d', $da);
    $giorni[$giorno] = ($giorni[$giorno] ?? 0.0) + $wh;
    if ($giorno === date('Y-m-d')) {
      $h = (int) date('G', $da);
      $ore[$h]['previsto'] = round(($ore[$h]['previsto'] ?? 0.0) + $wh, 1);
      $ore[$h]['picco'] = round((float) $g * PV_KWP * $pr($da));
    } elseif ($giorno === $dom) {
      $h = (int) date('G', $da);
      $domani[$h] = ['h' => $h, 'previsto' => round(($domani[$h]['previsto'] ?? 0.0) + $wh, 1), 'picco' => round($wh)];
    }
  }
  $fatto = 0.0;
  foreach (somme($link, $t0, $now + 1, static fn(int $t) => (int) date('G', $t)) as $h => $v) {
    if ($v['pv'] !== null && isset($ore[$h])) {
      $ore[$h]['prodotto'] = round($v['pv'], 1);
      $fatto += $v['pv'];
    }
  }
  $oggi = date('Y-m-d');
  $lista = [];
  for ($k = 0; $k < 7; $k++) {
    $d = date('Y-m-d', mktime(0, 0, 0, (int) date('n'), (int) date('j') + $k));
    $prev = $giorni[$d] ?? null;
    if ($d === $oggi) {
      $lista[] = ['giorno' => $d, 'prodotto' => round($fatto, 1), 'previsto' => round($prev ?? 0.0, 1)];
    } elseif ($prev !== null) {
      $lista[] = ['giorno' => $d, 'previsto' => round($prev, 1)];
    }
  }
  return [
    'ora' => $now,
    'aggiornata' => $c['ts'],
    'kwp' => PV_KWP,
    'rendimento' => $m === null ? ['appreso' => false, 'valore' => PV_PR]
      : ['appreso' => true, 'valore' => round($m['prAll'], 3), 'giorni' => $m['giorni'],
         'errore' => $m['err'] === null ? null : round($m['err'], 3), 'giorniErrore' => $m['giorniErr']],
    'ore' => array_map(static fn($h, $v) => ['h' => $h] + $v, array_keys($ore), $ore),
    'oreDomani' => array_values($domani),
    'giorni' => $lista,
  ];
}

try {
  require_once __DIR__ . '/instant_lib.php';
  $link = meteo_db();
  if (!$link) {
    out(['errore' => 'archivio non raggiungibile'], 503);
  }

  if (isset($_GET['giorno'])) {
    $d = $_GET['giorno'];
    if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
      out(['errore' => 'giorno non valido'], 400);
    }
    [$y, $mo, $g] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    $t0 = mktime(0, 0, 0, $mo, $g, $y);
    $t1 = mktime(0, 0, 0, $mo, $g + 1, $y);   // 23 or 25 hours on clock-change days
    $o = periodo($link, $t0, $t1, range(0, 23), static fn(int $t) => (int) date('G', $t));
    $o['a'] = $t1;
    $o['curva'] = curva($link, 'pvPower, gridPower, battPower, battAcW', $t0, $t1, static function (array $r): array {
      $pv = num($r['pvPower']);
      $grid = num($r['gridPower']);
      $ac = num($r['battAcW']);
      $batt = ($ac !== null) ? -$ac : (num($r['battPower']) ?? 0.0);
      return [
        $pv === null ? null : round($pv < PV_ZERO_THRESHOLD ? 0.0 : $pv),
        ($pv === null || $grid === null) ? null : round(max(0.0, $pv + $grid - $batt)),
      ];
    });
    out($o);
  }

  if (isset($_GET['mese'])) {
    $d = $_GET['mese'];
    if (!is_string($d) || !preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $d, $m)) {
      out(['errore' => 'mese non valido'], 400);
    }
    $t0 = mktime(0, 0, 0, (int) $m[2], 1, (int) $m[1]);
    $t1 = mktime(0, 0, 0, (int) $m[2] + 1, 1, (int) $m[1]);
    out(periodo($link, $t0, $t1, range(1, (int) date('t', $t0)), static fn(int $t) => (int) date('j', $t)));
  }

  if (isset($_GET['anno'])) {
    $d = $_GET['anno'];
    if (!is_string($d) || !preg_match('/^20\d{2}$/', $d)) {
      out(['errore' => 'anno non valido'], 400);
    }
    $t0 = mktime(0, 0, 0, 1, 1, (int) $d);
    $t1 = mktime(0, 0, 0, 1, 1, (int) $d + 1);
    out(periodo($link, $t0, $t1, range(1, 12), static fn(int $t) => (int) date('n', $t)));
  }

  if (isset($_GET['previsione'])) {
    out(previsione($link));
  }

  if (isset($_GET['carica'])) {
    $t1 = time();
    $t0 = $t1 - 86400;
    out([
      'da' => $t0,
      'a' => $t1,
      'curva' => curva($link, 'battSoc', $t0, $t1 + 1, static fn(array $r): array => [num($r['battSoc'])]),
    ]);
  }

  out(adesso($link));
} catch (Throwable $e) {
  error_log('energia_api: ' . $e->getMessage());
  out(['errore' => 'dati non disponibili'], 503);
}
