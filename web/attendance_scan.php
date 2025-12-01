<?php
// backend/web/attendance_scan.php
declare(strict_types=1);

require __DIR__.'/web_common.php';

// Require login; if not, bounce to login then back here with ?code=...
require_login_or_redirect();

render_header('Attendance');

// ---------- DB config (kept consistent with your other pages) ----------
$dsn    = getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=rehersal_db;charset=utf8mb4';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';

// ---------- helpers ----------
function show_card(string $kind, string $msg): void {
  $styles = [
    'ok'   => 'background:#f0fff4;border:1px solid #b7f7c2;color:#065f46',
    'warn' => 'background:#fffdf0;border:1px solid #ffec99;color:#8a6d00',
    'err'  => 'background:#fff0f0;border:1px solid #ffd1d1;color:#b00000',
  ];
  $style = $styles[$kind] ?? $styles['err'];
  echo '<div class="card" style="padding:12px;'.$style.'">'. $msg .'</div>';
}

$code = trim((string)($_GET['code'] ?? ''));
if ($code === '') {
  show_card('err','Missing check-in code.');
  render_footer(); exit;
}

try {
  $pdo = new PDO($dsn, $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);

  // ---- auto-create tables if not present (idempotent) ----
  $pdo->exec("
    CREATE TABLE IF NOT EXISTS attendance_sessions (
      id           INT AUTO_INCREMENT PRIMARY KEY,
      host_user_id INT NOT NULL,
      title        VARCHAR(255) NOT NULL,
      notes        TEXT NULL,
      token        VARCHAR(128) NOT NULL,
      expires_at   DATETIME NULL,
      created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY (token),
      KEY (host_user_id),
      KEY (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  ");
  $pdo->exec("
    CREATE TABLE IF NOT EXISTS attendance_logs (
      id         INT AUTO_INCREMENT PRIMARY KEY,
      session_id INT NOT NULL,
      user_id    INT NOT NULL,
      scanned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      user_agent VARCHAR(255) NULL,
      ip         VARCHAR(64) NULL,
      UNIQUE KEY uniq_session_user (session_id, user_id),
      KEY (session_id),
      KEY (user_id),
      CONSTRAINT fk_logs_session
        FOREIGN KEY (session_id) REFERENCES attendance_sessions(id)
        ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  ");

  // ---- load a live session by token ----
  $sel = $pdo->prepare("
    SELECT *
    FROM attendance_sessions
    WHERE token = ?
      AND (expires_at IS NULL OR expires_at > NOW())
    LIMIT 1
  ");
  $sel->execute([$code]);
  $session = $sel->fetch();

  if (!$session) {
    // clarify expired vs invalid
    $chk = $pdo->prepare("SELECT * FROM attendance_sessions WHERE token=? LIMIT 1");
    $chk->execute([$code]);
    $maybe = $chk->fetch();
    if ($maybe) {
      show_card('warn', 'This attendance QR has expired. Please ask the host to rotate it.');
    } else {
      show_card('err', 'Invalid attendance code.');
    }
    render_footer(); exit;
  }

  $sessionId = (int)$session['id'];
  $title     = (string)$session['title'];
  $expires   = (string)($session['expires_at'] ?? '');

  // ---- who am I? ----
  $me   = api_get('profile_overview.php');
  $user = (array)($me['user'] ?? $me['profile'] ?? []);
  $userId = (int)($user['id'] ?? 0);
  if ($userId <= 0) {
    show_card('err', 'Could not resolve your account. Please sign in again.');
    render_footer(); exit;
  }

  // ---- idempotent check-in ----
  $exists = $pdo->prepare("SELECT id, scanned_at FROM attendance_logs WHERE session_id=? AND user_id=? LIMIT 1");
  $exists->execute([$sessionId, $userId]);
  $row = $exists->fetch();

  if ($row) {
    echo '<div class="card" style="padding:16px">';
    echo '<div style="font-size:18px;font-weight:800;margin-bottom:6px">'.h($title).'</div>';
    show_card('ok', 'You are already checked in for this session.');
    echo '<div class="muted" style="margin-top:6px">Checked at: <b>'.h((string)$row['scanned_at']).'</b></div>';
    if ($expires) echo '<div class="muted" style="margin-top:6px">Session expires: <b>'.h($expires).'</b></div>';
    echo '</div>';
    render_footer(); exit;
  }

  // Insert a new attendance row
  $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
  $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');

  $ins = $pdo->prepare("
    INSERT INTO attendance_logs (session_id, user_id, scanned_at, user_agent, ip)
    VALUES (?, ?, NOW(), ?, ?)
  ");
  $ins->execute([$sessionId, $userId, $ua, $ip]);

  // Count (optional)
  $cnt = $pdo->prepare("SELECT COUNT(*) AS n FROM attendance_logs WHERE session_id=?");
  $cnt->execute([$sessionId]);
  $n = (int)($cnt->fetch()['n'] ?? 0);

  // Success UI
  echo '<div class="card" style="padding:16px">';
  echo '<div style="font-size:18px;font-weight:800;margin-bottom:6px">'.h($title).'</div>';
  show_card('ok', 'Checked in successfully. Enjoy the workshop!');
  if ($expires) echo '<div class="muted" style="margin-top:6px">Session expires: <b>'.h($expires).'</b></div>';
  echo '<div class="muted" style="margin-top:6px">Total attendees: <b>'. $n .'</b></div>';
  echo '</div>';

} catch (Throwable $e) {
  // Always show the real error to help you fix it now.
  // Later, you can hide details by wrapping this with WEB_DEBUG.
  $msg = $e->getMessage();
  show_card('err', 'Server error: ' . h($msg));
}

render_footer();
