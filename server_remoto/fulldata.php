<?php
declare(strict_types=1);

// The full dashboard: every card and chart. It was index.php until 2026-12-18,
// and comments elsewhere that mention index.php's cards mean this file. The
// home page is now the phone-first weather page.

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

date_default_timezone_set('Europe/Rome');

$file_path = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/') . "/icache.html";

ob_start();

require_once 'funzioni.php';
require_once 'connessione.php'; // Defines $link
require_once __DIR__ . '/instant_lib.php';
require_once __DIR__ . '/pv_learn_lib.php';

/**
 * Every number on this page comes from ONE render-ready snapshot kept in RAM
 * (/dev/shm/thermo_data/instant.json — see instant_store.php). carica_dati.php
 * rebuilds it on each upload from the Raspberry, so a normal page load costs
 * zero MySQL queries; we only rebuild here when the snapshot is missing or has
 * aged out. live.php serves the very same structure to the browser, which is
 * why the AJAX refresh can never disagree with this first paint.
 */
$p = meteo_payload_get($link instanceof mysqli ? $link : null);

if ($p === null) {
  http_response_code(503);
  exit('Dati non disponibili');
}

$emAvailable = !empty($p['emAvailable']);
$rev = (int) ($p['rev'] ?? 0);

/**
 * Inline `display:none` for the markup variants that are rendered but inactive
 * (forecast icons, the river's dry/wet glyph, blocks with nothing to say).
 * All variants stay in the DOM so the poller can swap them without a reload.
 */
function showStyle($cond): string
{
  return $cond ? '' : 'display:none;';
}

