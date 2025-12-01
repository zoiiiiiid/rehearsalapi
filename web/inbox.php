<?php
/* =================================================================
 * backend/web/inbox.php — DMs, fixed 2-pane layout (no overlap) + search
 * ================================================================= */
declare(strict_types=1);
require __DIR__.'/web_common.php';
require_web_auth();

/* me (for bubble alignment) */
$meResp = api_get('profile_overview.php');
$ME     = (array)($meResp['user'] ?? []);
$ME_ID  = (string)($ME['id'] ?? '');

/* target */
$peer = isset($_GET['peer_id']) ? (string)$_GET['peer_id'] : (isset($_GET['start']) ? (string)$_GET['start'] : null);

/* convos */
$convos = api_get('conversations_list.php');

/* resolve conversation id */
$CONV_ID = '';
if ($peer && !empty($convos['items']) && is_array($convos['items'])) {
  foreach ($convos['items'] as $c0) {
    $c = (array)$c0;
    $other = (string)($c['other_user_id'] ?? $c['peer_id'] ?? $c['id'] ?? '');
    if ($other === $peer) {
      $CONV_ID = (string)(
        $c['conversation_id'] ?? $c['thread_id'] ?? $c['chat_id'] ??
        $c['id'] ?? $c['thread'] ?? ''
      );
      break;
    }
  }
}

/* initial thread */
$thread = ['messages'=>[]];
if ($peer || $CONV_ID) {
  $thread = $CONV_ID
    ? api_get('messages_list.php', ['conversation_id'=>$CONV_ID])
    : api_get('messages_list.php', ['peer_id'=>$peer]);
}

/* helpers */
function pick($a, array $keys, $def=''){
  foreach ($keys as $k) {
    if (strpos($k, '.') !== false) {
      $cur = $a;
      foreach (explode('.', $k) as $seg) {
        if (!is_array($cur) || !array_key_exists($seg, $cur)) { $cur = null; break; }
        $cur = $cur[$seg];
      }
      if (!empty($cur)) return (string)$cur;
    } elseif (!empty($a[$k])) {
      return (string)$a[$k];
    }
  }
  return (string)$def;
}
function list_messages_array($payload): array {
  if (isset($payload['messages']) && is_array($payload['messages'])) return $payload['messages'];
  if (isset($payload['items'])     && is_array($payload['items']))     return $payload['items'];
  return [];
}
function infer_type_from_url(string $url): string {
  $p = strtolower(parse_url($url, PHP_URL_PATH) ?? '');
  if (preg_match('~\.(mp4|mov|webm)$~', $p)) return 'video';
  if (preg_match('~\.(jpe?g|png|webp|gif|bmp|avif)$~', $p)) return 'image';
  return '';
}

/* peer profile bits for header */
$PEER_AVA = ''; $PEER_NAME=''; $PEER_HANDLE='';
if ($peer) {
  $peerOv    = api_get('profile_overview.php', ['user_id'=>$peer]);
  $PEER_AVA  = (string)($peerOv['user']['avatar_url'] ?? '');
  $PEER_NAME = (string)($peerOv['user']['display_name'] ?? $peerOv['user']['name'] ?? 'User');
  $PEER_HANDLE = (string)($peerOv['user']['username'] ?? '');
}

