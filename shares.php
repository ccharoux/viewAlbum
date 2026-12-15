<?php
// shares.php - liste des liens de partage en cours (super-admin).
// Pour chaque partage : titre, nombre de fichiers, dates, apercu, et boutons
// Copier le lien / Ouvrir / Supprimer. Les partages sont les fichiers de
// cache/shares (cf. share_load / share_file dans bootstrap.php).
require __DIR__ . '/bootstrap.php';

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');

if (!$_super && empty($_SESSION['ever_super'])) {
    http_response_code(403);
    echo '<!doctype html><meta charset="UTF-8"><p style="font-family:system-ui;padding:24px">'
       . 'R&eacute;serv&eacute; au super-administrateur. Ouvrez viewAlbum avec le mot de passe super-admin.</p>';
    exit;
}

if (empty($_SESSION['shares_csrf'])) $_SESSION['shares_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['shares_csrf'];

// Suppression d'un partage (formulaire POST de cette page).
$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tok = (string)($_POST['del'] ?? '');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $flash = 'Requ&ecirc;te refus&eacute;e, rechargez la page.';
    } elseif (preg_match('/^[a-f0-9]{24}$/', $tok) && ($f = share_file($tok)) !== null) {
        @unlink($f);
        header('Location: shares.php?deleted=1');
        exit;
    }
}
if (isset($_GET['deleted'])) $flash = 'Lien supprim&eacute; : il ne fonctionne plus.';

// Liste des partages valides (share_load supprime au passage les expires).
$shares = [];
foreach ((@scandir(share_dir()) ?: []) as $name) {
    if (!preg_match('/([a-f0-9]{24})\.json$/', $name, $m)) continue;
    $S = share_load($m[1]);
    if (!$S) continue;
    $S['token'] = $m[1];
    $shares[] = $S;
}
usort($shares, function ($a, $b) { return (int)$b['created'] - (int)$a['created']; });

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?><!doctype html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Liens partag&eacute;s &mdash; viewAlbum</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
  :root{ --amber-bg:#e8cfa6; --amber-line:#cda368; --btn:#f0dcbb; --btn-line:#cba063;
    --active:#b5651d; --ink:#5a3a1a; --ink-soft:#7a5a37; --page:#faf5ec; --card-line:#e6dcc9; }
  *{box-sizing:border-box}
  body{margin:0;background:var(--page);color:#3a2c1a;
    font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;padding:24px 16px 60px}
  .wrap{max-width:920px;margin:0 auto}
  h1{font-size:1.5rem;margin:0 0 4px}
  .lede{color:var(--ink-soft);margin:0 0 20px}
  .flash{background:#fff7e8;border:1px solid #f0dcae;border-left:4px solid var(--active);
    border-radius:8px;padding:10px 14px;margin:0 0 16px}
  .empty{color:var(--ink-soft);font-style:italic}
  .share{display:flex;gap:14px;align-items:center;background:#fff;border:1px solid var(--card-line);
    border-radius:10px;padding:12px 14px;margin-bottom:10px}
  .share img{width:64px;height:64px;object-fit:cover;border-radius:6px;background:var(--amber-bg);flex:0 0 auto}
  .info{flex:1 1 auto;min-width:0}
  .info h2{margin:0;font-size:1rem;color:var(--ink);overflow-wrap:anywhere}
  .meta{color:var(--ink-soft);font-size:.85rem}
  .meta .soon{color:#a12a1a;font-weight:600}
  .actions{display:flex;gap:6px;flex-wrap:wrap;flex:0 0 auto}
  .actions form{margin:0}
  .btn{display:inline-flex;align-items:center;gap:6px;background:var(--btn);border:1px solid var(--btn-line);
    border-radius:8px;padding:6px 10px;color:var(--ink);font:inherit;font-size:.85rem;cursor:pointer;
    text-decoration:none;white-space:nowrap}
  .btn:hover{background:var(--amber-bg)}
  .btn.primary{background:var(--active);border-color:#8f4d14;color:#fff}
  .btn.danger{color:#a12a1a}
  @media (max-width:640px){
    .share{flex-wrap:wrap}
    .actions{width:100%}
  }
</style>
</head>
<body>
<div class="wrap">
  <h1>Liens partag&eacute;s</h1>
  <p class="lede">Partages de photos filtr&eacute;es en cours. Chaque lien expire automatiquement 30 jours apr&egrave;s sa cr&eacute;ation.</p>
  <?php if ($flash): ?><p class="flash"><?=$flash?></p><?php endif; ?>

  <?php if (!$shares): ?>
    <p class="empty">Aucun lien de partage en cours.</p>
  <?php endif; ?>

  <?php foreach ($shares as $S):
      $items = $S['items'];
      $nVid  = count(array_filter($items, function ($it) { return !empty($it['v']); }));
      $nImg  = count($items) - $nVid;
      $first = $items[0]['f'] ?? '';
      $daysLeft = (int)ceil(((int)$S['expires'] - time()) / 86400);
      $title = ($S['title'] ?? '') !== '' ? $S['title'] : 'Partage sans titre';
  ?>
    <div class="share">
      <img loading="lazy" alt="" src="thumb.php?w=120&amp;f=<?=$h(rawurlencode($first))?>">
      <div class="info">
        <h2><?=$h($title)?></h2>
        <div class="meta">
          <?=$nImg?> photo(s)<?=$nVid ? ", $nVid vid&eacute;o(s)" : ''?>
          &middot; cr&eacute;&eacute; le <?=date('d/m/Y', (int)$S['created'])?>
          &middot; <span class="<?=$daysLeft <= 3 ? 'soon' : ''?>">expire le <?=date('d/m/Y', (int)$S['expires'])?> (<?=$daysLeft?> j)</span>
        </div>
      </div>
      <div class="actions">
        <button type="button" class="btn primary" data-copy="<?=$h($S['token'])?>"><i class="fa-regular fa-copy"></i> Copier le lien</button>
        <a class="btn" href="share.php?s=<?=$h($S['token'])?>" target="_blank" rel="noopener"><i class="fa-solid fa-up-right-from-square"></i> Ouvrir</a>
        <form method="post" onsubmit="return confirm('Supprimer ce lien ? Il ne fonctionnera plus pour personne.')">
          <input type="hidden" name="csrf" value="<?=$h($csrf)?>">
          <input type="hidden" name="del" value="<?=$h($S['token'])?>">
          <button type="submit" class="btn danger"><i class="fa-solid fa-trash"></i> Supprimer</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<script>
  // Copier le lien : adresse absolue de share.php, calculee depuis cette page.
  document.querySelectorAll('[data-copy]').forEach(btn => {
    btn.addEventListener('click', async () => {
      const url = new URL('share.php?s=' + btn.dataset.copy, location.href).href;
      const label = btn.innerHTML;
      try {
        await navigator.clipboard.writeText(url);
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Lien copié';
        setTimeout(() => { btn.innerHTML = label; }, 2000);
      } catch (e) {
        prompt('Lien :', url);
      }
    });
  });
</script>
</body>
</html>
