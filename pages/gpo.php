<?php
$ad = ad();
$g = gpo();
$som = get('som');
if ($som !== '' && !str_ends_with(strtolower($som), strtolower($ad->baseDn))) $som = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($g) {
        $s = (string)post('som');
        $guid = (string)post('guid');
        switch ((string)post('action')) {
            case 'restore':
                $f = $_FILES['archive'] ?? null;
                if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Choisissez une archive .tar.gz.');
                $nm = trim((string)post('name'));
                if ($nm === '') throw new RuntimeException('Nom de la GPO restaurée requis.');
                $new = $g->restoreArchive($f['tmp_name'], $nm);
                return ["GPO « $nm » restaurée (non liée).", url('gpo_view', ['guid' => $new])];
            case 'create':
                $target = (string)post('target');
                if (!isset(GpoTarget::LABELS[$target])) throw new RuntimeException('Choisissez si la GPO vise des postes Windows ou Linux.');
                $new = $g->create((string)post('name'));
                GpoTarget::set($new, $target);
                if ($s !== '' && isset($_POST['linkhere'])) $g->link($s, $new);
                return ['GPO « ' . post('name') . ' » créée' . ($s !== '' && isset($_POST['linkhere']) ? ' et liée.' : '.'), url('gpo_view', ['guid' => $new])];
            case 'link':      $g->link($s, $guid); return 'GPO liée.';
            case 'unlink':    $g->unlink($s, $guid); return 'Lien supprimé (la GPO elle-même est conservée).';
            case 'enforce':   $g->setLinkFlag($s, $guid, Gpo::LINK_ENFORCED, post('on') === '1'); return 'Option « Appliqué » modifiée.';
            case 'linkstate': $g->setLinkFlag($s, $guid, Gpo::LINK_DISABLED, post('on') !== '1'); return 'État du lien modifié.';
            case 'up':        $g->moveLink($s, $guid, -1); return '';
            case 'down':      $g->moveLink($s, $guid, +1); return '';
            case 'block':     $g->setBlockInheritance($s, post('on') === '1'); return 'Blocage de l\'héritage modifié.';
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$ous = $ad->containers(false, true);
$all = $g->all();
$byGuid = [];
foreach ($all as $x) $byGuid[strtoupper($x['cn'][0])] = $x;
$links = $som !== '' ? $g->linksOf($som) : [];
$os = in_array(get('os'), ['windows', 'linux', 'none'], true) ? get('os') : '';
$osCount = ['windows' => 0, 'linux' => 0, 'none' => 0];
foreach ($all as $x) { $t = GpoTarget::get($x['cn'][0]); if ($t === null) $osCount['none']++; else { if ($t !== 'linux') $osCount['windows']++; if ($t !== 'windows') $osCount['linux']++; } }
$fits = function (string $guid) use ($os): bool {
    $t = GpoTarget::get($guid);
    return $os === '' || ($os === 'none' ? $t === null : ($t !== null && ($t === 'both' || $t === $os)));
};
$blocked = $som !== '' && $g->blocked($som);

page_start('Gestion des stratégies de groupe', 'gpo');
?>
<div class="split">
  <aside class="side">
    <div class="side-head"><strong>Forêt : <?= h(cfg('realm')) ?></strong></div>
    <?= tree_html([['label' => 'Objets de stratégie de groupe', 'href' => url('gpo'), 'icon' => 'gpo', 'sel' => $som === '', 'badge' => (string)count($all), 'attrs' => ['gporoot' => '1']]]) ?>
    <?= render_tree($ous, $ad->baseDn, $som, 'gpo', 'som') ?>
  </aside>

  <section class="content">
<?php if ($som === ''): ?>
    <div class="toolbar"><h1><?= icon('gpo') ?>Objets de stratégie de groupe</h1>
      <a class="btn" href="<?= h(url('rsop')) ?>">Qu'est-ce qui s'applique ?</a></div>
    <section class="panel">
      <form method="post" class="form inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="create">
        <input name="name" placeholder="Nom de la nouvelle GPO" required>
        <select name="target" required aria-label="Postes visés"><option value="">Pour quels postes ?</option><option value="windows">Postes Windows</option><option value="linux">Postes Linux</option><option value="both">Windows et Linux</option></select>
        <button class="btn primary">Créer une GPO</button>
      </form>
      <details class="mt8"><summary class="small"><strong>Restaurer une sauvegarde (.tar.gz)…</strong></summary>
        <form method="post" class="form inline-form mt8" enctype="multipart/form-data">
          <?= csrf_field() ?><input type="hidden" name="action" value="restore">
          <input type="file" name="archive" accept=".gz,.tgz,application/gzip" required>
          <input name="name" placeholder="Nom de la GPO restaurée" required>
          <button class="btn">Restaurer</button>
        </form>
        <p class="small muted">Archive produite par le bouton « Sauvegarder » d'une GPO. Une nouvelle GPO est créée avec ce contenu ; liez-la ensuite où il faut.</p>
      </details>
    </section>
    <nav class="os-filter">
      <?php foreach (['' => ['Toutes', count($all)], 'windows' => ['Windows', $osCount['windows']], 'linux' => ['Linux', $osCount['linux']], 'none' => ['À classer', $osCount['none']]] as $k => [$l, $n]):
          if ($k === 'none' && !$n) continue; ?>
        <a href="<?= h(url('gpo', $k === '' ? [] : ['os' => $k])) ?>" class="<?= $os === $k ? 'active ' : '' ?>osf-<?= $k ?: 'all' ?>"><?= h($l) ?> <span class="count"><?= $n ?></span></a>
      <?php endforeach; ?>
    </nav>
    <p class="muted small">Glissez une GPO sur le domaine ou une OU de l'arborescence pour l'y lier.</p>
    <table class="grid dnd"><thead><tr><th>Nom</th><th>Postes</th><th>État</th><th>Version (Util. / Ord.)</th><th>Modifiée</th></tr></thead><tbody>
    <?php foreach ($all as $x): if (!$fits($x['cn'][0])) continue; $ver = Gpo::versions((int)($x['versionnumber'][0] ?? 0)); ?>
      <tr draggable="true" data-gpo="<?= h($x['cn'][0]) ?>" data-name="<?= h($x['displayname'][0] ?? $x['cn'][0]) ?>" data-flags="<?= (int)($x['flags'][0] ?? 0) ?>"><td><a draggable="false" href="<?= h(url('gpo_view', ['guid' => $x['cn'][0]])) ?>"><?= icon('gpo') ?><?= h($x['displayname'][0] ?? $x['cn'][0]) ?></a></td>
          <td class="nowrap"><?= GpoTarget::badge(GpoTarget::get($x['cn'][0])) ?></td>
          <td><?= h(Gpo::statusLabel((int)($x['flags'][0] ?? 0))) ?></td>
          <td><?= $ver['user'] ?> / <?= $ver['machine'] ?></td>
          <td><?= h(AD::genTime($x['whenchanged'][0] ?? '')) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>

<?php else: $somName = strcasecmp($som, $ad->baseDn) === 0 ? cfg('realm') : AD::rdnValue($som); ?>
    <div class="toolbar">
      <h1><?= icon(strcasecmp($som, $ad->baseDn) === 0 ? 'domain' : 'ou') ?><?= h($somName) ?></h1>
      <div class="actions">
        <?= post_button('block', $blocked ? 'Rétablir l\'héritage' : 'Bloquer l\'héritage', ['som' => $som, 'on' => $blocked ? '0' : '1'], '', $blocked ? 'warnbtn' : '') ?>
      </div>
    </div>
    <?php if ($blocked): ?><div class="flash warn">L'héritage des stratégies est bloqué sur ce conteneur.</div><?php endif; ?>

    <section class="panel">
      <h2>Objets de stratégie de groupe liés</h2>
      <?php if (!$links): ?><p class="muted">Aucune GPO liée.</p><?php else: ?>
      <table class="grid dnd"><thead><tr><th>Ordre</th><th>GPO</th><th>Appliqué</th><th>Lien activé</th><th>État de la GPO</th><th></th></tr></thead><tbody>
      <?php foreach ($links as $l):
          $x = $byGuid[$l['guid']] ?? null;
          $enf = (bool)($l['flags'] & Gpo::LINK_ENFORCED);
          $on = !($l['flags'] & Gpo::LINK_DISABLED);
          $f = ['som' => $som, 'guid' => $l['guid']]; ?>
        <tr<?= $on ? '' : ' class="disabled"' ?> draggable="true" data-gpolink="<?= h($l['guid']) ?>" data-from="<?= h($som) ?>" data-name="<?= h($x['displayname'][0] ?? $l['guid']) ?>"
            data-enforced="<?= $enf ? 1 : 0 ?>" data-enabled="<?= $on ? 1 : 0 ?>" data-order="<?= (int)$l['order'] ?>" data-count="<?= count($links) ?>">
          <td><?= (int)$l['order'] ?></td>
          <td><?= $x ? '<a draggable="false" href="' . h(url('gpo_view', ['guid' => $l['guid']])) . '">' . icon('gpo') . h($x['displayname'][0] ?? '') . '</a> ' . GpoTarget::badge(GpoTarget::get($l['guid'])) : '<span class="bad">GPO introuvable ' . h($l['guid']) . '</span>' ?></td>
          <td><?= post_button('enforce', $enf ? 'Oui' : 'Non', $f + ['on' => $enf ? '0' : '1'], '', 'small ' . ($enf ? 'warnbtn' : '')) ?></td>
          <td><?= post_button('linkstate', $on ? 'Oui' : 'Non', $f + ['on' => $on ? '0' : '1'], '', 'small') ?></td>
          <td class="small"><?= $x ? h(Gpo::statusLabel((int)($x['flags'][0] ?? 0))) : '' ?></td>
          <td class="right nowrap">
            <?= post_button('up', '▲', $f, '', 'small') ?><?= post_button('down', '▼', $f, '', 'small') ?>
            <?= post_button('unlink', 'Supprimer le lien', $f, 'Supprimer ce lien ? (la GPO n\'est pas supprimée)', 'small') ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody></table>
      <p class="small muted">Ordre 1 = priorité la plus élevée. Glissez un lien sur une autre OU pour le déplacer.</p>
      <?php endif; ?>
    </section>

    <div class="cols">
      <section class="panel">
        <h2>Lier une GPO existante</h2>
        <form method="post" class="form inline-form">
          <?= csrf_field() ?><input type="hidden" name="action" value="link"><input type="hidden" name="som" value="<?= h($som) ?>">
          <select name="guid" required><?php foreach ($all as $x) { $t = GpoTarget::get($x['cn'][0]); echo '<option value="' . h($x['cn'][0]) . '">' . h($x['displayname'][0] ?? $x['cn'][0]) . ($t ? ' — ' . GpoTarget::LABELS[$t] : '') . '</option>'; } ?></select>
          <button class="btn primary">Lier</button>
        </form>
      </section>
      <section class="panel">
        <h2>Créer une GPO et la lier ici</h2>
        <form method="post" class="form inline-form">
          <?= csrf_field() ?><input type="hidden" name="action" value="create"><input type="hidden" name="som" value="<?= h($som) ?>"><input type="hidden" name="linkhere" value="1">
          <input name="name" placeholder="Nom de la GPO" required>
          <select name="target" required aria-label="Postes visés"><option value="">Pour quels postes ?</option><option value="windows">Postes Windows</option><option value="linux">Postes Linux</option><option value="both">Windows et Linux</option></select>
        <button class="btn primary">Créer et lier</button>
        </form>
      </section>
    </div>
<?php endif; ?>
  </section>
</div>
<?php page_end();
