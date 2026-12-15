<?php
// share.php - page publique d'un partage (selection filtree figee).
// Usage : share.php?s=<jeton>   (cree par api.php?action=share_create)
// Le destinataire ne voit QUE les fichiers du partage : pas d'arbre, pas de
// menu, aucun lien vers viewAlbum. Miniatures / videos / telechargements
// passent par thumb.php, media.php, transcode.php et download.php avec ?s=,
// controles dans bootstrap.php ($_share).
require __DIR__ . '/bootstrap.php';

$token = (string)($_GET['s'] ?? '');
$S = share_load($token);

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');

if (!$S) {
    http_response_code(404);
    echo "<!doctype html>\n<html lang=\"fr\"><head><meta charset=\"UTF-8\">"
       . "<title>Lien expir&eacute;</title>"
       . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">"
       . "<style>html,body{margin:0;height:100%}"
       . "body{display:flex;align-items:center;justify-content:center;"
       . "background:#1a1a1d;color:#a0a0a8;"
       . "font:16px/1.6 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;"
       . "text-align:center;padding:24px}p{margin:0}</style>"
       . "</head><body><p>Ce lien de partage n'existe pas ou a expir&eacute;.</p></body></html>";
    exit;
}

// Droits d'affichage : figes a la creation ; anciens partages = default_opts.
$O = is_array($S['opts'] ?? null)
   ? share_view_opts($S['opts'])
   : share_view_opts((array)($_global['default_opts'] ?? []));

