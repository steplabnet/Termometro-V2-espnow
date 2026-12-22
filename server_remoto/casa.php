<?php
// Casa: the entry page for the house controls (thermostat, fans, smart plugs and the
// emulated meter the battery follows), linked
// from the "Casa" card at the end of fulldata.php.
//
// Same password and signed cookie as crono.php, ventole.php,
// presa.php and meter.php (crono_secret.php), so one login opens them all. This page only links:
// it reads and stores nothing.

declare(strict_types=1);

require __DIR__ . '/crono_secret.php';  // CRONO_PASS_HASH, CRONO_COOKIE_KEY

const AUTH_COOKIE = 'crono_auth';
const AUTH_DAYS   = 180;

function auth_ok(): bool {
  $c = (string)($_COOKIE[AUTH_COOKIE] ?? '');
  if (!preg_match('/^(\d+)\.([0-9a-f]{64})$/', $c, $m)) return false;
  return (int)$m[1] > time() && hash_equals(hash_hmac('sha256', $m[1], CRONO_COOKIE_KEY), $m[2]);
}

function set_auth_cookie(): void {
  $exp = (string)(time() + AUTH_DAYS * 86400);
  setcookie(AUTH_COOKIE, $exp . '.' . hash_hmac('sha256', $exp, CRONO_COOKIE_KEY), [
    'expires' => (int)$exp, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
  ]);
}

$err = '';
$authed = auth_ok();
if (!$authed && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
  if (password_verify((string)$_POST['password'], CRONO_PASS_HASH)) {
    set_auth_cookie();
    header('Location: casa.php', true, 303);
    exit;
  }
  sleep(2);
  $err = 'Password errata';
}
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="it">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Casa</title>
  <meta name="theme-color" content="#9333ea">
  <link rel="manifest" href="casa.webmanifest">
  <link rel="icon" type="image/png" sizes="192x192" href="casa-icona-192.png">
  <link rel="apple-touch-icon" href="casa-icona-180.png">
  <style>
    :root {
      --bg: #f1f5f9; --card: #fff; --text: #1e293b; --muted: #64748b; --line: #e2e8f0;
      --accent: #9333ea; --hot: #dc2626; --crono: #9333ea; --fan: #0284c7; --plug: #16a34a; --meter: #d97706;
    }
    @media (prefers-color-scheme: dark) {
      :root {
        --bg: #0f172a; --card: #1e293b; --text: #f1f5f9; --muted: #94a3b8; --line: #334155;
        --accent: #a855f7; --hot: #f87171; --crono: #a855f7; --fan: #38bdf8; --plug: #4ade80; --meter: #fbbf24;
      }
    }
    * { box-sizing: border-box; }
    body { font-family: system-ui, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 1.2rem; }
    main { max-width: 720px; margin: 0 auto; }
    header { display: flex; align-items: center; justify-content: space-between; margin: .4rem 0 1.4rem; }
    h1 { font-size: 1.4rem; margin: 0; display: flex; align-items: center; gap: .5rem; }
    h1 svg { width: 1.6rem; height: 1.6rem; color: var(--accent); }
    header a { color: var(--muted); font-size: .9rem; text-decoration: none; }

    .tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; }
    .tile {
      display: flex; flex-direction: column; gap: .5rem; padding: 1.4rem 1.3rem; min-height: 170px;
      background: var(--card); color: inherit; text-decoration: none; border-radius: 18px;
      border: 1px solid var(--line); border-top: 4px solid var(--c); box-shadow: 0 1px 3px rgba(0, 0, 0, .08);
      transition: transform .15s ease, box-shadow .15s ease;
    }
    .tile:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0, 0, 0, .12); }
    .tile:active { opacity: .85; }
    .tile svg { width: 48px; height: 48px; padding: 10px; border-radius: 14px; color: var(--c); background: color-mix(in srgb, var(--c) 14%, transparent); }
    .tile b { font-size: 1.2rem; }
    .tile span { color: var(--muted); font-size: .9rem; line-height: 1.35; }
    .crono { --c: var(--crono); }
    .fan { --c: var(--fan); }
    .plug { --c: var(--plug); }
    .meter { --c: var(--meter); }

    form { max-width: 360px; margin: 12vh auto 0; background: var(--card); border-radius: 18px; padding: 24px; box-shadow: 0 1px 3px rgba(0, 0, 0, .08); }
    form h1 { font-size: 1.15rem; margin: 0 0 16px; }
    input { width: 100%; font-size: 1.1rem; padding: 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--bg); color: var(--text); }
    button { width: 100%; margin-top: 14px; min-height: 52px; border: 0; border-radius: 14px; background: var(--accent); color: #fff; font-size: 1.05rem; font-weight: 700; }
    .err { color: var(--hot); margin: 12px 0 0; font-size: .9rem; }
    .note { color: var(--muted); font-size: .8rem; margin-top: 1.4rem; }
  </style>
</head>

<body>
  <?php if (!$authed): ?>
    <form method="post">
      <h1><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 3 2 12h3v9h6v-6h2v6h6v-9h3L12 3z" /></svg>Casa</h1>
      <input type="password" name="password" placeholder="Password" autocomplete="current-password" autofocus required>
      <button type="submit">Entra</button>
      <?php if ($err): ?><p class="err"><?= htmlspecialchars($err) ?></p><?php endif; ?>
    </form>
  <?php else: ?>
    <main>
      <header>
        <h1><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 3 2 12h3v9h6v-6h2v6h6v-9h3L12 3z" /></svg>Casa</h1>
        <a href="index.php">&larr; Meteo</a>
      </header>
      <div class="tiles">
        <a class="tile crono" href="crono.php">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M14 14.76V3.5a2.5 2.5 0 0 0-5 0v11.26a4.5 4.5 0 1 0 5 0z" />
          </svg>
          <b>Cronotermostato</b>
          <span>Riscaldamento ufficio: modo, temperatura, accensioni temporanee.</span>
        </a>
        <a class="tile fan" href="ventole.php">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M12 12c-2-3-1.5-7 1-8 2.5-1 4 2 2 4.5L12 12z" />
            <path d="M12 12c3.5.5 6 3.5 5 6-1 2.4-4.3 1.6-5-1.5L12 12z" />
            <path d="M12 12c-1.5 3.3-5.3 4.7-7 2.6-1.6-2 .6-4.6 3.7-4L12 12z" />
            <circle cx="12" cy="12" r="1.5" />
          </svg>
          <b>Ventole</b>
          <span>Bagno e ufficio: stato, tempo di accensione, accensione 10/20/30 min.</span>
        </a>
        <a class="tile plug" href="presa.php">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M9 2v6M15 2v6M6 8h12v3a6 6 0 0 1-12 0zM12 17v5" />
          </svg>
          <b>Prese</b>
          <span>Prese Shelly: consumo, energia al giorno, accensione e spegnimento.</span>
        </a>
        <a class="tile meter" href="meter.php">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M4.9 19a9 9 0 1 1 14.2 0zM12 14l4-5" />
          </svg>
          <b>Meter</b>
          <span>Shelly simulato della batteria: modo estate/inverno, soglie, consumo minimo.</span>
        </a>
      </div>
      <p class="note">I comandi passano dal Raspberry di casa: se non è in linea le pagine lo segnalano.</p>
    </main>
  <?php endif; ?>
  <script src="visite.js?v=2" defer></script>
</body>

</html>
