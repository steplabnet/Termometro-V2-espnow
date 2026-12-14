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
 *
 * Country: looked up once per page view from the IP in DB-IP's free
 * "IP to Country Lite" database (CC BY 4.0, credited on visite.php), kept
 * outside the docroot and refreshed monthly by geoip_update.sh. The IP
 * itself is still never stored.
 */

const VISITE_PAGES = [
  '/', '/index.php', '/grafico.php', '/previsioni.php', '/energia_giorni.php',
  '/rendimento_classi.php', '/crono.php', '/temp_stats.php', '/dashboard.php',
];
// Query keys kept in the stored page name (which chart / which sensor / which day).
const VISITE_KEEP_QUERY = ['var', 'd'];
const VISITE_HOST = 'cesana.steplab.net';
// When the beacon replaced the log import (shown on the stats page).
// DB-IP country database (MaxMind DB format), see geoip_update.sh.
const VISITE_GEO_DB = '/home/meteo/geo/dbip-country-lite.mmdb';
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

/** ISO country code ('IT') of an IPv4/IPv6 address, '' if unknown. */
function visite_country(string $ip): string
{
  static $geo = null;
  $bin = @inet_pton($ip);
  if ($bin === false) return '';
  try {
    $geo ??= new VisiteGeo(VISITE_GEO_DB);
    $rec = $geo->lookup($bin);
  } catch (Throwable) {
    return '';
  }
  $cc = strtoupper((string) ($rec['country']['iso_code'] ?? ''));
  return preg_match('~^[A-Z]{2}$~', $cc) ? $cc : '';
}

/** "IT" -> "🇮🇹" (two regional-indicator letters). */
function visite_flag(string $cc): string
{
  if (!preg_match('~^[A-Z]{2}$~', $cc)) return '🏳️';
  return mb_chr(0x1F1E6 + ord($cc[0]) - 65) . mb_chr(0x1F1E6 + ord($cc[1]) - 65);
}

function visite_country_name(string $cc): string
{
  if ($cc === '') return 'Sconosciuta';
  if (class_exists('Locale')) {
    $n = Locale::getDisplayRegion('-' . $cc, 'it');
    if ($n !== '' && $n !== $cc) return mb_strtoupper(mb_substr($n, 0, 1)) . mb_substr($n, 1);
  }
  return $cc;
}

/**
 * Minimal MaxMind DB reader (the format DB-IP ships), enough for one lookup
 * per request: seeks in the file, never loads it whole. Spec:
 * https://maxmind.github.io/MaxMind-DB/
 */
final class VisiteGeo
{
  private $fh;
  private int $nodes;
  private int $recBits;
  private int $treeSize;
  private int $ipVersion;
  private int $dataBase = 0;   // file offset that data pointers are relative to

  public function __construct(string $file)
  {
    $fh = @fopen($file, 'rb');
    if (!$fh) throw new RuntimeException('no geo db');
    $this->fh = $fh;
    $size = fstat($fh)['size'];
    $tail = min($size, 128 * 1024);
    fseek($fh, $size - $tail);
    $buf = fread($fh, $tail);
    $at = strrpos($buf, "\xAB\xCD\xEFMaxMind.com");
    if ($at === false) throw new RuntimeException('bad geo db');
    $this->dataBase = $size - $tail + $at + 14;
    $meta = $this->decode($this->dataBase)[0];
    $this->nodes = (int) $meta['node_count'];
    $this->recBits = (int) $meta['record_size'];
    $this->ipVersion = (int) $meta['ip_version'];
    $this->treeSize = intdiv($this->recBits * 2, 8) * $this->nodes;
    $this->dataBase = $this->treeSize + 16;
  }

  public function lookup(string $bin): ?array
  {
    $bits = strlen($bin) * 8;
    $node = 0;
    if ($bits === 32 && $this->ipVersion === 6) {   // IPv4 lives under ::/96
      for ($i = 0; $i < 96 && $node < $this->nodes; $i++) $node = $this->record($node, 0);
    }
    for ($i = 0; $i < $bits && $node < $this->nodes; $i++) {
      $node = $this->record($node, (ord($bin[$i >> 3]) >> (7 - ($i & 7))) & 1);
    }
    if ($node <= $this->nodes) return null;   // == nodes: not in the db
    $v = $this->decode($this->treeSize + $node - $this->nodes)[0];
    return is_array($v) ? $v : null;
  }

  private function record(int $node, int $right): int
  {
    $len = intdiv($this->recBits * 2, 8);
    $b = $this->read($node * $len, $len);
    return match ($this->recBits) {
      24 => $right ? $this->uint(substr($b, 3, 3)) : $this->uint(substr($b, 0, 3)),
      28 => $right ? ((ord($b[3]) & 0x0F) << 24) | $this->uint(substr($b, 4, 3))
                   : ((ord($b[3]) & 0xF0) << 20) | $this->uint(substr($b, 0, 3)),
      32 => $right ? $this->uint(substr($b, 4, 4)) : $this->uint(substr($b, 0, 4)),
      default => throw new RuntimeException('record size'),
    };
  }

  private function read(int $off, int $len): string
  {
    if ($len === 0) return '';
    fseek($this->fh, $off);
    $b = fread($this->fh, $len);
    if ($b === false || strlen($b) !== $len) throw new RuntimeException('short read');
    return $b;
  }

  private function uint(string $b): int
  {
    $n = 0;
    for ($i = 0, $l = strlen($b); $i < $l; $i++) $n = ($n << 8) | ord($b[$i]);
    return $n;
  }

  /** Value at file offset $off: [value, offset after it]. */
  private function decode(int $off): array
  {
    $ctrl = ord($this->read($off++, 1));
    $type = $ctrl >> 5;
    if ($type === 1) {   // pointer, relative to the data section
      $ss = ($ctrl >> 3) & 3; $v = $ctrl & 7;
      $p = match ($ss) {
        0 => ($v << 8) | $this->uint($this->read($off, 1)),
        1 => (($v << 16) | $this->uint($this->read($off, 2))) + 2048,
        2 => (($v << 24) | $this->uint($this->read($off, 3))) + 526336,
        3 => $this->uint($this->read($off, 4)),
      };
      return [$this->decode($this->dataBase + $p)[0], $off + $ss + 1];
    }
    if ($type === 0) $type = 7 + ord($this->read($off++, 1));
    $size = $ctrl & 0x1F;
    if ($size >= 29) {
      $n = $size - 28;
      $size = [29, 285, 65821][$n - 1] + $this->uint($this->read($off, $n));
      $off += $n;
    }
    switch ($type) {
      case 2: case 4: return [$this->read($off, $size), $off + $size];
      case 3: return [unpack('E', $this->read($off, 8))[1], $off + 8];
      case 15: return [unpack('G', $this->read($off, 4))[1], $off + 4];
      case 5: case 6: case 8: case 9: case 10: return [$this->uint($this->read($off, $size)), $off + $size];
      case 14: return [$size !== 0, $off];
      case 7:
        $m = [];
        for ($i = 0; $i < $size; $i++) {
          [$k, $off] = $this->decode($off);
          [$m[$k], $off] = $this->decode($off);
        }
        return [$m, $off];
      case 11:
        $a = [];
        for ($i = 0; $i < $size; $i++) [$a[], $off] = $this->decode($off);
        return [$a, $off];
    }
    throw new RuntimeException('geo type ' . $type);
  }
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
  if (!isset($cols['country'])) $db->query("ALTER TABLE visite ADD COLUMN country CHAR(2) NOT NULL DEFAULT ''");
}
