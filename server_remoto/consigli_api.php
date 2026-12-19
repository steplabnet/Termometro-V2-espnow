<?php
declare(strict_types=1);

/**
 * consigli_api.php — the appliance advice, exactly as the Raspberry Pi sent it.
 *
 * Nothing is worked out here: consigli.py on the Pi publishes the finished
 * advice on casa/consigli and mqtt_ingest.py POSTs it here, with the same
 * secret as ingest.php.
 *
 *   POST  stores the message (X-Ingest-Token)
 *   GET   returns {"ora": <server time>, "consigli": <message or null>}
 *
 * The file is in RAM: after a reboot the bridge gets the retained message again.
 */

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const CONSIGLI_FILE = '/dev/shm/thermo_data/consigli.json';

function out(array $data, int $code = 200): never
{
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $atteso = require __DIR__ . '/ingest_secret.php';
  if (!is_string($atteso) || $atteso === '' || !hash_equals($atteso, (string) ($_SERVER['HTTP_X_INGEST_TOKEN'] ?? ''))) {
    out(['ok' => false, 'error' => 'bad token'], 403);
  }
  $raw = (string) file_get_contents('php://input', false, null, 0, 200000);
  $m = json_decode($raw, true);
  if (!is_array($m) || !is_int($m['ts'] ?? null) || !is_array($m['adesso'] ?? null)) {
    out(['ok' => false, 'error' => 'not an advice message'], 400);
  }
  // Written aside and renamed, so a reader never sees half a file.
  $tmp = CONSIGLI_FILE . '.' . getmypid();
  if (!is_dir(dirname(CONSIGLI_FILE))) {
    @mkdir(dirname(CONSIGLI_FILE), 0775, true);
  }
  if (@file_put_contents($tmp, $raw) !== strlen($raw) || !@rename($tmp, CONSIGLI_FILE)) {
    @unlink($tmp);
    out(['ok' => false, 'error' => 'store failed'], 500);
  }
  out(['ok' => true]);
}

$m = json_decode((string) @file_get_contents(CONSIGLI_FILE), true);
out(['ora' => time(), 'consigli' => is_array($m) ? $m : null]);