// Consumo casa leads to its hourly bar chart further down the page; to the
// line chart only when the bar chart is not there.
$casaHref = !empty($p['oraria']['casaShow']) ? '#oraria-casa' : 'grafico.php?var=casa';
?>
<!doctype html>
<html lang="it">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#f1f5f9">
  <meta name="theme-color" media="(max-width: 600px)" content="#f9f9ff">
  <title>Dashboard Meteo Cesana</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <!-- Material 3 phone layout only: the font is fetched only where a rule uses it. -->
  <link href="https://fonts.googleapis.com/css2?family=Roboto+Flex:opsz,wght@8..144,400..700&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg-color: #f1f5f9;
      --card-bg: #ffffff;
      --text-main: #0f172a;
      --text-muted: #64748b;
      --text-faint: #94a3b8;
      --line: #e2e8f0;
      --track: #e2e8f0;
      --card-border: rgba(15, 23, 42, 0.06);
      --radius: 20px;
      --gap: 18px;
      --accent-blue: #3b82f6;
      --accent-orange: #f59e0b;
      --accent-red: #ef4444;
      --accent-yellow: #eab308;
      --accent-teal: #14b8a6;
      --accent-ice: #0ea5e9;
      --accent-purple: #8b5cf6;
      --accent-dry: #92400e;
      --accent-green: #16a34a;
      --shadow: 0 1px 2px rgba(15, 23, 42, 0.04), 0 10px 28px -14px rgba(15, 23, 42, 0.18);
      --shadow-hover: 0 1px 2px rgba(15, 23, 42, 0.05), 0 18px 36px -16px rgba(15, 23, 42, 0.28);
    }

    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }

    html {
      -webkit-text-size-adjust: 100%;
      -webkit-tap-highlight-color: transparent;
    }

    body {
      font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif;
      background: radial-gradient(1200px 600px at 10% -10%, #e0f2fe 0%, transparent 60%),
        radial-gradient(900px 500px at 100% 0%, #fef3c7 0%, transparent 55%),
        var(--bg-color);
      background-attachment: fixed;
      color: var(--text-main);
      padding: 0 20px 28px;
      padding-left: max(20px, env(safe-area-inset-left));
      padding-right: max(20px, env(safe-area-inset-right));
      -webkit-font-smoothing: antialiased;
      font-feature-settings: 'cv11', 'ss01';
    }

    a {
      text-decoration: none !important;
      color: inherit;
      display: flex;
      flex-direction: column;
      align-items: center;
      width: 100%;
      height: 100%;
    }

    /* Testata fissa e traslucida: titolo a sinistra, i due orologi a destra.
       Su telefono va su due righe centrate (vedi la media query in fondo). */
    header {
      position: sticky;
      top: 0;
      z-index: 10;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px 16px;
      flex-wrap: wrap;
      max-width: 1240px;
      margin: 0 auto 22px;
      padding: 14px 4px;
      padding-top: max(14px, env(safe-area-inset-top));
      background: rgba(241, 245, 249, 0.72);
      -webkit-backdrop-filter: saturate(180%) blur(14px);
      backdrop-filter: saturate(180%) blur(14px);
      border-bottom: 1px solid var(--card-border);
    }

    header h1 {
      font-weight: 800;
      font-size: 1.35rem;
      letter-spacing: -0.02em;
    }

    .dashboard-grid {
      display: grid;
      gap: var(--gap);
      max-width: 1240px;
      margin: 0 auto;
      grid-template-columns: repeat(auto-fill, minmax(270px, 1fr));
    }

    /* Il colore della card resta nel bordo alto (le classi border-* e gli
       stati discharging/exporting/drawing lo cambiano), solo piu' sottile. */
    .card {
      position: relative;
      background: var(--card-bg);
      border-radius: var(--radius);
      padding: 20px 18px 16px;
      box-shadow: var(--shadow);
      border: 1px solid var(--card-border);
      border-top: 3px solid transparent;
      transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.3s ease;
      min-height: 240px;
      min-width: 0;   /* senza, il contenuto largo allarga la colonna della griglia */
      overflow: hidden;
    }

    @media (hover: hover) {
      .card:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow-hover);
      }
    }

    .card > a:active {
      opacity: 0.85;
    }

    /* L'icona sta in una pastiglia tinta del suo stesso colore. */
    .card-icon {
      width: 46px;
      height: 46px;
      padding: 10px;
      margin-bottom: 12px;
      border-radius: 14px;
      fill: currentColor;
      background: color-mix(in srgb, currentColor 12%, transparent);
      flex-shrink: 0;
    }

    .icon-temp {
      color: var(--accent-red);
    }

    .icon-power {
      color: var(--accent-orange);
    }

    .icon-humi {
      color: var(--accent-teal);
    }

    .icon-water {
      color: var(--accent-blue);
    }

    .icon-cold {
      display: none;
    }

    .card.freezing .icon-warm {
      display: none;
    }

    .card.freezing .icon-cold {
      display: block;
      color: var(--accent-ice);
      fill: none;
      stroke: var(--accent-ice);
      stroke-width: 2;
    }

    .icon-night {
      display: none;
    }

    .card.night-mode .icon-day {
      display: none;
    }

    .card.night-mode .icon-night {
      display: block;
    }

    .card-label {
      font-size: 0.7rem;
      font-weight: 600;
      color: var(--text-muted);
      text-transform: uppercase;
      letter-spacing: 0.07em;
      margin-bottom: 6px;
      text-align: center;
    }

    .card-value {
      font-size: 2.4rem;
      font-weight: 800;
      line-height: 1;
      letter-spacing: -0.03em;
      font-variant-numeric: tabular-nums;
    }

    .card-unit {
      font-size: 0.95rem;
      font-weight: 600;
      letter-spacing: 0;
      color: var(--text-muted);
      margin-left: 4px;
    }

    .minmax-row {
      display: flex;
      justify-content: center;
      width: 100%;
      padding-top: 12px;
      border-top: 1px solid var(--line);
      margin-top: auto;
    }

    .minmax-row + .minmax-row {
      margin-top: 10px;
    }

    .minmax-item {
      flex: 1;
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      font-size: 0.78rem;
      font-variant-numeric: tabular-nums;
      min-width: 0;
    }

    .minmax-item + .minmax-item {
      border-left: 1px solid var(--line);
    }

    .minmax-label {
      display: block;
      color: var(--text-faint);
      font-size: 0.6rem;
      font-weight: 600;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      margin-bottom: 3px;
    }

    .ice-prediction {
      font-size: 0.65rem;
      color: var(--accent-ice);
      margin-top: 2px;
      text-align: center;
      width: 100%;
    }

    .minmax-val {
      font-weight: 700;
    }

    /* La riga di testa della card Statistiche: stessa struttura delle altre,
       un filo piu' grande perche' e' il numero che si guarda per primo. */
    .minmax-lead .minmax-val {
      font-size: 1.15rem;
    }

    /* Seconda riga sotto un valore: i kWh che vanno con le ore di Statistiche. */
    .minmax-sub {
      color: var(--text-faint);
      font-size: 0.68rem;
      font-weight: 600;
      margin-top: 1px;
    }

    .val-min {
      color: var(--accent-blue);
    }

    .val-max {
      color: var(--accent-red);
    }

    .trend-up {
      color: var(--accent-red);
    }

    .trend-down {
      color: var(--accent-blue);
    }

    .border-temp {
      border-top-color: var(--accent-red);
    }

    .border-pres {
      border-top-color: var(--accent-purple);
    }

    .border-rain {
      border-top-color: var(--accent-blue);
    }

    .icon-rain {
      color: var(--accent-blue);
    }

    /* Six 15-minute buckets in one row: same idea as .minmax-row but tighter,
       since six clock times have to fit on a phone without wrapping. */
    .rain-row {
      display: flex;
      justify-content: space-between;
      width: 100%;
      padding-top: 15px;
      border-top: 1px solid var(--line);
      margin-top: auto;
      gap: 2px;
    }

    .rain-item {
      flex: 1;
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      min-width: 0;
    }

    .rain-when {
      color: var(--text-faint);
      font-size: 0.6rem;
      font-variant-numeric: tabular-nums;
      text-transform: uppercase;
      margin-bottom: 3px;
      white-space: nowrap;
    }

    .rain-mm {
      font-weight: 700;
      font-size: 0.8rem;
      font-variant-numeric: tabular-nums;
      color: var(--text-muted);
    }

    .rain-prob {
      font-size: 0.6rem;
      color: var(--text-faint);
      font-variant-numeric: tabular-nums;
      margin-top: 1px;
    }

    /* While it is raining the 90' total gives way to twelve hourly bars:
       sized to sit where the big .card-value number normally is. */
    .rain-chart {
      width: 100%;
      margin-top: 4px;
    }

    .rain-bars {
      display: flex;
      align-items: flex-end;
      gap: 2px;
      height: 44px;
      border-bottom: 1px solid var(--line);
    }

    .rain-bar {
      flex: 1;
      min-width: 0;
      border-radius: 2px 2px 0 0;
      background: var(--accent-blue);
    }

    .rain-hours {
      display: flex;
      gap: 2px;
      margin-top: 2px;
    }

    .rain-hours span {
      flex: 1;
      min-width: 0;
      font-size: 0.5rem;
      color: var(--text-faint);
      font-variant-numeric: tabular-nums;
      text-align: center;
      white-space: nowrap;
      overflow: visible;
      letter-spacing: -0.02em;
    }

    .rain-chart-caption {
      font-size: 0.68rem;
      color: var(--text-muted);
      margin-top: 2px;
      font-variant-numeric: tabular-nums;
    }

    .border-power {
      border-top-color: var(--accent-orange);
    }

    .border-humi {
      border-top-color: var(--accent-teal);
    }

    .border-sky {
      border-top-color: var(--accent-blue);
    }

    /* Emoji instead of an SVG: same pastille, glyph centred in it. */
    .sky-icon {
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.5rem;
      line-height: 1;
      color: var(--accent-blue);
    }

    .sky-value {
      font-size: 1.5rem;
      letter-spacing: -0.01em;
      text-align: center;
    }

    /* Humidity sharing the pressure card's big number. */
    .pres-humi-sep {
      margin: 0 8px;
      color: var(--text-faint);
      font-weight: 400;
    }

    .pres-humi {
      color: var(--accent-teal);
      cursor: pointer;
    }

    .border-water {
      border-top-color: var(--accent-blue);
    }

    .river-dry {
      border-top-color: var(--accent-dry);
    }

    .border-multi {
      border-top-color: var(--accent-teal);
    }

    .border-grid {
      border-top-color: var(--accent-blue);
    }

    .border-grid.exporting {
      border-top-color: var(--accent-green);
    }

    .border-house {
      border-top-color: var(--accent-purple);
    }

    /* Prelievo: verde quando e' zero (tutto da fotovoltaico), rosso quando
       stiamo comprando dalla rete. */
    .border-draw {
      border-top-color: var(--accent-green);
    }

    .border-draw.drawing {
      border-top-color: var(--accent-red);
    }

    .icon-draw {
      color: var(--accent-green);
    }

    .border-draw.drawing .icon-draw {
      color: var(--accent-red);
    }

    .icon-grid {
      color: var(--accent-blue);
    }

    .border-grid.exporting .icon-grid {
      color: var(--accent-green);
    }

    .icon-house {
      color: var(--accent-purple);
    }

    /* Statistiche: viola come le altre letture derivate. */
    .border-stats {
      border-top-color: var(--accent-purple);
    }

    .icon-stats {
      color: var(--accent-purple);
    }

    .state-row {
      display: flex;
      justify-content: center;
      padding: 6px 0 2px;
    }

    .state-icon {
      width: 26px;
      height: 26px;
    }

    /* Inizio carica: viola come le altre letture "derivate", per non farla
       sembrare la misura diretta di uno strumento. */
    .border-inizio {
      border-top-color: var(--accent-purple);
    }

    .icon-inizio {
      color: var(--accent-purple);
    }

    .border-casabatt {
      border-top-color: var(--accent-teal);
    }

    .icon-casabatt {
      color: var(--accent-teal);
    }

    /* Batteria: verde mentre carica o riposa, arancione mentre scarica --
       stessa logica del bordo e dell'icona, cosi' il colore si legge da lontano. */
    .border-batt {
      border-top-color: var(--accent-green);
    }

    .border-batt.discharging {
      border-top-color: var(--accent-orange);
    }

    .icon-batt {
      color: var(--accent-green);
    }

    .border-batt.discharging .icon-batt {
      color: var(--accent-orange);
    }

    /* Dati Venus E: i valori grezzi del pacco, stessa griglia della
       diagnostica. Grigio perche' non interpreta niente: e' la fonte. */
    .border-raw {
      border-top-color: var(--text-muted);
    }

    .icon-raw {
      color: var(--text-muted);
    }

    /* Quadro principale: stessa griglia della diagnostica batteria (riusa
       .diag-group / .diag-rows), altro colore perche' guarda l'impianto e non
       il pacco. Nessun valore e' un link: queste letture non sono storicizzate,
       quindi non c'e' grafico da aprire. */
    .border-quadro {
      border-top-color: var(--accent-purple);
    }

    .icon-quadro {
      color: var(--accent-purple);
    }

    /* Energia: stessa griglia della diagnostica (.diag-group / .diag-rows),
       giallo come il sole da cui arriva quasi tutta. */
    .border-energy {
      border-top-color: var(--accent-yellow);
    }

    .icon-energy {
      color: var(--accent-yellow);
    }

    /* Produzione FV oraria: card a tutta larghezza, barre disegnate in JS. */
    .card-wide {
      grid-column: 1 / -1;
      min-height: 0;
    }

    .hourly-chart {
      width: 100%;
      height: 220px;
      display: block;
    }

    .hourly-chart text {
      font-size: 11px;
      fill: var(--text-muted);
    }

    .hourly-block {
      width: 100%;
    }

    .hourly-totals-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr));
      gap: 12px 24px;
      margin-top: 14px;
    }

    .hourly-totals-title {
      font-size: 0.8rem;
      font-weight: 600;
      color: var(--text-muted);
      margin-bottom: 4px;
    }

    .hourly-totals {
      width: 100%;
      display: block;
    }

    .hourly-totals text {
      font-size: 12px;
      fill: var(--text-muted);
    }

    .hourly-more {
      text-align: right;
      margin-top: 10px;
    }

    .hourly-more a {
      display: inline-block;
      padding: 8px 14px;
      border-radius: 999px;
      border: 1px solid var(--line);
      font-size: 0.85rem;
      font-weight: 600;
      color: var(--accent-blue);
      text-decoration: none;
    }

    .hourly-more a:hover {
      border-color: var(--accent-blue);
    }

    /* Arrivati dal link di Consumo casa: un lampo per dire quale grafico. */
    .hourly-block {
      scroll-margin-top: 90px;   /* sotto la testata fissa */
      border-radius: 12px;
    }

    .hourly-block:target {
      animation: hourly-flash 1.6s ease-out;
    }

    @keyframes hourly-flash {
      from { background: rgba(139, 92, 246, 0.15); }
      to { background: transparent; }
    }

    .hourly-block + .hourly-block {
      margin-top: 18px;
    }

    .hourly-legend {
      display: flex;
      gap: 16px;
      flex-wrap: wrap;
      justify-content: center;
      font-size: 0.8rem;
      color: var(--text-muted);
      margin-top: 6px;
    }

    .hourly-legend i {
      display: inline-block;
      width: 10px;
      height: 10px;
      border-radius: 2px;
      margin-right: 5px;
      vertical-align: -1px;
    }

    .diag-group .src {
      text-transform: none;
      letter-spacing: 0;
      font-weight: 400;
    }

    .diag-rows .v .dir {
      font-weight: 600;
      color: var(--text-muted);
    }

    .diag-group {
      width: 100%;
      font-size: 0.62rem;
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: var(--text-faint);
      margin: 10px 0 3px;
      text-align: left;
    }

    .diag-rows {
      width: 100%;
      display: grid;
      grid-template-columns: 1fr auto;
      gap: 1px 8px;
      font-size: 0.72rem;
      font-variant-numeric: tabular-nums;
    }

    .diag-rows .k {
      color: var(--text-muted);
      text-align: left;
    }

    .diag-rows .v {
      font-weight: 700;
      text-align: right;
    }

    /* Ogni valore e' un link al proprio grafico. La regola globale su <a> in
       cima al file li stira a colonna a piena altezza (serve alle card, che
       sono interamente cliccabili): qui va annullata, altrimenti la griglia
       si sfascia. */
    .diag-rows a {
      display: inline;
      width: auto;
      height: auto;
      border-bottom: 1px dotted rgba(107, 114, 128, 0.5);
    }

    .diag-rows a:hover {
      border-bottom-style: solid;
      color: var(--accent-ice);
    }

    .diag-rows .v.warn {
      color: var(--accent-orange);
    }

    /* Livello di carica: la barra dice a colpo d'occhio cio' che la percentuale
       dice con precisione. La larghezza arriva dal payload (batt.fill). */
    .batt-bar {
      width: 100%;
      height: 8px;
      margin-top: 10px;
      border-radius: 999px;
      background: var(--track);
      overflow: hidden;
    }

    .batt-fill {
      height: 100%;
      border-radius: 999px;
      transition: width 0.4s ease, background-color 0.4s ease;
    }

    /* Barra a tre segmenti del Consumo Casa: verde fotovoltaico, giallo
       batteria, rosso rete. Stessa altezza e stesso raggio di .batt-bar --
       sono due letture diverse dello stesso impianto e non devono sembrare due
       componenti diversi. */
    .mix-bar {
      display: flex;
      width: 100%;
      height: 8px;
      margin-top: 10px;
      border-radius: 999px;
      background: var(--track);
      overflow: hidden;
    }

    .mix-seg {
      height: 100%;
      transition: width 0.4s ease;
    }

    .mix-legend {
      display: flex;
      justify-content: center;
      flex-wrap: wrap;
      gap: 8px;
      margin-top: 6px;
      font-size: 0.65rem;
      font-weight: 700;
    }

    /* Card Carichi consigliati: un elettrodomestico per riga, nome in nero e
       un pallino il cui colore arriva dal payload. */
    .load-list {
      margin-top: 8px;
      font-size: 0.8rem;
      font-weight: 700;
      color: var(--text-main);
    }

    .load-row {
      display: flex;
      align-items: center;
      gap: 8px;
      padding: 2px 0;
    }

    .load-dot {
      width: 10px;
      height: 10px;
      border-radius: 50%;
      flex-shrink: 0;
    }

    /* Ora consigliata per carico, dalla previsione di irraggiamento. */
    .load-best {
      margin-top: 8px;
      padding-top: 6px;
      border-top: 1px dashed var(--text-muted);
      font-size: 0.72rem;
      color: var(--text-muted);
    }

    .load-best-head {
      font-weight: 800;
      text-transform: uppercase;
      font-size: 0.65rem;
      margin-bottom: 2px;
    }

    .load-best-row {
      display: flex;
      justify-content: space-between;
      gap: 8px;
    }

    .load-best-row b {
      color: var(--text-main);
    }

    /* FV previsto: una riga per giorno, oggi + 6. */
    .fc-rows {
      margin-top: 10px;
      display: grid;
      gap: 5px;
      font-size: 0.72rem;
      color: var(--text-muted);
      font-variant-numeric: tabular-nums;
    }

    .fc-row {
      display: grid;
      grid-template-columns: 3.4em 1fr 3em;
      align-items: center;
      gap: 6px;
    }

    .fc-row.fc-today {
      font-weight: 800;
      color: var(--text-main);
    }

    .fc-day {
      text-align: left;
      white-space: nowrap;
    }

    .fc-track {
      height: 10px;
      display: flex;
      gap: 2px;
    }

    .fc-bar {
      background: var(--accent-orange);
      border-radius: 0 4px 4px 0;
    }

    .fc-bar:not(:last-child) {
      border-radius: 0;
    }

    /* Oggi: la parte ancora da produrre, solo prevista. */
    .fc-bar-rest {
      opacity: 0.4;
    }

    .fc-val {
      text-align: right;
      color: var(--text-main);
    }

    /* Card Rendimento: le ultime 10 misure come barrette. */
    .eff-bars {
      display: flex;
      align-items: flex-end;
      gap: 3px;
      height: 34px;
      width: 100%;
      max-width: 180px;
      margin: 8px auto 0;
      border-bottom: 1px solid var(--text-muted);
      position: relative;
    }

    /* Rendimento per classe di potenza: 18 colonne, scala 0-100 %. */
    .curve-chart {
      display: flex;
      align-items: flex-end;
      gap: 3px;
      height: 140px;
      width: 100%;
      margin-top: 10px;
      border-bottom: 1px solid var(--text-muted);
    }

    /* L'altezza % della barra e' sull'area sotto il padding: l'etichetta
       sta nel padding, cosi' non schiaccia la barra e 100 % e' tutta l'area. */
    .curve-col {
      flex: 1;
      height: 100%;
      box-sizing: border-box;
      padding-top: 12px;
      display: flex;
      flex-direction: column;
      justify-content: flex-end;
      align-items: center;
    }

    .curve-val {
      font-size: 0.6rem;
      color: var(--text-muted);
      line-height: 12px;
      height: 12px;
      margin-bottom: -12px;
      transform: translateY(-12px);
      flex-shrink: 0;
    }

    .curve-bar {
      flex-shrink: 0;
      width: 100%;
      background: var(--accent-orange);
      border-radius: 2px 2px 0 0;
    }

    .curve-bar.empty {
      height: 2px;
      background: var(--text-muted);
      opacity: 0.3;
    }

    /* Il grafico porta alla pagina degli istogrammi per classe. */
    .curve-link {
      display: block;
      width: 100%;
      color: inherit;
      text-decoration: none;
      cursor: pointer;
    }

    .curve-axis {
      position: relative;
      width: 100%;
      height: 14px;
      font-size: 0.6rem;
      color: var(--text-muted);
    }

    .curve-axis span {
      position: absolute;
      transform: translateX(-50%);
    }

    .curve-axis span:first-child {
      transform: none;
    }

    .curve-axis span:last-child {
      transform: translateX(-100%);
    }

    /* La media delle 10 misure, tratteggiata sopra le barre. */
    .eff-avg {
      position: absolute;
      left: 0;
      right: 0;
      border-top: 1.5px dashed var(--text-main);
      pointer-events: none;
    }

    .eff-bar {
      flex: 1;
      border-radius: 2px 2px 0 0;
      min-height: 2px;
    }

    .flow-state {
      font-weight: 800;
      font-size: 0.78rem;
      margin-top: 5px;
      text-transform: uppercase;
    }

    .icon-multi {
      color: var(--accent-teal);
    }

    /* Background blink when a value is patched in by the live poller: a single
       fade was easy to miss on a dashboard nobody is staring at, so the changed
       number flashes three times before settling. */
    .pulse {
      animation: pulse-blink 1.35s ease-in-out;
    }

    @keyframes pulse-blink {
      0%   { background: transparent; }
      8%   { background: rgba(59, 130, 246, 0.35); }
      25%  { background: transparent; }
      40%  { background: rgba(59, 130, 246, 0.35); }
      55%  { background: transparent; }
      70%  { background: rgba(59, 130, 246, 0.35); }
      85%  { background: transparent; }
      100% { background: transparent; }
    }

    /* The negative margin cancels the padding, so the highlight is wider than
       the glyphs without nudging the layout when it appears. */
    .card-value, .minmax-val, .flow-state, [data-live], [data-live-html] {
      border-radius: 6px;
      padding: 0 4px;
      margin-left: -4px;
      margin-right: -4px;
    }

    /* I due orologi in una pillola, con un pallino "live" che pulsa verde
       finche' il poller riceve risposte e diventa rosso quando smette. */
    .header-meta {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      align-items: center;
      gap: 6px;
      padding: 6px 12px;
      border-radius: 999px;
      background: var(--card-bg);
      border: 1px solid var(--card-border);
      box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
      font-size: 0.8rem;
      font-weight: 600;
      font-variant-numeric: tabular-nums;
      color: var(--text-main);
    }

    .header-meta::before {
      content: '';
      width: 8px;
      height: 8px;
      border-radius: 50%;
      background: var(--accent-green);
      box-shadow: 0 0 0 0 rgba(22, 163, 74, 0.5);
      animation: live-dot 2s infinite;
    }

    .header-meta:has(#live-updated.stale)::before {
      background: var(--accent-red);
      animation: none;
    }

    @keyframes live-dot {
      0% { box-shadow: 0 0 0 0 rgba(22, 163, 74, 0.45); }
      70% { box-shadow: 0 0 0 7px rgba(22, 163, 74, 0); }
      100% { box-shadow: 0 0 0 0 rgba(22, 163, 74, 0); }
    }

    .header-meta .meta-label {
      font-size: 0.62rem;
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      opacity: 0.7;
    }

    .header-meta .meta-sep {
      opacity: 0.4;
    }

    /* The poller stopped getting answers: the time above is no longer current. */
    #live-updated.stale {
      color: var(--accent-red);
      font-weight: 700;
    }

    footer {
      margin-top: 36px;
      text-align: center;
      font-size: 0.75rem;
      color: var(--text-faint);
    }

    @media (prefers-reduced-motion: reduce) {
      .card, .header-meta::before { transition: none; animation: none; }
    }

    /* Tablet: card un po' piu' strette, cosi' ne stanno due per riga. */
    @media (max-width: 900px) {
      :root { --gap: 14px; }

      .dashboard-grid {
        grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
      }
    }

    /* Telefono: due colonne. Le card da un numero solo (temperature, umidita',
       Piave, potenze, i due link) stanno affiancate e compatte; tutte le altre
       -- liste, griglie di valori, grafici -- prendono la riga intera. Il
       flusso "dense" riempie i buchi che lasciano le card larghe. */
    @media (max-width: 600px) {
      :root { --gap: 10px; --radius: 18px; }

      body {
        padding: 0 10px 20px;
        padding-left: max(10px, env(safe-area-inset-left));
        padding-right: max(10px, env(safe-area-inset-right));
      }

      header {
        justify-content: center;
        text-align: center;
        margin-bottom: 14px;
        padding: 10px 0;
        padding-top: max(10px, env(safe-area-inset-top));
      }

      header h1 { font-size: 1.1rem; width: 100%; }

      html, body { overflow-x: clip; }

      .header-meta { font-size: 0.72rem; padding: 4px 10px; }

      .dashboard-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        grid-auto-flow: row dense;
      }

      .card {
        grid-column: 1 / -1;
        min-height: 0;
        padding: 16px 14px 14px;
      }

      .card[data-card="tempSole"], .card[data-card="tempOmbra"],
      .card[data-card="tempInterno"], .card[data-card="sky"],
      .card[data-card="piave"], .card[data-card="pv"],
      .card[data-card="grid"], .card[data-card="prelievo"],
      .card.border-multi {
        grid-column: auto;
        padding: 14px 10px 12px;
      }

      .card-icon {
        width: 40px;
        height: 40px;
        padding: 8px;
        border-radius: 12px;
        margin-bottom: 8px;
      }

      .card-value { font-size: 2rem; }

      .card[data-card="tempSole"] .card-value, .card[data-card="tempOmbra"] .card-value,
      .card[data-card="sky"] .card-value.sky-value { font-size: 1.15rem; }

      .card[data-card="tempInterno"] .card-value,
      .card[data-card="piave"] .card-value, .card[data-card="pv"] .card-value,
      .card[data-card="grid"] .card-value, .card[data-card="prelievo"] .card-value {
        font-size: 1.65rem;
      }

      .card.border-multi .card-value {
        font-size: 1rem !important;
      }

      .card-label { font-size: 0.62rem; letter-spacing: 0.05em; }

      .card-unit { font-size: 0.8rem; }

      .minmax-item { font-size: 0.72rem; }

      .minmax-label { font-size: 0.55rem; letter-spacing: 0.03em; }

      .diag-rows { font-size: 0.78rem; gap: 3px 8px; }

      .hourly-chart { height: 180px; }

      .hourly-legend { gap: 6px 12px; font-size: 0.72rem; }
    }

    /* ── Material 3 (telefono) ───────────────────────────────────────────
       Sopra i 600 px la pagina resta com'e'. Sotto, lo stesso markup prende
       il linguaggio Material 3: token colore della baseline (seed blu),
       Roboto Flex, card "filled" senza bordo colorato e tinte del proprio
       colore (lo stato -- scarica, prelievo, export, Piave secco -- cambia la
       tinta come prima cambiava il bordo), top app bar che si colora quando
       la pagina scorre, orologi in un assist chip, state layer al tocco.
       --c e' il colore di categoria di ogni card: definito qui accanto alle
       classi border-* esistenti, lo usa solo il blocco del telefono. */
    .card { --c: var(--text-muted); }
    .border-temp { --c: var(--accent-red); }
    .border-pres, .border-house, .border-stats, .border-inizio, .border-quadro { --c: var(--accent-purple); }
    .border-rain, .border-sky, .border-water, .border-grid { --c: var(--accent-blue); }
    .border-power { --c: var(--accent-orange); }
    .border-humi, .border-multi, .border-casabatt { --c: var(--accent-teal); }
    .border-energy { --c: var(--accent-yellow); }
    .border-draw, .border-batt, .border-grid.exporting { --c: var(--accent-green); }
    .border-draw.drawing { --c: var(--accent-red); }
    .border-batt.discharging { --c: var(--accent-orange); }
    .river-dry { --c: var(--accent-dry); }
    .card.freezing { --c: var(--accent-ice); }

    /* Prossimi giorni: esiste solo nel layout del telefono. */
    .card[data-card="days"] { display: none; }

    @media (max-width: 600px) {
      :root {
        --md-primary: #415f91;
        --md-on-primary: #ffffff;
        --md-primary-container: #d6e3ff;
        --md-secondary-container: #dae2f9;
        --md-on-secondary-container: #3e4759;
        --md-surface: #f9f9ff;
        --md-surface-container-lowest: #ffffff;
        --md-surface-container-low: #f3f3fa;
        --md-surface-container: #ededf4;
        --md-surface-container-high: #e7e8ee;
        --md-surface-container-highest: #e2e2e9;
        --md-on-surface: #191c20;
        --md-on-surface-variant: #44474e;
        --md-outline: #74777f;
        --md-outline-variant: #c4c6d0;
        --md-easing: cubic-bezier(0.2, 0, 0, 1);

        /* Le variabili che il resto del foglio gia' usa, rimappate sui token:
           cosi' divisori, testi secondari e tracce seguono senza toccarli. */
        --bg-color: var(--md-surface);
        --card-bg: var(--md-surface-container-lowest);
        --text-main: var(--md-on-surface);
        --text-muted: var(--md-on-surface-variant);
        --text-faint: var(--md-outline);
        --line: var(--md-outline-variant);
        --track: var(--md-surface-container-highest);
        --card-border: transparent;
        --radius: 16px;
        --gap: 10px;
      }

      body {
        font-family: 'Roboto Flex', Roboto, system-ui, sans-serif;
        font-feature-settings: normal;
        background: var(--md-surface);
        padding: 0 12px 24px;
        padding-left: max(12px, env(safe-area-inset-left));
        padding-right: max(12px, env(safe-area-inset-right));
      }

      /* Top app bar: superficie piena, titolo title-large a sinistra, chip
         sotto. Diventa surface-container quando il contenuto ci scorre sotto
         (classe .scrolled dallo script in fondo). */
      header {
        justify-content: flex-start;
        text-align: left;
        gap: 6px;
        margin: 0 -12px 12px;
        padding: 12px 16px 10px;
        padding-top: max(12px, env(safe-area-inset-top));
        background: var(--md-surface);
        -webkit-backdrop-filter: none;
        backdrop-filter: none;
        border-bottom: 0;
        transition: background-color 0.25s var(--md-easing), box-shadow 0.25s var(--md-easing);
      }

      header.scrolled {
        background: var(--md-surface-container);
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.12);
      }

      header h1 {
        font-size: 1.375rem;      /* title-large 22/28 */
        line-height: 1.75rem;
        font-weight: 400;
        letter-spacing: 0;
        width: 100%;
      }

      /* Assist chip: 32 px, angoli 8 px, contorno outline-variant. */
      .header-meta {
        height: 32px;
        padding: 0 12px 0 10px;
        gap: 6px;
        border-radius: 8px;
        background: transparent;
        border: 1px solid var(--md-outline-variant);
        box-shadow: none;
        font-size: 0.875rem;      /* label-large */
        font-weight: 500;
        letter-spacing: 0.006em;
        color: var(--md-on-surface-variant);
      }

      .header-meta .meta-label {
        font-size: 0.75rem;
        font-weight: 500;
        text-transform: none;
        letter-spacing: 0.03em;
      }

      /* Card "filled": niente ombra ne' bordo, la tinta del proprio colore
         sulla superficie. Il bordo alto colorato del desktop qui non c'e'. */
      .card {
        border: 0;
        box-shadow: none;
        background: color-mix(in srgb, var(--c) 7%, var(--md-surface-container-lowest));
        transition: background-color 0.3s var(--md-easing);
        -webkit-tap-highlight-color: transparent;
      }

      /* State layer al tocco: on-surface al 10 %, sopra la tinta. */
      .card::after {
        content: '';
        position: absolute;
        inset: 0;
        border-radius: inherit;
        background: var(--md-on-surface);
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.15s var(--md-easing);
      }

      .card:active::after { opacity: 0.1; }
      .card > a:active { opacity: 1; }

      /* Icona in un contenitore tonale tondo, del colore della card. */
      .card-icon {
        border-radius: 50%;
        background: color-mix(in srgb, currentColor 16%, transparent);
      }

      .card-label {
        font-size: 0.75rem;       /* label-medium */
        font-weight: 500;
        text-transform: none;
        letter-spacing: 0.03em;
        color: var(--md-on-surface-variant);
      }

      /* Numeri: display/headline, peso regolare come vuole M3. */
      .card-value {
        font-weight: 400;
        letter-spacing: -0.01em;
      }

      .card-unit {
        font-weight: 500;
        color: var(--md-on-surface-variant);
      }

      /* Le temperature attuali sono il dato che si cerca per primo: display-
         small (40 px), le piu' grandi della pagina. La regola del telefono
         piu' sopra le aveva ridotte a 1.15rem per Sole/Ombra. In mezza
         larghezza "-12.5 °C" ci sta ancora (~125 px su ~158 utili a 360 px). */
      .card[data-card="tempSole"] .card-value,
      .card[data-card="tempOmbra"] .card-value,
      .card[data-card="tempInterno"] .card-value {
        font-size: 2.5rem;
        font-weight: 500;
        letter-spacing: -0.02em;
        margin: 2px 0 4px;
      }

      /* Di notte la card FV e' nascosta e lascerebbe un buco accanto a Cielo:
         il flusso "dense" ci tirerebbe su Fiume Piave, scombinando l'ordine
         (Piave deve stare dopo Carichi, prima di Pressione). Cielo allora
         prende la riga intera. "none" copre sia display:none del PHP sia
         display: none messo dal poller. */
      .dashboard-grid:has(> .card[data-card="pv"][style*="none"]) > .card[data-card="sky"] {
        grid-column: 1 / -1;
      }

      /* Pioggia prevista: sul telefono solo quando c'e' qualcosa da dire
         (classe gestita dallo script del nowcast). Sul desktop resta. */
      .card.rain-zero { display: none; }

      /* Prossimi giorni: striscia compatta, una colonna per giorno. */
      .card[data-card="days"] {
        display: block;
        grid-column: 1 / -1;
        padding: 12px 8px 10px;
      }

      .card[data-card="days"].days-empty { display: none; }

      .card[data-card="days"] .card-label { margin-bottom: 8px; }

      .days-row {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        width: 100%;
      }

      .day {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 2px;
        min-width: 0;
        font-variant-numeric: tabular-nums;
      }

      .day + .day { border-left: 1px solid color-mix(in srgb, var(--md-outline-variant) 70%, transparent); }

      .day-name {
        font-size: 0.6875rem;     /* label-small */
        font-weight: 500;
        letter-spacing: 0.03em;
        color: var(--md-on-surface-variant);
        text-transform: capitalize;
      }

      .day-icon { font-size: 1.35rem; line-height: 1.3; }

      .day-temp { font-size: 0.75rem; white-space: nowrap; }
      .day-temp .max { color: var(--accent-red); font-weight: 500; }
      .day-temp .min { color: var(--accent-blue); }

      .day-rain {
        font-size: 0.625rem;
        font-weight: 500;
        color: var(--accent-blue);
        min-height: 0.75rem;
      }

      .card[data-card="tempSole"] .card-unit,
      .card[data-card="tempOmbra"] .card-unit,
      .card[data-card="tempInterno"] .card-unit {
        font-size: 1rem;
      }

      .minmax-label, .rain-when {
        font-size: 0.6875rem;     /* label-small */
        font-weight: 500;
        text-transform: none;
        letter-spacing: 0.03em;
      }

      .minmax-val { font-weight: 500; }

      .minmax-row, .rain-row {
        border-top-color: color-mix(in srgb, var(--md-outline-variant) 70%, transparent);
      }

      .minmax-item + .minmax-item {
        border-left-color: color-mix(in srgb, var(--md-outline-variant) 70%, transparent);
      }

      /* Intestazioni di sezione delle griglie di valori: label-large primary. */
      .diag-group {
        font-size: 0.8125rem;
        font-weight: 500;
        text-transform: none;
        letter-spacing: 0.01em;
        color: var(--md-primary);
        margin: 14px 0 4px;
      }

      .diag-rows { gap: 4px 12px; }
      .diag-rows .v { font-weight: 500; }

      .flow-state {
        font-weight: 500;
        text-transform: none;
        letter-spacing: 0.01em;
      }

      /* Linear progress M3: traccia tonale, segmenti separati da un varco. */
      .batt-bar, .mix-bar {
        height: 6px;
        background: var(--md-secondary-container);
      }

      .mix-bar { gap: 3px; background: transparent; }
      .mix-seg { border-radius: 999px; }
      .mix-seg[style*="width:0%"], .mix-seg[style*="width: 0%"] { display: none; }

      .mix-legend { font-weight: 500; }

      /* "Altri grafici": filled tonal button, 40 px. */
      .hourly-more a {
        display: inline-flex;
        width: auto;
        flex-direction: row;
        justify-content: center;
        align-items: center;
        height: 40px;
        padding: 0 24px;
        border: 0;
        border-radius: 20px;
        background: var(--md-secondary-container);
        color: var(--md-on-secondary-container);
        font-size: 0.875rem;
        font-weight: 500;
        letter-spacing: 0.006em;
      }

      .hourly-totals-title {
        font-size: 0.875rem;      /* title-small */
        font-weight: 500;
        color: var(--md-on-surface);
      }

      /* La nota sotto i totali (stesso class, peso 400 inline): body-small. */
      .hourly-totals-title[style*="font-weight:400"] {
        font-size: 0.75rem;
        color: var(--md-on-surface-variant);
      }

      .load-list { font-weight: 500; }
      .load-best { border-top: 1px solid var(--md-outline-variant); }
      .load-best-head { font-weight: 500; text-transform: none; font-size: 0.75rem; letter-spacing: 0.03em; }
      .fc-row.fc-today { font-weight: 600; }

      .pulse { animation-name: pulse-blink-m3; }

      @keyframes pulse-blink-m3 {
        0%, 25%, 55%, 85%, 100% { background: transparent; }
        8%, 40%, 70% { background: color-mix(in srgb, var(--md-primary) 22%, transparent); }
      }

      footer {
        font-size: 0.75rem;       /* body-small */
        color: var(--md-on-surface-variant);
        margin-top: 28px;
      }
    }
  </style>