// share.php?s=<jeton>&meta=<fichier> : infos d'une photo du partage pour
// l'info-bulle et la vue en grand (lieu, GPS, mots-cles, ages), comme
// api.php?action=photo mais limite aux fichiers du partage et aux infos
// que le groupe createur montre (cf. $O).
if (isset($_GET['meta'])) {
    $f = (string)$_GET['meta'];
    header('Content-Type: application/json; charset=UTF-8', true);
    if (!in_array($f, array_column($S['items'], 'f'), true) || !is_file($f)) {
        http_response_code(404);
        echo '{"error":"not found"}';
        exit;
    }
    $img = is_image($f);
    $out = [];
    if ($O['tt_date']) {
        $city = ($img && function_exists('photo_city')) ? photo_city($f) : null;
        if ($city) $out['city'] = $city;
        // Lien carte : coords de la base (GPS pose via viewAlbum compris),
        // repli EXIF ; seulement si le groupe createur a la carte.
        if ($O['map']) {
            $lat = null; $lng = null;
            $db = db_get();
            if ($db) {
                $st = $db->prepare("SELECT lat, lng FROM photo WHERE path=?");
                $st->execute([$f]);
                $r = $st->fetch(PDO::FETCH_ASSOC);
                if ($r && $r['lat'] !== null && $r['lng'] !== null) {
                    $lat = (float)$r['lat']; $lng = (float)$r['lng'];
                }
            }
            if ($lat === null && $img) list($lat, $lng) = db_extract_gps($f);
            if ($lat !== null && $lng !== null) {
                $out['lat'] = round($lat, 6);
                $out['lng'] = round($lng, 6);
            }
        }
    }
    if ($img && ($O['tt_iptc'] || $O['tt_age'])) {
        $kw = iptc_kw_cached($f);
        // Date de prise de vue (memes replis que action_photo) pour les ages.
        $date = null;
        if ($O['tt_age']) {
            $exif = exif_data($f);
            $date = $exif['date'] ?? date_from_filename(basename($f));
        }
        $tags = [];
        foreach ($kw as $k) {
            $a = $date ? geneal_age_for_keyword($k, $date) : null;
            if ($a && $O['tt_age']) $tags[] = ['k' => $k, 'name' => $a['name'], 'age' => $a['age']];
            elseif ($O['tt_iptc'])  $tags[] = ['k' => $k];
        }
        if ($tags) $out['tags'] = $tags;
    }
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$title = $S['title'] !== '' ? $S['title'] : 'Photos partagées';
$items = array_map(function ($it) {
    return [
        'f'  => (string)$it['f'],
        'n'  => (string)$it['n'],
        'v'  => (int)($it['v'] ?? 0),
        'w'  => (int)($it['w'] ?? 0),
        'h'  => (int)($it['h'] ?? 0),
        'ts' => (int)($it['ts'] ?? 0),
    ];
}, $S['items']);
// Fichiers supprimes depuis la creation du partage : on ne les montre plus.
$items = array_values(array_filter($items, function ($it) use ($BASE_DIR) {
    return is_file("$BASE_DIR/{$it['f']}");
}));
$expires = (int)$S['expires'];
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
           | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?><!doctype html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title><?=htmlspecialchars($title, ENT_QUOTES, 'UTF-8')?></title>
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#1a1a1d">
<meta name="robots" content="noindex, nofollow">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe.css">
<style>
  :root { --bg:#1a1a1d; --fg:#e8e8ec; --muted:#a0a0a8; --tile:#26262b; }
  html, body { margin:0; background:var(--bg); color:var(--fg);
    font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif; }
  header { padding:16px 16px 8px; }
  h1 { margin:0; font-size:20px; font-weight:600; }
  .sub { color:var(--muted); font-size:13px; margin-top:2px; }
  .grid { display:grid; gap:4px; padding:8px 16px 24px;
    grid-template-columns:repeat(auto-fill, minmax(150px, 1fr)); }
  @media (max-width:480px) { .grid { grid-template-columns:repeat(3, 1fr); gap:2px; padding:4px 2px 16px; } }
  .tile { position:relative; aspect-ratio:1; background:var(--tile); overflow:hidden;
    cursor:pointer; border:0; padding:0; display:block; width:100%; }
  .tile img { width:100%; height:100%; object-fit:cover; display:block; }
  .tile .play { position:absolute; inset:0; display:flex; align-items:center; justify-content:center;
    color:#fff; font-size:28px; text-shadow:0 1px 6px rgba(0,0,0,.7); pointer-events:none; }
  .tile .dur { position:absolute; right:4px; bottom:4px; background:rgba(0,0,0,.6); color:#fff;
    font-size:11px; padding:1px 5px; border-radius:3px; }
  .pswp__caption { position:absolute; left:0; right:0; bottom:0; padding:10px 16px;
    text-align:center; color:#ddd; font-size:13px; background:linear-gradient(transparent, rgba(0,0,0,.6));
    pointer-events:none; }
  .pswp__caption a { pointer-events:auto; }
  .pswp__button--dl { color:#fff; font-size:18px; }
  /* Lieu + mots-cles : memes styles que l'info-bulle / la legende de viewAlbum
     (assets/app.css, #tooltip et .pswp__caption). */
  .geo { color:#fff; }
  .map-link { color:#7fb8ff; text-decoration:none; margin-left:6px; padding:2px 4px; }
  .map-link:hover { color:#fff; }
  .iptc { margin-top:4px; display:flex; flex-wrap:wrap; gap:3px; justify-content:center; }
  .iptc-tag { background:rgba(255,255,255,0.12); color:#fff; padding:1px 7px; border-radius:8px; font-size:11px; }
  .iptc-person { background:rgba(245,180,0,0.2); color:#f5b400; font-weight:500; }
  .iptc-age { font-weight:normal; color:#e8e8ea; margin-left:2px; }
  #tooltip { position:fixed; z-index:1000; background:rgba(20,20,25,.96); color:#e8e8ea;
    border:1px solid #3a3a42; border-radius:6px; padding:8px 12px; font-size:12px; line-height:1.45;
    box-shadow:0 4px 18px rgba(0,0,0,.5); pointer-events:none; max-width:320px; display:none; }
  #tooltip.show { display:block; }
  #tooltip.touch { pointer-events:auto; }
  #tooltip .tt-date { color:#fff; font-weight:700; font-size:13px; }
  #tooltip .tt-meta { color:#c8c8cc; }
  #tooltip .iptc { justify-content:flex-start; }
  #tooltip .iptc-tag { background:#1a1a1d; border:1px solid #3a3a42; color:#c8c8cc; padding:1px 6px; }
  #tooltip .iptc-person { background:rgba(245,180,0,0.2); color:#f5b400; }
  /* Ecrans tactiles (info-bulle sur appui long) : plus grand, comme viewAlbum. */
  @media (hover: none) {
    #tooltip { font-size:15px; max-width:86vw; padding:12px 16px; line-height:1.5; }
    #tooltip .tt-date { font-size:17px; }
    #tooltip .iptc { gap:6px; margin-top:6px; }
    #tooltip .iptc-tag { font-size:15px; padding:5px 11px; border-radius:10px; }
    .map-link { font-size:18px; padding:4px 8px; }
    .pswp__caption .iptc-tag { font-size:13px; padding:3px 9px; }
  }
</style>
</head>
<body>
<header>
  <h1><?=htmlspecialchars($title, ENT_QUOTES, 'UTF-8')?></h1>
  <div class="sub"><?=count($items)?> photo(s) / vid&eacute;o(s) &middot; lien valable jusqu'au <?=date('d/m/Y', $expires)?></div>
</header>
<main id="grid" class="grid"></main>
<div id="tooltip"></div>

<script type="module">
import PhotoSwipeLightbox from 'https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe-lightbox.esm.min.js';
import PhotoSwipe from 'https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe.esm.min.js';

const TOKEN = <?=json_encode($token, $jsonFlags)?>;
const ITEMS = <?=json_encode($items, $jsonFlags)?>;

const q = (f) => 's=' + encodeURIComponent(TOKEN) + '&f=' + encodeURIComponent(f);
const thumbUrl = (f, w) => 'thumb.php?w=' + w + '&' + q(f);
const esc = (s) => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const fmtDate = (ts) => ts ? new Date(ts * 1000).toLocaleString('fr-FR',
  { day:'numeric', month:'long', year:'numeric', hour:'2-digit', minute:'2-digit' }) : '';

// --- Infos photo (lieu, carte, mots-cles, ages) : chargees a la demande ---
const metaCache = new Map();
function getMeta(f) {
  if (!metaCache.has(f)) {
    metaCache.set(f, fetch('share.php?s=' + encodeURIComponent(TOKEN) + '&meta=' + encodeURIComponent(f))
      .then(r => r.ok ? r.json() : {}).catch(() => ({})));
  }
  return metaCache.get(f);
}
// Age a la date de la photo (meme format que ageStr() de viewAlbum).
function ageStr(a) {
  if (!a) return '';
  const parts = [];
  if (a.y) parts.push(a.y + ' an' + (a.y > 1 ? 's' : ''));
  if (a.m && a.y < 20) parts.push(a.m + ' mois');
  if (!a.y && !a.m && a.d) parts.push(a.d + ' jour' + (a.d > 1 ? 's' : ''));
  if (!parts.length) return a.neg ? '\xE0 naitre' : 'Naissance';
  return (a.neg ? '- ' : '') + parts.join(' et ');
}
const mapUrl = (m) => 'https://www.openstreetmap.org/?mlat=' + m.lat + '&mlon=' + m.lng
                    + '#map=16/' + m.lat + '/' + m.lng;
function geoHTML(m) {
  if (!m.city && m.lat == null) return '';
  let h = m.city ? '<span class="geo">📍 ' + esc(m.city) + '</span>' : '';
  if (m.lat != null) {
    h += '<a class="map-link" href="' + esc(mapUrl(m)) + '" target="_blank" rel="noopener"'
       + ' title="Voir sur la carte"><i class="fa-solid fa-map-location-dot"></i></a>';
  }
  return h;
}
function tagsHTML(m) {
  if (!m.tags || !m.tags.length) return '';
  return '<div class="iptc">' + m.tags.map(t => t.age
    ? '<span class="iptc-tag iptc-person">' + esc(t.name)
      + ' <span class="iptc-age">(' + esc(ageStr(t.age)) + ')</span></span>'
    : '<span class="iptc-tag">' + esc(t.k) + '</span>').join('') + '</div>';
}

// --- Info-bulle : survol a la souris, appui long au doigt (comme viewAlbum) ---
const tip = document.getElementById('tooltip');
let tipEl = null;
function tipHTML(it, m) {
  const meta = [];
  if (it.ts) meta.push('<span class="tt-date">' + esc(fmtDate(it.ts)) + '</span>');
  const g = geoHTML(m);
  if (g) meta.push(g);
  return (meta.length ? '<div class="tt-meta">' + meta.join('<br>') + '</div>' : '')
       + tagsHTML(m);
}
function showTip(x, y, html, touch) {
  if (!html) { hideTip(); return; }
  tip.innerHTML = html;
  tip.classList.toggle('touch', !!touch);
  tip.classList.add('show');
  const r = tip.getBoundingClientRect();
  let left = x + 14, top = y + 14;
  if (left + r.width  > innerWidth  - 8) left = x - r.width - 14;
  if (top  + r.height > innerHeight - 8) top  = y - r.height - 14;
  tip.style.left = Math.max(4, left) + 'px';
  tip.style.top  = Math.max(4, top)  + 'px';
}
function hideTip() { tipEl = null; tip.classList.remove('show'); }
addEventListener('scroll', hideTip, true);
addEventListener('blur', hideTip);

const canHover = matchMedia('(hover: hover)').matches;
function attachTip(el, it) {
  if (canHover) {
    el.addEventListener('pointerenter', async (ev) => {
      if (ev.pointerType && ev.pointerType !== 'mouse') return;
      tipEl = el;
      const m = await getMeta(it.f);
      if (tipEl === el) showTip(ev.clientX, ev.clientY, tipHTML(it, m));
    });
    el.addEventListener('pointermove', (ev) => {
      if (tipEl === el && tip.classList.contains('show')) showTip(ev.clientX, ev.clientY, tip.innerHTML);
    });
    el.addEventListener('pointerleave', () => { if (tipEl === el) hideTip(); });
    return;
  }
  // Appui long (~0,5 s) : affiche l'info-bulle (lien carte cliquable) ; un tap
  // simple ouvre toujours la vue en grand. Un glissement annule.
  let timer = null, sx = 0, sy = 0;
  const clear = () => { if (timer) { clearTimeout(timer); timer = null; } };
  el.addEventListener('pointerdown', (ev) => {
    if (ev.pointerType === 'mouse') return;
    sx = ev.clientX; sy = ev.clientY;
    clear();
    timer = setTimeout(async () => {
      timer = null;
      const m = await getMeta(it.f);
      showTip(sx, sy, tipHTML(it, m), true);
      // Le clic qui termine l'appui long ne doit pas ouvrir la photo.
      const kill = (e) => { e.stopPropagation(); e.preventDefault(); };
      el.addEventListener('click', kill, { capture: true, once: true });
      setTimeout(() => el.removeEventListener('click', kill, true), 800);
      // Prochain toucher hors de l'info-bulle : on la ferme.
      setTimeout(() => {
        const dismiss = (e) => {
          if (tip.contains(e.target)) return;
          hideTip();
          document.removeEventListener('pointerdown', dismiss, true);
        };
        document.addEventListener('pointerdown', dismiss, true);
      }, 0);
    }, 500);
  });
  el.addEventListener('pointermove', (ev) => {
    if (timer && (Math.abs(ev.clientX - sx) > 22 || Math.abs(ev.clientY - sy) > 22)) clear();
  });
  el.addEventListener('pointerup', clear);
  el.addEventListener('contextmenu', (e) => e.preventDefault());
}

// --- Grille ---
const grid = document.getElementById('grid');
ITEMS.forEach((it, i) => {
  const b = document.createElement('button');
  b.className = 'tile';
  b.type = 'button';
  b.innerHTML = '<img loading="lazy" alt="" src="' + esc(thumbUrl(it.f, 400)) + '">'
              + (it.v ? '<span class="play"><i class="fa-solid fa-circle-play"></i></span>' : '');
  b.addEventListener('click', () => { hideTip(); lightbox.loadAndOpen(i, slides); });
  attachTip(b, it);
  grid.appendChild(b);
});

// --- Slides (photos + videos, comme dans viewAlbum) ---
const slides = ITEMS.map(it => {
  if (it.v) {
    return {
      html: '<div class="pswp-video-wrap" style="position:absolute;inset:50px 0 60px;'
          + 'display:flex;align-items:center;justify-content:center">'
          + '<video controls playsinline preload="none" style="max-width:100%;max-height:100%"'
          + ' data-src="' + esc('media.php?' + q(it.f)) + '"'
          + ' data-fallback-src="' + esc('transcode.php?' + q(it.f)) + '"></video></div>',
      isVideo: true, it,
    };
  }
  const w = it.w || 1600, h = it.h || 1200;
  const dispW = Math.min(w, 1600);
  return { src: thumbUrl(it.f, 1600), width: dispW, height: Math.round(h * dispW / w), it };
});

function videoActivate(pswp) {
  pswp.element.querySelectorAll('.pswp-video-wrap video').forEach(v => v.pause());
  const slide = pswp.currSlide;
  if (!slide || !slide.data.isVideo || !slide.container) return;
  const v = slide.container.querySelector('video');
  if (!v) return;
  if (!v.getAttribute('src')) {
    v.dataset.fallback = '0';
    // Format non lisible par le navigateur (HEVC...) : flux transcode.
    v.onerror = () => {
      if (v.dataset.fallback === '1') return;
      v.dataset.fallback = '1';
      v.removeAttribute('src');
      v.load();
      v.autoplay = true;
      v.src = v.dataset.fallbackSrc;
      v.load();
    };
    // Glisser sur la barre de lecture = avancer dans la video, pas changer de slide.
    v.addEventListener('pointerdown', (ev) => {
      const r = v.getBoundingClientRect();
      if (ev.clientY > r.bottom - 60) ev.stopPropagation();
    });
    v.src = v.dataset.src;
  }
  v.play().catch(() => {});
}

const lightbox = new PhotoSwipeLightbox({
  pswpModule: () => Promise.resolve({ default: PhotoSwipe }),
  showHideAnimationType: 'fade',
  bgOpacity: 0.95,
});
lightbox.on('uiRegister', () => {
  lightbox.pswp.ui.registerElement({
    name: 'dl', order: 8, isButton: true, tagName: 'a',
    html: '<i class="fa-solid fa-download"></i>',
    onInit: (el, pswp) => {
      el.classList.add('pswp__button--dl');
      el.setAttribute('title', 'Télécharger');
      const upd = () => {
        const it = pswp.currSlide.data.it;
        el.href = 'download.php?' + q(it.f);
        el.setAttribute('download', it.n);
      };
      pswp.on('change', upd);
    },
  });
  lightbox.pswp.ui.registerElement({
    name: 'caption', order: 9, isButton: false, appendTo: 'root',
    onInit: (el, pswp) => {
      el.className = 'pswp__caption';
      // Le lien carte ne doit pas declencher le tap PhotoSwipe (zoom/fermeture).
      el.addEventListener('pointerdown', (e) => { if (e.target.closest('a')) e.stopPropagation(); });
      const upd = async () => {
        const it = pswp.currSlide.data.it;
        el.innerHTML = esc(fmtDate(it.ts));
        const m = await getMeta(it.f);
        if (pswp.currSlide.data.it !== it) return;   // slide changee entre-temps
        const g = geoHTML(m);
        el.innerHTML = esc(fmtDate(it.ts)) + (it.ts && g ? '  &middot;  ' : '') + g + tagsHTML(m);
      };
      pswp.on('change', upd);
    },
  });
});
lightbox.on('change', () => videoActivate(lightbox.pswp));
lightbox.on('contentAppend', ({ content }) => {
  if (content.data && content.data.isVideo) setTimeout(() => videoActivate(lightbox.pswp));
});
lightbox.on('close', () => {
  lightbox.pswp.element.querySelectorAll('.pswp-video-wrap video').forEach(v => {
    v.pause();
    v.removeAttribute('src');
    v.load();
  });
});
lightbox.init();
</script>
</body>
</html>
