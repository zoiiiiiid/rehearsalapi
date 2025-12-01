<?php
// File: backend/web/post.php
declare(strict_types=1);
require __DIR__.'/web_common.php';
require_web_auth();

$id = (string)($_GET['id'] ?? '');
if ($id === '') redirect(WEB_BASE.'/index.php');

/* who am i (admin/owner can delete) */
$me    = api_get('profile_overview.php');
$userC = (array)($me['user'] ?? []);
$isAdmin = strtolower((string)($userC['role'] ?? '')) === 'admin';

/* ---------- helpers ---------- */
function first_ok(array $arr) {
  foreach ($arr as $x) if (is_array($x) && $x) return $x;
  return [];
}
function extract_media(array $core): array {
  $url = (string)(
    $core['media_url'] ?? $core['image_url'] ?? $core['video_url'] ??
    $core['url'] ?? $core['image'] ?? $core['file_url'] ?? $core['src'] ?? ''
  );

  if ($url === '' && isset($core['media']) && is_array($core['media'])) {
    $m   = $core['media'];
    $url = (string)($m['url'] ?? $m['image_url'] ?? $m['video_url'] ?? '');
    $typ = strtolower((string)($m['type'] ?? ''));
    if ($typ === '') $typ = (isset($m['video_url']) ? 'video' : 'image');
    if ($url !== '') return [$url, $typ];
  }

  $type = strtolower((string)(
    $core['media_type'] ?? ($core['video_url'] ?? '') ? 'video' : 'image'
  ));
  $type = ($type === 'video') ? 'video' : 'image';

  return [$url, $type];
}
function post_from_payload(array $p): array {
  $core = first_ok([
    (array)($p['post'] ?? []),
    (array)($p['item'] ?? []),
    (array)($p['data'] ?? []),
    $p,
  ]);

  $out = [];
  $out['id']         = (string)($core['id'] ?? $core['post_id'] ?? $core['pid'] ?? '');
  $out['user']       = (array)($core['user'] ?? []);
  $out['user_id']    = (string)($core['user_id'] ?? $out['user']['id'] ?? '');
  $out['caption']    = (string)($core['caption'] ?? $core['text'] ?? $core['body'] ?? '');

  $likes = $core['likes'] ?? $core['like_count'] ?? $core['likes_count'] ?? $core['total_likes'] ?? null;
  if ($likes === null && !empty($core['likers']) && is_array($core['likers'])) $likes = count($core['likers']);
  $out['likes']      = (int)($likes ?? 0);
  $out['liked']      = (bool)($core['liked'] ?? $core['is_liked'] ?? $core['has_liked'] ?? false);
  $out['time_ago']   = (string)($core['time_ago'] ?? $core['created_at'] ?? $core['created'] ?? '');
  $out['skill']      = (string)($core['skill'] ?? '');

  [$url, $type]      = extract_media($core);
  $out['media_url']  = $url;
  $out['media_type'] = $type;

  $u = &$out['user'];
  $u['id']           = (string)($u['id'] ?? $out['user_id'] ?? '');
  $u['display_name'] = (string)($u['display_name'] ?? $u['name'] ?? '');
  $u['username']     = (string)($u['username'] ?? $u['handle'] ?? '');
  $u['avatar_url']   = (string)($u['avatar_url'] ?? '');

  return $out;
}

/* ---------- load post detail ---------- */
$detail = first_ok([
  api_get('post_detail.php', ['id'=>$id]),
  api_get('post_get.php',    ['id'=>$id]),
  api_get('post_view.php',   ['id'=>$id]),
  api_get('post.php',        ['id'=>$id]),
]);
$post = post_from_payload($detail);

/* ---- GET fallbacks from profile grid (media/type/likes passed in link) ---- */
$qsMedia = trim((string)($_GET['media'] ?? ''));
$qsType  = strtolower(trim((string)($_GET['type']  ?? '')));
$qsLikes = (int)($_GET['likes'] ?? 0);
if (($post['media_url'] ?? '') === '' && $qsMedia !== '') {
  $infer = (preg_match('/\.(mp4|mov|webm)(\?|$)/i', $qsMedia) ? 'video' : 'image');
  $post['media_url']  = $qsMedia;
  $post['media_type'] = in_array($qsType, ['video','image'], true) ? $qsType : $infer;
}
if ((int)($post['likes'] ?? 0) === 0 && $qsLikes > 0) {
  $post['likes'] = $qsLikes;
}