render_header('Inbox'); ?>
<style>
  :root{--ring:#1112;--hover:#f6f6f6}
  /* ---- Two-pane grid ---- */
  .dm-wrap{display:grid;grid-template-columns:320px 1fr;gap:16px}
  @media (max-width:920px){
    .dm-wrap{grid-template-columns:1fr}
    .dm-pane-list{display:<?= $peer ? 'none' : 'block' ?>}
    .dm-pane-thread{display:<?= $peer ? 'block' : 'none' ?>}
    .dm-header .back{display:inline-flex}
  }

  .card{background:var(--card);border:1px solid var(--bd);border-radius:12px}

  /* ---- Left pane ---- */
  .dm-title{padding:12px 12px 8px}
  .dm-search{display:flex;gap:8px;padding:0 12px 12px}
  .dm-search input{width:100%;padding:10px 12px;border:1px solid var(--bd);border-radius:10px;background:#fff;outline:none}
  .dm-search input:focus{box-shadow:0 0 0 4px var(--ring)}
  .dm-list{padding:0}
  .dm-list .row{
    display:flex;gap:10px;align-items:center;padding:10px 12px;border-bottom:1px solid var(--bd);
    text-decoration:none;color:inherit
  }
  .dm-list .row:hover{background:var(--hover)}
  .dm-list .row.active{background:#eef1ff}
  .dm-ava{width:40px;height:40px;border-radius:999px;object-fit:cover;background:#eee}
  .dm-meta{margin-left:auto;text-align:right;font-size:11px;color:var(--mut)}
  .dm-name{font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .dm-prev{color:var(--mut);font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .dm-unread{width:8px;height:8px;border-radius:999px;background:#0a7;display:inline-block;margin-left:6px}

  /* ---- Right pane column (fixes overlap) ---- */
  .dm-pane-thread{display:flex;flex-direction:column;min-height:70vh}
  .dm-header{
    position:sticky;top:0;z-index:1;display:flex;align-items:center;gap:10px;
    padding:10px;border-bottom:1px solid var(--bd);background:var(--card);border-top-left-radius:12px;border-top-right-radius:12px
  }
  .dm-header .back{display:none}
  .dm-h-name{font-weight:800}
  .dm-h-handle{color:var(--mut);font-size:12px}
  .dm-h-ava{width:34px;height:34px;border-radius:999px;object-fit:cover;background:#eee}

  /* The ONLY scrollable area in right pane */
  .dm-thread{
    flex:1 1 auto;min-height:300px;max-height:calc(100vh - 240px);
    overflow:auto;padding:10px;scroll-behavior:smooth;border-top:0;border-radius:0 0 12px 12px
  }

  .dm-row{display:flex;gap:8px;margin:6px 0;align-items:flex-end}
  .dm-bubble{
    display:inline-block;box-sizing:border-box;max-width:520px;padding:10px 12px;border-radius:18px;word-wrap:break-word;white-space:pre-wrap;
    transition:transform .08s ease, opacity .2s ease
  }
  .dm-bubble.sending{opacity:.75;transform:scale(.99)}
  .dm-bubble img,.dm-bubble video{display:block;max-width:360px;max-height:360px;border-radius:12px}
  .dm-bubble.only-media{padding:0;background:transparent}
  .me   {justify-content:flex-end}
  .me .dm-bubble{background:#111;color:#fff;border-top-right-radius:6px}
  .them {justify-content:flex-start}
  .them .dm-bubble{background:#f2f3f5;color:#111;border-top-left-radius:6px}
  .dm-time{font-size:11px;color:var(--mut);margin:0 6px;opacity:.8}
  .dm-divider{position:relative;text-align:center;margin:12px 0}
  .dm-divider span{display:inline-block;background:var(--card);padding:4px 10px;border:1px solid var(--bd);border-radius:999px;font-size:12px;color:var(--mut)}

  /* Composer — NOT sticky to viewport, so no overlap */
  .dm-input{margin-top:8px;background:var(--bg)}
  .dm-input .field{
    flex:1;padding:10px 12px;border:1px solid var(--bd);border-radius:10px;background:#fff;outline:none;resize:none;max-height:160px;min-height:44px
  }
  .dm-input .field:focus{box-shadow:0 0 0 4px var(--ring)}

  .dm-ava-sm{width:26px;height:26px;border-radius:999px;object-fit:cover;background:#eee}
  .uploader{display:flex;align-items:center;gap:8px}
  .file-pill{font-size:12px;border:1px solid var(--bd);border-radius:999px;padding:4px 8px}
  .btn{display:inline-flex;align-items:center;gap:8px;background:#111;color:#fff;border:0;border-radius:999px;padding:10px 14px;font-weight:700;cursor:pointer}
  .btn.out{background:#fff;color:#111;border:1px solid var(--bd)}
  .btn.icon{padding:8px 10px;border-radius:10px}
  .drop{outline:2px dashed #bbb;outline-offset:4px}
</style>

<div class="dm-wrap">
  <!-- LEFT PANE -->
  <div class="dm-pane-list">
    <div class="card dm-title"><b>Messages</b></div>
    <div class="card">
      <div class="dm-search">
        <input id="q" type="search" placeholder="Search by name or preview…">
      </div>
      <div id="list" class="dm-list">
        <?php foreach ((array)($convos['items'] ?? []) as $c0):
          $c    = (array)$c0;
          $cid  = pick($c, ['other_user_id','peer_id','id']);
          $nm   = pick($c, ['other_display_name','name','username'], 'User '.$cid);
          $prev = pick($c, ['last_content','preview','last_message','message']);
          $ava  = pick($c, [
            'other_avatar_url','avatar_url','avatar','profile_pic_url','profile_pic','photo_url',
            'other_user.avatar_url','user.avatar_url','other.avatar_url'
          ]);
          $when = pick($c, ['last_time_ago','last_at','updated_at','created_at'], '');
          $unread = (int)($c['unread'] ?? $c['unread_count'] ?? 0);
          $active = ($peer === $cid) ? 'active' : '';
        ?>
          <a class="row <?=$active?>" href="?peer_id=<?=urlencode($cid)?>"
             data-name="<?=h(strtolower($nm))?>" data-prev="<?=h(strtolower($prev))?>">
            <img class="dm-ava" alt="" src="<?= h($ava ?: default_avatar_data_uri()) ?>" />
            <div style="min-width:0">
              <div class="dm-name"><?=h($nm)?> <?php if($unread>0): ?><span class="dm-unread" title="<?= (int)$unread ?> unread"></span><?php endif; ?></div>
              <?php if ($prev): ?><div class="dm-prev"><?=h($prev)?></div><?php endif; ?>
            </div>
            <div class="dm-meta"><?= h($when) ?></div>
          </a>
        <?php endforeach; ?>
        <?php if (empty($convos['items'])): ?>
          <div style="padding:12px" class="dm-prev">No conversations yet.</div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- RIGHT PANE -->
  <div class="dm-pane-thread">
    <div class="card dm-header">
      <a class="btn out icon back" href="<?= h(WEB_BASE) ?>/inbox.php" aria-label="Back to conversations">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M15 18l-6-6 6-6"/></svg>
      </a>
      <img class="dm-h-ava" src="<?= h($PEER_AVA ?: default_avatar_data_uri()) ?>" alt="">
      <div style="min-width:0">
        <div class="dm-h-name"><?= h($PEER_NAME ?: 'Thread') ?></div>
        <?php if ($PEER_HANDLE): ?><div class="dm-h-handle">@<?= h($PEER_HANDLE) ?></div><?php endif; ?>
      </div>
    </div>

    <div id="thread" class="card dm-thread">
      <?php
        $msgs = list_messages_array($thread);
        $curDay = '';
        $divider = function(string $label){
          echo '<div class="dm-divider"><span>'.h($label).'</span></div>';
        };

        if (!$msgs) {
          echo '<div class="dm-prev" style="padding:12px">No messages.</div>';
        } else {
          foreach ($msgs as $m0):
            $m     = (array)$m0;
            $sid   = pick($m, ['sender_id','from_id','user_id']);
            $who   = ($sid !== '' && $sid === $ME_ID) ? 'me' : 'them';
            $text  = pick($m, ['content','message','text','body'], '');

            $media = pick($m, [
              'media_url','url','file_url','attachment_url','attachment','media',
              'image_url','video_url',
              'file.path','file.url','image.path','image.url','video.path','video.url'
            ]);
            $type  = strtolower(pick($m, ['media_type','type','mime_type'], ''));
            if ($type === '' && $media !== '') $type = infer_type_from_url($media);

            $when  = pick($m, ['time_ago','created_at','created'], '');
            $dateKey = '';
            if (preg_match('~\b(\d{4}-\d{2}-\d{2})\b~', $when, $mm)) $dateKey = $mm[1];
            if ($dateKey && $dateKey !== $curDay) { $divider($dateKey); $curDay = $dateKey; }

            $u     = (array)($m['sender'] ?? []);
            $ava   = pick($u, ['avatar_url','avatar','profile_pic_url','profile_pic'], '');
            if ($who === 'them' && $ava === '') $ava = $PEER_AVA;

            $mediaOnly = $media !== '' && trim($text) === '';
      ?>
        <div class="dm-row <?=$who?>">
          <?php if ($who === 'them'): ?><img class="dm-ava-sm" src="<?= h($ava ?: default_avatar_data_uri()) ?>" alt=""><?php endif; ?>
          <div class="dm-bubble<?= $mediaOnly ? ' only-media' : '' ?>">
            <?php if ($media): ?>
              <?php if (($type ?: infer_type_from_url($media)) === 'video'): ?>
                <figure><video src="<?=h($media)?>" controls playsinline></video></figure>
              <?php else: ?>
                <figure><a href="<?=h($media)?>" target="_blank" rel="noopener"><img src="<?=h($media)?>" alt=""></a></figure>
              <?php endif; ?>
            <?php endif; ?>
            <?php if (trim($text)!==''): ?><?=nl2br(h($text))?><?php endif; ?>
          </div>
          <div class="dm-time" title="<?= h($when) ?>"><?=h($when)?></div>
        </div>
      <?php endforeach; } ?>
    </div>

    <?php if ($peer): ?>
    <form id="composer" class="card dm-input" style="padding:10px" enctype="multipart/form-data" aria-label="Message composer">
      <?php csrf_field(); ?>
      <div class="uploader" style="margin-bottom:8px">
        <input id="file" type="file" accept="image/jpeg,image/png,image/webp,video/mp4" style="display:none">
        <button id="btn-attach" class="btn out icon" type="button" title="Attach file" aria-label="Attach file">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M7 13v-2l7-7 2 2-7 7H7zm0 0v6a4 4 0 0 0 8 0v-7"/></svg>
          Attach
        </button>
        <span id="file-pill" class="file-pill" style="display:none"></span>
        <button id="btn-clear" class="btn out icon" type="button" style="display:none" aria-label="Remove attachment">Remove</button>
      </div>
      <div style="display:flex;gap:8px">
        <textarea id="msg" rows="2" class="field" placeholder="Message… (Enter to send · Shift+Enter for newline)"></textarea>
        <button class="btn" type="submit" id="btn-send" aria-label="Send">Send</button>
      </div>
    </form>
    <?php endif; ?>
  </div>
</div>

<script>
(() => {
const API_BASE = <?= json_encode(API_BASE_URL) ?>;
const TOKEN    = <?= json_encode(web_token()) ?>;
const PEER     = <?= json_encode($peer) ?>;
const CONV_ID  = <?= json_encode($CONV_ID) ?>;
const ME_ID    = <?= json_encode($ME_ID) ?>;
const PEER_AVA = <?= json_encode($PEER_AVA) ?>;
const DEF_AVA  = (window.DEF_AVA || '');

const EP_LIST       = API_BASE + 'messages_list.php';
const EP_SEND       = API_BASE + 'messages_send.php';
const EP_SEND_MEDIA = API_BASE + 'messages_send_media.php';

const threadEl = document.getElementById('thread');
const listEl   = document.getElementById('list');
const qEl      = document.getElementById('q');

const formEl   = document.getElementById('composer');
const msgEl    = document.getElementById('msg');
const fileEl   = document.getElementById('file');
const pillEl   = document.getElementById('file-pill');
const attachBtn= document.getElementById('btn-attach');
const clearBtn = document.getElementById('btn-clear');
const sendBtn  = document.getElementById('btn-send');

function esc(s){ return String(s??'').replace(/[&<>"']/g, m=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;', "'":'&#39;' }[m])); }
function inferType(url){
  const p=(url||'').split('?')[0].toLowerCase();
  if(/\.(mp4|mov|webm)$/.test(p))return'video';
  if(/\.(jpg|jpeg|png|webp|gif|bmp|avif)$/.test(p))return'image';
  return'';
}
function mediaHTML(url, type){
  if (!url) return '';
  const t = (type || inferType(url)).toLowerCase();
  if (t === 'video') return `<figure><video src="${esc(url)}" controls playsinline></video></figure>`;
  return `<figure><a href="${esc(url)}" target="_blank" rel="noopener"><img src="${esc(url)}" alt=""></a></figure>`;
}
function bubbleHTML(m, sending=false){
  const me  = (m.senderId && m.senderId === ME_ID);
  const ava = !me ? (m.avatar || PEER_AVA || DEF_AVA) : '';
  const hasMedia = !!(m.media && String(m.media).trim());
  const hasText  = !!(m.text && m.text.trim());
  const bubbleClass = 'dm-bubble' + (sending ? ' sending' : '') + (hasMedia && !hasText ? ' only-media' : '');
  const mediaBlock = hasMedia ? mediaHTML(m.media, m.type) : '';
  const textBlock  = hasText ? esc(m.text).replace(/\n/g,'<br>') : '';
  return `
    <div class="dm-row ${me ? 'me' : 'them'}">
      ${me ? '' : `<img class="dm-ava-sm" src="${esc(ava)}" alt="">`}
      <div class="${bubbleClass}">${mediaBlock}${textBlock}</div>
      <div class="dm-time" title="${esc(m.when||'')}">${esc(m.when||'')}</div>
    </div>`;
}

/* List filter */
if (qEl && listEl){
  const deb = (fn,ms)=>{let t;return (...a)=>{clearTimeout(t);t=setTimeout(()=>fn(...a),ms)}};
  const apply = ()=>{
    const q = (qEl.value||'').trim().toLowerCase();
    listEl.querySelectorAll('.row').forEach(r=>{
      if (!q) { r.style.display='flex'; return; }
      const n = r.getAttribute('data-name')||'';
      const p = r.getAttribute('data-prev')||'';
      r.style.display = (n.includes(q)||p.includes(q)) ? 'flex' : 'none';
    });
  };
  qEl.addEventListener('input', deb(apply, 120));
}

/* Thread refresh */
function getPath(obj, path){ return path.split('.').reduce((c,k)=> (c && typeof c==='object') ? c[k] : undefined, obj); }
function firstNonEmpty(obj, paths){
  for (const p of paths){
    const v = p.includes('.') ? getPath(obj, p) : obj[p];
    if (v !== undefined && v !== null && String(v).trim() !== '') return String(v);
  }
  return '';
}
function normaliseMessages(j){
  const arr = Array.isArray(j?.messages) ? j.messages : (Array.isArray(j?.items) ? j.items : []);
  return arr.map(m => {
    const senderId = firstNonEmpty(m, ['sender_id','from_id','user_id']);
    const text     = firstNonEmpty(m, ['content','message','text','body']);
    const when     = firstNonEmpty(m, ['time_ago','created_at','created']);
    const media    = firstNonEmpty(m, [
      'media_url','url','file_url','attachment_url','attachment','media',
      'image_url','video_url',
      'file.url','file.path','image.url','image.path','video.url','video.path'
    ]);
    const type     = (firstNonEmpty(m, ['media_type','type','mime_type']) || inferType(media)).toLowerCase();
    const avatar   = firstNonEmpty(m.sender||{}, ['avatar_url','avatar','profile_pic_url','profile_pic']);
    return {senderId, text, when, type, media, avatar};
  });
}
function scrollToBottom(){ if (threadEl) threadEl.scrollTop = threadEl.scrollHeight + 2000; }
let lastRenderKey = '';

async function loadThread(){
  if (!threadEl || (!PEER && !CONV_ID)) return;
  const tokenQS = 'token=' + encodeURIComponent(TOKEN);
  let r = null;

  if (CONV_ID) for (const k of ['conversation_id','thread_id','chat_id','id','thread']) {
    try { r = await fetch(`${EP_LIST}?${tokenQS}&${k}=${encodeURIComponent(CONV_ID)}`); } catch(_) {}
    if (r && r.ok) break;
  }
  if ((!r || !r.ok) && PEER) for (const k of ['peer_id','other_user_id','to_user_id','recipient_id','peer','other','to','recipient']) {
    try { r = await fetch(`${EP_LIST}?${tokenQS}&${k}=${encodeURIComponent(PEER)}`); } catch(_) {}
    if (r && r.ok) break;
  }
  if (!r || !r.ok) return;

  const j = await r.json().catch(()=> ({}));
  const list = normaliseMessages(j);
  const key  = JSON.stringify(list.map(m=>[m.senderId,m.text,m.media,m.when]).slice(-20));
  if (key === lastRenderKey) return;
  lastRenderKey = key;

  const day = (w)=>{ const m = String(w||'').match(/\b(\d{4}-\d{2}-\d{2})\b/); return m?m[1]:''; };
  let html = '';
  let curDay = '';
  for (const m of list){
    const d = day(m.when);
    if (d && d!==curDay){ html += `<div class="dm-divider"><span>${esc(d)}</span></div>`; curDay=d; }
    html += bubbleHTML(m, false);
  }
  if (!html) html = '<div class="dm-prev" style="padding:12px">No messages.</div>';
  threadEl.innerHTML = html;
  scrollToBottom();
}

/* Composer UX */
function autosize(){
  if (!msgEl) return;
  msgEl.style.height='auto';
  msgEl.style.height = Math.min(160, Math.max(44, msgEl.scrollHeight)) + 'px';
}
if (msgEl){
  msgEl.addEventListener('input', autosize);
  msgEl.addEventListener('keydown', (e)=>{
    if (e.key === 'Enter' && !e.shiftKey){
      e.preventDefault();
      sendBtn?.click();
    }
  });
  autosize();
}

/* Drag & drop / paste attach */
if (formEl){
  ['dragenter','dragover'].forEach(ev => formEl.addEventListener(ev, e=>{ e.preventDefault(); e.stopPropagation(); formEl.classList.add('drop'); }));
  ['dragleave','drop'].forEach(ev => formEl.addEventListener(ev, e=>{ e.preventDefault(); e.stopPropagation(); formEl.classList.remove('drop'); }));
  formEl.addEventListener('drop', e=>{
    const f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
    if (f){ fileEl.files = e.dataTransfer.files; showPill(); }
  });
  formEl.addEventListener('paste', e=>{
    const items = e.clipboardData && e.clipboardData.items;
    if (!items) return;
    for (const it of items){
      if (it.kind === 'file'){
        const f = it.getAsFile();
        if (f){ const dt = new DataTransfer(); dt.items.add(f); fileEl.files = dt.files; showPill(); break; }
      }
    }
  });
}

/* attach/remove */
function showPill(){
  const f = fileEl.files && fileEl.files[0];
  if (f) { pillEl.textContent = f.name + ' • ' + Math.ceil(f.size/1024) + ' KB'; pillEl.style.display='inline-block'; clearBtn.style.display='inline-flex'; }
  else   { pillEl.style.display='none'; clearBtn.style.display='none'; }
}
if (attachBtn && fileEl) attachBtn.addEventListener('click', ()=> fileEl.click());
if (fileEl) fileEl.addEventListener('change', showPill);
if (clearBtn) clearBtn.addEventListener('click', ()=>{ fileEl.value=''; showPill(); });

/* send */
async function sendTextMessage(text){
  const body = new URLSearchParams({ receiver_id: PEER||'', conversation_id: CONV_ID||'', content: text, token: TOKEN });
  const r = await fetch(EP_SEND, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'}, body });
  if (!r.ok) return false;
  const ct = r.headers.get('content-type') || '';
  if (!ct.includes('json')) return true;
  try { const j = await r.json(); return !!(j && (j.ok === true || j.status === 'ok')); } catch { return true; }
}
async function sendMediaMessage(file, caption){
  const fd = new FormData();
  fd.append('file', file);
  if (caption) fd.append('caption', caption);
  if (CONV_ID) fd.append('conversation_id', CONV_ID); else if (PEER) fd.append('receiver_id', PEER);
  fd.append('token', TOKEN);
  const r = await fetch(EP_SEND_MEDIA, { method:'POST', body: fd });
  if (!r.ok) return false;
  const ct = r.headers.get('content-type') || '';
  if (!ct.includes('json')) return true;
  try { const j = await r.json(); return !!(j && (j.ok === true || j.status === 'ok')); } catch { return true; }
}

if (formEl && msgEl) {
  formEl.addEventListener('submit', async (e)=>{
    e.preventDefault();
    const txt = (msgEl.value || '').trim();
    const f = fileEl.files && fileEl.files[0];
    if (!txt && !f) return;

    // optimistic bubble (right column only; no viewport overlap)
    const url = f ? URL.createObjectURL(f) : '';
    const t   = f ? (/^video\//.test(f.type) ? 'video' : 'image') : '';
    const when = 'now';
    const frag = document.createElement('div');
    frag.innerHTML = bubbleHTML({senderId:ME_ID, text:txt, when, media:url, type:t, avatar:''}, true);
    threadEl.appendChild(frag.firstElementChild);
    threadEl.scrollTop = threadEl.scrollHeight;

    // reset UI
    msgEl.value=''; autosize();
    pillEl.style.display='none'; clearBtn.style.display='none';

    const ok = f ? await sendMediaMessage(f, txt) : await sendTextMessage(txt);
    if (!ok) { alert('Failed to send. Please try again.'); }
    await loadThread();

    try{ if(f) URL.revokeObjectURL(url); }catch{}
    fileEl.value='';
  });
}

/* init */
loadThread();
setInterval(loadThread, 6000);
})();
</script>

<?php render_footer();
