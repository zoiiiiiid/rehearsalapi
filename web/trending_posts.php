<?php
/* =========================================================================
 * File: backend/web/trending_posts.php
 * Vertical feed; whole card clickable; separate Skillset + Time filters.
 * Uses API canonical URL (no guessing): /backend/api/trending_posts.php
 * ========================================================================= */
declare(strict_types=1);
require __DIR__.'/web_common.php';
require_web_auth();

/* inputs */
$skills = skill_labels();
$skill  = strtolower(trim((string)($_GET['skill'] ?? 'all')));
if (!array_key_exists($skill, $skills)) $skill = 'all';

$validDays = [0, 7, 30, 90];            // UI only unless API supports ?days
$days = (int)($_GET['days'] ?? 0);
if (!in_array($days, $validDays, true)) $days = 0;

/* helpers */
function time_ago(?string $ts): string {
  if (!$ts) return '';
  try {
    $t = new DateTime($ts); $n = new DateTime();
    $d = $n->getTimestamp() - $t->getTimestamp();
    if ($d < 60)   return $d.'s';
    if ($d < 3600) return floor($d/60).'m';
    if ($d < 86400)return floor($d/3600).'h';
    if ($d < 86400*30) return floor($d/86400).'d';
    return $t->format('Y-m-d');
  } catch (Throwable) { return ''; }
}

