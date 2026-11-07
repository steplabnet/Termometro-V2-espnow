<?php
// ── Telegram chats: who writes to each bot, and who may use it ──────────────
// The bot pollers (alarm_watcher.py, crono_watcher.py, timbratura_bot.py)
// record every chat that writes to them in seen.db through bot_access.py.
// This page shows those chats per bot and writes the decisions to acl.json,
// which the pollers re-read on their next message. See bot_access.py for why
// the two files are separate and outside the web root.
define('SEEN_DB',   '/var/lib/bot_access/seen.db');
define('ACL_PATH',  '/var/lib/bot_access/acl.json');
define('ALARMS_DB', '/var/www/html/alarms.db');

function load_acl() {
  $raw = @file_get_contents(ACL_PATH);
  $acl = $raw === false ? [] : json_decode($raw, true);
  return is_array($acl) ? $acl : [];
}

// Written in place under a lock: www-data owns acl.json but not its folder,
// so it can't write a temp file and rename it.
function update_acl($botId, $chatId, $status) {
  $fh = @fopen(ACL_PATH, 'c+');
  if (!$fh) throw new RuntimeException('impossibile aprire ' . ACL_PATH . ' (deve essere scrivibile da www-data)');
  try {
    flock($fh, LOCK_EX);
    $acl = json_decode(stream_get_contents($fh), true);
    if (!is_array($acl)) $acl = [];
    if ($status === 'default') {
      unset($acl[$botId][$chatId]);
      if (empty($acl[$botId])) unset($acl[$botId]);
    } else {
      $acl[$botId][$chatId] = $status;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode((object)$acl, JSON_PRETTY_PRINT));
    fflush($fh);
    flock($fh, LOCK_UN);
  } finally {
    fclose($fh);
  }
}

// ── POST: set a chat's status, then redirect (no resubmit on reload) ────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // A page on another site must not be able to authorize a chat through the browser
  $origin = $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '';
  $sameSite = $origin !== '' && parse_url($origin, PHP_URL_HOST) === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
  $botId  = $_POST['bot_id']  ?? '';
  $chatId = $_POST['chat_id'] ?? '';
  $status = $_POST['status']  ?? '';
  $flash = '';
  if (!$sameSite) {
    $flash = 'err|Richiesta rifiutata: origine non valida.';
  } elseif (!preg_match('/^\d+$/', $botId) || !preg_match('/^-?\d+$/', $chatId)
            || !in_array($status, ['allowed', 'blocked', 'default'], true)) {
    $flash = 'err|Richiesta non valida.';
  } else {
    try {
      update_acl($botId, $chatId, $status);
      $labels = ['allowed' => 'autorizzata', 'blocked' => 'bloccata', 'default' => 'riportata al predefinito'];
      $flash = "ok|Chat $chatId {$labels[$status]}.";
    } catch (Throwable $e) {
      $flash = 'err|Errore: ' . $e->getMessage();
    }
  }
  header('Location: telegram_chats.php?msg=' . urlencode($flash) . '#bot-' . urlencode($botId), true, 303);
  exit;
}

// ── Load ────────────────────────────────────────────────────────────────────
$error = '';
$bots = [];
$chats = [];
try {
  if (!file_exists(SEEN_DB)) throw new RuntimeException('nessun dato ancora: ' . SEEN_DB . ' viene creato dai bot al primo avvio');
  $db = new SQLite3(SEEN_DB, SQLITE3_OPEN_READONLY);
  $db->busyTimeout(2000);
  $res = $db->query('SELECT bot_id, username, service, default_chats, started_at FROM bots ORDER BY service, username');
  while ($b = $res->fetchArray(SQLITE3_ASSOC)) {
    $b['defaults'] = json_decode($b['default_chats'] ?? '[]', true) ?: [];
    $bots[$b['bot_id']] = $b;
  }
  $res = $db->query('SELECT * FROM chats ORDER BY last_seen DESC');
  while ($c = $res->fetchArray(SQLITE3_ASSOC)) $chats[$c['bot_id']][(string)$c['chat_id']] = $c;
  $db->close();
} catch (Throwable $e) {
  $error = 'Lettura chat non riuscita: ' . $e->getMessage();
}
$acl = load_acl();

// Bots configured in bots.php that no poller has registered: they only send
// (alarm rules), so no chat can reach them
$sendOnly = [];
try {
  $adb = new SQLite3(ALARMS_DB, SQLITE3_OPEN_READONLY);
  $res = $adb->query('SELECT name, token FROM bots ORDER BY name');
  while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
    $id = explode(':', $r['token'])[0];
    if ($id !== '' && !isset($bots[$id])) $sendOnly[] = $r['name'];
  }
  $adb->close();
} catch (Throwable $e) {
  // alarms.db missing: nothing to list
}

