<?php
// backend/web/workshops.php
declare(strict_types=1);
require __DIR__.'/web_common.php';
require_web_auth();

$skill = preg_replace('~[^a-z]+~','', strtolower($_GET['skill'] ?? 'all')) ?: 'all';

// Data
$ongoing = api_get('workshops_list.php', ['status'=>'ongoing','page'=>1,'limit'=>20]);
$artists = api_get('spotlight_leaderboard.php', [
  'days'=>30,
  'limit'=>12
] + ($skill==='all' ? [] : ['skill'=>$skill]));

render_header('Workshops');
?>
<style>
  .ws-wrap{max-width:1100px;margin:0 auto}
  .muted{color:#6b7280}

  /* Row header + actions */
  .ws-row{display:flex;align-items:center;gap:10px;margin:0 0 8px;flex-wrap:wrap}
  .btn{display:inline-flex;align-items:center;gap:8px;background:#111;color:#fff;border:0;border-radius:999px;padding:9px 14px;font-weight:700;cursor:pointer;text-decoration:none}
  .btn.out{background:#fff;color:#111;border:1px solid var(--bd)}
  .btn.icon{padding:8px 10px;border-radius:10px}
  .btn:disabled{opacity:.5;cursor:not-allowed}

  /* Ongoing carousel */
  .ws-track{position:relative}
  .ws-rail{display:flex;gap:12px;overflow:auto;padding:2px 44px 6px 44px;scroll-behavior:smooth}
  .ws-rail::-webkit-scrollbar{height:8px}
  .ws-rail::-webkit-scrollbar-thumb{background:#ddd;border-radius:20px}
  .ws-nav{position:absolute;top:50%;transform:translateY(-50%);display:flex;gap:6px}
  .ws-prev{left:4px}
  .ws-next{right:4px}
  .ws-nav .btn{box-shadow:0 3px 9px rgba(0,0,0,.08)}
  .ws-card{min-width:260px;height:130px;text-decoration:none;color:inherit;border:1px solid var(--bd);border-radius:16px;background:#fff;transition:box-shadow .15s ease, transform .15s ease;display:block}
  .ws-card:hover{box-shadow:0 10px 18px rgba(0,0,0,.06);transform:translateY(-1px)}
  .ws-card>.in{padding:12px;display:flex;flex-direction:column;height:100%}
  .ws-live{display:inline-flex;align-items:center;gap:6px;font-size:12px;border:1px solid #dbeafe;background:#eff6ff;color:#1e3a8a;border-radius:999px;padding:3px 8px}
  .ws-when{font-size:12px;display:inline-flex;align-items:center;gap:6px;color:#111}
  .ws-title{margin-top:auto;font-weight:800;font-size:16px;line-height:1.2;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}

  /* Chips */
  .chip{display:inline-flex;padding:6px 10px;border-radius:999px;border:1px solid var(--bd);text-decoration:none;color:inherit;white-space:nowrap}
  .chip.on{background:#111;color:#fff;border-color:#111}
  .chipbar{display:flex;gap:8px;overflow:auto;padding-bottom:2px}

  /* Spotlight */
  .sp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:12px}
  .sp-card{background:#F7F7F8;border:1px solid var(--bd);border-radius:14px;padding:12px;display:flex;flex-direction:column}
  .sp-card .ava{width:64px;height:64px;border-radius:999px;object-fit:cover;background:#eee;margin:0 auto}
  .sp-name{font-weight:800;text-align:center;margin-top:10px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .sp-handle{font-size:12px;text-align:center}
  .sp-actions{margin-top:10px;text-align:center}

  /* Utility */
  .banner{padding:12px;margin-bottom:12px;background:#F7F8FA;border:1px solid var(--bd);border-radius:12px}
</style>

<div class="ws-wrap">

  <!-- Info banner -->
  <div class="banner">Workshops are hosted live via Zoom/Meet. Tap a session to view details and join.</div>

  <!-- Ongoing (peek) -->
  <div class="ws-row">
    <div style="font-weight:800">Ongoing now</div>
    <div style="margin-left:auto;display:flex;gap:8px">
      <a class="btn out" href="<?=WEB_BASE?>/workshops_browse.php" title="Browse workshops"><?=icon('menu')?> Browse</a>
      <a class="btn out" href="<?=WEB_BASE?>/workshops.php" title="Refresh">Refresh</a>
    </div>
  </div>

  <div class="ws-track">
    <div class="ws-nav ws-prev"><button class="btn icon" id="wsPrev" aria-label="Previous">‹</button></div>
    <div class="ws-nav ws-next"><button class="btn icon" id="wsNext" aria-label="Next">›</button></div>

    <div id="wsRail" class="ws-rail">
      <?php foreach ((array)($ongoing['items'] ?? []) as $w):
        $w     = (array)$w;
        $wid   = (string)($w['id'] ?? '');
        $title = (string)($w['title'] ?? 'Session');
        $start = (string)($w['starts_at'] ?? '');
      ?>
        <a class="ws-card" href="<?=WEB_BASE?>/workshop_detail.php?id=<?=urlencode($wid)?>" aria-label="Open workshop: <?=h($title)?>">
          <div class="in">
            <div class="ws-live" title="Live now">● Live</div>
            <?php if ($start): ?>
              <div class="ws-when" style="margin-top:6px">
                <?=icon('clock')?> <time class="when" datetime="<?=h($start)?>" data-iso="<?=h($start)?>"><?=h($start)?></time>
              </div>
            <?php endif; ?>
            <div class="ws-title"><?=h($title)?></div>
          </div>
        </a>
      <?php endforeach; if (empty($ongoing['items'])): ?>
        <div class="muted" style="padding:8px 0">No current sessions</div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Spotlight artists -->
  <div style="border-top:1px solid var(--bd);padding-top:12px;margin-top:6px">
    <div class="ws-row">
      <div>
        <div style="font-weight:800">Spotlight artists</div>
        <div class="muted" style="font-size:12px">Applaud your favorites</div>
      </div>
    </div>

    <div class="chipbar" aria-label="Skill filters">
      <?php foreach (skills_labels() as $k=>$lbl): $on = $skill===$k ? 'chip on' : 'chip'; ?>
        <a class="<?=$on?>" href="?skill=<?=h($k)?>"><?=h($lbl)?></a>
      <?php endforeach; ?>
    </div>

    <div class="sp-grid" style="margin-top:10px">
      <?php foreach ((array)($artists['items'] ?? []) as $u):
        $u=(array)$u; $id=(string)($u['id']??'');
        $nm=(string)($u['display_name'] ?? $u['name'] ?? 'User');
        $hd=(string)($u['handle'] ?? ($u['username'] ? '@'.$u['username'] : ''));
        $av=(string)($u['avatar_url'] ?? ''); $score=(int)($u['score'] ?? 0); ?>
        <div class="sp-card">
          <a href="<?=WEB_BASE?>/public_profile.php?id=<?=urlencode($id)?>" style="text-decoration:none;color:inherit">
            <?php avatar_img($av, ['class'=>'ava','alt'=>'']); ?>
            <div class="sp-name"><?=h($nm)?></div>
            <?php if ($hd): ?><div class="muted sp-handle"><?=h($hd)?></div><?php endif; ?>
          </a>
          <form method="post" action="<?=WEB_BASE?>/public_profile.php?id=<?=urlencode($id)?>" class="sp-actions">
            <input type="hidden" name="action" value="spot_vote">
            <button class="btn out" type="submit" style="padding:6px 10px" title="Applaud">
              <span style="display:inline-flex;gap:6px;align-items:center"><?=icon('flame')?> <b><?=$score?></b></span>
            </button>
          </form>
        </div>
      <?php endforeach; if (empty($artists['items'])): ?>
        <div class="muted">Nothing to show</div>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
// Format ISO timestamps into local time like "M/D • h:mm AM/PM"
(function(){
  const two = n => n < 10 ? '0'+n : ''+n;
  document.querySelectorAll('time.when').forEach(el => {
    const iso = el.dataset.iso || el.getAttribute('datetime') || '';
    const d = new Date(iso);
    if (!isNaN(d.getTime())) {
      const h12 = (d.getHours() % 12) || 12;
      const ampm = d.getHours() >= 12 ? 'PM' : 'AM';
      el.textContent = `${d.getMonth()+1}/${d.getDate()} • ${h12}:${two(d.getMinutes())} ${ampm}`;
    }
  });

  // Carousel arrows
  const rail = document.getElementById('wsRail');
  const prev = document.getElementById('wsPrev');
  const next = document.getElementById('wsNext');
  function updateArrows(){
    if (!rail) return;
    const atStart = rail.scrollLeft <= 0;
    const atEnd   = Math.ceil(rail.scrollLeft + rail.clientWidth) >= rail.scrollWidth;
    if (prev) prev.disabled = atStart;
    if (next) next.disabled = atEnd;
  }
  if (prev) prev.addEventListener('click', ()=>{ rail.scrollBy({left:-Math.max(320, rail.clientWidth*.8), behavior:'smooth'}); });
  if (next) next.addEventListener('click', ()=>{ rail.scrollBy({left: Math.max(320, rail.clientWidth*.8), behavior:'smooth'}); });
  if (rail) { rail.addEventListener('scroll', updateArrows); updateArrows(); }
})();
</script>

<?php render_footer(); ?>
