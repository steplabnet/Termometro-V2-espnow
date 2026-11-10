<?php
/*
 * Rendimento FV appreso dall'irraggiamento previsto.
 *
 * Il FV previsto e' GTI x kWp x rendimento: GTI e' l'irraggiamento di
 * Open-Meteo sul piano dei moduli (global_tilted_irradiance, 28° verso 30°
 * est), lo stesso che usa il browser. Il rendimento non e' una costante: dentro
 * ci sono le montagne che coprono il sole all'alba e al tramonto, la neve, lo
 * sporco, la temperatura dei moduli e l'errore sistematico del modello meteo.
 * Quindi lo si impara, per ora locale, dal rapporto fra il prodotto misurato
 * (energia_oraria.pv_wh) e il potenziale GTI x kWp delle ultime
 * PV_LEARN_DAYS giornate.
 *
 * Tutto sta in un SQLite fuori dalla docroot, riempito da pv_learn.php (cron
 * orario); index.php legge solo la tabella `modello`.
 */

defined('PV_LEARN_DB') || define('PV_LEARN_DB', '/var/www/vhosts/steplab.net/var/meteo/pv_learn.sqlite');
/** Giornate su cui si impara: abbastanza per avere ogni ora con sole vero,
 * poche perche' l'ombra delle montagne segua la stagione. */
defined('PV_LEARN_DAYS') || define('PV_LEARN_DAYS', 30);
/** Sotto questo irraggiamento l'ora non insegna niente: alba, notte, buio pesto. */
defined('PV_LEARN_MIN_GTI') || define('PV_LEARN_MIN_GTI', 30.0);
/** Peso, in Wh di potenziale, del valore di partenza: un'ora con poco sole
 * resta vicina alla media, una con molte ore di sole pieno fa da se'. */
defined('PV_LEARN_PRIOR_WH') || define('PV_LEARN_PRIOR_WH', 3000.0);
/** Prima ora misurata davvero: prima energia_oraria e' una stima da dati_meteo. */
defined('PV_LEARN_FROM') || define('PV_LEARN_FROM', '2026-10-18 14:00');

/** Il DB, con lo schema creato al primo accesso. null se SQLite non c'e' o il
 * file non e' scrivibile (e $create e' false: index.php non lo crea). */
function pvLearnDb(bool $create = false): ?PDO
{
  if (!$create && !is_file(PV_LEARN_DB)) {
    return null;
  }
  try {
    if ($create && !is_dir(dirname(PV_LEARN_DB))) {
      mkdir(dirname(PV_LEARN_DB), 0750, true);
    }
    $db = new PDO('sqlite:' . PV_LEARN_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 3000');
    if ($create) {
      $db->exec('PRAGMA journal_mode = WAL');
      $db->exec('CREATE TABLE IF NOT EXISTS ore (
        ora INTEGER PRIMARY KEY,   -- inizio dell ora, unix (come energia_oraria.ora)
        gti REAL,                  -- W/m2 medi dell ora, la stima piu recente di Open-Meteo
        gti_d1 REAL,               -- W/m2 previsti con almeno 12 h di anticipo
        pv_wh REAL,                -- prodotto misurato
        updated INTEGER
      )');
      $db->exec('CREATE TABLE IF NOT EXISTS modello (
        ora_locale INTEGER PRIMARY KEY,  -- 0..23; -1 = tutte le ore insieme
        pr REAL,                         -- rendimento: pv_wh / (gti x kWp)
        n INTEGER,                       -- ore usate
        pot_wh REAL,                     -- potenziale sommato, Wh
        updated INTEGER
      )');
      $db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)');
    }
    return $db;
  } catch (Throwable $e) {
    return null;
  }
}

