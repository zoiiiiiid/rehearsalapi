<?php
/* =============================================================================
 * File: backend/web/attendance.php
 * Purpose: Mentor creates manual attendance session + QR (scannable)
 * Additions: PRG for create/rotate; explicit status=active; polling endpoint
 * ============================================================================= */
declare(strict_types=1);

require __DIR__.'/web_common.php';
require_web_auth();

/* ---- DB ---- */
$dsn    = getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=rehersal_db;charset=utf8mb4';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';

$me = api_get('profile_overview.php');
$meId = (int)($me['user']['id'] ?? $me['profile']['id'] ?? 0);
if ($meId <= 0) { render_header('Attendance'); echo '<div class="card" style="padding:14px">Auth required.</div>'; render_footer(); exit; }

/* ---- Helpers ---- */
function b64token(int $bytes=16): string {
  return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}
function column_exists(PDO $pdo, string $table, string $column): bool {
  try { $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?"); $stmt->execute([$column]); return (bool)$stmt->fetch(); }
  catch (Throwable $e) { return false; }
}
/** Build CSV and write to backend/web/exports; returns ['path'=>..., 'url'=>...] */
function build_attendance_csv(PDO $pdo, array $session): array {
  $sid = (int)$session['id'];
  $rows = $pdo->prepare("SELECT user_id, scanned_at FROM attendance_logs WHERE session_id=? ORDER BY scanned_at");
  $rows->execute([$sid]);

  $dirFs = __DIR__ . '/exports';
  if (!is_dir($dirFs)) @mkdir($dirFs, 0775, true);

  $stamp = date('Ymd_His');
  $fileName = "attendance_{$sid}_{$stamp}.csv";
  $pathFs   = $dirFs . '/' . $fileName;
  $pathUrl  = rtrim(WEB_BASE, '/') . '/exports/' . rawurlencode($fileName);

  $fp = fopen($pathFs, 'w');
  if ($fp === false) throw new RuntimeException('Cannot write CSV');

  fputcsv($fp, ['session_id','title','host_user_id','expires_at']);
  fputcsv($fp, [$sid, (string)$session['title'], (int)$session['host_user_id'], (string)$session['expires_at']]);
  fputcsv($fp, []);
  fputcsv($fp, ['user_id','scanned_at']);
  while ($r = $rows->fetch(PDO::FETCH_ASSOC)) {
    fputcsv($fp, [(string)$r['user_id'], (string)$r['scanned_at']]);
  }
  fclose($fp);

  return ['path' => $pathFs, 'url' => $pathUrl];
}

/* ---- PDO ---- */
$pdo = new PDO($dsn, $dbUser, $dbPass, [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

/* ============================================================================
 * POLLING: /attendance.php?poll=1&id=123
 * Returns JSON with current attendees + state, only for the owner (host)
 * ==========================================================================*/
if (isset($_GET['poll']) && $_GET['poll'] === '1') {
  header('Content-Type: application/json; charset=utf-8');
  $sid = (int)($_GET['id'] ?? 0);
  if ($sid <= 0) { echo json_encode(['ok'=>false]); exit; }

  $sel = $pdo->prepare("SELECT * FROM attendance_sessions WHERE id=?");
  $sel->execute([$sid]);
  $session = $sel->fetch();
  if (!$session || (int)$session['host_user_id'] !== $meId) { echo json_encode(['ok'=>false]); exit; }

  $att = $pdo->prepare("SELECT COUNT(*) AS n FROM attendance_logs WHERE session_id=?");
  $att->execute([$sid]);
  $attendees = (int)($att->fetch()['n'] ?? 0);

  $expiresAt = (string)$session['expires_at'];
  $expired   = strtotime($expiresAt) <= time();
  $status    = strtolower((string)($session['status'] ?? 'active'));

  echo json_encode([
    'ok'         => true,
    'attendees'  => $attendees,
    'expires_at' => $expiresAt,
    'expired'    => $expired,
    'status'     => $status,
  ]);
  exit;
}

/* ============================================================================
 * ACTIONS (do these BEFORE any output so redirects can send headers)
 * ==========================================================================*/
$action   = (string)($_POST['_action'] ?? '');
$session  = null;
$notice   = '';
$autoDlUrl = '';

try {
  if ($action === 'create') {
    $title = trim((string)($_POST['title'] ?? ''));
    $notes = trim((string)($_POST['notes'] ?? ''));
    $mins  = max(1, min(24*60, (int)($_POST['valid_minutes'] ?? 480)));
    if ($title === '') throw new RuntimeException('Title is required.');

    $tok = b64token(16);
    $exp = (new DateTimeImmutable('now'))->modify("+{$mins} minutes")->format('Y-m-d H:i:s');

    // Insert
    $pdo->prepare("INSERT INTO attendance_sessions(host_user_id,title,notes,token,expires_at) VALUES(?,?,?,?,?)")
        ->execute([$meId, $title, $notes, $tok, $exp]);
    $sid = (int)$pdo->lastInsertId();

    // Ensure status=active if the column exists
    if (column_exists($pdo, 'attendance_sessions', 'status')) {
      $pdo->prepare("UPDATE attendance_sessions SET status='active' WHERE id=?")->execute([$sid]);
    }

    // PRG redirect to avoid duplicates on refresh
    redirect(WEB_BASE . '/attendance.php?id=' . $sid);
  }

  elseif ($action === 'rotate') {
    $sid = (int)($_POST['session_id'] ?? 0);
    $mins  = max(1, min(24*60, (int)($_POST['valid_minutes'] ?? 480)));
    if ($sid <= 0) throw new RuntimeException('Invalid session.');

    $sel = $pdo->prepare("SELECT * FROM attendance_sessions WHERE id=?");
    $sel->execute([$sid]);
    $session = $sel->fetch();
    if (!$session) throw new RuntimeException('Session not found.');
    if ((int)$session['host_user_id'] !== $meId) throw new RuntimeException('Forbidden.');

    $isEnded = strtotime((string)$session['expires_at']) <= time();
    if (column_exists($pdo, 'attendance_sessions', 'status')) {
      if (strtolower((string)($session['status'] ?? '')) === 'ended') $isEnded = true;
    }
    if ($isEnded) throw new RuntimeException('Session already ended.');

    $tok = b64token(16);
    $exp = (new DateTimeImmutable('now'))->modify("+{$mins} minutes")->format('Y-m-d H:i:s');

    $pdo->prepare("UPDATE attendance_sessions SET token=?, expires_at=? WHERE id=?")
        ->execute([$tok, $exp, $sid]);

    // PRG redirect back to the same session
    redirect(WEB_BASE . '/attendance.php?id=' . $sid);
  }

  elseif ($action === 'end_now') {
    $sid = (int)($_POST['session_id'] ?? 0);
    if ($sid <= 0) throw new RuntimeException('Invalid session.');

    $sel = $pdo->prepare("SELECT * FROM attendance_sessions WHERE id=?");
    $sel->execute([$sid]);
    $session = $sel->fetch();
    if (!$session) throw new RuntimeException('Session not found.');
    if ((int)$session['host_user_id'] !== $meId) throw new RuntimeException('Forbidden.');

    $pdo->beginTransaction();
    try {
      $pdo->prepare("
        UPDATE attendance_sessions
           SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE),
               token      = CONCAT(token, '.ended', FLOOR(RAND()*100000))
         WHERE id = ?
      ")->execute([$sid]);

      if (column_exists($pdo, 'attendance_sessions', 'status')) {
        $pdo->prepare("UPDATE attendance_sessions SET status='ended' WHERE id=?")->execute([$sid]);
      }
      if (column_exists($pdo, 'attendance_sessions', 'locked_at')) {
        $pdo->prepare("UPDATE attendance_sessions SET locked_at=NOW() WHERE id=?")->execute([$sid]);
      }

      $sel->execute([$sid]); $session = $sel->fetch();
      $csvInfo = build_attendance_csv($pdo, $session);

      $pdo->commit();

      // Redirect to clean page; JS will auto-download
      redirect(WEB_BASE . '/attendance.php?dl=' . rawurlencode($csvInfo['url']));
    } catch (Throwable $e) {
      $pdo->rollBack();
      throw $e;
    }
  }

  // If no post but id provided, fetch that session to display
  elseif (!empty($_GET['id'])) {
    $sid = (int)$_GET['id'];
    $sel = $pdo->prepare("SELECT * FROM attendance_sessions WHERE id=?");
    $sel->execute([$sid]);
    $ss = $sel->fetch();
    if ($ss && (int)$ss['host_user_id'] === $meId) $session = $ss;
  }

} catch (Throwable $e) {
  $notice = '<span style="color:#b00000">Server error:</span> '.h($e->getMessage());
}

/* If returning from redirect after end_now, we will auto-download */
$autoDlUrl = (string)($_GET['dl'] ?? '');

/* ============================================================================
 * RENDER
 * ==========================================================================*/
render_header('Attendance');

/* ---- Derived view data for active session only ---- */
$attCount = 0;
$checkUrl = '';
if ($session) {
  $c = $pdo->prepare("SELECT COUNT(*) AS n FROM attendance_logs WHERE session_id=?");
  $c->execute([(int)$session['id']]);
  $attCount = (int)($c->fetch()['n'] ?? 0);
  $checkUrl = WEB_BASE . '/attendance_scan.php?code=' . rawurlencode((string)$session['token']);
}
?>
<style>
  .form{max-width:900px}
  .row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
  .row-1{display:grid;grid-template-columns:1fr;gap:12px}
  label{display:block;font-size:12px;color:#444;margin:8px 0 4px}
  input[type=text],input[type=number],textarea{width:100%;padding:10px 12px;border:1px solid #d1d5db;border-radius:10px;font-size:14px;background:#fff}
  textarea{min-height:90px;resize:vertical}
  .btn{display:inline-flex;align-items:center;gap:8px;background:#111;color:#fff;border:0;border-radius:999px;padding:10px 14px;font-weight:700;cursor:pointer;text-decoration:none}
  .btn.out{background:#fff;color:#111;border:1px solid var(--bd)}
  .muted{color:#6b7280}
  .qrbox{width:220px;height:220px;border:1px solid var(--bd);border-radius:12px;display:grid;place-items:center;background:#fff}
</style>

<?php if ($notice): ?>
  <div class="card" style="padding:10px;margin-bottom:10px"><?= $notice ?></div>
<?php endif; ?>

<?php if ($autoDlUrl !== ''): ?>
  <div class="card" style="padding:10px;margin-bottom:10px">
    Session ended. Your CSV download should begin automatically.
    <div style="margin-top:6px"><a class="btn out" href="<?=h($autoDlUrl)?>">Download again</a></div>
  </div>
<?php endif; ?>

<!-- fresh create form -->
<div class="card form" style="padding:14px;margin-bottom:12px">
  <form method="post">
    <input type="hidden" name="_action" value="create">
    <div class="row-1">
      <div>
        <label>Title *</label>
        <input type="text" name="title" required placeholder="Attendance for: DJ 101 (Nov 27)">
      </div>
      <div>
        <label>Notes</label>
        <textarea name="notes" placeholder="Optional info visible to you only"></textarea>
      </div>
    </div>
    <div class="row">
      <div>
        <label>Valid for (minutes)</label>
        <input type="number" name="valid_minutes" min="1" max="1440" value="480">
        <div class="muted">QR will expire automatically after this duration.</div>
      </div>
      <div></div>
    </div>
    <div style="margin-top:12px;display:flex;gap:8px">
      <button class="btn" type="submit">Create session &amp; QR</button>
      <a class="btn out" href="<?=WEB_BASE?>/attendance.php">Reset</a>
    </div>
  </form>
</div>

<?php if ($session): ?>
  <div class="card" style="padding:14px;display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap">
    <div class="qrbox" id="qrBox"><div class="muted">Generating…</div></div>
    <div style="min-width:280px;flex:1">
      <div style="font-weight:800;font-size:18px"><?=h((string)$session['title'])?></div>
      <div class="muted" style="margin-top:4px">Session ID: <?= (int)$session['id'] ?></div>
      <div style="margin-top:10px"><b>Check-in URL</b></div>
      <div id="qrLink" class="muted" style="word-break:break-all"><?=h($checkUrl)?></div>
      <div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap">
        <button class="btn out" id="btnCopy" type="button">Copy link</button>
        <button class="btn out" id="btnSave" type="button">Download QR</button>
        <a class="btn out" href="<?=h($checkUrl)?>" target="_blank" rel="noopener">Open</a>
      </div>
      <div style="margin-top:10px" class="muted">Expires: <b id="expiresAt"><?=h((string)$session['expires_at'])?></b></div>
      <div style="margin-top:6px" class="muted">Attendees: <b id="attCnt"><?= (int)$attCount ?></b></div>

      <form method="post" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <input type="hidden" name="session_id" value="<?= (int)$session['id'] ?>">
        <input type="number" name="valid_minutes" min="1" max="1440" value="480" style="width:120px;padding:8px 10px;border:1px solid var(--bd);border-radius:8px">
        <button class="btn" name="_action" value="rotate">Rotate</button>
        <button class="btn out" name="_action" value="end_now">End now</button>
        <a class="btn out" href="<?=WEB_BASE?>/attendance.php?id=<?= (int)$session['id'] ?>">Refresh</a>
      </form>
    </div>
  </div>
<?php endif; ?>

<!-- QR lib + behaviors + polling -->
<script>
(function ensureQRCode(callback){
  if (window.QRCode) return callback && callback();
  function add(src, next){
    var s=document.createElement('script'); s.src=src; s.async=true; s.onload=next; s.onerror=next;
    document.head.appendChild(s);
  }
  add('https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js', function(){
    if (window.QRCode) return callback && callback();
    add('https://unpkg.com/qrcodejs@1.0.0/qrcode.min.js', function(){ callback && callback(); });
  });
})(function(){

  // Auto-download CSV if dl=... present
  (function(){
    var url = <?= json_encode($autoDlUrl) ?>;
    if (url) { setTimeout(function(){ var a=document.createElement('a'); a.href=url; a.download=''; document.body.appendChild(a); a.click(); a.remove(); }, 50); }
  })();

  // Render QR + wire buttons if showing a session
  (function(){
    var box=document.getElementById('qrBox'); if(!box) return;
    var link=(document.getElementById('qrLink')?.textContent||'').trim();
    function renderQR(){
      box.innerHTML='';
      if(!link){ box.innerHTML='<div class="muted">QR failed to render.</div>'; return; }
      try{ new QRCode(box,{ text: link, width: 220, height: 220, correctLevel: QRCode.CorrectLevel.M }); }
      catch(e){ box.innerHTML='<div class="muted">QR failed to render.</div>'; }
    }
    renderQR();

    var cp=document.getElementById('btnCopy');
    if(cp){
      cp.addEventListener('click', async function(){
        try{ await navigator.clipboard.writeText(link); alert('Copied'); }
        catch{ alert('Copy failed'); }
      });
    }
    var dl=document.getElementById('btnSave');
    if(dl){
      dl.addEventListener('click', function(){
        try{
          var img=box.querySelector('img');
          if(img && img.src){
            var a=document.createElement('a'); a.href=img.src; a.download='attendance-qr.png';
            document.body.appendChild(a); a.click(); a.remove(); return;
          }
          var canvas=box.querySelector('canvas');
          if(canvas){
            var a=document.createElement('a'); a.href=canvas.toDataURL('image/png'); a.download='attendance-qr.png';
            document.body.appendChild(a); a.click(); a.remove(); return;
          }
          alert('No QR to save yet.');
        }catch(e){ alert('Save failed'); }
      });
    }
  })();

  // ---- Polling (every 5s) to refresh attendees + expiry; auto-refresh if ended
  (function(){
    var sessionId = <?= $session ? (int)$session['id'] : 0 ?>;
    if (!sessionId) return;

    var attEl = document.getElementById('attCnt');
    var expEl = document.getElementById('expiresAt');

    async function poll(){
      try{
        const url = new URL(window.location.href);
        url.search = ''; // strip existing query
        url.searchParams.set('poll','1');
        url.searchParams.set('id', String(sessionId));
        const r = await fetch(url.toString(), { credentials:'same-origin' });
        const j = await r.json().catch(()=>({}));
        if (!j || j.ok !== true) return;

        if (attEl) attEl.textContent = String(j.attendees);
        if (expEl && j.expires_at) expEl.textContent = j.expires_at;

        // if session expired or status != active, refresh to reset UI
        if (j.expired || (j.status && j.status !== 'active')) {
          location.href = '<?= WEB_BASE ?>/attendance.php';
        }
      }catch(e){ /* ignore polling errors */ }
    }

    poll();
    setInterval(poll, 5000);
  })();

});
</script>

<?php render_footer(); ?>