</head>

<body>
  <header>
    <h1>Stazione Meteo Cesana</h1>
    <!-- Two different clocks: when the station took the reading (server time,
         travels with the payload) and when this browser last heard back from
         live.php (the visitor's own clock, filled in by the poller). -->
    <p class="header-meta">
      <span class="meta-label">Dato</span>
      <span data-live="headerTime"><?php echo $p['headerTime']; ?></span>
      <span class="meta-sep">&middot;</span>
      <span class="meta-label">Aggiornato</span>
      <span id="live-updated">&mdash;</span>
    </p>
  </header>

  <div class="dashboard-grid">
    <!-- 1. Temp Sole -->
    <div class="card border-temp <?php echo $p['tempSole']['freezing'] ? 'freezing' : ''; ?>" data-card="tempSole">
      <a href="temp_stats.php?var=temperatura">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-temp icon-warm" viewBox="0 0 24 24">
          <path
            d="M14 2a5 5 0 0 0-5 5v8a5 5 0 0 0-2.15 4.096A5 5 0 0 0 12 24a5 5 0 0 0 5.15-4.904A5 5 0 0 0 15 15V7a5 5 0 0 0-1-3Z" />
        </svg>
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-cold" viewBox="0 0 24 24">
          <path d="M2 12h20M12 2v20M20 4l-8 8-8-8M4 20l8-8 8 8" />
        </svg>
        <div class="card-label">Temperatura Sole</div>
        <div class="card-value"><span data-live="tempSole.val"><?php echo $p['tempSole']['val']; ?></span><span
            class="card-unit">°C</span></div>
        <div class="minmax-row">
          <div class="minmax-item"><span class="minmax-label">Min</span><span class="minmax-val val-min"
              data-live="tempSole.min" data-suffix="°"><?php echo $p['tempSole']['min']; ?>°</span></div>
          <div class="minmax-item"><span class="minmax-label">Trend</span><span
              data-live-html="tempSole.trend"><?php echo $p['tempSole']['trend']; ?></span></div>
          <div class="minmax-item"><span class="minmax-label">Max</span><span class="minmax-val val-max"
              data-live="tempSole.max" data-suffix="°"><?php echo $p['tempSole']['max']; ?>°</span></div>
        </div>
      </a>
    </div>

    <!-- 2. Temp Ombra (DB column: tombra) -->
    <div class="card border-temp <?php echo $p['tempOmbra']['freezing'] ? 'freezing' : ''; ?>" data-card="tempOmbra">
      <a href="temp_stats.php?var=tombra">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-temp icon-warm" viewBox="0 0 24 24">
          <path
            d="M14 2a5 5 0 0 0-5 5v8a5 5 0 0 0-2.15 4.096A5 5 0 0 0 12 24a5 5 0 0 0 5.15-4.904A5 5 0 0 0 15 15V7a5 5 0 0 0-1-3Z" />
        </svg>
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-cold" viewBox="0 0 24 24">
          <path d="M2 12h20M12 2v20M20 4l-8 8-8-8M4 20l8-8 8 8" />
        </svg>
        <div class="card-label">Temperatura Ombra</div>
        <div class="card-value"><span data-live="tempOmbra.val"><?php echo $p['tempOmbra']['val']; ?></span><span
            class="card-unit">°C</span></div>
        <div class="minmax-row">
          <div class="minmax-item"><span class="minmax-label">Min</span><span class="minmax-val val-min"
              data-live="tempOmbra.min" data-suffix="°"><?php echo $p['tempOmbra']['min']; ?>°</span></div>
          <div class="minmax-item"><span class="minmax-label">Trend</span><span
              data-live-html="tempOmbra.trend"><?php echo $p['tempOmbra']['trend']; ?></span></div>
          <div class="minmax-item"><span class="minmax-label">Max</span><span class="minmax-val val-max"
              data-live="tempOmbra.max" data-suffix="°"><?php echo $p['tempOmbra']['max']; ?>°</span></div>
        </div>
      </a>
    </div>

    <!-- 5. Cielo adesso (Open-Meteo `current`, lato browser come la pioggia):
         weather code + nuvolosità. Riempita dallo script del nowcast. -->
    <div class="card border-sky" data-card="sky">
      <a href="previsioni.php">
        <span class="card-icon sky-icon" id="sky-icon">&#9729;&#65039;</span>
        <div class="card-label">Cielo</div>
        <div class="card-value sky-value" id="sky-text">&mdash;</div>
        <div id="sky-sub"
          style="font-weight:800; font-size:0.75rem; color:var(--text-muted); margin-top:5px; text-transform:uppercase;">
          Caricamento&hellip;
        </div>
        <div id="sky-layers" style="margin-top:3px; font-size:0.68rem; color:var(--text-muted);"></div>
        <div class="minmax-row">
          <div class="minmax-item"><span class="minmax-label">Nuvole</span><span class="minmax-val"
              id="sky-cloud">&mdash;</span></div>
          <div class="minmax-item"><span class="minmax-label">Prossime 12h</span><span class="minmax-val"
              id="sky-cloud12">&mdash;</span></div>
          <div class="minmax-item"><span class="minmax-label">Visibilità</span><span class="minmax-val"
              id="sky-vis">&mdash;</span></div>
        </div>
        <!-- Irraggiamento previsto sul piano dei moduli (Open-Meteo
             global_tilted_irradiance, 28° verso 30° est) e il FV che ne viene. -->
        <div class="minmax-row">
          <div class="minmax-item"><span class="minmax-label">Sole ora</span><span class="minmax-val"
              id="sky-irr">&mdash;</span></div>
          <div class="minmax-item"><span class="minmax-label" id="sky-irr-peak-label">Picco</span><span class="minmax-val"
              id="sky-irr-peak">&mdash;</span></div>
          <div class="minmax-item"><span class="minmax-label" id="sky-pv-label">FV previsto</span><span class="minmax-val"
              id="sky-pv">&mdash;</span></div>
        </div>
        <div id="sky-pr" style="margin-top:3px; font-size:0.65rem; color:var(--text-muted);"></div>
      </a>
    </div>

    <!-- 5b. Prossimi giorni: solo telefono, striscia a tutta larghezza sotto
         Cielo (che di giorno e' a mezza larghezza). Open-Meteo daily in ora
         locale, riempita da renderDays(); resta nascosta (days-empty) finche'
         non arrivano i dati o se la richiesta fallisce. -->
    <div class="card border-sky days-empty" data-card="days">
      <a href="previsioni.php">
        <div class="card-label">Prossimi giorni</div>
        <div class="days-row" id="days-row"></div>
      </a>
    </div>

    <!-- 3. Nowcast pioggia (Open-Meteo, lato browser: nessun dato nostro).
         rain-zero: sul telefono la card sparisce finche' la previsione e'
         0 mm nei prossimi 90' e nessuna pioggia nelle 12 h (vedi CSS). Parte
         con la classe, cosi' non compare e poi sparisce: render() / fail() la
         tolgono appena c'e' qualcosa da dire. -->
    <div class="card border-rain rain-zero" data-card="rain">
      <a href="previsioni.php">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-rain" viewBox="0 0 24 24" fill="currentColor">
          <path
            d="M17.5 18c-3 0-5.5-2.5-5.5-5.5 0-3 2.5-5.5 5.5-5.5.4 0 .7 0 1.1.1C17.7 4.8 15 3 12 3 8.1 3 5 6.1 5 10c0 .1 0 .3 0 .4C3.3 11.3 2 13 2 15c0 2.8 2.2 5 5 5h10.5c2.5 0 4.5-2 4.5-4.5s-2-4.5-4.5-4.5" />
          <g stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <line x1="8" y1="21" x2="8" y2="23" />
            <line x1="12" y1="21" x2="12" y2="23" />
            <line x1="16" y1="21" x2="16" y2="23" />
          </g>
        </svg>
        <div class="card-label">Pioggia Prevista</div>
        <div class="card-value" id="rain-value"><span id="rain-total">&mdash;</span><span class="card-unit">mm/90'</span></div>

        <!-- Shown instead of the 90' total while it is actually raining:
             mm/h for each of the next 12 hours, built by the nowcast script. -->
        <div id="rain-chart" class="rain-chart" style="display:none;">
          <div class="rain-bars" id="rain-bars"></div>
          <div class="rain-hours" id="rain-hours"></div>
          <div class="rain-chart-caption" id="rain-chart-caption"></div>
        </div>

        <div id="rain-summary"
          style="font-weight:800; font-size:0.75rem; color:var(--text-muted); margin-top:5px; text-transform:uppercase;">
          Caricamento&hellip;
        </div>

        <div id="rain-next" style="margin-top:3px; font-size:0.68rem; color:var(--text-muted); display:none;">
          &#128337; <span id="rain-next-text"></span>
        </div>

        <!-- One column per native 15-minute bucket of the model, six of them:
             the current one plus the next 90 minutes. Labels are filled in
             with the bucket's own clock time, so the card never implies a
             resolution the API does not have. -->
        <div class="rain-row" id="rain-row">
          <div class="rain-item"><span class="rain-when" data-rain-when="0">&nbsp;</span><span class="rain-mm"
              data-rain="0">&mdash;</span><span class="rain-prob" data-rain-prob="0"></span></div>
          <div class="rain-item"><span class="rain-when" data-rain-when="1">&nbsp;</span><span class="rain-mm"
              data-rain="1">&mdash;</span><span class="rain-prob" data-rain-prob="1"></span></div>
          <div class="rain-item"><span class="rain-when" data-rain-when="2">&nbsp;</span><span class="rain-mm"
              data-rain="2">&mdash;</span><span class="rain-prob" data-rain-prob="2"></span></div>
          <div class="rain-item"><span class="rain-when" data-rain-when="3">&nbsp;</span><span class="rain-mm"
              data-rain="3">&mdash;</span><span class="rain-prob" data-rain-prob="3"></span></div>
          <div class="rain-item"><span class="rain-when" data-rain-when="4">&nbsp;</span><span class="rain-mm"
              data-rain="4">&mdash;</span><span class="rain-prob" data-rain-prob="4"></span></div>
          <div class="rain-item"><span class="rain-when" data-rain-when="5">&nbsp;</span><span class="rain-mm"
              data-rain="5">&mdash;</span><span class="rain-prob" data-rain-prob="5"></span></div>
        </div>
      </a>
    </div>

    <!-- 4. Produzione Fotovoltaico (Shelly Pro EM-50, canale em1:1).
         Nascosta mentre la produzione e' 0 (notte, sotto PV_ZERO_THRESHOLD):
         il poller la rimostra appena riparte (pvZero nello script). -->
    <div class="card border-power <?php echo $p['pv']['night'] ? 'night-mode' : ''; ?>" data-card="pv"
      style="<?php echo showStyle(!(is_numeric($p['pv']['val']) && (float) $p['pv']['val'] == 0)); ?>">
      <a href="<?php echo $p['pv']['link']; ?>" data-live-href="pv.link">

        <!-- Day icon: solar panel + lightning -->
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-power icon-day" viewBox="0 0 24 24"
          fill="currentColor">
          <!-- panel -->
          <path d="M3 11h18l-1 8H4l-1-8zm2 2 .5 4h13L19 13H5z" opacity="0.9" />
          <path d="M4 9h16v2H4V9z" />
          <!-- panel grid -->
          <path d="M8 11.5v7M12 11.5v7M16 11.5v7" opacity="0.35" />
          <path d="M5.8 14.5h12.4" opacity="0.35" />
          <!-- lightning -->
          <path d="M13 2 8 12h4l-1 10 5-10h-4l1-10z" />
        </svg>

        <!-- Night icon: solar panel + moon -->
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-night" viewBox="0 0 24 24" fill="currentColor">
          <!-- moon -->
          <path
            d="M18.5 2.5c-3.6.6-6.3 3.7-6.3 7.5 0 4.2 3.4 7.6 7.6 7.6 1.1 0 2.1-.2 3-.6-1.2 2.8-4 4.8-7.2 4.8-4.3 0-7.8-3.5-7.8-7.8 0-3.8 2.7-6.9 6.3-7.5-.6-.2-1.1-.3-1.6-.3z"
            opacity="0.9" />
          <!-- panel -->
          <path d="M3 11h18l-1 8H4l-1-8zm2 2 .5 4h13L19 13H5z" opacity="0.55" />
          <path d="M4 9h16v2H4V9z" opacity="0.55" />
          <!-- panel grid -->
          <path d="M8 11.5v7M12 11.5v7M16 11.5v7" opacity="0.25" />
          <path d="M5.8 14.5h12.4" opacity="0.25" />
        </svg>

        <div class="card-label">Produzione Fotovoltaico</div>
        <div class="card-value"><span data-live="pv.val"><?php echo $p['pv']['val']; ?></span><span
            class="card-unit">W</span></div>
        <!-- Le ultime 10 letture, come nella card Consumo Casa. -->
        <div class="eff-bars" data-live-html="pv.bars"><?php echo $p['pv']['bars'] ?? ''; ?></div>
        <div style="font-size:0.65rem; color:var(--text-muted); margin-top:2px;">
          ultime 10 letture · max <span data-live="pv.barsMax"><?php echo $p['pv']['barsMax'] ?? ''; ?></span>
        </div>

        <div style="font-weight:800; font-size:0.75rem; color:<?php echo $p['pv']['skyColor']; ?>; margin-top:5px; text-transform:uppercase; <?php echo showStyle($p['pv']['skyText'] !== ''); ?>"
          data-live-show="pv.skyText" data-live-color="pv.skyColor">
          &#9728; <span data-live="pv.skyText"><?php echo $p['pv']['skyText']; ?></span>
        </div>

        <div class="minmax-row">
          <div class="minmax-item">
            <span class="minmax-label">Picco 24h</span>
            <span class="minmax-val" data-live="pv.peak"><?php echo $p['pv']['peak']; ?></span>
          </div>
          <div class="minmax-item">
            <span class="minmax-label">Ieri stessa ora</span>
            <span class="minmax-val" data-live="pv.yesterday"><?php echo $p['pv']['yesterday']; ?></span>
          </div>
        </div>
        <!-- [FV-TEO-W] Cielo sereno adesso (3 kWp, 30° verso est, 28°) e la resa. -->
        <div class="minmax-row">
          <div class="minmax-item">
            <span class="minmax-label">Teorica sereno</span>
            <span class="minmax-val" style="color:#f97316;" data-live="pv.teo"><?php echo $p['pv']['teo'] ?? '--'; ?></span>
          </div>
          <div class="minmax-item">
            <span class="minmax-label">Resa</span>
            <span class="minmax-val" data-live="pv.resa"><?php echo $p['pv']['resa'] ?? '--'; ?></span>
          </div>
        </div>
      </a>
    </div>

    <?php if ($emAvailable && !empty($p['battAvailable'])): ?>
      <!-- 4b. Carichi consigliati: via libera quando il FV supera il consumo
           casa e il pacco e' almeno al 30%. Verde se l'avanzo FV, coi 800 W
           della batteria, regge il carico; giallo se no. Nascosta, come la
           card FV, mentre la produzione e' 0. -->
      <div class="card border-power" data-card="carichi"
        style="<?php echo showStyle(!(is_numeric($p['pv']['val']) && (float) $p['pv']['val'] == 0)); ?>">
        <a href="<?php echo $p['pv']['link']; ?>" data-live-href="pv.link">
          <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-power" viewBox="0 0 24 24"
            fill="currentColor">
            <!-- plug -->
            <path d="M8 2h2v5H8V2zm6 0h2v5h-2V2z" />
            <path d="M6 7h12v4a6 6 0 0 1-5 5.9V22h-2v-5.1A6 6 0 0 1 6 11V7z" />
          </svg>
          <div class="card-label">Carichi consigliati</div>
          <div class="flow-state" style="font-size:1rem; color:<?php echo $p['carichi']['stateColor']; ?>;"
            data-live="carichi.state" data-live-color="carichi.stateColor"><?php echo $p['carichi']['state']; ?></div>
          <div style="font-size:0.7rem; color:var(--text-muted); margin-top:2px;"
            data-live="carichi.why"><?php echo $p['carichi']['why']; ?></div>
          <div class="load-list" data-live-html="carichi.list"><?php echo $p['carichi']['list']; ?></div>
          <!-- Ora migliore per ogni carico, dall'irraggiamento previsto:
               riempita dallo script del nowcast, non dal payload live. -->
          <div id="carichi-best" class="load-best" style="display:none;"></div>
          <div class="mix-legend">
            <span style="color:var(--accent-green);">&#9679; FV + batteria</span>
            <span style="color:var(--accent-yellow);">&#9679; poco FV</span>
            <span style="color:var(--accent-red);">&#9679; niente avanzo FV</span>
            <span style="color:var(--text-muted);">&#9679; batteria bassa</span>
          </div>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label"
                data-live="carichi.surplusLabel"><?php echo $p['carichi']['surplusLabel'] ?? 'Avanzo FV'; ?></span><span class="minmax-val"
                data-live="carichi.surplus"><?php echo $p['carichi']['surplus']; ?></span></div>
            <div class="minmax-item"><span class="minmax-label">Batteria</span><span class="minmax-val"
                data-live="carichi.residuo"><?php echo $p['carichi']['residuo']; ?></span></div>
          </div>
        </a>
      </div>
    <?php endif; ?>

    <!-- 6. Piave -->
    <div class="card border-water <?php echo ($p['piave']['status'] == 'dry' ? 'river-dry' : ''); ?>"
      data-card="piave">
      <a href="grafico.php?var=portata">
        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-piave-icon="dry"
          style="color:var(--accent-dry); <?php echo showStyle(($p['piave']['status'] == 'dry' ? 'dry' : 'wet') === 'dry'); ?>">
          <path d="M2 13h20v2H2v-2zm2-4h16v2H4V9zm4-4h8v2H8V5z" opacity="0.3" />
          <path
            d="M12 22a9 9 0 0 1-9-9c0-1.5.5-3 1.5-4l1.5 1.5c-.6.7-1 1.6-1 2.5 0 3.9 3.1 7 7 7s7-3.1 7-7c0-.9-.4-1.8-1-2.5l1.5-1.5c1 1 1.5 2.5 1.5 4a9 9 0 0 1-9 9z" />
        </svg>
        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-piave-icon="wet"
          style="color:var(--accent-blue); <?php echo showStyle(($p['piave']['status'] == 'dry' ? 'dry' : 'wet') === 'wet'); ?>">
          <path d="M3 14c2 0 3-1 3-3s1-3 3-3 3 1 3 3 1 3 3 3 3-1 3-3 1-3 3-3 3 1 3 3-1 3-3 3H3z" />
          <path d="M3 19c2 0 3-1 3-3s1-3 3-3 3 1 3 3 1 3 3 3 3-1 3-3 1-3 3-3 3 1 3 3-1 3-3 3H3z" opacity="0.4" />
          <path d="M12 2l-4 4h8l-4-4z" style="color:var(--accent-red); <?php echo showStyle($p['piave']['rising']); ?>"
            data-live-show="piave.rising" />
        </svg>
        <div class="card-label">Fiume Piave</div>
        <div class="card-value"><span data-live="piave.val"><?php echo $p['piave']['val']; ?></span><span
            class="card-unit">m³/s</span></div>
        <div style="font-weight:800; font-size:0.8rem; margin-top:5px; text-transform:uppercase; color:<?php echo $p['piave']['statusColor']; ?>;"
          data-live="piave.statusText" data-live-color="piave.statusColor">
          <?php echo $p['piave']['statusText']; ?>
        </div>
        <div class="minmax-row">
          <div class="minmax-item"><span class="minmax-label">Trend Orario</span><span
              data-live-html="piave.trend"><?php echo $p['piave']['trend']; ?></span></div>
        </div>
      </a>
    </div>

    <!-- 4. Pressione / Forecast -->
    <!-- Every icon variant is in the DOM; the poller shows the one that matches
         pres.icon, so the forecast can change without a page reload. -->
    <div class="card border-pres" data-card="pres">
      <a href="grafico.php?var=press">

        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-fc-icon="sun"
          style="color:var(--accent-orange); <?php echo showStyle($p['pres']['icon'] === 'sun'); ?>">
          <circle cx="12" cy="12" r="5" />
          <g stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <line x1="12" y1="1" x2="12" y2="3" />
            <line x1="12" y1="21" x2="12" y2="23" />
            <line x1="4.22" y1="4.22" x2="5.64" y2="5.64" />
            <line x1="18.36" y1="18.36" x2="19.78" y2="19.78" />
            <line x1="1" y1="12" x2="3" y2="12" />
            <line x1="21" y1="12" x2="23" y2="12" />
            <line x1="4.22" y1="19.78" x2="5.64" y2="18.36" />
            <line x1="18.36" y1="5.64" x2="19.78" y2="4.22" />
          </g>
        </svg>

        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-fc-icon="partly_cloudy"
          style="<?php echo showStyle($p['pres']['icon'] === 'partly_cloudy'); ?>">
          <g style="color:var(--accent-orange)">
            <circle cx="16" cy="8" r="4" />
            <g stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
              <line x1="16" y1="1" x2="16" y2="2.5" />
              <line x1="16" y1="13.5" x2="16" y2="15" />
              <line x1="21" y1="3" x2="22" y2="2" />
              <line x1="10" y1="13" x2="11" y2="14" />
              <line x1="23" y1="8" x2="21.5" y2="8" />
              <line x1="10.5" y1="8" x2="9" y2="8" />
              <line x1="21" y1="13" x2="22" y2="14" />
              <line x1="10" y1="3" x2="11" y2="2" />
            </g>
          </g>
          <path
            d="M16.5 19c-3 0-5.5-2.5-5.5-5.5 0-3 2.5-5.5 5.5-5.5.4 0 .7 0 1.1.1C16.7 5.8 14 4 11 4 7.1 4 4 7.1 4 11c0 .1 0 .3 0 .4C2.3 12.3 1 14 1 16c0 2.8 2.2 5 5 5h10.5c2.5 0 4.5-2 4.5-4.5s-2-4.5-4.5-4.5c0 0 0 0 0 0"
            style="color:var(--text-muted)" />
        </svg>

        <svg viewBox="0 0 24 24" class="card-icon" fill="none" stroke="currentColor"
          stroke-width="2" stroke-linecap="round"
          data-fc-icon="snow"
          style="color:var(--accent-ice); <?php echo showStyle($p['pres']['icon'] === 'snow'); ?>">
          <path d="M12 2v20M2 12h20M4 4l16 16M20 4L4 20" />
        </svg>

        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-fc-icon="sleet"
          style="color:var(--accent-ice); <?php echo showStyle($p['pres']['icon'] === 'sleet'); ?>">
          <path
            d="M17.5 18c-3 0-5.5-2.5-5.5-5.5S14.5 7 17.5 7c.4 0 .7 0 1.1.1C17.7 4.8 15 3 12 3 8.1 3 5 6.1 5 10c0 .1 0 .3 0 .4C3.3 11.3 2 13 2 15c0 2.8 2.2 5 5 5h10.5c2.5 0 4.5-2 4.5-4.5S20 11 17.5 11" />
          <g stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none">
            <line x1="9" y1="21" x2="9" y2="23" />
            <line x1="15" y1="21" x2="15" y2="23" />
          </g>
        </svg>

        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-fc-icon="snow_storm"
          style="color:var(--accent-ice); <?php echo showStyle($p['pres']['icon'] === 'snow_storm'); ?>">
          <path
            d="M17.5 18c-3 0-5.5-2.5-5.5-5.5 0-3 2.5-5.5 5.5-5.5.4 0 .7 0 1.1.1C17.7 4.8 15 3 12 3 8.1 3 5 6.1 5 10c0 .1 0 .3 0 .4C3.3 11.3 2 13 2 15c0 2.8 2.2 5 5 5h10.5c2.4 0 4.5-2 4.5-4.5s-2-4.5-4.5-4.5" />
          <g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <path d="M9 20h6" />
            <path d="M12 18v6" />
            <path d="M10 19l4 4" />
            <path d="M14 19l-4 4" />
          </g>
        </svg>

        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-fc-icon="rain"
          style="color:var(--accent-blue); <?php echo showStyle($p['pres']['icon'] === 'rain'); ?>">
          <path
            d="M17.5 18c-3 0-5.5-2.5-5.5-5.5 0-3 2.5-5.5 5.5-5.5.4 0 .7 0 1.1.1C17.7 4.8 15 3 12 3 8.1 3 5 6.1 5 10c0 .1 0 .3 0 .4C3.3 11.3 2 13 2 15c0 2.8 2.2 5 5 5h10.5c2.5 0 4.5-2 4.5-4.5s-2-4.5-4.5-4.5" />
          <g stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <line x1="8" y1="21" x2="8" y2="23" />
            <line x1="12" y1="21" x2="12" y2="23" />
            <line x1="16" y1="21" x2="16" y2="23" />
          </g>
        </svg>

        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-fc-icon="storm"
          style="color:var(--accent-red); <?php echo showStyle($p['pres']['icon'] === 'storm'); ?>">
          <path
            d="M17.5 18c-3 0-5.5-2.5-5.5-5.5 0-3 2.5-5.5 5.5-5.5.4 0 .7 0 1.1.1C17.7 4.8 15 3 12 3 8.1 3 5 6.1 5 10c0 .1 0 .3 0 .4C3.3 11.3 2 13 2 15c0 2.8 2.2 5 5 5h10.5c2.4 0 4.5-2 4.5-4.5s-2-4.5-4.5-4.5" />
          <path d="M13 20l-2 3h3l-2 3" stroke="currentColor" stroke-width="1.5" fill="none" />
        </svg>

        <svg viewBox="0 0 24 24" class="card-icon" fill="currentColor"
          data-fc-icon="cloud"
          style="color:var(--text-muted); <?php echo showStyle($p['pres']['icon'] === 'cloud'); ?>">
          <path
            d="M17.5 19c-3 0-5.5-2.5-5.5-5.5 0-3 2.5-5.5 5.5-5.5.4 0 .7 0 1.1.1C17.7 5.8 15 4 12 4 8.1 4 5 7.1 5 11c0 .1 0 .3 0 .4C3.3 12.3 2 14 2 16c0 2.8 2.2 5 5 5h10.5c2.5 0 4.5-2 4.5-4.5s-2-4.5-4.5-4.5" />
        </svg>

        <div class="card-label">Pressione &middot; Umidità</div>
        <div class="card-value"><span data-live="pres.val"><?php echo $p['pres']['val']; ?></span><span
            class="card-unit">hPa</span><span class="pres-humi-sep">&middot;</span><span
            class="pres-humi" title="Umidità (ombra) &mdash; tocca per il grafico"
            onclick="event.preventDefault(); event.stopPropagation(); location.href='grafico.php?var=hombra';"><span
              data-live="humi.val"><?php echo $p['humi']['val']; ?></span><span class="card-unit">%</span></span></div>

        <div style="font-weight:800; font-size: 0.75rem; color:<?php echo $p['pres']['color']; ?>; margin-top:5px; text-transform:uppercase;"
          data-live="pres.text" data-live-color="pres.color">
          <?php echo $p['pres']['text']; ?>
        </div>

        <div style="margin-top:3px; font-size:0.68rem; color:var(--text-muted); <?php echo showStyle($p['pres']['timing'] !== ''); ?>"
          data-live-show="pres.timing">
          &#128337; <span data-live="pres.timing"><?php echo $p['pres']['timing']; ?></span>
        </div>

        <div style="margin-top:4px; font-size:0.7rem; font-weight:700; color:var(--accent-ice); <?php echo showStyle($p['pres']['ice']); ?>"
          data-live-show="pres.ice">
          &#10052; Rischio gelo
        </div>

        <div class="minmax-row">
          <div class="minmax-item"><span class="minmax-label">Liv. Mare</span><span class="minmax-val"
              data-live="pres.mslp"><?php echo $p['pres']['mslp']; ?></span></div>
          <div class="minmax-item"><span class="minmax-label">Trend 3h</span><span
              class="minmax-val <?php echo $p['pres']['trendClass']; ?>" data-live="pres.trendText"
              data-live-trendclass="pres.trendClass"><?php echo $p['pres']['trendText']; ?></span>
          </div>
          <div class="minmax-item"><span class="minmax-label">Umid. 24h</span><span class="minmax-val"
              data-live="humi.range"><?php echo $p['humi']['range']; ?></span></div>
        </div>
      </a>
    </div>

    <!-- 7. Temp Interno (DB column: tMobile) -->
    <div class="card border-temp <?php echo $p['tempInterno']['freezing'] ? 'freezing' : ''; ?>"
      data-card="tempInterno">
      <a href="temp_stats.php?var=tMobile">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-temp icon-warm" viewBox="0 0 24 24">
          <path
            d="M14 2a5 5 0 0 0-5 5v8a5 5 0 0 0-2.15 4.096A5 5 0 0 0 12 24a5 5 0 0 0 5.15-4.904A5 5 0 0 0 15 15V7a5 5 0 0 0-1-3Z" />
        </svg>
        <div class="card-label">Temperatura Interno</div>
        <div class="card-value"><span data-live="tempInterno.val"><?php echo $p['tempInterno']['val']; ?></span><span
            class="card-unit">°C</span></div>
        <div class="minmax-row">
          <div class="minmax-item"><span class="minmax-label">Min</span><span class="minmax-val val-min"
              data-live="tempInterno.min" data-suffix="°"><?php echo $p['tempInterno']['min']; ?>°</span></div>
          <div class="minmax-item"><span class="minmax-label">Trend</span><span
              data-live-html="tempInterno.trend"><?php echo $p['tempInterno']['trend']; ?></span></div>
          <div class="minmax-item"><span class="minmax-label">Max</span><span class="minmax-val val-max"
              data-live="tempInterno.max" data-suffix="°"><?php echo $p['tempInterno']['max']; ?>°</span></div>
        </div>
      </a>
    </div>

    <?php if ($emAvailable): ?>
      <!-- 8. Scambio con la rete (canale em1:0): >0 prelievo, <0 immissione -->
      <div class="card border-grid <?php echo $p['grid']['exporting'] ? 'exporting' : ''; ?>" data-card="grid">
        <a href="grafico.php?var=gridPower">
          <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-grid" viewBox="0 0 24 24" fill="currentColor">
            <path d="M11 2h2v4h-2V2zM6.2 4.6l1.6 1.2-2.4 3.2-1.6-1.2 2.4-3.2zm11.6 0 2.4 3.2-1.6 1.2-2.4-3.2 1.6-1.2z" />
            <path d="M7 8h10l3 12H4L7 8zm2 2-.6 2.5h7.2L15 10H9zm-1.1 4.5-.9 3.5h9.9l-.9-3.5H7.9z" opacity="0.85" />
          </svg>
          <div class="card-label">Scambio Rete</div>
          <div class="card-value"><span data-live="grid.val"><?php echo $p['grid']['val']; ?></span><span
              class="card-unit">W</span></div>
          <div class="flow-state" style="color:<?php echo $p['grid']['flowColor']; ?>;"
            data-live-html="grid.flow" data-live-color="grid.flowColor">
            <?php echo $p['grid']['flow']; ?>
          </div>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label">Max prelievo</span><span class="minmax-val val-max"
                data-live="grid.maxIn"><?php echo $p['grid']['maxIn']; ?></span></div>
            <div class="minmax-item"><span class="minmax-label">Max immissione</span><span class="minmax-val val-min"
                data-live="grid.maxOut"><?php echo $p['grid']['maxOut']; ?></span>
            </div>
          </div>
        </a>
      </div>

    <?php endif; ?>

    <?php if (!empty($p['battAvailable'])): ?>
      <!-- 9. Batteria Marstek Venus E. Il consumo casa qui sopra e' gia' al
           netto di questa: quando la batteria carica, quei watt non sono
           consumo della casa ma accumulo. -->
      <div class="card border-batt <?php echo $p['batteria']['discharging'] ? 'discharging' : ''; ?>"
        data-card="batteria">
        <a href="grafico.php?var=battSoc">
          <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-batt" viewBox="0 0 24 24"
            fill="currentColor">
            <path d="M4 7h13a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2zm0 2v6h13V9H4z" />
            <path d="M20 10h2v4h-2v-4z" />
            <path d="M11 8.5 7.5 13H10l-1 3.5L12.5 12H10l1-3.5z" />
          </svg>
          <div class="card-label">Batteria</div>
          <div class="card-value"><span data-live="batteria.val"><?php echo $p['batteria']['val']; ?></span><span
              class="card-unit">%</span></div>

          <div class="batt-bar">
            <div class="batt-fill" data-live-width="batteria.fill" data-live-bg="batteria.fillColor"
              style="width:<?php echo $p['batteria']['fill']; ?>; background:<?php echo $p['batteria']['fillColor']; ?>;">
            </div>
          </div>

          <div class="flow-state" style="color:<?php echo $p['batteria']['flowColor']; ?>;"
            data-live-html="batteria.flow" data-live-color="batteria.flowColor">
            <?php echo $p['batteria']['flow']; ?>
          </div>

          <!-- Registro 42000 riletto dal pacco: chi lo sta comandando adesso. -->
          <div style="margin-top:4px; font-size:0.7rem; font-weight:700; color:<?php echo $p['batteria']['ctrlColor']; ?>;"
            data-live="batteria.ctrl" data-live-color="batteria.ctrlColor"><?php echo $p['batteria']['ctrl']; ?></div>

          <!-- Quanto manca, a che potenza media, a che ritmo e fino a che
               ora: in scarica fino al 12% di riserva, in carica fino al 100%.
               Sempre sul ritmo dell'ultima mezz'ora. -->
          <div style="margin-top:4px; font-size:0.7rem; font-weight:700; color:<?php echo $p['batteria']['etaColor']; ?>; <?php echo showStyle($p['batteria']['etaShow']); ?>"
            data-live-show="batteria.etaShow" data-live-color="batteria.etaColor">
            &#9203; <span data-live="batteria.eta"><?php echo $p['batteria']['eta']; ?></span><span
              data-live-html="batteria.etaClock"><?php echo $p['batteria']['etaClock']; ?></span>
          </div>

          <!-- Cella piu' calda, non l'elettronica: e' quella su cui lavorano i
               limiti del BMS. Sotto 0 gradi la carica si ferma da sola. -->
          <div style="margin-top:4px; font-size:0.7rem; font-weight:700; color:<?php echo $p['batteria']['tempColor']; ?>; <?php echo showStyle($p['batteria']['tempShow']); ?>"
            data-live-show="batteria.tempShow" data-live-color="batteria.tempColor">
            &#127777; <span data-live="batteria.temp"><?php echo $p['batteria']['temp']; ?></span><span
              data-live="batteria.tempNote"><?php echo $p['batteria']['tempNote']; ?></span>
          </div>

          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label">Potenza</span><span class="minmax-val"
                data-live="batteria.power"><?php echo $p['batteria']['power']; ?></span></div>
            <div class="minmax-item"><span class="minmax-label">Residuo</span><span class="minmax-val"
                data-live="batteria.residuo"><?php echo $p['batteria']['residuo']; ?></span></div>
            <div class="minmax-item"><span class="minmax-label">Range 24h</span><span class="minmax-val"
                data-live="batteria.range"><?php echo $p['batteria']['range']; ?></span></div>
          </div>
        </a>
      </div>
    <?php endif; ?>

    <?php if (!empty($p['battAvailable'])): ?>
      <!-- 9c. Potenza batteria: quella che entra nell'inverter del pacco (DC
           in scarica, AC in carica) e la barra che la divide fra usata --
           arrivata alla casa o accumulata nelle celle -- e dispersa nella
           conversione. Al posto della vecchia card Autonomia. -->
      <?php $bf = $p['battFlow'] ?? ['show' => false]; ?>
      <div class="card border-inizio" data-card="battFlow"
        style="<?php echo showStyle($bf['show']); ?>" data-live-show="battFlow.show">
        <a href="grafico.php?var=battPower">
          <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-inizio" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z" />
          </svg>
          <div class="card-label">Potenza batteria</div>
          <div class="card-value"><span data-live="battFlow.val"><?php echo $bf['val'] ?? '--'; ?></span><span
              class="card-unit">W</span></div>
          <div class="flow-state" data-live="battFlow.state"><?php echo $bf['state'] ?? ''; ?></div>
          <!-- Verde quello che arriva a destinazione, ardesia quello che si
               perde: lo stesso colore della barra Dispersione della Produzione FV. -->
          <!-- In carica il rosso e' la parte accumulata presa dalla rete,
               come la barra Batt Chg del Consumo casa. -->
          <div class="mix-bar">
            <div class="mix-seg" title="Dalla rete" data-live-width="battFlow.grid"
              style="width:<?php echo $bf['grid'] ?? '0%'; ?>; background:var(--accent-red);"></div>
            <div class="mix-seg" title="Usata" data-live-width="battFlow.used"
              style="width:<?php echo $bf['used'] ?? '0%'; ?>; background:var(--accent-green);"></div>
            <div class="mix-seg" title="Dispersa" data-live-width="battFlow.loss"
              style="width:<?php echo $bf['loss'] ?? '0%'; ?>; background:#64748b;"></div>
          </div>
          <div class="mix-legend">
            <span data-live-show="battFlow.gridShow"
              style="color:var(--accent-red);<?php echo showStyle(!empty($bf['gridShow'])); ?>">&#9679; Da rete <span
                data-live="battFlow.gridW"><?php echo $bf['gridW'] ?? '--'; ?></span></span>
            <span style="color:var(--accent-green);">&#9679; <span data-live="battFlow.usedLabel"><?php echo $bf['usedLabel'] ?? 'Usata'; ?></span>
              <span data-live="battFlow.usedW"><?php echo $bf['usedW'] ?? '--'; ?></span></span>
            <span style="color:#64748b;">&#9679; Dispersa <span
                data-live="battFlow.lossW"><?php echo $bf['lossW'] ?? '--'; ?></span></span>
          </div>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label">Rendimento</span><span class="minmax-val"
                data-live="battFlow.eff"><?php echo $bf['eff'] ?? '--'; ?></span></div>
          </div>
        </a>
      </div>
    <?php endif; ?>

    <?php if ($emAvailable): ?>
      <!-- 9b. Prelievo dalla rete: 0 quando il fotovoltaico copre tutto il
           consumo, altrimenti la parte importata dello scambio rete. -->
      <div class="card border-draw <?php echo $p['prelievo']['drawing'] ? 'drawing' : ''; ?>" data-card="prelievo">
        <a href="grafico.php?var=prelievo">
          <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-draw" viewBox="0 0 24 24" fill="currentColor">
            <path d="M7 2h10l3 12H4L7 2zm2.2 2-.5 2h6.6l-.5-2H9.2zm-1 4-.6 2.5h8.8L15.4 8H8.2z" opacity="0.85" />
            <path d="M11 15h2v3h3l-4 6-4-6h3v-3z" />
          </svg>
          <div class="card-label">Prelievo Rete</div>
          <div class="card-value"><span data-live="prelievo.val"><?php echo $p['prelievo']['val']; ?></span><span
              class="card-unit">W</span></div>
          <div class="flow-state" style="color:<?php echo $p['prelievo']['stateColor']; ?>;"
            data-live-html="prelievo.stateText" data-live-color="prelievo.stateColor">
            <?php echo $p['prelievo']['stateText']; ?>
          </div>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label">Quota consumo</span><span class="minmax-val"
                style="<?php echo showStyle($p['prelievo']['shareShow']); ?>" data-live-show="prelievo.shareShow"
                data-live="prelievo.share"><?php echo $p['prelievo']['share']; ?></span></div>
            <div class="minmax-item"><span class="minmax-label">Max 24h</span><span class="minmax-val val-max"
                data-live="prelievo.max"><?php echo $p['prelievo']['max']; ?></span></div>
          </div>
        </a>
      </div>

      <!-- 10. Consumo di casa = produzione + scambio rete -->
      <div class="card border-house" data-card="casa">
        <a href="<?php echo $casaHref; ?>">
          <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-house" viewBox="0 0 24 24" fill="currentColor">
            <path d="M12 3 2 12h3v9h6v-6h2v6h6v-9h3L12 3z" />
          </svg>
          <div class="card-label">Consumo Casa</div>
          <div class="card-value"><span data-live="casa.val"><?php echo $p['casa']['val']; ?></span><span
              class="card-unit">W</span></div>
          <!-- Le ultime 10 letture, una per messaggio, scala 0-massimo delle dieci. -->
          <div class="eff-bars" data-live-html="casa.bars"><?php echo $p['casa']['bars'] ?? ''; ?></div>
          <div style="font-size:0.65rem; color:var(--text-muted); margin-top:2px;">
            ultime 10 letture · max <span data-live="casa.barsMax"><?php echo $p['casa']['barsMax'] ?? ''; ?></span>
          </div>
          <div class="flow-state" style="color:var(--accent-purple); <?php echo showStyle($p['casa']['shareShow']); ?>"
            data-live-show="casa.shareShow" data-live="casa.share">
            <?php echo $p['casa']['share']; ?>
          </div>

          <!-- Da dove arriva il consumo: una barra sola divisa in tre, perche'
               le tre quote sono parti dello stesso numero e non tre misure
               indipendenti. Le larghezze arrivano gia' in percentuale dal
               payload, quindi il poller le sposta senza sapere nulla del
               calcolo. -->
          <?php $mix = $p['casa']['mix'] ?? ['show' => false]; ?>
          <div class="mix-bar" style="<?php echo showStyle($mix['show']); ?>" data-live-show="casa.mix.show">
            <div class="mix-seg" title="Fotovoltaico" data-live-width="casa.mix.pv"
              style="width:<?php echo $mix['pv'] ?? '0%'; ?>; background:var(--accent-green);"></div>
            <div class="mix-seg" title="Batteria" data-live-width="casa.mix.batt"
              style="width:<?php echo $mix['batt'] ?? '0%'; ?>; background:var(--accent-yellow);"></div>
            <div class="mix-seg" title="Rete" data-live-width="casa.mix.grid"
              style="width:<?php echo $mix['grid'] ?? '0%'; ?>; background:var(--accent-red);"></div>
          </div>
          <div class="mix-legend" style="<?php echo showStyle($mix['show']); ?>" data-live-show="casa.mix.show">
            <span style="color:var(--accent-green);">&#9679; FV <span
                data-live="casa.mix.pvW"><?php echo $mix['pvW'] ?? '--'; ?></span></span>
            <span style="color:var(--accent-yellow);">&#9679; Batteria <span
                data-live="casa.mix.battW"><?php echo $mix['battW'] ?? '--'; ?></span></span>
            <span style="color:var(--accent-red);">&#9679; Rete <span
                data-live="casa.mix.gridW"><?php echo $mix['gridW'] ?? '--'; ?></span></span>
          </div>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label">Picco 24h</span><span class="minmax-val"
                data-live="casa.peak"><?php echo $p['casa']['peak']; ?></span></div>
            <!-- Perdita dell'inverter della batteria (ingresso - uscita), a
                 parte: il consumo qui sopra conta solo il lato AC. -->
            <div class="minmax-item"><span class="minmax-label">Dispersione</span><span class="minmax-val"
                data-live="casa.loss"><?php echo $p['casa']['loss'] ?? '--'; ?></span></div>
          </div>
        </a>
      </div>
      <?php if (!empty($p['battAvailable'])): ?>
        <!-- 10b. Casa + batteria: quello che l'impianto tira davvero mentre
             riempie anche il pacco. La batteria entra solo se sta caricando:
             in scarica non e' un consumo, e' la sorgente.

             Fuori dalla carica la card sparisce del tutto, invece di ripetere
             il valore della card Consumo Casa qui accanto. Resta pero' nel
             DOM, nascosta: cosi' il poller la fa ricomparire appena la
             batteria riprende a caricare, senza ricaricare la pagina (e' la
             stessa ragione per cui esistono le varianti di icona altrove). -->
        <div class="card border-casabatt" data-card="casaBatt"
          style="<?php echo showStyle($p['casaBatt']['charging']); ?>"
          data-live-show="casaBatt.charging">
          <a href="grafico.php?var=casaBatt">
            <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-casabatt" viewBox="0 0 24 24"
              fill="currentColor">
              <path d="M9 2 1 9h2.5v7h5v-4h1v4h5V9H17L9 2z" opacity="0.9" />
              <path d="M16.5 12H22a1 1 0 0 1 1 1v7a1 1 0 0 1-1 1h-5.5a1 1 0 0 1-1-1v-7a1 1 0 0 1 1-1zm.5 2v5h4v-5h-4z" />
              <path d="M18 10h3v1.5h-3V10z" />
            </svg>
            <div class="card-label">Casa + Batteria</div>
            <div class="card-value"><span data-live="casaBatt.val"><?php echo $p['casaBatt']['val']; ?></span><span
                class="card-unit">W</span></div>
            <div class="flow-state" style="color:<?php echo $p['casaBatt']['breakdownColor']; ?>;"
              data-live="casaBatt.breakdown" data-live-color="casaBatt.breakdownColor">
              <?php echo $p['casaBatt']['breakdown']; ?>
            </div>

            <!-- Le due parti della somma: viola la casa (stesso colore della
                 card Consumo Casa), teal il pacco. Stessa barra del mix di
                 sorgenti qui accanto, con due segmenti invece di tre. -->
            <?php $cbMix = $p['casaBatt']['mix'] ?? ['show' => false]; ?>
            <div class="mix-bar" style="<?php echo showStyle($cbMix['show']); ?>" data-live-show="casaBatt.mix.show">
              <div class="mix-seg" title="Casa" data-live-width="casaBatt.mix.casa"
                style="width:<?php echo $cbMix['casa'] ?? '0%'; ?>; background:var(--accent-purple);"></div>
              <div class="mix-seg" title="Batteria" data-live-width="casaBatt.mix.batt"
                style="width:<?php echo $cbMix['batt'] ?? '0%'; ?>; background:var(--accent-teal);"></div>
            </div>
            <div class="mix-legend" style="<?php echo showStyle($cbMix['show']); ?>" data-live-show="casaBatt.mix.show">
              <span style="color:var(--accent-purple);">&#9679; Casa <span
                  data-live="casaBatt.mix.casaW"><?php echo $cbMix['casaW'] ?? '--'; ?></span></span>
              <span style="color:var(--accent-teal);">&#9679; Batteria <span
                  data-live="casaBatt.mix.battW"><?php echo $cbMix['battW'] ?? '--'; ?></span></span>
            </div>
            <div class="minmax-row">
              <div class="minmax-item"><span class="minmax-label">Picco 24h</span><span class="minmax-val"
                  data-live="casaBatt.peak"><?php echo $p['casaBatt']['peak']; ?></span></div>
            </div>
          </a>
        </div>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($emAvailable && !empty($p['quadro']['show'])): ?>
      <!-- 12. Quadro principale: la fotografia elettrica dietro alle due card
           di potenza. Tensione e frequenza sono di linea (un solo contatore,
           due TA sulla stessa monofase: le due tensioni misurate sono la
           stessa), le correnti no -- una e' quella dell'inverter, l'altra
           quella che attraversa il contatore.
           Le correnti arrivano SENZA segno: il verso sta solo nel segno di
           gridPower, per questo accanto agli ampere della rete c'e' la parola
           che lo dice. -->
      <div class="card border-quadro" data-card="quadro"
        style="display:flex; flex-direction:column; align-items:center;">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-quadro" viewBox="0 0 24 24"
          fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="3" width="18" height="18" rx="2" />
          <line x1="3" y1="9" x2="21" y2="9" />
          <line x1="9" y1="9" x2="9" y2="21" />
          <line x1="6" y1="6" x2="6" y2="6" />
        </svg>
        <div class="card-label">Quadro Principale</div>
        <div style="font-size:0.6rem; color:var(--text-muted); margin-bottom:2px;">letture dei due TA del contatore</div>

        <div class="diag-group">Linea</div>
        <div class="diag-rows">
            <span class="k">Tensione</span><span class="v" data-live="quadro.vLine"><?php echo $p['quadro']['vLine']; ?></span>
            <span class="k">Frequenza</span><span class="v" data-live="quadro.hz"><?php echo $p['quadro']['hz']; ?></span>
        </div>

        <div class="diag-group">Scambio rete</div>
        <div class="diag-rows">
            <span class="k">Corrente</span><span class="v"><span data-live="quadro.iGrid"><?php echo $p['quadro']['iGrid']; ?></span> <span class="dir" data-live="quadro.dirGrid"><?php echo $p['quadro']['dirGrid']; ?></span></span>
            <span class="k">Potenza attiva</span><span class="v" data-live="quadro.wGrid"><?php echo $p['quadro']['wGrid']; ?></span>
            <span class="k">Fattore di potenza</span><span class="v" data-live="quadro.pfGrid"><?php echo $p['quadro']['pfGrid']; ?></span>
            <span class="k">Tensione</span><span class="v" data-live="quadro.vGrid"><?php echo $p['quadro']['vGrid']; ?></span>
        </div>

        <div class="diag-group">Fotovoltaico</div>
        <div class="diag-rows">
            <span class="k">Corrente</span><span class="v" data-live="quadro.iPv"><?php echo $p['quadro']['iPv']; ?></span>
            <span class="k">Potenza attiva</span><span class="v" data-live="quadro.wPv"><?php echo $p['quadro']['wPv']; ?></span>
            <span class="k">Fattore di potenza</span><span class="v" data-live="quadro.pfPv"><?php echo $p['quadro']['pfPv']; ?></span>
            <span class="k">Tensione</span><span class="v" data-live="quadro.vPv"><?php echo $p['quadro']['vPv']; ?></span>
        </div>
      </div>
    <?php endif; ?>

    <?php if (!empty($p['battAvailable'])): ?>
      <!-- 13 quater. Rendimento per classe di potenza AC: in scarica AC / DC
           per AC erogata (16 classi da 50 W, 0-800 W), in carica DC / AC per
           AC prelevata (20 classi da 100 W, 0-2000 W). Ogni classe tiene
           l'istogramma dei rendimenti misurati, a passo 1 %; la barra e' la
           media dell'istogramma (tabelle in /dev/shm, vedi trend_store.php).
           Un clic sul grafico apre rendimento_classi.php, con l'istogramma
           di ogni classe. Piena la
           classe in cui si trova ora il pacco. -->
      <?php
      $curveCards = [
        'battCurve' => ['Rendimento scarica per potenza erogata',
          'W erogati in AC · rendimento AC / DC in %'],
        'battCurveChg' => ['Rendimento carica per potenza prelevata',
          'W prelevati in AC · rendimento DC / AC in %'],
      ];
      ?>
      <?php foreach ($curveCards as $ck => [$cLabel, $cNote]): ?>
        <?php if (empty($p[$ck])) continue; ?>
        <?php
        $cMax = BATT_CURVES[$ck === 'battCurveChg' ? 'eff_chg' : 'eff_dis']['max'];
        $cTick = $cMax > 1000 ? 250 : 150;
        ?>
        <div class="card border-casabatt card-wide" data-card="<?php echo $ck; ?>"
          style="display:flex; flex-direction:column; align-items:center;">
          <div class="card-label"><?php echo $cLabel; ?></div>
          <a class="curve-link" href="rendimento_classi.php?t=<?php echo $ck === 'battCurveChg' ? 'chg' : 'dis'; ?>"
            title="Istogramma di ogni classe">
            <div class="curve-chart" data-live-html="<?php echo $ck; ?>.bars"><?php echo $p[$ck]['bars']; ?></div>
            <div class="curve-axis">
              <?php for ($w = 0; $w <= $cMax; $w += $cTick): ?>
                <span style="left:<?php echo round($w / $cMax * 100, 2); ?>%;"><?php echo $w; ?></span>
              <?php endfor; ?>
            </div>
          </a>
          <div style="font-size:0.7rem; color:var(--text-muted); margin-top:6px;">
            <?php echo $cNote; ?> ·
            <span data-live="<?php echo $ck; ?>.note"><?php echo $p[$ck]['note']; ?></span>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>

    <?php if (!empty($p['oraria'])): ?>
      <!-- 13a-bis. Energia ora per ora: Wh integrati da ogni lettura MQTT
           (energia_oraria), oggi a colori e ieri in grigio dietro. Le barre
           le disegna renderHourly() nello script in fondo. -->
      <div class="card border-energy card-wide" data-card="oraria">
        <?php foreach ([
          'pv' => ['Produzione FV per ora', 'var(--accent-yellow)'],
          'casa' => ['Consumo casa per ora', 'var(--accent-purple)'],
          'batt' => ['Energia dalla batteria per ora', 'var(--accent-green)'],
        ] as $ch => [$title, $color]): ?>
          <div class="hourly-block" id="oraria-<?php echo $ch; ?>" style="<?php echo showStyle($p['oraria'][$ch . 'Show'] ?? false); ?>"
            data-live-show="oraria.<?php echo $ch; ?>Show">
            <div class="card-label"><?php echo $title; ?></div>
            <svg class="hourly-chart" id="hourly-<?php echo $ch; ?>" role="img"
              aria-label="<?php echo $title; ?>"></svg>
            <div class="hourly-legend">
              <span><i style="background:<?php echo $color; ?>"></i>Oggi <b id="hourly-<?php echo $ch; ?>-today"></b></span>
              <?php if ($ch === 'casa'): ?>
                <!-- Le tre sorgenti, coi colori della barra mix della card Consumo Casa. -->
                <span><i style="background:var(--accent-green)"></i>FV <b id="hourly-casa_pv-today"></b></span>
                <span><i style="background:var(--accent-yellow)"></i>Batteria <b id="hourly-casa_batt-today"></b></span>
                <span><i style="background:var(--accent-red)"></i>Rete <b id="hourly-casa_grid-today"></b></span>
              <?php endif; ?>
              <span><i style="background:#d1d5db"></i>Ieri <b id="hourly-<?php echo $ch; ?>-yest"></b></span>
              <?php if ($ch === 'pv'): ?>
                <!-- Cielo sereno per la data di oggi: 3 kWp, 30° verso est, 28°, Lentiai. -->
                <span><i style="background:none; border-top:2px dashed #f97316; height:0; width:14px;"></i>Teorica sereno <b id="hourly-pv-teo"></b></span>
              <?php endif; ?>
            </div>
            <?php if ($ch === 'casa' || $ch === 'pv'): ?>
              <!-- Totali di oggi, del mese e dell'anno a barre orizzontali:
                   per casa il consumo e le tre sorgenti che lo coprono, per
                   il FV la produzione, quanta se n'e' usata, quanta e' finita
                   in rete, quanta ha caricato la batteria e quanta questa ne
                   ha restituita. Le disegna renderTotals(). -->
              <div class="hourly-totals-grid">
                <?php foreach (['giorno' => 'Oggi', 'mese' => 'Questo mese', 'anno' => "Quest'anno"] as $per => $perLabel): ?>
                  <div>
                    <div class="hourly-totals-title"><?php echo $perLabel; ?></div>
                    <svg class="hourly-totals" id="hourly-<?php echo $ch; ?>-totals-<?php echo $per; ?>" role="img"
                      aria-label="<?php echo $ch === 'casa' ? 'Consumo casa per sorgente' : 'Produzione FV usata e immessa'; ?>, <?php echo htmlspecialchars($perLabel); ?>"></svg>
                  </div>
                <?php endforeach; ?>
              </div>
              <?php if ($ch === 'pv'): ?>
                <div class="hourly-totals-title" style="margin-top:8px; font-weight:400;">
                  Contatori FV dal <?php echo date('d/m/Y', strtotime(ENERGY_PV_FROM)); ?> &middot;
                  Teorica: cielo sereno fino ad ora, <?php echo rtrim(rtrim(number_format(PV_KWP, 1), '0'), '.'); ?> kWp,
                  inclinazione <?php echo round(PV_TILT); ?>&deg;,
                  <?php echo round(abs(PV_AZIMUTH)) . '&deg; verso ' . (PV_AZIMUTH < 0 ? 'est' : 'ovest'); ?>,
                  lat. <?php echo number_format(PV_SITE_LAT, 2); ?>&deg;
                </div>
              <?php endif; ?>
              <div class="hourly-more">
                <a href="energia_giorni.php">Giorno per giorno &rarr;</a>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($p['stats']['show'])): ?>
      <!-- 13b. Statistiche del pacco: quante volte la batteria e' scesa fino
           alla riserva del 12% e si e' fermata li' (si conta un giorno per
           volta -- per arrivarci due volte in un giorno il pacco dovrebbe
           anche ricaricarsi del tutto in mezzo), e da quanto tempo il pacco
           ha davvero retto la casa. -->
      <div class="card border-stats" data-card="stats">
        <a href="grafico.php?var=battSoc">
          <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-stats" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 3v18h18" />
            <path d="M7 15l4-5 3 3 5-7" />
          </svg>
          <div class="card-label">Statistiche batteria</div>
          <!-- Le ore di scarica in hh:mm:ss, divise in due colonne: a
               sinistra il tempo in cui il pacco ha retto la casa DA SOLO
               (niente prelievo dalla rete), a destra quello in cui la rete
               dava comunque una mano. Le due colonne sommate fanno il tempo di
               scarica: e' la stessa ora, letta in due modi, e per questo
               stanno affiancate invece che su righe diverse.
               Sotto ogni durata, i kWh che il pacco ha dato alla casa in
               quelle stesse situazioni: sono le barre Batt. 100% / Batt. parz.
               di Consumo casa (energia_oraria), non un contatore a parte.
               "Oggi" e "Ieri" sono giorni di calendario: "Oggi" riparte a
               mezzanotte e vive in RAM; "Ieri" e "Totale" vengono dal file su
               disco. -->
          <?php foreach ([
            ['today', 'Oggi', ' minmax-lead'],
            ['yest', 'Ieri', ''],
            ['tot', 'Totale', ''],
          ] as [$sk, $sl, $sc]): ?>
          <div class="minmax-row<?php echo $sc; ?>">
            <div class="minmax-item"><span class="minmax-label"><?php echo $sl; ?> 100%</span><span class="minmax-val"
                data-live="stats.<?php echo $sk; ?>Full"><?php echo $p['stats'][$sk . 'Full'] ?? '--'; ?></span><span class="minmax-sub"
                data-live="stats.<?php echo $sk; ?>FullE"><?php echo $p['stats'][$sk . 'FullE'] ?? '--'; ?></span></div>
            <div class="minmax-item"><span class="minmax-label"><?php echo $sl; ?> parziale</span><span class="minmax-val"
                data-live="stats.<?php echo $sk; ?>Part"><?php echo $p['stats'][$sk . 'Part'] ?? '--'; ?></span><span class="minmax-sub"
                data-live="stats.<?php echo $sk; ?>PartE"><?php echo $p['stats'][$sk . 'PartE'] ?? '--'; ?></span></div>
          </div>
          <?php endforeach; ?>
          <!-- [STATS-CHG] Ore di carica, divise fra quella pagata dai pannelli
               e quella pagata dalla rete (la rete se copre piu' di meta' della
               carica, vedi instant_lib.php). -->
          <?php foreach ([['today', 'Oggi'], ['yest', 'Ieri'], ['tot', 'Totale']] as [$sk, $sl]): ?>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label"><?php echo $sl; ?> carica FV</span><span class="minmax-val"
                style="color:var(--accent-green);"
                data-live="stats.<?php echo $sk; ?>ChgPv"><?php echo $p['stats'][$sk . 'ChgPv'] ?? '--'; ?></span></div>
            <div class="minmax-item"><span class="minmax-label"><?php echo $sl; ?> carica rete</span><span class="minmax-val"
                style="color:var(--accent-red);"
                data-live="stats.<?php echo $sk; ?>ChgGrid"><?php echo $p['stats'][$sk . 'ChgGrid'] ?? '--'; ?></span></div>
          </div>
          <?php endforeach; ?>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label">A riserva</span><span class="minmax-val"><span
                  data-live="stats.hits"><?php echo $p['stats']['hits']; ?></span> volte</span></div>
            <div class="minmax-item"><span class="minmax-label">Ultima</span><span class="minmax-val"
                data-live="stats.last"><?php echo $p['stats']['last']; ?></span></div>
            <div class="minmax-item"><span class="minmax-label">Periodo</span><span class="minmax-val"
                data-live="stats.window"><?php echo $p['stats']['window']; ?></span></div>
          </div>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label">Top-up oggi</span><span class="minmax-val"><span
                  data-live="stats.topToday"><?php echo $p['stats']['topToday']; ?></span> volte</span></div>
            <div class="minmax-item"><span class="minmax-label">Top-up totale</span><span class="minmax-val"><span
                  data-live="stats.topTotal"><?php echo $p['stats']['topTotal']; ?></span> volte</span></div>
            <div class="minmax-item"><span class="minmax-label">Ultimo top-up</span><span class="minmax-val"
                data-live="stats.topLast"><?php echo $p['stats']['topLast']; ?></span></div>
          </div>
          <div class="minmax-row">
            <div class="minmax-item"><span class="minmax-label">Ultimo 100%</span><span class="minmax-val"
                data-live="stats.lastFull"><?php echo $p['stats']['lastFull']; ?></span></div>
          </div>
        </a>
      </div>
    <?php endif; ?>

    <?php if (!empty($p['srcStats']['show'])): ?>
      <!-- 13c. [STATS-SRC] Statistiche FV e rete: per quanto tempo l'impianto
           ha prodotto, la casa e' andata a rete + FV insieme, e solo a rete.
           Stesso contatore della card batteria (src_runtime_accumulate). -->
      <div class="card border-stats" data-card="srcStats">
        <a href="grafico.php?var=gridPower">
          <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-stats" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="9" />
            <path d="M12 7v5l3 2" />
          </svg>
          <div class="card-label">Statistiche FV e rete</div>
          <?php foreach ([['today', 'Oggi', ' minmax-lead'], ['yest', 'Ieri', ''], ['tot', 'Totale', '']] as [$sk, $sl, $sc]): ?>
          <div class="minmax-row<?php echo $sc; ?>">
            <div class="minmax-item"><span class="minmax-label"><?php echo $sl; ?> FV &gt; 0</span><span class="minmax-val"
                style="color:var(--accent-yellow);"
                data-live="srcStats.<?php echo $sk; ?>Pv"><?php echo $p['srcStats'][$sk . 'Pv'] ?? '--'; ?></span></div>
            <div class="minmax-item"><span class="minmax-label"><?php echo $sl; ?> rete + FV</span><span class="minmax-val"
                style="color:var(--accent-orange);"
                data-live="srcStats.<?php echo $sk; ?>Mix"><?php echo $p['srcStats'][$sk . 'Mix'] ?? '--'; ?></span></div>
            <div class="minmax-item"><span class="minmax-label"><?php echo $sl; ?> solo rete</span><span class="minmax-val"
                style="color:var(--accent-red);"
                data-live="srcStats.<?php echo $sk; ?>Grid"><?php echo $p['srcStats'][$sk . 'Grid'] ?? '--'; ?></span></div>
          </div>
          <?php endforeach; ?>
        </a>
      </div>
    <?php endif; ?>

    <!-- FV previsto, oggi e i prossimi 6 giorni: kWh della giornata
         intera, righe costruite dallo script del nowcast. -->
    <div class="card border-power" data-card="pvWeek">
      <a href="previsioni.php">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-power" viewBox="0 0 24 24" fill="currentColor">
          <circle cx="12" cy="12" r="5" />
          <g stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <line x1="12" y1="2" x2="12" y2="4" />
            <line x1="12" y1="20" x2="12" y2="22" />
            <line x1="2" y1="12" x2="4" y2="12" />
            <line x1="20" y1="12" x2="22" y2="12" />
            <line x1="4.9" y1="4.9" x2="6.3" y2="6.3" />
            <line x1="17.7" y1="17.7" x2="19.1" y2="19.1" />
            <line x1="4.9" y1="19.1" x2="6.3" y2="17.7" />
            <line x1="17.7" y1="6.3" x2="19.1" y2="4.9" />
          </g>
        </svg>
        <div class="card-label">FV previsto 7 giorni</div>
        <div class="fc-rows" id="pv-week"></div>
        <div class="rain-chart-caption" id="pv-week-caption">Caricamento&hellip;</div>
      </a>
    </div>

    <?php if (!empty($p['battRaw']['show'])): ?>
      <!-- 13 bis. Dati Venus E: tutto quello che il pacco manda, cosi' com'e'
           salvato -- niente conti, soglie o colori. Serve a controllare le
           altre card contro la fonte. Le righe vengono da BATT_RAW_ROWS. -->
      <div class="card border-raw" data-card="battRaw"
        style="display:flex; flex-direction:column; align-items:center;">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-raw" viewBox="0 0 24 24"
          fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="3" width="18" height="18" rx="2" />
          <path d="M3 9h18M3 15h18M9 3v18" />
        </svg>
        <div class="card-label">Dati Venus E</div>

        <div class="diag-rows">
            <span class="k">Letti alle</span><span class="v" data-live="battRaw.ts"><?php echo $p['battRaw']['ts']; ?></span>
        </div>
        <?php foreach (BATT_RAW_ROWS as $group => $rows): ?>
          <div class="diag-group"><?php echo htmlspecialchars($group); ?></div>
          <div class="diag-rows">
            <?php foreach ($rows as $k => [$label]): ?>
              <span class="k"><?php echo htmlspecialchars($label); ?></span><span class="v" data-live="battRaw.<?php echo $k; ?>"><?php echo $p['battRaw'][$k]; ?></span>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <!-- Meteo Cesana: link alla pagina meteo pensata per il telefono. -->
    <div class="card border-sky" data-card="meteoCasa">
      <a href="index.php">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon" style="color:var(--accent-blue);" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
          <path d="M19.35 10.04A7.49 7.49 0 0 0 12 4C9.11 4 6.6 5.64 5.35 8.04A5.994 5.994 0 0 0 0 14c0 3.31 2.69 6 6 6h13c2.76 0 5-2.24 5-5 0-2.64-2.05-4.78-4.65-4.96z" />
        </svg>
        <div class="card-label">Meteo Cesana</div>
        <div class="card-value" style="font-size:1.6rem;">Adesso e previsioni</div>
        <div class="rain-chart-caption" style="margin-top:10px; font-size:0.8rem;">Temperature &middot; Umidit&agrave; &middot; Piave</div>
      </a>
    </div>

    <!-- Energia di casa: link alla pagina pensata per il telefono. -->
    <div class="card border-power" data-card="energiaCasa">
      <a href="energia.html">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon" style="color:var(--accent-orange);" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
          <path d="M7 2v11h3v9l7-12h-4l4-8z" />
        </svg>
        <div class="card-label">Energia di casa</div>
        <div class="card-value" style="font-size:1.6rem;">Adesso e storico</div>
        <div class="rain-chart-caption" style="margin-top:10px; font-size:0.8rem;">Sole &middot; Batteria &middot; Rete</div>
      </a>
    </div>

    <!-- Casa: ingresso ai comandi di casa (cronotermostato e ventole), dietro
         la stessa password di crono.php. La card e' solo un link: qui non si
         legge nessun dato della casa. -->
    <div class="card border-house" data-card="home">
      <a href="casa.php">
        <svg xmlns="http://www.w3.org/2000/svg" class="card-icon icon-house" viewBox="0 0 24 24" fill="currentColor">
          <path d="M12 3 2 12h3v9h6v-6h2v6h6v-9h3L12 3z" />
        </svg>
        <div class="card-label">Casa</div>
        <div class="card-value" style="font-size:1.6rem;">Comandi</div>
        <div class="rain-chart-caption" style="margin-top:10px; font-size:0.8rem;">Cronotermostato &middot; Ventole</div>
        <div class="rain-chart-caption" style="margin-top:6px;">&#128274; accesso con password</div>
      </a>
    </div>
  </div>

  <footer>
    &copy; <?php echo date("Y"); ?> Cesana Beach | Alt: 264m slm | Powered by Steplab
  </footer>

  <script>
    // Material 3 top app bar (phone CSS): surface-container once content
    // scrolls under it. Harmless on desktop, where .scrolled has no rule.
    (function () {
      var h = document.querySelector('header');
      if (!h) return;
      var on = false;
      function upd() {
        var s = window.scrollY > 4;
        if (s !== on) { on = s; h.classList.toggle('scrolled', s); }
      }
      window.addEventListener('scroll', upd, { passive: true });
      upd();
    })();
  </script>
  <script>
    /**
     * Live refresh: long-poll live.php with the revision we are showing and
     * patch the DOM the moment the server has a newer one. The connection is
     * held open server-side, so a new reading from the Raspberry lands here in
     * well under a second instead of waiting for a timed page reload.
     */
    (function () {
      var rev = <?php echo $rev; ?>;
      var emAvailable = <?php echo $emAvailable ? 'true' : 'false'; ?>;
      var battAvailable = <?php echo !empty($p['battAvailable']) ? 'true' : 'false'; ?>;
      var backoff = 0;          // grows only while the endpoint is failing
      var inFlight = false;
      var firstPoll = true;     // the first request skips the server-side hold

      /** "pres.trendText" -> value, so markup can address fields by path. */
      function flatten(obj, prefix, out) {
        for (var k in obj) {
          if (!Object.prototype.hasOwnProperty.call(obj, k)) continue;
          var v = obj[k];
          var key = prefix ? prefix + '.' + k : k;
          if (v && typeof v === 'object' && !Array.isArray(v)) flatten(v, key, out);
          else out[key] = v;
        }
        return out;
      }

      function pulse(el) {
        el.classList.remove('pulse');
        void el.offsetWidth;      // restart the animation
        el.classList.add('pulse');
      }

      function card(name) {
        return document.querySelector('[data-card="' + name + '"]');
      }

      var updatedEl = document.getElementById('live-updated');

      /**
       * Stamp the header with the moment this browser last heard from the
       * server. Deliberately the visitor's own clock, not the server's: it
       * answers "is what I am looking at current?", which is a question about
       * the here and now. The reading's own timestamp sits next to it.
       */
      function markUpdated() {
        if (!updatedEl) return;
        updatedEl.textContent = new Date().toLocaleTimeString('it-IT', { hour12: false });
        updatedEl.classList.remove('stale');
      }

      /** Poll failed: the time on display is no longer being kept current. */
      function markStale() {
        if (updatedEl) updatedEl.classList.add('stale');
      }

      /**
       * Bar charts of the hourly energy (PV, house, battery): today in the
       * channel's colour, yesterday as a wider grey bar behind it, the hour in
       * progress lighter (still filling).
       */
      var SVGNS = 'http://www.w3.org/2000/svg';
      var HOURLY_COLORS = { pv: '#eab308', casa: '#8b5cf6', batt: '#16a34a' };
      // Clear-sky theoretical PV for the date the page was loaded on, Wh per
      // hour (pvClearSkyHourly): computed once here, not on every live update.
      var PV_TEO = <?php echo json_encode(pvClearSkyHourly(mktime(0, 0, 0))); ?>;
      // Consumo casa stacked by source, bottom to top, in the colours of the
      // card's mix bar. Whatever the parts do not cover (hours from before
      // they were recorded) stays in the plain casa colour on top.
      var CASA_PARTS = [
        { key: 'casa_pv', label: 'FV', color: '#16a34a' },          // [CASA-FV]
        { key: 'casa_batt', label: 'Batteria', color: '#eab308' },  // [CASA-BATT]
        { key: 'casa_grid', label: 'Rete', color: '#ef4444' }        // [CASA-RETE]
      ];
      function fmtWh(wh) {
        return wh >= 1000 ? (wh / 1000).toFixed(2) + ' kWh' : Math.round(wh) + ' Wh';
      }
      function whH(wh) {
        return Math.round(wh) + ' Wh';
      }
      function renderAllHourly(o) {
        if (!o) return;
        Object.keys(HOURLY_COLORS).forEach(function (ch) {
          if (!o[ch]) return;
          var parts = (ch === 'casa') ? CASA_PARTS.filter(function (pt) { return o[pt.key]; })
            .map(function (pt) { return { key: pt.key, label: pt.label, color: pt.color, vals: o[pt.key].today }; }) : null;
          renderHourly(ch, { today: o[ch].today, yest: o[ch].yest, hour: o.hour, parts: parts,
            teo: (ch === 'pv') ? PV_TEO : null });
        });
        renderTotals(o);
      }
      /**
       * Bar IDs ([FV-TOT], [CASA-RETE], ...) are explained in
       * docs/barre-energia.html.
       *
       * Today, this month and this year as horizontal bars, one chart per
       * period on the period's own scale (the total is the longest): house
       * consumption and the three sources covering it, and PV production split
       * into the part used here (house and battery) and the part fed to the
       * grid.
       */
      function renderTotals(o) {
        var sum = function (a) { return (a || []).reduce(function (s, v) { return s + v; }, 0); };
        var totali = o.totali || {};
        ['giorno', 'mese', 'anno'].forEach(function (per) {
          var t = totali[per];
          // Without the server totals, today can still come from the hours.
          if (!t && per === 'giorno') {
            t = {};
            ['casa', 'pv', 'batt'].concat(CASA_PARTS.map(function (pt) { return pt.key; })).forEach(function (k) {
              if (o[k]) t[k] = sum(o[k].today);
            });
          }
          var casaRows = null, pvRows = null;
          if (t && 'casa' in t) {
            casaRows = [{ label: 'Totale', color: HOURLY_COLORS.casa, wh: t.casa }];  // [CASA-TOT]
            CASA_PARTS.filter(function (pt) { return pt.key in t; }).forEach(function (pt) {
              casaRows.push({ label: pt.label, color: pt.color, wh: t[pt.key] });
              if (pt.key === 'casa_batt' && 'casa_batt_full' in t) {
                // Under the battery total, its split like the Statistiche
                // card: alone on the house, or alongside the grid / the panels.
                casaRows.push({ label: 'Batt. 100%', color: '#ca8a04', wh: t.casa_batt_full },   // [CASA-BATT-100]
                  { label: 'Batt. parz.', color: '#fcd34d', wh: t.casa_batt_part });             // [CASA-BATT-PARZ]
              }
            });
            // Under Rete, the grid import that went into the battery instead
            // of the house (PV short or at 0). Counted in the Totale, so the
            // total is FV + Batteria + Rete + Batt Chg.
            if ('batt_grid' in t) {
              casaRows[0].wh += t.batt_grid;
              casaRows.push({ label: 'Batt Chg', color: '#fca5a5', wh: t.batt_grid });  // [CASA-BATT-CHG]
            }
          }
          if (t && 'pv' in t) {
            pvRows = [{ label: 'Totale', color: HOURLY_COLORS.pv, wh: t.pv }];  // [FV-TOT]
            if ('export' in t) {
              // What PV sent to the battery is what neither the house nor the
              // grid took: sample by sample that is the charge it covered.
              // pv_grid: the export the PV actually made, without what the
              // battery fed back to the grid (energyTotals).
              var pvGrid = ('pv_grid' in t) ? t.pv_grid : Math.min(t.export, t.pv);
              var used = Math.max(0, t.pv - pvGrid);
              pvRows.push({ label: 'Usata', color: '#16a34a', wh: used },  // [FV-USATA]
                { label: 'Immessa', color: '#3b82f6', wh: pvGrid });          // [FV-IMM]
              // pv_casa: the house's PV over the PV counters' own period.
              var pvCasa = ('pv_casa' in t) ? t.pv_casa : t.casa_pv;
              if (pvCasa != null) {
                pvRows.push({ label: 'Carica FV', color: '#14b8a6', wh: Math.max(0, used - pvCasa) });  // [FV-CAR]
              }
            }
            // The battery charge the grid paid for instead of the panels:
            // not a share of the PV, so no %.
            if ('batt_grid' in t) {
              pvRows.push({ label: 'Carica rete', color: '#fca5a5', wh: t.batt_grid, noPct: true });  // [FV-CAR-RETE]
            }
            // What the battery gave back: not a share of the PV, so no %.
            if ('batt' in t) {
              pvRows.push({ label: 'Scaricata', color: '#f59e0b', wh: t.batt, noPct: true });  // [FV-SCA]
            }
            // What the battery's inverter lost between its DC and AC sides,
            // charging and discharging: not a share of the PV either.
            if ('batt_loss' in t) {
              pvRows.push({ label: 'Dispersione', color: '#64748b', wh: t.batt_loss, noPct: true });  // [FV-DISP]
            }
          }
          renderTotalsChart(document.getElementById('hourly-casa-totals-' + per), casaRows);
          renderTotalsChart(document.getElementById('hourly-pv-totals-' + per), pvRows);
        });
      }
      /** rows[0] is the total; the others show their share of it. */
      function renderTotalsChart(svg, rows) {
        if (!svg) return;
        svg.parentNode.style.display = rows ? '' : 'none';
        if (!rows) return;
        var tot = rows[0].wh || 0;
        var W = svg.clientWidth || 600, rowH = 26, H = rows.length * rowH;
        // R: room for the value, and for the Teorica row's "(resa NN%)" too.
        var hasSuffix = rows.some(function (r) { return r.suffix; });
        var L = 76, R = hasSuffix ? 150 : 108, pw = Math.max(W - L - R, 10);
        var max = Math.max.apply(null, rows.map(function (r) { return r.wh; }).concat([1]));
        svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
        svg.setAttribute('height', H);
        while (svg.firstChild) svg.removeChild(svg.firstChild);
        function el(name, attrs, text) {
          var e = document.createElementNS(SVGNS, name);
          for (var k in attrs) e.setAttribute(k, attrs[k]);
          if (text != null) e.textContent = text;
          svg.appendChild(e);
          return e;
        }
        rows.forEach(function (r, i) {
          var cy = i * rowH + rowH / 2, w = r.wh / max * pw;
          el('text', { x: L - 8, y: cy + 4, 'text-anchor': 'end' }, r.label);
          el('rect', { x: L, y: cy - 8, width: pw, height: 16, fill: '#f3f4f6', rx: 3 });
          if (w > 0) el('rect', { x: L, y: cy - 8, width: w, height: 16, fill: r.color, rx: 3 });
          var pct = (i > 0 && tot > 0 && !r.noPct) ? ' (' + Math.round(r.wh / tot * 100) + '%)' : '';
          el('text', { x: L + pw + 8, y: cy + 4 }, fmtWh(r.wh) + pct + (r.suffix || ''));
        });
      }
      function renderHourly(ch, d) {
        var svg = document.getElementById('hourly-' + ch);
        if (!svg || !d) return;
        var color = HOURLY_COLORS[ch];
        var W = svg.clientWidth || 600, H = 220;
        var L = 52, R = 8, T = 10, B = 24;
        var pw = W - L - R, ph = H - T - B, slot = pw / 24;
        var max = Math.max.apply(null, d.today.concat(d.yest, d.teo || [], [100]));
        // A round axis top: 1, 2 or 5 times a power of ten.
        var mag = Math.pow(10, Math.floor(Math.log10(max)));
        var top = [1, 2, 5, 10].map(function (k) { return k * mag; }).filter(function (v) { return v >= max; })[0];
        var y = function (v) { return T + ph - v / top * ph; };

        function el(name, attrs, text) {
          var e = document.createElementNS(SVGNS, name);
          for (var k in attrs) e.setAttribute(k, attrs[k]);
          if (text != null) e.textContent = text;
          svg.appendChild(e);
          return e;
        }

        svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
        while (svg.firstChild) svg.removeChild(svg.firstChild);
        for (var g = 0; g <= 4; g++) {
          var v = top * g / 4, gy = y(v);
          el('line', { x1: L, x2: W - R, y1: gy, y2: gy, stroke: '#e5e7eb', 'stroke-width': 1 });
          // Per-hour energy always in Wh (= mean W over that hour); only the
          // daily totals in the legend switch to kWh.
          el('text', { x: L - 6, y: gy + 4, 'text-anchor': 'end' }, Math.round(v) + ' Wh');
        }
        for (var h = 0; h < 24; h++) {
          var x = L + h * slot;
          if (d.yest[h] > 0) {
            el('rect', { x: x + slot * 0.08, y: y(d.yest[h]), width: slot * 0.84,
              height: T + ph - y(d.yest[h]), fill: '#d1d5db', rx: 2 });
          }
          if (d.today[h] > 0 && h <= d.hour) {
            // Stacked segments (casa by source), or one bar; the rest of the
            // total, if the parts fall short, on top in the channel colour.
            var segs = [], base = 0;
            (d.parts || []).forEach(function (pt) {
              var v = Math.min(pt.vals[h], d.today[h] - base);
              if (v > 0) { segs.push([base, v, pt.color]); base += v; }
            });
            if (d.today[h] - base > 0.5 || !segs.length) segs.push([base, d.today[h] - base, color]);
            segs.forEach(function (sg) {
              el('rect', { x: x + slot * 0.22, y: y(sg[0] + sg[1]), width: slot * 0.56,
                height: y(sg[0]) - y(sg[0] + sg[1]), fill: sg[2],
                opacity: h === d.hour ? 0.55 : 1 });
            });
          }
          if (h % 3 === 0) {
            el('text', { x: x + slot / 2, y: H - 6, 'text-anchor': 'middle' }, (h < 10 ? '0' : '') + h);
          }
          // Full-height hover target carrying both values.
          var hit = el('rect', { x: x, y: T, width: slot, height: ph, fill: 'transparent' });
          var t = document.createElementNS(SVGNS, 'title');
          t.textContent = (h < 10 ? '0' : '') + h + ':00–' + (h < 9 ? '0' : '') + (h + 1) + ':00\n' +
            'Oggi: ' + (h <= d.hour ? whH(d.today[h]) + (h === d.hour ? ' (in corso)' : '') : '—') +
            (h <= d.hour ? (d.parts || []).map(function (pt) {
              return '\n  ' + pt.label + ': ' + whH(pt.vals[h]);
            }).join('') : '') +
            '\nIeri: ' + whH(d.yest[h]) +
            (d.teo ? '\nTeorica: ' + whH(d.teo[h]) : '');
          hit.appendChild(t);
        }
        // Clear-sky theoretical production: a dashed line through the middle
        // of each hour, drawn over the bars.
        if (d.teo) {
          var pts = [];
          for (var k = 0; k < 24; k++) {
            if (d.teo[k] > 0 || d.teo[k - 1] > 0 || d.teo[k + 1] > 0) {
              pts.push((L + (k + 0.5) * slot).toFixed(1) + ',' + y(d.teo[k]).toFixed(1));
            }
          }
          if (pts.length) {
            el('polyline', { points: pts.join(' '), fill: 'none', stroke: '#f97316',
              'stroke-width': 2, 'stroke-dasharray': '5 4', 'stroke-linejoin': 'round',
              'pointer-events': 'none' });
          }
        }
        var sum = function (a) { return a.reduce(function (s, v) { return s + v; }, 0); };
        var teoEl = document.getElementById('hourly-' + ch + '-teo');
        if (teoEl && d.teo) teoEl.textContent = fmtWh(sum(d.teo));
        var tEl = document.getElementById('hourly-' + ch + '-today');
        var yEl = document.getElementById('hourly-' + ch + '-yest');
        if (tEl) tEl.textContent = fmtWh(sum(d.today));
        if (yEl) yEl.textContent = fmtWh(sum(d.yest));
        (d.parts || []).forEach(function (pt) {
          var pEl = document.getElementById('hourly-' + pt.key + '-today');
          if (pEl) pEl.textContent = fmtWh(sum(pt.vals));
        });
      }
      var hourlyData = <?php echo json_encode($p['oraria'] ?? null); ?>;
      window.pvHourly = hourlyData;   // per la card FV previsto 7 giorni
      renderAllHourly(hourlyData);
      window.addEventListener('resize', function () { renderAllHourly(hourlyData); });

      function apply(p) {
        var f = flatten(p, '', {});
        if (p.oraria) {
          hourlyData = p.oraria;
          window.pvHourly = hourlyData;
        }

        document.querySelectorAll('[data-live]').forEach(function (el) {
          var k = el.getAttribute('data-live');
          if (!(k in f)) return;
          var next = String(f[k]) + (el.getAttribute('data-suffix') || '');
          // Compare trimmed: PHP renders some of these with surrounding
          // newlines, which would otherwise look like a change on every poll.
          if (el.textContent.trim() === next.trim()) return;
          el.textContent = next;
          pulse(el);
        });

        document.querySelectorAll('[data-live-html]').forEach(function (el) {
          var k = el.getAttribute('data-live-html');
          if (!(k in f) || el.innerHTML.trim() === String(f[k]).trim()) return;
          el.innerHTML = f[k];
          pulse(el);
        });

        document.querySelectorAll('[data-live-color]').forEach(function (el) {
          var k = el.getAttribute('data-live-color');
          if (!(k in f)) return;
          // Compared against the last value we applied, not el.style.color: the
          // browser normalises "#3b82f6" to "rgb(...)", so reading it back would
          // look like a change on every single poll.
          var prev = el.__liveColor;
          el.style.color = f[k];
          el.__liveColor = f[k];
          if (prev !== undefined && prev !== f[k]) pulse(el);
        });

        document.querySelectorAll('[data-live-show]').forEach(function (el) {
          var k = el.getAttribute('data-live-show');
          if (!(k in f)) return;
          var v = f[k];
          var next = (v === '' || v === false || v === null) ? 'none' : '';
          if (el.style.display === next) return;
          el.style.display = next;
          if (next === '') pulse(el);   // blink only when a block appears
        });

        // The battery's fill bar: a width and a colour rather than text, so it
        // gets its own two hooks instead of squeezing into data-live.
        document.querySelectorAll('[data-live-width]').forEach(function (el) {
          var k = el.getAttribute('data-live-width');
          if (!(k in f) || el.style.width === f[k]) return;
          el.style.width = f[k];
        });

        document.querySelectorAll('[data-live-bg]').forEach(function (el) {
          var k = el.getAttribute('data-live-bg');
          if (!(k in f)) return;
          // Same reason as data-live-color: the browser rewrites the value it
          // stores, so the comparison is against what we last set.
          if (el.__liveBg === f[k]) return;
          el.style.background = f[k];
          el.__liveBg = f[k];
        });

        // Amber when a spread goes out of range: a class, not a colour, so
        // the threshold stays in PHP with the value it judges.
        document.querySelectorAll('[data-live-warn]').forEach(function (el) {
          var k = el.getAttribute('data-live-warn');
          if (!(k in f)) return;
          el.classList.toggle('warn', !!f[k]);
        });

        document.querySelectorAll('[data-live-href]').forEach(function (el) {
          var k = el.getAttribute('data-live-href');
          if (k in f) el.setAttribute('href', f[k]);
        });

        document.querySelectorAll('[data-live-trendclass]').forEach(function (el) {
          var k = el.getAttribute('data-live-trendclass');
          if (!(k in f)) return;
          el.classList.remove('trend-up', 'trend-down');
          if (f[k]) el.classList.add(f[k]);
        });

        // Icon swaps: only the variant matching the current state stays visible.
        document.querySelectorAll('[data-fc-icon]').forEach(function (el) {
          el.style.display = (el.getAttribute('data-fc-icon') === p.pres.icon) ? '' : 'none';
        });
        var piaveIcon = (p.piave.status === 'dry') ? 'dry' : 'wet';
        document.querySelectorAll('[data-piave-icon]').forEach(function (el) {
          el.style.display = (el.getAttribute('data-piave-icon') === piaveIcon) ? '' : 'none';
        });

        // Card-level state classes.
        [['tempSole', p.tempSole.freezing], ['tempOmbra', p.tempOmbra.freezing],
        ['tempInterno', p.tempInterno.freezing]].forEach(function (pair) {
          var c = card(pair[0]);
          if (c) c.classList.toggle('freezing', !!pair[1]);
        });
        if (card('pv')) {
          card('pv').classList.toggle('night-mode', !!p.pv.night);
          // Hidden while production is exactly 0; a missing / non-numeric
          // value keeps it visible, so a dead meter still shows its "--".
          var pvZero = String(p.pv.val).trim() !== '' && Number(p.pv.val) === 0;
          card('pv').style.display = pvZero ? 'none' : '';
          // Carichi consigliati says nothing useful without production either.
          if (card('carichi')) card('carichi').style.display = pvZero ? 'none' : '';
        }
        if (card('piave')) card('piave').classList.toggle('river-dry', p.piave.status === 'dry');
        if (card('grid')) card('grid').classList.toggle('exporting', !!p.grid.exporting);
        if (card('prelievo')) card('prelievo').classList.toggle('drawing', !!p.prelievo.drawing);
        if (card('batteria') && p.batteria) {
          card('batteria').classList.toggle('discharging', !!p.batteria.discharging);
        }

        // Last, after data-live-show: a chart that just appeared has its width.
        renderAllHourly(hourlyData);
      }

      function schedule(ms) {
        setTimeout(function () { if (!document.hidden) poll(); }, ms);
      }

      function poll() {
        if (inFlight) return;
        inFlight = true;

        // The server holds the request; abort a little past its own deadline so
        // a dead proxy can never leave us hanging forever.
        var ctrl = ('AbortController' in window) ? new AbortController() : null;
        var killer = setTimeout(function () { if (ctrl) ctrl.abort(); }, 45000);
        var started = Date.now();

        // The first request asks the server not to hold: it answers at once,
        // which stamps the "Aggiornato" clock straight away instead of leaving
        // a dash on screen for the length of the first hold. Every request
        // after it long-polls normally.
        var wasFirst = firstPoll;
        firstPoll = false;

        fetch('live.php?rev=' + rev + (wasFirst ? '&wait=0' : ''), {
          cache: 'no-store',
          signal: ctrl ? ctrl.signal : undefined
        })
          .then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
          })
          .then(function (data) {
            backoff = 0;
            // A "nothing new" answer is still a completed round trip, so it
            // counts: this clock doubles as the proof the link is alive.
            markUpdated();
            var changed = false;
            if (data && !data.nochange && typeof data.rev === 'number') {
              changed = true;
              // The two meter cards only exist in the markup when the Shelly is
              // reporting; if that flips, the layout itself has to change.
              if (!!data.emAvailable !== emAvailable) { location.reload(); return; }
              // Same for the battery card: it is in the markup only while the
              // battery reports, so its arrival or departure is a layout change.
              if (!!data.battAvailable !== battAvailable) { location.reload(); return; }
              rev = data.rev;
              apply(data);
            }
            // Reconnect at once: normally the server just held the request for
            // its full window. Only an immediate "nothing new" means the hold
            // is not working (disabled, or a proxy buffering us), and then we
            // degrade to a plain 5 s poll rather than spinning.
            schedule((!changed && !wasFirst && Date.now() - started < 2000) ? 5000 : 0);
          })
          .catch(function () {
            markStale();
            backoff = Math.min(backoff ? backoff * 2 : 5000, 60000);
            schedule(backoff);
          })
          .then(function () {
            clearTimeout(killer);
            inFlight = false;
          });
      }

      // A hidden tab holds a PHP worker for nothing: stop, and catch up on return.
      document.addEventListener('visibilitychange', function () {
        if (!document.hidden) poll();
      });

      poll();
    })();
  </script>

  <script>
    /**
     * Rain nowcast (Open-Meteo, no key, no quota registration).
     *
     * This is the one card whose numbers do NOT come from our own snapshot:
     * the browser talks to api.open-meteo.com directly, so a failure here can
     * never hold up a PHP worker or delay the rest of the dashboard.
     *
     * The columns are the model's OWN 15-minute buckets (mm fallen in each),
     * not round-number horizons: 15 minutes is the finest grid Open-Meteo
     * publishes for Central Europe (ICON-D2 / AROME), so anything labelled
     * "5 minuti" would only be that same bucket wearing a nicer label. Each
     * bucket is shown as mm/h, with the probability read from the hourly
     * series -- the only resolution at which Open-Meteo exposes it.
     *
     * Asking for minutely_15 makes Open-Meteo's best_match serve the WHOLE
     * request from ICON-D2, while previsioni.php (hourly only) gets its own
     * blend -- and the two can differ by tens of mm/h. So "is it raining" and
     * the 12-hour chart come from a second, hourly-only request that matches
     * previsioni.php; the 15-minute series is used only for the dry 90' view.
     */
    (function () {
      var LAT = 46.0186, LON = 11.9931;   // Cesana di Lentiai (BL), 264 m slm
      var SLOTS = 6;                      // current bucket + the next 90 minutes
      var REFRESH_MS = 10 * 60 * 1000;

      /* Impianto (PV_* in instant_lib.php): Open-Meteo vuole l'azimut con
       * 0 = sud, -90 = est, come PV_AZIMUTH. `loads` sono i carichi della
       * card Carichi consigliati con l'avanzo FV che serve per il verde;
       * `baseW` e' il consumo casa di fondo che la previsione sottrae al FV:
       * la mediana delle ore 8-18 di ieri (le ore con un elettrodomestico
       * acceso non la spostano), 250 W se manca. `learn` e' il rendimento
       * imparato per ora locale (pv_learn_lib.php), null finche' il cron non
       * ha girato: allora vale PV_PR per tutte le ore. */
      <?php
        $pvBase = 250;
        $yCasa = array_slice($p['oraria']['casa']['yest'] ?? [], 8, 11);
        $yCasa = array_values(array_filter($yCasa, static fn($v) => $v > 0));
        if (count($yCasa) >= 5) {
          sort($yCasa);
          $pvBase = (int) round($yCasa[intdiv(count($yCasa), 2)]);
        }
      ?>
      var PV = <?php echo json_encode([
        'kwp' => PV_KWP, 'tilt' => PV_TILT, 'azimuth' => PV_AZIMUTH, 'pr' => PV_PR,
        'baseW' => $pvBase, 'loads' => CARICHI, 'learn' => pvLearnModel(),
      ]); ?>;

      /** Rendimento per l'ora che inizia a `ms`: quello imparato per
       * quell'ora locale, poi quello di tutte le ore, poi PV_PR. */
      function prAt(ms) {
        var L = PV.learn;
        if (!L) return PV.pr;
        var v = L.prHour[new Date(ms).getHours()];
        return (typeof v === 'number') ? v : L.prAll;
      }

      var URL = 'https://api.open-meteo.com/v1/forecast'
        + '?latitude=' + LAT + '&longitude=' + LON
        + '&minutely_15=precipitation'
        + '&hourly=precipitation_probability'
        + '&forecast_days=2&timezone=UTC';

      // Same model selection as previsioni.php: no minutely_15 in this one.
      var URL_H = 'https://api.open-meteo.com/v1/forecast'
        + '?latitude=' + LAT + '&longitude=' + LON
        + '&hourly=precipitation,precipitation_probability,cloud_cover,global_tilted_irradiance'
        + '&tilt=' + PV.tilt + '&azimuth=' + PV.azimuth
        + '&current=weather_code,is_day,cloud_cover,cloud_cover_low,cloud_cover_mid,cloud_cover_high,visibility'
        // 8 e non 7: sono giorni UTC, e tra mezzanotte e le 2 locali il primo
        // e' ancora ieri (card FV previsto 7 giorni).
        + '&forecast_days=8&timezone=UTC';

      // Prossimi giorni (solo telefono): giorni locali, oggi + 6.
      var URL_D = 'https://api.open-meteo.com/v1/forecast'
        + '?latitude=' + LAT + '&longitude=' + LON
        + '&daily=weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max'
        + '&forecast_days=7&timezone=Europe%2FRome';

      var rowEl = document.getElementById('rain-row');
      var summaryEl = document.getElementById('rain-summary');
      var totalEl = document.getElementById('rain-total');
      var nextEl = document.getElementById('rain-next');
      var nextTextEl = document.getElementById('rain-next-text');
      var valueEl = document.getElementById('rain-value');
      var chartEl = document.getElementById('rain-chart');
      var barsEl = document.getElementById('rain-bars');
      var hoursEl = document.getElementById('rain-hours');
      var captionEl = document.getElementById('rain-chart-caption');
      var CHART_HOURS = 12;
      var rainCard = document.querySelector('[data-card="rain"]');
      function rainZero(on) { if (rainCard) rainCard.classList.toggle('rain-zero', !!on); }

      /** Open-Meteo timestamps come back as "2026-08-29T14:30" in UTC. */
      function ts(s) { return Date.parse(s + ':00Z'); }

      /** Index of the entry whose slot of `stepMin` minutes contains `t`. */
      function slotIndex(times, t, stepMin) {
        var span = stepMin * 60000;
        for (var i = 0; i < times.length; i++) {
          var start = ts(times[i]);
          if (t >= start && t < start + span) return i;
        }
        return -1;
      }

      function num(v) { return (typeof v === 'number' && isFinite(v)) ? v : null; }

      /** mm/h -> the wording a person would use looking out of the window. */
      function describe(mmh) {
        if (mmh < 0.1) return ['Asciutto', 'var(--text-muted)'];
        if (mmh < 1) return ['Pioviggine', 'var(--accent-teal)'];
        if (mmh < 4) return ['Pioggia debole', 'var(--accent-blue)'];
        if (mmh < 10) return ['Pioggia', 'var(--accent-blue)'];
        return ['Rovescio', 'var(--accent-red)'];
      }

      function fmt(mmh) {
        if (mmh === null) return '—';
        if (mmh < 0.1) return '0';
        return mmh < 10 ? mmh.toFixed(1) : Math.round(mmh).toString();
      }

      function fail(msg) {
        rainZero(false);   // "non disponibile" is worth seeing
        summaryEl.textContent = msg;
        summaryEl.style.color = 'var(--text-muted)';
        totalEl.textContent = '—';
        chartEl.style.display = 'none';
        valueEl.style.display = '';
        rowEl.style.display = '';
      }

      /**
       * Index of the hourly entry covering `t`. Hourly precipitation is the
       * sum of the PRECEDING hour, so the 08:00 entry is 07:00-08:00.
       */
      function hourIndex(times, t) {
        for (var i = 0; i < times.length; i++) {
          var end = ts(times[i]);
          if (t < end && t >= end - 3600000) return i;
        }
        return -1;
      }

      /** Twelve hourly bars from the hour in progress (hourly-only series). */
      function renderChart(hTimes, hPrec, c) {
        var bars = [], peak = 0, sum = 0;
        for (var h = 0; h < CHART_HOURS && c + h < hTimes.length; h++) {
          var mm = num(hPrec[c + h]);
          bars.push({ start: ts(hTimes[c + h]) - 3600000, mmh: mm });
          if (mm !== null) { sum += mm; if (mm > peak) peak = mm; }
        }

        // At least 2 mm/h full scale, so a drizzle does not look like a storm.
        var scale = Math.max(peak, 2);
        var barsHtml = '', hoursHtml = '';
        for (var b = 0; b < bars.length; b++) {
          var x = bars[b];
          var pct = x.mmh === null ? 0 : Math.max(x.mmh >= 0.1 ? 6 : 0, x.mmh / scale * 100);
          var color = x.mmh !== null && x.mmh >= 0.1 ? describe(x.mmh)[1] : 'var(--text-muted)';
          var hhmm = function (t) {
            return new Date(t).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit', hour12: false });
          };
          var from = hhmm(x.start), to = hhmm(x.start + 3600000);
          barsHtml += '<div class="rain-bar" style="height:' + pct.toFixed(0) + '%;background:' + color
            + '" title="' + from + '–' + to + ' · ' + fmt(x.mmh) + ' mm"></div>';
          // Labelled with the START of its hour, so the first column is the
          // hour we are in (previsioni.php shifts its rain bars to match).
          // The hour in progress is in bold.
          hoursHtml += '<span' + (b === 0 ? ' style="font-weight:700;color:var(--text-muted)"' : '') + '>'
            + from.slice(0, 2) + '</span>';
        }
        barsEl.innerHTML = barsHtml;
        hoursEl.innerHTML = hoursHtml;
        captionEl.textContent = (sum < 0.05 ? '0' : sum.toFixed(1)) + ' mm in ' + bars.length
          + ' h · max ' + fmt(peak) + ' mm/h';
      }

      /**
       * Rain in the hour in progress or any of the next 12, according to the
       * hourly series: the 90' total and the 15' row say little then (and
       * come from a model that may disagree), so show the 12 hours instead.
       * Returns true when it took over the card.
       */
      function renderRaining(hourly, now) {
        var hTimes = hourly && hourly.hourly && hourly.hourly.time;
        var hPrec = hourly && hourly.hourly && hourly.hourly.precipitation;
        if (!hTimes || !hPrec) return false;
        var c = hourIndex(hTimes, now);
        if (c < 0) return false;

        // First wet hour of the twelve, and the wettest one.
        var first = -1, peakIdx = -1, peak = 0;
        for (var h = 0; h < CHART_HOURS && c + h < hTimes.length; h++) {
          var mm = num(hPrec[c + h]);
          if (mm === null || mm < 0.1) continue;
          if (first < 0) first = h;
          if (mm > peak) { peak = mm; peakIdx = c + h; }
        }
        if (first < 0) return false;

        renderChart(hTimes, hPrec, c);
        valueEl.style.display = 'none';
        rowEl.style.display = 'none';
        chartEl.style.display = '';

        // Raining now: describe this hour. Not yet: describe the wettest one.
        var at = first === 0 ? c : peakIdx;
        var prob = num((hourly.hourly.precipitation_probability || [])[at]);
        var d = describe(num(hPrec[at]));
        summaryEl.textContent = d[0] + (prob !== null ? ' · ' + Math.round(prob) + '%' : '');
        summaryEl.style.color = d[1];

        if (first === 0) {
          nextTextEl.textContent = 'in corso';
        } else {
          var startAt = ts(hTimes[c + first]) - 3600000;
          var mins = Math.max(0, Math.round((startAt - now) / 60000));
          nextTextEl.textContent = 'inizio ' + (mins < 60 ? 'tra ~' + mins + ' min' :
            'verso le ' + new Date(startAt).toLocaleTimeString('it-IT',
              { hour: '2-digit', minute: '2-digit', hour12: false }));
        }
        nextEl.style.display = '';
        return true;
      }

      function render(data, hourly) {
        var mTimes = data && data.minutely_15 && data.minutely_15.time;
        var mPrec = data && data.minutely_15 && data.minutely_15.precipitation;

        var now = Date.now();
        if (renderRaining(hourly, now)) { rainZero(false); return; }

        chartEl.style.display = 'none';
        valueEl.style.display = '';
        rowEl.style.display = '';
        if (!mTimes || !mPrec) { fail('Previsione non disponibile'); return; }

        var hTimes = (data.hourly && data.hourly.time) || [];
        var hProb = (data.hourly && data.hourly.precipitation_probability) || [];

        var maxMmh = 0, total = 0, maxProb = null, firstWet = null;

        // The bucket we are inside right now; the row walks forward from it.
        var base = slotIndex(mTimes, now, 15);
        if (base < 0) { fail('Previsione non disponibile'); return; }

        for (var k = 0; k < SLOTS; k++) {
          var i = base + k;
          var start = i < mTimes.length ? ts(mTimes[i]) : null;
          var mm = start === null ? null : num(mPrec[i]);
          var mmh = mm === null ? null : mm * 4;

          var j = start === null ? -1 : slotIndex(hTimes, start, 60);
          var prob = j >= 0 ? num(hProb[j]) : null;

          var whenEl = document.querySelector('[data-rain-when="' + k + '"]');
          var valEl = document.querySelector('[data-rain="' + k + '"]');
          var probEl = document.querySelector('[data-rain-prob="' + k + '"]');

          if (whenEl) {
            // The first column is the quarter-hour in progress, so it gets the
            // word rather than a clock time that is already partly in the past.
            whenEl.textContent = start === null ? '—' : (k === 0 ? 'ora' :
              new Date(start).toLocaleTimeString('it-IT',
                { hour: '2-digit', minute: '2-digit', hour12: false }));
          }
          if (valEl) {
            valEl.textContent = fmt(mmh);
            valEl.style.color = (mmh !== null && mmh >= 0.1) ? describe(mmh)[1] : 'var(--text-muted)';
          }
          if (probEl) probEl.textContent = prob === null ? '' : Math.round(prob) + '%';

          if (mmh !== null && mmh > maxMmh) maxMmh = mmh;
          if (prob !== null && (maxProb === null || prob > maxProb)) maxProb = prob;
          if (mm !== null) {
            total += mm;
            if (firstWet === null && mm >= 0.05) firstWet = start;
          }
        }

        totalEl.textContent = total < 0.05 ? '0' : total.toFixed(1);
        rainZero(total < 0.05 && firstWet === null);

        var d = describe(maxMmh);
        summaryEl.textContent = d[0] + (maxProb !== null ? ' · ' + Math.round(maxProb) + '%' : '');
        summaryEl.style.color = d[1];

        if (firstWet !== null) {
          var mins = Math.max(0, Math.round((firstWet - now) / 60000));
          nextTextEl.textContent = mins <= 0 ? 'in corso' : 'inizio tra ~' + mins + ' min';
          nextEl.style.display = '';
        } else {
          nextEl.style.display = 'none';
        }
      }

      /** WMO weather codes -> glyph + wording, same table as previsioni.php. */
      var WMO = {
        0: ['☀️', 'Sereno'], 1: ['🌤️', 'Poco nuvoloso'], 2: ['⛅', 'Parz. nuvoloso'],
        3: ['☁️', 'Coperto'], 45: ['🌫️', 'Nebbia'], 48: ['🌫️', 'Nebbia gelata'],
        51: ['🌧️', 'Pioviggine'], 53: ['🌧️', 'Pioviggine'], 55: ['🌧️', 'Pioviggine forte'],
        56: ['🌨️', 'Pioviggine gelata'], 57: ['🌨️', 'Pioviggine gelata'],
        61: ['🌧️', 'Pioggia debole'], 63: ['🌧️', 'Pioggia'], 65: ['🌧️', 'Pioggia forte'],
        66: ['🌨️', 'Pioggia gelata'], 67: ['🌨️', 'Pioggia gelata'],
        71: ['❄️', 'Neve debole'], 73: ['❄️', 'Neve'], 75: ['❄️', 'Neve forte'],
        77: ['❄️', 'Granuli di neve'], 80: ['🌦️', 'Rovesci'], 81: ['🌦️', 'Rovesci'],
        82: ['⛈️', 'Rovesci forti'], 85: ['🌨️', 'Rovesci di neve'], 86: ['🌨️', 'Rovesci di neve'],
        95: ['⛈️', 'Temporale'], 96: ['⛈️', 'Temporale e grandine'], 99: ['⛈️', 'Temporale e grandine']
      };
      // After dark the sun glyphs would be wrong: clear / mostly clear get the moon.
      var WMO_NIGHT = { 0: '🌙', 1: '🌙', 2: '☁️' };

      /** Cloud cover % -> wording (okta-style bands). */
      function describeCloud(pct) {
        if (pct < 13) return 'sereno';
        if (pct < 38) return 'poco nuvoloso';
        if (pct < 63) return 'parz. nuvoloso';
        if (pct < 88) return 'nuvoloso';
        return 'coperto';
      }

      function setText(id, s) { var e = document.getElementById(id); if (e) e.textContent = s; }

      /**
       * "Cielo" card, from the hourly-only request (same blend as
       * previsioni.php): the model's `current` weather code and cloud cover,
       * split by altitude, plus the mean hourly cover of the next 12 hours
       * (hourly cloud_cover is an instant, read from the next hour onward).
       * This is the model's sky, not an observation: there is no sky sensor.
       */
      function renderSky(hourly) {
        var cur = hourly && hourly.current;
        var code = cur ? num(cur.weather_code) : null;
        var cover = cur ? num(cur.cloud_cover) : null;
        if (code === null && cover === null) {
          setText('sky-text', '—');
          setText('sky-sub', 'Dati non disponibili');
          return;
        }

        var w = code !== null && WMO[code] ? WMO[code] : ['❓', '—'];
        var glyph = (cur.is_day === 0 && WMO_NIGHT[code]) ? WMO_NIGHT[code] : w[0];
        setText('sky-icon', glyph);
        setText('sky-text', w[1]);
        setText('sky-sub', cur.is_day === 0 ? 'Notte' : 'Giorno');

        setText('sky-cloud', cover === null ? '—' : Math.round(cover) + '%');

        var parts = [];
        [['basse', 'cloud_cover_low'], ['medie', 'cloud_cover_mid'], ['alte', 'cloud_cover_high']]
          .forEach(function (p) {
            var v = num(cur[p[1]]);
            if (v !== null) parts.push(p[0] + ' ' + Math.round(v) + '%');
          });
        setText('sky-layers', parts.length ? 'Nuvole ' + parts.join(' · ') : '');

        var avg = null;
        var hTimes = hourly.hourly && hourly.hourly.time;
        var hCloud = hourly.hourly && hourly.hourly.cloud_cover;
        if (hTimes && hCloud) {
          var c = slotIndex(hTimes, Date.now(), 60), sum = 0, n = 0;
          for (var h = 1; c >= 0 && h <= CHART_HOURS && c + h < hTimes.length; h++) {
            var v = num(hCloud[c + h]);
            if (v !== null) { sum += v; n++; }
          }
          if (n) avg = sum / n;
        }
        setText('sky-cloud12', avg === null ? '—' : Math.round(avg) + '% ' + describeCloud(avg));

        var vis = num(cur.visibility);   // metres
        setText('sky-vis', vis === null ? '—' :
          (vis >= 10000 ? Math.round(vis / 1000) + ' km' : (vis / 1000).toFixed(1) + ' km'));
      }

      /**
       * "Prossimi giorni": da domani, sei colonne con giorno, icona WMO,
       * max/min e la probabilita' di pioggia quando arriva al 30 %. Nessun
       * dato: la card resta nascosta (days-empty), non mostra trattini.
       */
      function renderDays(daily) {
        var cardEl = document.querySelector('[data-card="days"]');
        var row = document.getElementById('days-row');
        var d = daily && daily.daily;
        if (!cardEl || !row || !d || !d.time) { if (cardEl) cardEl.classList.add('days-empty'); return; }
        var html = '';
        for (var i = 1; i < d.time.length && i <= 6; i++) {
          var parts = d.time[i].split('-');   // "2026-12-15", local day
          var date = new Date(+parts[0], +parts[1] - 1, +parts[2]);
          var name = date.toLocaleDateString('it-IT', { weekday: 'short' }).replace('.', '');
          var code = num((d.weather_code || [])[i]);
          var w = code !== null && WMO[code] ? WMO[code] : ['❓', '—'];
          var tMax = num((d.temperature_2m_max || [])[i]);
          var tMin = num((d.temperature_2m_min || [])[i]);
          var pr = num((d.precipitation_probability_max || [])[i]);
          html += '<div class="day" title="' + date.toLocaleDateString('it-IT',
              { weekday: 'long', day: 'numeric', month: 'long' }) + ' · ' + w[1] + '">'
            + '<span class="day-name">' + name + '</span>'
            + '<span class="day-icon">' + w[0] + '</span>'
            + '<span class="day-temp"><span class="max">' + (tMax === null ? '—' : Math.round(tMax) + '°')
            + '</span> <span class="min">' + (tMin === null ? '—' : Math.round(tMin) + '°') + '</span></span>'
            + '<span class="day-rain">' + (pr !== null && pr >= 30 ? '💧' + Math.round(pr) + '%' : '') + '</span>'
            + '</div>';
        }
        row.innerHTML = html;
        cardEl.classList.toggle('days-empty', html === '');
      }

      function hh(ms) { var d = new Date(ms); return (d.getHours() < 10 ? '0' : '') + d.getHours(); }

      function fmtPvW(w) { return w >= 1000 ? (w / 1000).toFixed(1) + ' kW' : Math.round(w) + ' W'; }

      /**
       * Irraggiamento previsto (global_tilted_irradiance: W/m² sul piano dei
       * moduli, media dell'ora PRECEDENTE il timestamp, come la pioggia) e il
       * FV che ne viene, GTI x kWp x PR. Orizzonte: le ore che restano oggi;
       * se il sole utile di oggi e' finito, domani. Da qui anche l'ora
       * migliore per ogni carico: la prima finestra in cui FV previsto meno il
       * consumo di fondo arriva alla soglia del verde della card Carichi.
       */
      function renderSolar(hourly) {
        var h = hourly && hourly.hourly;
        var times = h && h.time, gti = h && h.global_tilted_irradiance;
        var bestEl = document.getElementById('carichi-best');
        if (!times || !gti) {
          setText('sky-irr', '—'); setText('sky-irr-peak', '—'); setText('sky-pv', '—');
          if (bestEl) bestEl.style.display = 'none';
          return;
        }
        var now = Date.now();
        var slots = [];
        for (var i = 0; i < times.length; i++) {
          var g = num(gti[i]);
          var end = ts(times[i]);
          if (g === null || end <= now) continue;   // ore gia' finite
          var start = end - 3600000;
          slots.push({ start: start, gti: g, pvW: g * PV.kwp * prAt(start),
                       // dell'ora in corso conta solo il pezzo che manca
                       frac: start < now ? (end - now) / 3600000 : 1 });
        }
        var cur = (slots.length && slots[0].start <= now) ? slots[0] : null;
        setText('sky-irr', cur ? Math.round(cur.gti) + ' W/m²' : '—');

        // Oggi, oppure domani se oggi non resta un'ora con almeno 100 W di FV.
        var today = new Date(now).toDateString();
        var tomorrow = new Date(now + 86400000).toDateString();
        function onDay(d) {
          return slots.filter(function (s) { return new Date(s.start).toDateString() === d; });
        }
        var day = 'oggi', hz = onDay(today);
        if (!hz.some(function (s) { return s.pvW >= 100; })) { day = 'domani'; hz = onDay(tomorrow); }

        var peak = null, wh = 0;
        hz.forEach(function (s) {
          if (!peak || s.gti > peak.gti) peak = s;
          wh += s.pvW * s.frac;
        });
        setText('sky-irr-peak-label', 'Picco ' + day);
        setText('sky-irr-peak', peak && peak.gti >= 1 ? Math.round(peak.gti) + ' W/m² · ' + hh(peak.start) : '—');
        setText('sky-pv-label', day === 'oggi' ? 'FV resto oggi' : 'FV domani');
        setText('sky-pv', hz.length ? (wh / 1000).toFixed(1) + ' kWh' : '—');
        var L = PV.learn;
        setText('sky-pr', L && L.giorni
          ? 'Rendimento appreso ' + Math.round(L.prAll * 100) + '% (' + L.giorni + ' gg)'
            + (L.err !== null && L.giorniErr ? ' · errore medio ±' + Math.round(L.err * 100) + '% su ' + L.giorniErr + ' gg' : '')
          : 'Rendimento ' + Math.round(PV.pr * 100) + '% (fisso, ancora da imparare)');

        if (!bestEl) return;   // card Carichi solo con la batteria in linea
        var names = Object.keys(PV.loads).sort(function (a, b) { return PV.loads[a] - PV.loads[b]; });
        var rows = names.map(function (name) {
          var need = PV.loads[name], from = -1, to = -1, best = null;
          for (var k = 0; k < hz.length; k++) {
            var surplus = hz[k].pvW - PV.baseW;
            if (!best || surplus > best.surplus) best = { s: hz[k], surplus: surplus };
            if (surplus >= need) { if (from < 0) from = k; to = k; }
            else if (from >= 0) break;   // solo la prima finestra
          }
          var when, color;
          if (from >= 0) {
            var a = hz[from].start, b = hz[to].start + 3600000;
            when = (a <= now ? 'adesso' : 'dalle ' + hh(a)) + ' alle ' + hh(b);
            color = 'var(--accent-green)';
          } else if (best && best.surplus > 0) {
            when = 'meglio alle ' + hh(best.s.start) + ' (+' + fmtPvW(best.surplus) + ')';
            color = 'var(--accent-yellow)';
          } else {
            when = 'poco sole ' + day;
            color = 'var(--text-muted)';
          }
          return '<div class="load-best-row"><span>' + name + '</span><b style="color:' + color + ';">'
            + when + '</b></div>';
        });
        bestEl.innerHTML = '<div class="load-best-head">Ora migliore ' + day
          + (peak && peak.pvW >= 50 ? ' · FV max ~' + fmtPvW(peak.pvW) + ' alle ' + hh(peak.start) : '')
          + '</div>' + rows.join('');
        bestEl.style.display = '';
      }

      /**
       * kWh previsti per oggi e i 6 giorni dopo: GTI x kWp x rendimento di ogni
       * ora, sommati per giorno locale. Oggi e' la giornata intera: il misurato
       * delle ore passate (energia_oraria, ora in corso compresa) piu' la
       * previsione di quello che manca, cosi' si confronta con gli altri giorni.
       * Senza misure fresche (ora del server diversa da quella del browser di
       * piu' di un'ora) resta la sola previsione.
       */
      function renderPvWeek(hourly) {
        var box = document.getElementById('pv-week');
        if (!box) return;
        var h = hourly && hourly.hourly;
        var times = h && h.time, gti = h && h.global_tilted_irradiance;
        if (!times || !gti) {
          box.innerHTML = '';
          setText('pv-week-caption', 'Previsione non disponibile');
          return;
        }

        var now = new Date(), days = [], byKey = {};
        for (var k = 0; k < 7; k++) {
          var d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + k);
          days.push(byKey[d.toDateString()] = { date: d, wh: 0, done: 0, n: 0 });
        }

        var msNow = now.getTime(), hourNow = now.getHours();
        var o = window.pvHourly, measured = !!(o && o.pv && o.pv.today
          && (o.hour === hourNow || o.hour === hourNow - 1));
        if (measured) {
          for (var m = 0; m <= hourNow; m++) days[0].done += num(o.pv.today[m]) || 0;
          days[0].n = 1;
        }

        for (var i = 0; i < times.length; i++) {
          var g = num(gti[i]);
          var end = ts(times[i]), start = end - 3600000;   // media dell'ora PRECEDENTE
          var day = byKey[new Date(start).toDateString()];
          if (g === null || !day) continue;
          var frac = 1;
          if (measured && day === days[0]) {
            if (end <= msNow) continue;                    // gia' nel misurato
            if (start < msNow) frac = (end - msNow) / 3600000;
          }
          day.wh += g * PV.kwp * prAt(start) * frac;
          day.n++;
        }

        var peak = 0, total = 0, known = 0;
        days.forEach(function (x) {
          if (!x.n) return;
          var sum = x.done + x.wh;
          total += sum; known++;
          if (sum > peak) peak = sum;
        });

        box.innerHTML = days.map(function (x, idx) {
          var name = idx === 0 ? 'Oggi'
            : x.date.toLocaleDateString('it-IT', { weekday: 'short' }) + ' ' + x.date.getDate();
          var sum = x.done + x.wh;
          var val = x.n ? (sum / 1000).toFixed(1) : '—';
          var bars = '';
          if (x.n && peak > 0) {
            if (x.done > 0) {
              bars += '<div class="fc-bar" style="width:' + (x.done / peak * 100).toFixed(1) + '%"></div>';
              if (x.wh > 0) {
                bars += '<div class="fc-bar fc-bar-rest" style="width:' + (x.wh / peak * 100).toFixed(1) + '%"></div>';
              }
            } else {
              bars = '<div class="fc-bar' + (idx === 0 && measured ? ' fc-bar-rest' : '') + '" style="width:'
                + Math.max(x.wh > 0 ? 2 : 0, x.wh / peak * 100).toFixed(1) + '%"></div>';
            }
          }
          return '<div class="fc-row' + (idx === 0 ? ' fc-today' : '') + '" title="'
            + x.date.toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric', month: 'long' })
            + ': ' + val + ' kWh'
            + (idx === 0 && measured ? ' (' + (x.done / 1000).toFixed(1) + ' prodotti, ' + (x.wh / 1000).toFixed(1) + ' previsti)' : '')
            + '"><span class="fc-day">' + name + '</span>'
            + '<div class="fc-track">' + bars + '</div>'
            + '<span class="fc-val">' + val + '</span></div>';
        }).join('');
        setText('pv-week-caption', !known ? 'Previsione non disponibile'
          : (measured ? 'Oggi: ' + (days[0].done / 1000).toFixed(1) + ' prodotti + '
              + (days[0].wh / 1000).toFixed(1) + ' previsti · ' : 'kWh per giornata intera · ')
            + 'totale ' + (total / 1000).toFixed(1) + ' kWh');
      }

      /** A failed request resolves to null, so one series can still render. */
      function get(url) {
        return fetch(url, { cache: 'no-store' })
          .then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
          })
          .catch(function () { return null; });
      }

      function load() {
        // The daily strip goes first and on its own: a failure there must not
        // stop the cards below from rendering (get() already resolves to null).
        get(URL_D).then(renderDays);
        Promise.all([get(URL), get(URL_H)])
          .then(function (res) { renderSky(res[1]); renderSolar(res[1]); renderPvWeek(res[1]); render(res[0], res[1]); })
          .catch(function () { fail('Previsione non disponibile'); });
      }

      load();
      setInterval(function () { if (!document.hidden) load(); }, REFRESH_MS);
    })();
  </script>
<script src="visite.js?v=2" defer></script>
</body>
</html>
<?php
$output = ob_get_contents();
ob_end_flush();
if ($output !== false)
  file_put_contents($file_path, $output);
?>