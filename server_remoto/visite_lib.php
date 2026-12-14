<?php
declare(strict_types=1);

/**
 * Visite: shared pieces for visite_beacon.php (writes) and visite.php (reads).
 *
 * Page views come from a beacon (visite.js) that only a browser running the
 * page sends, like steplab.net's _common/live.js: bots that fetch HTML and
 * leave never count. "pv" when the page first becomes visible, "hb" every
 * 30 s while visible, "bye" when hidden or closed; last_ts - ts is the time on
 * the page. A visitor is a 16-hex hash of salt + IP + User-Agent: no cookie,
 * no IP stored. The salt lives in visite_secret.php (denied by the vhost's
 * *_secret.php rule).
 *
 * Rows with src='log' were imported once from the Apache log (2026-11-30 ..
 * 2026-12-14) before the beacon existed; bot=1 marks those whose browser never
 * ran the page's script.
 */

const VISITE_PAGES = [
  '/', '/index.php', '/grafico.php', '/previsioni.php', '/energia_giorni.php',
  '/rendimento_classi.php', '/crono.php', '/temp_stats.php', '/dashboard.php',
];
// Query keys kept in the stored page name (which chart / which sensor / which day).
const VISITE_KEEP_QUERY = ['var', 'd'];
const VISITE_HOST = 'cesana.steplab.net';
// When the beacon replaced the log import (shown on the stats page).
const VISITE_JS_SINCE = 1797289200;   // 2026-12-15 00:00 Europe/Rome

const VISITE_BOT_RE = '~bot|crawl|spider|slurp|curl|wget|python|go-http|java/|httpclient|okhttp|axios|node-fetch'
  . '|headless|externalagent|read-aloud|facebookexternal|preview|scan|nx-zdhub|lighthouse|monitor|uptime'
  . '|feedfetcher|validator|ahrefs|semrush|mj12|dataforseo|petal|yandex|baidu|bytespider|gptbot|perplexity'
  . '|censys|inspect|zgrab|masscan|expanse|nmap|nuclei|netcraft|survey|windows nt 5\.|windows; u;~i';

function visite_db(): ?mysqli
{
  global $link;
  if (!isset($link)) require_once __DIR__ . '/connessione.php';
  return ($link ?? null) instanceof mysqli ? $link : null;
}

function visite_salt(): string
{
  static $salt = null;
  if ($salt === null) {
    $f = __DIR__ . '/visite_secret.php';
    $salt = is_file($f) ? (string) (require $f) : '';
  }
  return $salt;
}

function visite_visitor(string $ip, string $ua): string
{
  return substr(hash('sha256', visite_salt() . '|' . $ip . '|' . $ua), 0, 16);
}

/** Scanners love fake ancient browsers: nobody browses on Chrome/Firefox < 80. */
function visite_is_bot(string $ua): bool
{
  if ($ua === '' || !str_starts_with($ua, 'Mozilla/') || preg_match(VISITE_BOT_RE, $ua)) return true;
  if (preg_match('~(?:Chrome|CriOS|Firefox|FxiOS)/(\d+)~', $ua, $m)) return (int) $m[1] < 80;
  if (preg_match('~rv:(\d+)\.\d+\) Gecko/~', $ua, $m)) return (int) $m[1] < 80;
  return false;
}

function visite_device(string $ua): string
{
  if (preg_match('~iPad|Tablet~i', $ua) || (str_contains($ua, 'Android') && !str_contains($ua, 'Mobile'))) return 'tablet';
  if (preg_match('~Mobi|iPhone|Android~i', $ua)) return 'mobile';
  return 'desktop';
}

function visite_browser(string $ua): string
{
  foreach ([
    'Edg' => 'Edge', 'OPR' => 'Opera', 'SamsungBrowser' => 'Samsung', 'Firefox' => 'Firefox',
    'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari',
  ] as $k => $name) {
    if (str_contains($ua, $k)) return $name;
  }
  return 'Altro';
}

function visite_os(string $ua): string
{
  if (preg_match('~iPhone|iPad|iPod~', $ua)) return 'iOS';
  if (str_contains($ua, 'Android')) return 'Android';
  if (str_contains($ua, 'Windows')) return 'Windows';
  if (str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh')) return 'macOS';
  if (str_contains($ua, 'Linux')) return 'Linux';
  return 'Altro';
}

/** "/grafico.php?var=temperatura&x=1" -> "/grafico.php?var=temperatura"; null if not a page we count. */
function visite_page(string $target): ?string
{
  $path = parse_url($target, PHP_URL_PATH) ?: '/';
  if (!in_array($path, VISITE_PAGES, true)) return null;
  parse_str((string) parse_url($target, PHP_URL_QUERY), $q);
  if (isset($q['api'])) return null;
  if ($path === '/') $path = '/index.php';
  $keep = array_intersect_key($q, array_flip(VISITE_KEEP_QUERY));
  $keep = array_filter($keep, static fn($v) => is_string($v) && preg_match('~^[\w.-]{1,40}$~', $v));
  return $path . ($keep ? '?' . http_build_query($keep) : '');
}

/** Referrer as stored: '' direct, a page path if internal, else the host. */
function visite_referrer(string $ref): string
{
  if ($ref === '' || $ref === '-') return '';
  $host = strtolower((string) parse_url($ref, PHP_URL_HOST));
  if ($host === '') return '';
  if ($host === VISITE_HOST) {
    $q = parse_url($ref, PHP_URL_QUERY);
    return visite_page((string) (parse_url($ref, PHP_URL_PATH) ?? '/') . ($q ? "?$q" : '')) ?? '/';
  }
  return substr(preg_replace('~^www\.~', '', $host), 0, 100);
}

/** Columns added for the beacon; idempotent, cheap (SHOW COLUMNS). */
function visite_schema(mysqli $db): void
{
  $db->query("CREATE TABLE IF NOT EXISTS visite (
    id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ts       INT UNSIGNED NOT NULL,
    visitor  CHAR(16) NOT NULL,
    page     VARCHAR(80) NOT NULL,
    referrer VARCHAR(100) NOT NULL DEFAULT '',
    device   VARCHAR(8) NOT NULL,
    browser  VARCHAR(12) NOT NULL,
    os       VARCHAR(10) NOT NULL,
    UNIQUE KEY uniq (ts, visitor, page),
    KEY k_ts (ts),
    KEY k_visitor (visitor)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $cols = [];
  if ($r = $db->query('SHOW COLUMNS FROM visite')) while ($c = $r->fetch_row()) $cols[$c[0]] = 1;
  if (!isset($cols['pv'])) $db->query("ALTER TABLE visite ADD COLUMN pv CHAR(12) NULL, ADD UNIQUE KEY k_pv (pv)");
  if (!isset($cols['last_ts'])) $db->query("ALTER TABLE visite ADD COLUMN last_ts INT UNSIGNED NOT NULL DEFAULT 0, ADD KEY k_last (last_ts)");
  if (!isset($cols['src'])) $db->query("ALTER TABLE visite ADD COLUMN src VARCHAR(3) NOT NULL DEFAULT 'log'");
  if (!isset($cols['bot'])) $db->query("ALTER TABLE visite ADD COLUMN bot TINYINT NOT NULL DEFAULT 0");
}
