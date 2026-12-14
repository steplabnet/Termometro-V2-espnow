<?php
declare(strict_types=1);

/**
 * Visite: page views of cesana.steplab.net, from Apache's access log.
 *
 * Runs from cron as root (the logs are root:adm 0640), every 10 minutes:
 *   /etc/cron.d/meteo-visite -> /usr/bin/php /usr/local/lib/meteo/visite_collect.php
 * It lives OUTSIDE the docroot and includes nothing from it: a root job that
 * loaded a file the web user can write would hand root to that user. The DB
 * login and the hash salt come from /etc/meteo-visite.conf (root, 0600):
 *   host=localhost  user=...  pass=...  db=...  salt=<random hex>
 *
 * Only real page opens are kept: GET, 200/304, a page in PAGES, a browser
 * User-Agent (bots, the ESP thermostats, the Raspberry, curl and the uptime
 * monitor with no UA are dropped), and none of the pages' own API polling
 * (crono.php?api=...). No IP address is stored: a visitor is a 16-hex hash of
 * salt + IP + User-Agent, enough to count people, not to identify them.
 *
 * Idempotent: rows have a UNIQUE key, inserts are INSERT IGNORE, so re-reading
 * a log (first run reads all 14 rotated files, later runs the current one and
 * the one just rotated) never double-counts. Rows older than KEEP_DAYS go.
 *
 *   php visite_collect.php          normal run
 *   php visite_collect.php --all    re-read every rotated log (first run does this)
 *   php visite_collect.php --dry    read every log, write nothing, print a summary
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const CONF = '/etc/meteo-visite.conf';
const LOG_GLOB = '/var/log/apache2/cesana_access.log*';
const STATE = '/var/lib/meteo-visite/state.json';
const KEEP_DAYS = 400;

// Pages people open. Anything else (endpoints, assets, probes) is ignored.
const PAGES = [
  '/', '/index.php', '/grafico.php', '/previsioni.php', '/energia_giorni.php',
  '/rendimento_classi.php', '/crono.php', '/temp_stats.php', '/dashboard.php',
];
// Query keys kept in the stored page name (which chart / which sensor).
const KEEP_QUERY = ['var', 'd'];

const BOT_RE = '~bot|crawl|spider|slurp|curl|wget|python|go-http|java/|httpclient|okhttp|axios|node-fetch'
  . '|headless|externalagent|read-aloud|facebookexternal|preview|scan|nx-zdhub|lighthouse|monitor|uptime'
  . '|feedfetcher|validator|ahrefs|semrush|mj12|dataforseo|petal|yandex|baidu|bytespider|gptbot|perplexity'
  . '|censys|inspect|zgrab|masscan|expanse|nmap|nuclei|netcraft|survey|windows nt 5\.|windows; u;~i';

/** Scanners love fake ancient browsers: nobody really browses on Chrome or
 *  Firefox older than 2020 (v80), so those are dropped as bots too. */
function ancient(string $ua): bool
{
  if (preg_match('~(?:Chrome|CriOS|Firefox|FxiOS)/(\d+)~', $ua, $m)) return (int) $m[1] < 80;
  if (preg_match('~rv:(\d+)\.\d+\) Gecko/~', $ua, $m)) return (int) $m[1] < 80;
  return false;
}

