<?php
/*
 * Cron orario: impara il rendimento FV dall'irraggiamento (pv_learn_lib.php).
 *
 *   php pv_learn.php              ultimi 3 giorni + previsione di domani
 *   php pv_learn.php --backfill   ultimi 92 giorni (il massimo di past_days)
 *
 * 1. Open-Meteo: global_tilted_irradiance sul piano dei moduli, stessa
 *    richiesta (modello best_match, solo hourly) del browser, cosi' il
 *    rendimento impara anche l'errore sistematico di QUEL modello. Le ore
 *    passate (past_days) aggiornano `gti`; quelle che arrivano fra 12 e 36 h
 *    aggiornano `gti_d1`, la previsione "del giorno prima" su cui si misura
 *    l'errore.
 * 2. energia_oraria (MySQL): pv_wh delle ore finite.
 * 3. pvLearnFit(): ricalcola il modello.
 *
 * Solo da riga di comando: sta nella docroot perche' ci sta tutto il resto.
 */

if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  exit;
}

// PHP sul server e' UTC: come le altre pagine (PV_LEARN_FROM e' ora locale).
date_default_timezone_set('Europe/Rome');
require_once __DIR__ . '/instant_lib.php';
require_once __DIR__ . '/pv_learn_lib.php';

$now = time();
$backfill = in_array('--backfill', $argv, true);
$db = pvLearnDb(true);
if ($db === null) {
  fwrite(STDERR, "pv_learn: SQLite non disponibile in " . PV_LEARN_DB . "\n");
  exit(1);
}

/* ---- 1. Irraggiamento ---- */
$url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
  'latitude' => PV_SITE_LAT,
  'longitude' => PV_SITE_LON,
  'hourly' => 'global_tilted_irradiance',
  'tilt' => PV_TILT,
  'azimuth' => PV_AZIMUTH,
  'past_days' => $backfill ? 92 : 3,
  'forecast_days' => 2,
  'timezone' => 'UTC',
  'timeformat' => 'unixtime',
]);
$ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'meteo-pv-learn']]);
$json = @file_get_contents($url, false, $ctx);
$om = $json === false ? null : json_decode($json, true);
$times = $om['hourly']['time'] ?? null;
$gtis = $om['hourly']['global_tilted_irradiance'] ?? null;
$nGti = $nD1 = 0;
if (!is_array($times) || !is_array($gtis)) {
  fwrite(STDERR, "pv_learn: Open-Meteo non risponde, uso i dati gia' salvati\n");
} else {
  $db->beginTransaction();
  $insGti = $db->prepare('INSERT INTO ore (ora, gti, updated) VALUES (?, ?, ?)
    ON CONFLICT(ora) DO UPDATE SET gti = excluded.gti, updated = excluded.updated');
  $insD1 = $db->prepare('INSERT INTO ore (ora, gti_d1, updated) VALUES (?, ?, ?)
    ON CONFLICT(ora) DO UPDATE SET gti_d1 = excluded.gti_d1, updated = excluded.updated');
  foreach ($times as $i => $t) {
    $g = $gtis[$i] ?? null;
    if ($g === null) {
      continue;
    }
    // Il valore al tempo T e' la media dell'ora che finisce a T; energia_oraria
    // indicizza l'ora col suo inizio.
    $end = (int) $t;
    $ora = $end - 3600;
    if ($end <= $now) {
      $insGti->execute([$ora, (float) $g, $now]);
      $nGti++;
    } elseif ($ora - $now >= 12 * 3600 && $ora - $now < 36 * 3600) {
      $insD1->execute([$ora, (float) $g, $now]);
      $nD1++;
    }
  }
  $db->commit();
}

/* ---- 2. Prodotto misurato ---- */
$nPv = 0;
require __DIR__ . '/connessione.php';   // $link
if (!($link instanceof mysqli)) {
  fwrite(STDERR, "pv_learn: MySQL non raggiungibile\n");
} else {
  $since = max((int) strtotime(PV_LEARN_FROM), $now - ($backfill ? 93 : 4) * 86400);
  $until = $now - 3600 - 300;   // solo ore finite da almeno 5 minuti
  $res = $link->query('SELECT ora, pv_wh FROM energia_oraria WHERE ora >= ' . $since
    . ' AND ora <= ' . $until . ' AND pv_wh IS NOT NULL');
  if ($res instanceof mysqli_result) {
    $db->beginTransaction();
    $insPv = $db->prepare('INSERT INTO ore (ora, pv_wh, updated) VALUES (?, ?, ?)
      ON CONFLICT(ora) DO UPDATE SET pv_wh = excluded.pv_wh, updated = excluded.updated');
    while ($r = $res->fetch_assoc()) {
      $insPv->execute([(int) $r['ora'], (float) $r['pv_wh'], $now]);
      $nPv++;
    }
    $db->commit();
  }
}

/* ---- 3. Modello ---- */
$fit = pvLearnFit($db, $now, PV_KWP, PV_PR);
$m = $fit['model'];
$hours = [];
for ($h = 0; $h < 24; $h++) {
  if ($m[$h]['n'] > 0) {
    $hours[] = sprintf('%02d:%.2f', $h, $m[$h]['pr']);
  }
}
printf("%s gti=%d d1=%d pv=%d | pr=%.3f su %d ore | err giorno=%s su %d | %s\n",
  date('Y-m-d H:i', $now), $nGti, $nD1, $nPv, $m[-1]['pr'], $m[-1]['n'],
  $fit['meta']['err_giorno'] === null ? '--' : round($fit['meta']['err_giorno'] * 100) . '%',
  $fit['meta']['giorni_err'], implode(' ', $hours));