function fmt_time($ts) {
  if (!$ts) return '—';
  return date(date('Y-m-d', $ts) === date('Y-m-d') ? 'H:i' : 'd/m/Y H:i', $ts);
}

function status_of($acl, $botId, $chatId, $defaults) {
  $s = $acl[$botId][$chatId] ?? null;
  if ($s === 'allowed') return ['allowed', 'Autorizzata'];
  if ($s === 'blocked') return ['blocked', 'Bloccata'];
  return in_array((int)$chatId, array_map('intval', $defaults), true)
    ? ['default', 'Autorizzata (predefinita)']
    : ['pending', 'In attesa'];
}

[$flashType, $flashText] = array_pad(explode('|', $_GET['msg'] ?? '', 2), 2, '');
$serviceNames = [
  'meteo-alarms'   => 'Stazione meteo (allarmi e comandi)',
  'meteo-crono'    => 'Cronotermostato ufficio',
  'timbratura-bot' => 'Timbratura EngiDash',
];
?>
<!DOCTYPE html>
<html lang="it">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Stazione Meteo — Chat Telegram</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: system-ui, sans-serif; background: #f1f5f9; color: #1e293b; min-height: 100vh; padding: 1.5rem; }
    header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.5rem; gap: 1rem; flex-wrap: wrap; }
    header h1 { font-size: 1.4rem; font-weight: 600; letter-spacing: .02em; }
    header h1 svg { width: 1.5rem; height: 1.5rem; vertical-align: -.25rem; margin-right: .4rem; color: #0284c7; }
    .back-link { font-size: .85rem; color: #0284c7; text-decoration: none; }
    .back-link:hover { text-decoration: underline; }
    .panel { background: #fff; border-radius: .75rem; padding: 1.25rem 1.5rem; box-shadow: 0 1px 3px rgba(0,0,0,.08); margin-bottom: 1rem; }
    .panel h2 { font-size: 1rem; font-weight: 600; margin-bottom: .2rem; }
    .panel .sub { font-size: .8rem; color: #64748b; margin-bottom: .9rem; }
    table { width: 100%; border-collapse: collapse; font-size: .85rem; }
    th { text-align: left; font-size: .72rem; color: #64748b; text-transform: uppercase; letter-spacing: .05em; padding: .4rem .5rem; border-bottom: 1px solid #e2e8f0; }
    td { padding: .55rem .5rem; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
    tr:last-child td { border-bottom: none; }
    .who { font-weight: 600; }
    .meta { font-size: .75rem; color: #64748b; }
    .last { max-width: 22rem; overflow-wrap: anywhere; }
    code { font-size: .78rem; background: #f1f5f9; padding: .05rem .3rem; border-radius: .25rem; }
    .badge { display: inline-block; font-size: .72rem; font-weight: 600; padding: .15rem .5rem; border-radius: 999px; white-space: nowrap; }
    .badge.allowed, .badge.default { background: #dcfce7; color: #16a34a; }
    .badge.blocked { background: #fee2e2; color: #dc2626; }
    .badge.pending { background: #fef9c3; color: #a16207; }
    .actions { display: flex; gap: .35rem; flex-wrap: wrap; }
    .actions form { display: inline; }
    .actions button { border-radius: .35rem; padding: .3rem .65rem; font-size: .78rem; font-weight: 600; cursor: pointer; font-family: inherit; background: #fff; }
    .btn-allow { color: #16a34a; border: 1px solid #bbf7d0; }
    .btn-allow:hover { background: #f0fdf4; }
    .btn-block { color: #dc2626; border: 1px solid #fecaca; }
    .btn-block:hover { background: #fef2f2; }
    .btn-reset { color: #475569; border: 1px solid #cbd5e1; }
    .btn-reset:hover { background: #f8fafc; }
    .msg { border-radius: .5rem; padding: .65rem 1rem; margin-bottom: 1rem; font-size: .85rem; }
    .msg.ok  { background: #dcfce7; color: #16a34a; }
    .msg.err { background: #fee2e2; color: #dc2626; }
    .empty { padding: 1rem; color: #94a3b8; text-align: center; font-style: italic; border: 1px dashed #cbd5e1; border-radius: .5rem; }
    .help { font-size: .78rem; color: #64748b; line-height: 1.5; }
    @media (max-width: 700px) { .hide-sm { display: none; } }
  </style>
</head>
<body>
  <header>
    <h1>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
        stroke-linejoin="round" aria-hidden="true">
        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
      </svg>
      Chat Telegram
    </h1>
    <div style="display:flex;gap:1rem;align-items:center">
      <a class="back-link" href="telegram_chats.php">↻ Aggiorna</a>
      <a class="back-link" href="bots.php">Bot Telegram</a>
      <a class="back-link" href="index.php">Dashboard</a>
    </div>
  </header>

  <?php if ($flashText): ?>
    <div class="msg <?= $flashType === 'ok' ? 'ok' : 'err' ?>"><?= htmlspecialchars($flashText) ?></div>
  <?php endif; ?>
  <?php if ($error): ?>
    <div class="msg err"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <?php foreach ($bots as $botId => $bot):
    // Chats that wrote in, plus default chats that never did (so they can be blocked too)
    $rows = $chats[$botId] ?? [];
    foreach ($bot['defaults'] as $d) {
      if (!isset($rows[(string)$d])) $rows[(string)$d] = ['chat_id' => $d, 'never' => true];
    }
    foreach (array_keys($acl[$botId] ?? []) as $d) {
      if (!isset($rows[(string)$d])) $rows[(string)$d] = ['chat_id' => $d, 'never' => true];
    }
  ?>
    <div class="panel" id="bot-<?= htmlspecialchars($botId) ?>">
      <h2><?= htmlspecialchars($serviceNames[$bot['service']] ?? $bot['service']) ?></h2>
      <div class="sub">
        <?= $bot['username'] ? '@' . htmlspecialchars($bot['username']) : 'bot ' . htmlspecialchars($botId) ?>
        · servizio <code><?= htmlspecialchars($bot['service']) ?></code>
        · avviato <?= fmt_time($bot['started_at']) ?>
      </div>
      <?php if (!$rows): ?>
        <div class="empty">Nessuna chat ha ancora scritto a questo bot.</div>
      <?php else: ?>
        <table>
          <thead><tr>
            <th>Chat</th><th class="hide-sm">Ultimo messaggio</th><th>Stato</th><th>Azioni</th>
          </tr></thead>
          <tbody>
          <?php foreach ($rows as $chatId => $c):
            [$st, $stLabel] = status_of($acl, $botId, (string)$chatId, $bot['defaults']); ?>
            <tr>
              <td>
                <div class="who"><?= htmlspecialchars(($c['title'] ?? '') ?: (!empty($c['never']) ? 'Chat predefinita' : 'Senza nome')) ?></div>
                <div class="meta">
                  <?= !empty($c['username']) ? '@' . htmlspecialchars($c['username']) . ' · ' : '' ?>
                  <?= htmlspecialchars($c['chat_type'] ?? '') ?> <code><?= htmlspecialchars((string)$chatId) ?></code>
                </div>
              </td>
              <td class="last hide-sm">
                <?php if (!empty($c['never'])): ?>
                  <span class="meta">non ha ancora scritto</span>
                <?php else: ?>
                  <?= htmlspecialchars($c['last_text'] ?? '') ?>
                  <div class="meta"><?= fmt_time($c['last_seen']) ?> · <?= (int)$c['messages'] ?> messaggi · dal <?= fmt_time($c['first_seen']) ?></div>
                <?php endif; ?>
              </td>
              <td><span class="badge <?= $st ?>"><?= $stLabel ?></span></td>
              <td>
                <div class="actions">
                  <?php foreach ([['allowed', 'Autorizza', 'btn-allow'], ['blocked', 'Blocca', 'btn-block'], ['default', 'Ripristina', 'btn-reset']] as [$value, $label, $cls]):
                    // Only offer actions that change something
                    if ($value === 'allowed' && in_array($st, ['allowed', 'default'], true)) continue;
                    if ($value === 'blocked' && $st === 'blocked') continue;
                    if ($value === 'default' && !isset($acl[$botId][(string)$chatId])) continue; ?>
                    <form method="post">
                      <input type="hidden" name="bot_id" value="<?= htmlspecialchars($botId) ?>">
                      <input type="hidden" name="chat_id" value="<?= htmlspecialchars((string)$chatId) ?>">
                      <input type="hidden" name="status" value="<?= $value ?>">
                      <button type="submit" class="<?= $cls ?>"><?= $label ?></button>
                    </form>
                  <?php endforeach; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <?php if (!$bots && !$error): ?>
    <div class="panel"><div class="empty">Nessun bot registrato: i bot compaiono qui dopo il riavvio del loro servizio.</div></div>
  <?php endif; ?>

  <div class="panel help">
    Ogni bot risponde solo alle chat <strong>autorizzate</strong>. Le chat che scrivono senza esserlo
    restano <strong>in attesa</strong>: il bot le ignora finché non le autorizzi qui.
    <em>Predefinita</em> = autorizzata dalla configurazione del servizio; puoi bloccarla comunque,
    e <em>Ripristina</em> torna a quel comportamento. Le modifiche valgono dal messaggio successivo, senza riavvii.
    Bloccare una chat ferma solo i comandi in arrivo: gli avvisi automatici (allarmi, caldaia) continuano a partire.
    <?php if ($sendOnly): ?>
      <br>Bot solo invio, senza chat in arrivo: <?= htmlspecialchars(implode(', ', $sendOnly)) ?>.
    <?php endif; ?>
  </div>
</body>
</html>