function conf(): array
{
  $c = [];
  foreach (@file(CONF, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if ($line[0] === '#' || !str_contains($line, '=')) continue;
    [$k, $v] = explode('=', $line, 2);
    $c[trim($k)] = trim($v);
  }
  foreach (['host', 'user', 'pass', 'db', 'salt'] as $k) {
    if (!isset($c[$k]) || $c[$k] === '') { fwrite(STDERR, "missing $k in " . CONF . "\n"); exit(1); }
  }
  return $c;
}

function device(string $ua): string
{
  if (preg_match('~iPad|Tablet|Tab(?!le)~i', $ua) || (str_contains($ua, 'Android') && !str_contains($ua, 'Mobile'))) return 'tablet';
  if (preg_match('~Mobi|iPhone|Android~i', $ua)) return 'mobile';
  return 'desktop';
}

function browser(string $ua): string
{
  foreach ([
    'Edg' => 'Edge', 'OPR' => 'Opera', 'SamsungBrowser' => 'Samsung', 'Firefox' => 'Firefox',
    'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari',
  ] as $k => $name) {
    if (str_contains($ua, $k)) return $name;
  }
  return 'Altro';
}

function os(string $ua): string
{
  if (preg_match('~iPhone|iPad|iPod~', $ua)) return 'iOS';
  if (str_contains($ua, 'Android')) return 'Android';
  if (str_contains($ua, 'Windows')) return 'Windows';
  if (str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh')) return 'macOS';
  if (str_contains($ua, 'Linux')) return 'Linux';
  return 'Altro';
}

/** "/grafico.php?var=temperatura&x=1" -> "/grafico.php?var=temperatura"; null if not a page view. */
function page(string $target): ?string
{
  $path = parse_url($target, PHP_URL_PATH) ?: '/';
  if (!in_array($path, PAGES, true)) return null;
  parse_str((string) parse_url($target, PHP_URL_QUERY), $q);
  if (isset($q['api'])) return null;                       // the page's own polling
  if ($path === '/') $path = '/index.php';
  if ($path === '/index.php' && $q) return null;           // index takes no query: scanners do
  $keep = array_intersect_key($q, array_flip(KEEP_QUERY));
  $keep = array_filter($keep, static fn($v) => is_string($v) && preg_match('~^[\w.-]{1,40}$~', $v));
  return $path . ($keep ? '?' . http_build_query($keep) : '');
}

/** Referrer as stored: '' direct, a page path if internal, else the host. */
function referrer(string $ref): string
{
  if ($ref === '' || $ref === '-') return '';
  $host = strtolower((string) parse_url($ref, PHP_URL_HOST));
  if ($host === '') return '';
  if ($host === 'cesana.steplab.net') {
    $p = page((string) (parse_url($ref, PHP_URL_PATH) ?? '/') . (($q = parse_url($ref, PHP_URL_QUERY)) ? "?$q" : ''));
    return $p ?? '/';
  }
  return substr(preg_replace('~^www\.~', '', $host), 0, 100);
}

$dry = in_array('--dry', $argv, true);
$c = $dry ? ['salt' => 'dry-run'] : conf();
$all = $dry || in_array('--all', $argv, true) || !is_file(STATE);
$sum = ['pages' => [], 'ua' => [], 'visitors' => [], 'dev' => [], 'ref' => []];

if (!$dry) {
$db = new mysqli($c['host'], $c['user'], $c['pass'], $c['db']);
$db->set_charset('utf8mb4');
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
$ins = $db->prepare('INSERT IGNORE INTO visite (ts, visitor, page, referrer, device, browser, os) VALUES (?,?,?,?,?,?,?)');
}

$files = glob(LOG_GLOB) ?: [];
if (!$all) $files = array_values(array_filter($files, static fn($f) => preg_match('~\.log(\.1)?$~', $f)));

$re = '~^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+) [^"]*" (\d{3}) \S+ "([^"]*)" "([^"]*)"~';
$read = $kept = $added = 0;

foreach ($files as $f) {
  $h = str_ends_with($f, '.gz') ? gzopen($f, 'r') : fopen($f, 'r');
  if (!$h) continue;
  if (!$dry) $db->begin_transaction();
  while (($line = str_ends_with($f, '.gz') ? gzgets($h) : fgets($h)) !== false) {
    $read++;
    if (!preg_match($re, $line, $m)) continue;
    [, $ip, $time, $method, $target, $status, $ref, $ua] = $m;
    if ($method !== 'GET' || ($status !== '200' && $status !== '304')) continue;
    if ($ua === '' || $ua === '-' || !str_starts_with($ua, 'Mozilla/') || preg_match(BOT_RE, $ua) || ancient($ua)) continue;
    $pg = page($target);
    if ($pg === null) continue;
    $dt = DateTime::createFromFormat('d/M/Y:H:i:s O', $time);
    if (!$dt) continue;
    $ts = $dt->getTimestamp();
    $visitor = substr(hash('sha256', $c['salt'] . '|' . $ip . '|' . $ua), 0, 16);
    $r = referrer($ref);
    $d = device($ua); $b = browser($ua); $o = os($ua);
    $kept++;
    if ($dry) {
      $sum['pages'][$pg] = ($sum['pages'][$pg] ?? 0) + 1;
      $sum['ua'][substr($ua, 0, 70)] = ($sum['ua'][substr($ua, 0, 70)] ?? 0) + 1;
      $sum['visitors'][$visitor] = 1;
      $sum['dev'][$d] = ($sum['dev'][$d] ?? 0) + 1;
      $sum['ref'][$r] = ($sum['ref'][$r] ?? 0) + 1;
      continue;
    }
    $ins->bind_param('issssss', $ts, $visitor, $pg, $r, $d, $b, $o);
    $ins->execute();
    $added += $ins->affected_rows > 0 ? 1 : 0;
  }
  if (!$dry) $db->commit();
  str_ends_with($f, '.gz') ? gzclose($h) : fclose($h);
}

if ($dry) {
  echo "files=" . count($files) . " lines=$read views=$kept visitors=" . count($sum['visitors']) . "
";
  foreach (['pages', 'ua', 'dev', 'ref'] as $k) {
    arsort($sum[$k]);
    echo "--- $k
";
    foreach (array_slice($sum[$k], 0, 15, true) as $x => $n) echo str_pad((string) $n, 7, ' ', STR_PAD_LEFT) . "  $x
";
  }
  exit;
}

$db->query('DELETE FROM visite WHERE ts < ' . (time() - KEEP_DAYS * 86400));

@mkdir(dirname(STATE), 0700, true);
file_put_contents(STATE, json_encode([
  'last_run' => time(), 'files' => count($files), 'lines' => $read, 'views' => $kept, 'new' => $added,
]));
echo date('c') . " files=" . count($files) . " lines=$read views=$kept new=$added\n";