/* ---- If still missing media/likes, look in profile_posts ---- */
if (($post['media_url'] ?? '') === '' && ($post['user_id'] ?? '') !== '') {
  $pp = api_get('/profile_posts.php', ['user_id'=>$post['user_id']]);
  $plist = (array)($pp['posts'] ?? $pp['items'] ?? []);
  foreach ($plist as $it0) {
    $it = (array)$it0;
    $pid = (string)($it['id'] ?? $it['post_id'] ?? '');
    if ($pid === $post['id']) {
      [$url2, $type2] = extract_media($it);
      if ($url2 !== '') { $post['media_url'] = $url2; $post['media_type'] = $type2; }
      if (empty($post['caption'])) $post['caption'] = (string)($it['caption'] ?? $it['text'] ?? '');
      if ((int)$post['likes'] === 0) {
        $l2 = $it['likes'] ?? $it['like_count'] ?? $it['likes_count'] ?? $it['total_likes'] ?? 0;
        $post['likes'] = (int)$l2;
      }
      break;
    }
  }
}

/* ---- Ensure we have display name + username (mirror index.php) ---- */
$u   = (array)($post['user'] ?? []);
$uid = (string)($post['user_id'] ?? ($u['id'] ?? ''));
$name   = (string)($u['display_name'] ?? $u['name'] ?? 'User');
$handle = (string)($u['username'] ?? '');

if (($name === 'User' || $handle === '') && $uid !== '') {
  $ov = api_get('/profile_overview.php', ['user_id'=>$uid]);
  $ou = (array)($ov['user'] ?? []);
  if ($ou) {
    $u['display_name'] = (string)($u['display_name'] ?: ($ou['display_name'] ?? $ou['name'] ?? 'User'));
    $u['username']     = (string)($u['username']     ?: ($ou['username'] ?? ''));
    $u['avatar_url']   = (string)($u['avatar_url']   ?: ($ou['avatar_url'] ?? ''));
    $name   = (string)($u['display_name'] ?: 'User');
    $handle = (string)($u['username'] ?: '');
    $post['user'] = $u; // keep in sync
  }
}

/* ---------- load comments ---------- */
$cm = first_ok([
  api_get('comments_list.php', ['post_id'=>$id, 'limit'=>200]),
  api_get('comment_list.php',  ['post_id'=>$id, 'limit'=>200]),
]);
$comments = (array)($cm['items'] ?? $cm['comments'] ?? []);

/* Permissions for delete button */
$canDeletePost = $isAdmin || ($uid !== '' && (string)$uid === (string)($userC['id'] ?? ''));

