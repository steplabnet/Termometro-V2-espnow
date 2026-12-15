<?php
declare(strict_types=1);

/**
 * Visite beacon endpoint (POST from visite.js). See visite_lib.php.
 *
 *   e=pv  u=<path+query> r=<document.referrer> p=<page-view id>  -> new row
 *         m=<device model, Client Hints> s=<screen WxH@dpr>      (optional)
 *   e=hb  p=<id>   heartbeat while the tab is visible               -> last_ts
 *   e=bye p=<id>   tab hidden / closed (sendBeacon)                 -> last_ts
 *
 * Always answers 204 with no body: the page never waits on it and a refused
 * request tells a prober nothing. Only same-site POSTs count (Origin or
 * Referer must be cesana), and the User-Agent goes through the same bot
 * filter the log import used.
 */

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
http_response_code(204);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') exit;

require_once __DIR__ . '/visite_lib.php';

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
if (strtolower((string) parse_url($origin, PHP_URL_HOST)) !== VISITE_HOST) exit;

$ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
if (visite_is_bot($ua)) exit;

$e = (string) ($_POST['e'] ?? '');
$pv = (string) ($_POST['p'] ?? '');
if (!preg_match('~^[a-z0-9]{12}$~', $pv)) exit;
if (visite_salt() === '') exit;   // not configured: count nothing rather than hash with ''

$db = visite_db();
if (!$db) exit;
mysqli_report(MYSQLI_REPORT_OFF);

$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$visitor = visite_visitor($ip, $ua);
$now = time();

if ($e === 'pv') {
  $page = visite_page((string) ($_POST['u'] ?? ''));
  if ($page === null) exit;
  visite_schema($db);
  $ref = visite_referrer(substr((string) ($_POST['r'] ?? ''), 0, 500));
  $dev = visite_device($ua); $brw = visite_browser($ua); $os = visite_os($ua);
  $cc = visite_country($ip);
  $model = visite_clean_model((string) ($_POST['m'] ?? ''));
  $scr = (string) ($_POST['s'] ?? '');
  if (!preg_match('~^\d{2,5}x\d{2,5}@\d{1,2}(\.\d{1,2})?$~', $scr)) $scr = '';
  $st = $db->prepare("INSERT IGNORE INTO visite (ts, visitor, page, referrer, device, browser, os, pv, last_ts, src, country, model, screen)
    VALUES (?,?,?,?,?,?,?,?,?,'js',?,?,?)");
  if ($st) {
    $st->bind_param('isssssssisss', $now, $visitor, $page, $ref, $dev, $brw, $os, $pv, $now, $cc, $model, $scr);
    $st->execute();
  }
} elseif ($e === 'hb' || $e === 'bye') {
  // Only the visitor that opened the row can extend it, and never past 4 h
  // (a tab left open on a wall display would otherwise read as one long visit).
  $st = $db->prepare('UPDATE visite SET last_ts = ? WHERE pv = ? AND visitor = ? AND ? - ts < 14400');
  if ($st) {
    $st->bind_param('issi', $now, $pv, $visitor, $now);
    $st->execute();
  }
}