$title = 'Trending Posts';
render_header($title);
?>
<style>
  .filters{display:flex;flex-direction:column;gap:10px;margin:0 0 14px}
  .filter-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
  .filter-label{font-size:12px;font-weight:700;color:var(--mut);min-width:max-content}
  .chipset{display:flex;gap:8px;flex-wrap:wrap}
  .chip{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border:1px solid var(--bd);border-radius:999px}
  .chip.on{background:#111;color:#fff;border-color:#111}

  .feed-card{max-width:760px;margin:0 auto 12px;background:var(--card);border:1px solid var(--bd);border-radius:12px;position:relative;overflow:hidden;transition:box-shadow .15s}
  .feed-card:focus-within, .feed-card:hover{box-shadow:0 4px 18px rgba(0,0,0,.06)}
  .card-link{position:absolute;inset:0;z-index:1}
  .card-focus{position:absolute;inset:0;box-shadow:0 0 0 3px rgba(17,17,17,.35);border-radius:12px;pointer-events:none;opacity:0;transition:opacity .15s}
  .feed-card:has(.card-link:focus-visible) .card-focus{opacity:1}

  .post-head{display:flex;align-items:center;gap:10px;padding:12px;border-bottom:1px solid var(--bd)}
  .ava{width:34px;height:34px;border-radius:999px;object-fit:cover;background:#eee}
  .rank-badge{display:inline-grid;place-items:center;width:24px;height:24px;border-radius:999px;border:1px solid var(--bd);font-weight:700;font-size:12px;background:#fff}
  .handle{color:var(--mut);font-size:12px}

  .post-media{position:relative;overflow:hidden}
  .post-media::before{content:'';display:block;padding-top:56.25%}
  .post-media > img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}

  .post-body{padding:12px}
  .post-title{font-weight:600;margin:0 0 8px}
  .pills{display:flex;gap:8px;flex-wrap:wrap;color:var(--mut);font-size:12px}
  .pill{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--bd);border-radius:999px;padding:4px 8px;background:#fff}
  .sp{flex:1 1 auto}

  .empty{padding:16px;border:1px dashed var(--bd);border-radius:10px;max-width:760px;margin:10px auto}
</style>

<!-- Filters -->
<div class="filters" aria-label="Trending filters">
  <div class="filter-row" role="tablist" aria-label="Skillset filter">
    <div class="filter-label">Skillset</div>
    <div class="chipset">
      <?php foreach ($skills as $k => $label): $on = ($k === $skill); ?>
        <a class="chip <?=$on?'on':''?>" role="tab" aria-selected="<?=$on?'true':'false'?>"
           href="?skill=<?=h($k)?><?= $days ? '&days='.$days : '' ?>"><?=h($label)?></a>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="filter-row" role="tablist" aria-label="Time range filter">
    <div class="filter-label">Time range</div>
    <div class="chipset">
      <?php foreach ([0=>'All time',7=>'Last 7 days',30=>'Last 30 days',90=>'Last 90 days'] as $d=>$lbl): $on = ($d===$days); ?>
        <a class="chip <?=$on?'on':''?>" role="tab" aria-selected="<?=$on?'true':'false'?>"
           href="?skill=<?=h($skill)?><?= $d ? '&days='.$d : '' ?>"><?=h($lbl)?></a>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<?php
/* fetch from API (use canonical URL from API; do not guess) */
$params = ['limit'=>10];
if ($skill !== 'all') $params['skill'] = $skill;
if ($days) $params['days'] = $days; // UI only unless API supports

$resp  = api_get('trending_posts.php', $params);
$items = is_array($resp['items'] ?? null) ? $resp['items'] : [];
$error = (isset($resp['ok']) && !$resp['ok']) ? ($resp['error'] ?? 'API error') : null;
?>

<?php if ($error): ?>
  <div class="empty" style="border-color:#ffd1d1;color:#b00000;background:#fff8f8">Trending API error: <?=h((string)$error)?></div>
<?php endif; ?>

<?php if (!$items): ?>
  <div class="empty">No trending posts found<?=$skill!=='all' ? ' for “'.h($skills[$skill]).'”' : ''?>.</div>
<?php else: ?>
  <?php foreach ($items as $i => $p):
    $rank   = $i+1;
    $url    = (string)($p['url'] ?? '');         // canonical URL from API
    $title  = trim((string)($p['title'] ?? ''));
    if ($title === '') $title='(Untitled)';
    $likes  = (int)($p['likes'] ?? 0);
    $media  = (string)($p['media_url'] ?? '');
    $u      = (array)($p['user'] ?? []);
    $uname  = (string)($u['name'] ?? ($u['username'] ?? 'User'));
    $handle = !empty($u['username']) ? '@'.$u['username'] : '';
    $ava    = user_avatar_url($u);
    $age    = time_ago($p['created_at'] ?? null);
    $skillVal = ($p['skill'] ?? null) ?: ($skill !== 'all' ? $skill : null);
  ?>
  <article class="feed-card" tabindex="-1">
    <?php if ($url): ?><a class="card-link" href="<?=h($url)?>" aria-label="Open post ‘<?=h($title)?>’"></a><?php endif; ?>
    <div class="card-focus" aria-hidden="true"></div>

    <header class="post-head">
      <div class="rank-badge" title="Rank #<?=h((string)$rank)?>"><?=h((string)$rank)?></div>
      <img src="<?=h($ava)?>" alt="" class="ava" loading="lazy">
      <div>
        <div><b><?=h($uname)?></b> <?php if ($handle): ?><span class="handle"><?=h($handle)?></span><?php endif; ?></div>
        <div class="handle muted">Trending #<?=h((string)$rank)?></div>
      </div>
    </header>

    <?php if ($media): ?>
      <div class="post-media">
        <img src="<?=h($media)?>" alt="" loading="lazy" referrerpolicy="no-referrer">
      </div>
    <?php endif; ?>

    <div class="post-body">
      <h3 class="post-title"><?=h($title)?></h3>
      <div class="pills">
        <span class="pill"><?=icon('heart')?> <?=h((string)$likes)?></span>
        <?php if ($skillVal): ?><span class="pill"><?=h(ucfirst((string)$skillVal))?></span><?php endif; ?>
        <span class="sp"></span>
        <?php if ($age): ?><span class="pill" title="<?=h((string)($p['created_at'] ?? ''))?>"><?=h($age)?></span><?php endif; ?>
      </div>
    </div>
  </article>
  <?php endforeach; ?>
<?php endif; ?>

<script>
/* Keyboard: Enter opens card (for accessibility) */
document.querySelectorAll('.feed-card').forEach(card=>{
  card.addEventListener('keydown', (e)=>{ if (e.key === 'Enter') card.querySelector('.card-link')?.click(); });
});
</script>

<?php render_footer(); ?>