$title = 'Post';
render_header($title);
?>
<div class="card" style="max-width:720px;margin:0 auto">
  <header class="post-head">
    <a href="<?=WEB_BASE?>/public_profile.php?user_id=<?=urlencode($uid)?>" style="display:inline-block">
      <?php avatar_img($u, ['class'=>'ava','alt'=>'']); ?>
    </a>
    <div style="flex:1;min-width:0">
      <div>
        <a href="<?=WEB_BASE?>/public_profile.php?user_id=<?=urlencode($uid)?>" style="color:inherit;text-decoration:none">
          <b><?=h($name)?></b>
        </a>
        <?php if (!empty($post['skill'])): ?>
          <span class="badge"><?=h(strtoupper((string)$post['skill']))?></span>
        <?php endif; ?>
      </div>
      <div class="handle">
        @<?=h($handle)?><?php if (!empty($post['time_ago'])): ?> · <?=h($post['time_ago'])?><?php endif; ?>
      </div>
    </div>

    <!-- same hamburger menu you added -->
    <div class="menu-wrap">
      <button class="icon-btn menu-toggle" type="button" aria-haspopup="true" aria-expanded="false" aria-label="More">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true">
          <path d="M3 6h18v2H3zM3 11h18v2H3zM3 16h18v2H3z"/>
        </svg>
      </button>
      <div class="post-menu" role="menu" hidden>
        <?php if ($canDeletePost): ?>
          <button class="menu-item menu-del" type="button" role="menuitem">Delete post</button>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <?php if (!empty($post['media_url'])): ?>
    <div class="post-media" style="background:#000">
      <?php if (($post['media_type'] ?? 'image') === 'video'): ?>
        <video src="<?=h((string)$post['media_url'])?>" controls playsinline preload="metadata" style="width:100%;height:auto;display:block"></video>
      <?php else: ?>
        <img src="<?=h((string)$post['media_url'])?>" alt="" style="width:100%;height:auto;display:block;object-fit:contain;background:#000">
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="post-body">
    <?php if (!empty($post['caption'])): ?>
      <div style="margin-bottom:8px"><?=nl2br(h((string)$post['caption']))?></div>
    <?php endif; ?>

    <div class="actions-row" style="justify-content:space-between">
      <button id="btn-like" class="btn out" type="button" data-liked="<?= !empty($post['liked']) ? '1':'0' ?>">
        <?=icon('heart')?> <span id="like-label"><?= !empty($post['liked']) ? 'Unlike' : 'Like' ?></span>
      </button>

      <div class="counts">
        <span><b id="likes-count"><?= (int)($post['likes'] ?? 0) ?></b> likes</span>
        <span><b id="comments-count"><?= count($comments) ?></b> comments</span>
      </div>
    </div>

    <!-- Hidden delete form -->
    <?php if ($canDeletePost): ?>
      <form id="delForm" method="post" action="<?=WEB_BASE?>/act_post_delete.php" style="display:none">
        <?php csrf_field(); ?>
        <input type="hidden" name="post_id" value="<?=h($id)?>">
      </form>
    <?php endif; ?>

    <div class="hr"></div>
    <h3 style="margin:0 0 8px 0">Comments</h3>

    <form id="c-form" class="row" style="display:flex;gap:8px;margin-bottom:10px">
      <?php csrf_field(); ?>
      <input type="text" id="c-text" name="text" placeholder="Add a comment…" required style="flex:1;padding:10px;border:1px solid #ddd;border-radius:10px">
      <button class="btn" type="submit">Post</button>
    </form>

    <?php if (!$comments): ?>
      <div class="muted" id="c-empty">No comments yet.</div>
    <?php endif; ?>

    <div id="c-list-wrap">
      <?php foreach ($comments as $c0): $c=(array)$c0; $cu=(array)($c['user'] ?? []); ?>
        <div class="card c-item" style="border:0;border-top:1px solid #eee;border-radius:0;padding:10px 0">
          <div style="display:flex;gap:8px;align-items:center">
            <?php avatar_img($cu, ['class'=>'ava','alt'=>'']); ?>
            <div style="flex:1">
              <b><?=h((string)($cu['display_name'] ?? $cu['name'] ?? 'User'))?></b>
              <div class="muted" style="font-size:12px"><?=h((string)($c['time_ago'] ?? $c['created_at'] ?? ''))?></div>
            </div>
          </div>
          <div style="margin-top:6px"><?=nl2br(h((string)($c['text'] ?? $c['content'] ?? $c['body'] ?? ''))) ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<style>
  .menu-wrap{position:relative;display:flex;align-items:center}
  .post-menu{
    position:absolute; right:0; top:100%;
    background:#fff; border:1px solid var(--bd); border-radius:10px; min-width:160px;
    padding:6px; margin-top:6px; box-shadow:0 6px 20px rgba(0,0,0,.08); z-index:20;
  }
  .menu-item{
    width:100%; text-align:left; padding:8px 10px; border:0; background:transparent; border-radius:8px; cursor:pointer;
    font-weight:600;
  }
  .menu-item:hover{background:#f5f5f5}
  .menu-del{color:#b00000}
</style>

<script>
const API_BASE    = <?= json_encode(API_BASE_URL) ?>;
const TOKEN       = <?= json_encode(web_token()) ?>;
const POST_ID     = <?= json_encode($id) ?>;
const DEFAULT_AVA = <?= json_encode(default_avatar_data_uri()) ?>;
const COMMENTS_LIST  = API_BASE + 'comments_list.php';
const COMMENT_CREATE = API_BASE + 'comment_create.php';
const LIKE_ENDPOINT  = API_BASE + 'like_toggle.php';

const $ = (s,ctx=document)=>ctx.querySelector(s);

/* Dropdown */
function closeMenu(m){ if (m){ m.hidden = true; const t = m.parentElement?.querySelector('.menu-toggle'); t && t.setAttribute('aria-expanded','false'); } }
function closeAllMenus(except=null){ document.querySelectorAll('.post-menu').forEach(m=>{ if(m!==except) closeMenu(m); }); }
document.addEventListener('click', (e)=>{
  const t = e.target;
  const toggler = t.closest('.menu-toggle');
  if (toggler) {
    const wrap = toggler.closest('.menu-wrap');
    const menu = $('.post-menu', wrap);
    const isOpen = !menu.hidden;
    closeAllMenus(menu);
    menu.hidden = isOpen;
    toggler.setAttribute('aria-expanded', String(!isOpen));
    return;
  }
  if (t.closest('.post-menu')) {
    if (t.closest('.menu-del')) {
      const form = document.getElementById('delForm');
      if (form && confirm('Delete this post?')) form.submit();
      closeAllMenus();
    }
    return;
  }
  closeAllMenus();
});
document.addEventListener('keydown', (e)=>{ if(e.key==='Escape') closeAllMenus(); });

/* Like (same as before) */
const btnLike   = $('#btn-like');
const likeLabel = $('#like-label');
const likeCount = $('#likes-count');
if (btnLike) {
  btnLike.addEventListener('click', async ()=>{
    const liked = btnLike.dataset.liked === '1';
    btnLike.dataset.liked = liked ? '0' : '1';
    likeLabel.textContent = liked ? 'Like' : 'Unlike';
    likeCount.textContent = String(Math.max(0, (parseInt(likeCount.textContent,10)||0) + (liked ? -1 : 1)));
    try{
      const body = new URLSearchParams({ post_id: POST_ID, like: liked ? '0' : '1', token: TOKEN });
      const r = await fetch(LIKE_ENDPOINT, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body });
      const j = await r.json().catch(()=>({}));
      if (!r.ok && !(j && (j.ok===true || j.status==='ok'))) throw new Error('Like failed');
      if (typeof j.likes === 'number') likeCount.textContent = String(j.likes);
      if (typeof j.liked === 'boolean') {
        btnLike.dataset.liked = j.liked ? '1':'0';
        likeLabel.textContent = j.liked ? 'Unlike' : 'Like';
      }
    }catch(e){
      btnLike.dataset.liked = liked ? '1' : '0';
      likeLabel.textContent = liked ? 'Unlike' : 'Like';
      likeCount.textContent = String(Math.max(0, (parseInt(likeCount.textContent,10)||0) + (liked ? 1 : -1)));
      alert('Could not update like. Please try again.');
    }
  });
}

/* Comments (unchanged) */
const cForm     = $('#c-form');
const cText     = $('#c-text');
const cEmpty    = $('#c-empty');
const cListWrap = $('#c-list-wrap');
function escapeHtml(s){return String(s).replace(/[&<>"']/g, m=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;', "'":'&#39;' }[m]));}
function prependComment(item){
  if (!cListWrap || !item) return;
  const user = item.user || {};
  const name = user.display_name || user.name || 'User';
  const when = item.time || item.created_at || '';
  const body = item.body || item.text || '';
  const ava  = user.avatar_url || DEFAULT_AVA;
  const wrap = document.createElement('div');
  wrap.className = 'card c-item';
  wrap.style.cssText = 'border:0;border-top:1px solid #eee;border-radius:0;padding:10px 0';
  wrap.innerHTML = `
    <div style="display:flex;gap:8px;align-items:center">
      <img src="${ava}" class="ava" alt="" style="width:34px;height:34px;border-radius:999px;object-fit:cover;background:#eee">
      <div style="flex:1">
        <b>${escapeHtml(name)}</b>
        <div class="muted" style="font-size:12px">${escapeHtml(when)}</div>
      </div>
    </div>
    <div style="margin-top:6px">${escapeHtml(body)}</div>`;
  cListWrap.prepend(wrap);
}
if (cForm) {
  cForm.addEventListener('submit', async (e)=>{
    e.preventDefault();
    const txt = (cText.value || '').trim();
    if (!txt) return;
    try {
      const r = await fetch(COMMENT_CREATE, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Authorization': 'Bearer ' + TOKEN },
        body: new URLSearchParams({ post_id: POST_ID, body: txt })
      });
      const j = await r.json().catch(()=>({}));
      if (!r.ok || !(j && j.ok === true)) throw new Error('CREATE_FAILED');
      cText.value = '';
      if (cEmpty) cEmpty.remove();
      prependComment(j.item || { body: txt, time: '', user: {} });
      const cnt = document.getElementById('comments-count');
      if (cnt) cnt.textContent = String(j.count ?? (parseInt(cnt.textContent,10)||0) + 1);
    } catch (e) { alert('Could not post comment.'); }
  });
}
</script>

<?php render_footer(); ?>