/** Ora locale (Europe/Rome) di un timestamp, qualunque sia il fuso di PHP. */
function pvLearnLocalHour(int $ts): int
{
  static $tz = null;
  $tz = $tz ?? new DateTimeZone('Europe/Rome');
  return (int) (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('G');
}

/**
 * Ricalcola la tabella `modello` dalle ultime PV_LEARN_DAYS giornate e
 * l'errore della previsione del giorno prima (meta). Rapporto delle somme,
 * non media dei rapporti: le ore col sole pieno pesano piu' di quelle velate,
 * che e' quello che conta per i kWh.
 */
function pvLearnFit(PDO $db, int $now, float $kwp, float $prDefault): array
{
  $from = max($now - PV_LEARN_DAYS * 86400, (int) strtotime(PV_LEARN_FROM));
  $st = $db->prepare('SELECT ora, gti, gti_d1, pv_wh FROM ore
    WHERE ora >= ? AND pv_wh IS NOT NULL AND gti IS NOT NULL ORDER BY ora');
  $st->execute([$from]);
  $rows = $st->fetchAll(PDO::FETCH_ASSOC);

  $sumPv = array_fill(0, 24, 0.0);
  $sumPot = array_fill(0, 24, 0.0);
  $n = array_fill(0, 24, 0);
  foreach ($rows as $r) {
    if ((float) $r['gti'] < PV_LEARN_MIN_GTI) {
      continue;
    }
    $h = pvLearnLocalHour((int) $r['ora']);
    $sumPv[$h] += (float) $r['pv_wh'];
    $sumPot[$h] += (float) $r['gti'] * $kwp;
    $n[$h]++;
  }
  $clamp = static fn(float $v) => max(0.05, min(1.2, $v));
  $totPv = array_sum($sumPv);
  $totPot = array_sum($sumPot);
  $prAll = $clamp(($totPv + PV_LEARN_PRIOR_WH * $prDefault) / ($totPot + PV_LEARN_PRIOR_WH));
  $model = [-1 => ['pr' => $prAll, 'n' => array_sum($n), 'pot' => $totPot]];
  for ($h = 0; $h < 24; $h++) {
    $model[$h] = [
      'pr' => $clamp(($sumPv[$h] + PV_LEARN_PRIOR_WH * $prAll) / ($sumPot[$h] + PV_LEARN_PRIOR_WH)),
      'n' => $n[$h],
      'pot' => $sumPot[$h],
    ];
  }

  $db->beginTransaction();
  $up = $db->prepare('INSERT OR REPLACE INTO modello (ora_locale, pr, n, pot_wh, updated) VALUES (?, ?, ?, ?, ?)');
  foreach ($model as $h => $m) {
    $up->execute([$h, round($m['pr'], 4), $m['n'], round($m['pot'], 1), $now]);
  }

  /* Quanto ci azzecca, a giornata: kWh previsti col giorno prima (gti_d1) e
   * il modello di adesso contro i kWh misurati, sulle giornate intere in cui
   * ogni ora di sole ha sia la previsione sia la misura. */
  $days = [];
  foreach ($rows as $r) {
    $day = (new DateTimeImmutable('@' . $r['ora']))->setTimezone(new DateTimeZone('Europe/Rome'))->format('Y-m-d');
    $days[$day] = $days[$day] ?? ['pred' => 0.0, 'pv' => 0.0, 'ok' => true];
    if ($r['gti_d1'] === null) {
      if ((float) $r['gti'] >= PV_LEARN_MIN_GTI) {
        $days[$day]['ok'] = false;
      }
      continue;
    }
    $days[$day]['pred'] += (float) $r['gti_d1'] * $kwp * $model[pvLearnLocalHour((int) $r['ora'])]['pr'];
    $days[$day]['pv'] += (float) $r['pv_wh'];
  }
  $today = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Europe/Rome'))->format('Y-m-d');
  $errs = [];
  foreach ($days as $day => $d) {
    if ($day !== $today && $d['ok'] && $d['pv'] >= 200) {
      $errs[] = abs($d['pred'] - $d['pv']) / $d['pv'];
    }
  }
  $meta = [
    'fit_at' => $now,
    'giorni' => count(array_unique(array_map(static fn($r) => intdiv((int) $r['ora'], 86400), $rows))),
    'err_giorno' => $errs ? round(array_sum($errs) / count($errs), 3) : null,
    'giorni_err' => count($errs),
  ];
  $mt = $db->prepare('INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)');
  foreach ($meta as $k => $v) {
    $mt->execute([$k, $v === null ? null : (string) $v]);
  }
  $db->commit();
  return ['model' => $model, 'meta' => $meta];
}

/**
 * Il modello per il browser: rendimento per ora locale 0..23, quello di tutte
 * le ore insieme, giornate imparate ed errore medio a giornata. null se il DB
 * non c'e' ancora (index.php resta su PV_PR).
 */
function pvLearnModel(): ?array
{
  $db = pvLearnDb(false);
  if ($db === null) {
    return null;
  }
  try {
    $hours = array_fill(0, 24, null);
    $all = null;
    foreach ($db->query('SELECT ora_locale, pr FROM modello') as $r) {
      if ((int) $r['ora_locale'] < 0) {
        $all = (float) $r['pr'];
      } else {
        $hours[(int) $r['ora_locale']] = (float) $r['pr'];
      }
    }
    if ($all === null) {
      return null;
    }
    $meta = [];
    foreach ($db->query('SELECT k, v FROM meta') as $r) {
      $meta[$r['k']] = $r['v'];
    }
    return [
      'prHour' => $hours,
      'prAll' => $all,
      'giorni' => (int) ($meta['giorni'] ?? 0),
      'err' => isset($meta['err_giorno']) ? (float) $meta['err_giorno'] : null,
      'giorniErr' => (int) ($meta['giorni_err'] ?? 0),
    ];
  } catch (Throwable $e) {
    return null;
  }
}
