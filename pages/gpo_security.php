<?php
// GPO > Filtrage de sécurité : à qui la GPO s'applique
$g = gpo(); $ad = ad();
$guid = Gpo::checkGuid(get('guid'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($g, $ad, $guid) {
        switch ((string)post('action')) {
            case 'add':
                [$sid, $name] = $ad->principal((string)post('who'));
                $g->addFilter($guid, $sid, $name);
                return "La GPO s'appliquera aussi à « $name ».";
            case 'remove':
                $sid = (string)post('sid');
                [$name] = $ad->sidName($sid);
                $g->removeFilter($guid, $sid, $name);
                return "« $name » retiré du filtrage de sécurité.";
            case 'only':
                [$sid, $name] = $ad->principal((string)post('who'));
                $g->addFilter($guid, $sid, $name);
                $g->removeFilter($guid, 'S-1-5-11', 'Utilisateurs authentifiés');
                return "La GPO ne s'applique plus qu'à « $name » (les ordinateurs gardent le droit de lecture).";
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$o = $g->get($guid);
$name = $o['displayname'][0] ?? $guid;
$err = '';
try { $list = $g->securityFilter($guid); } catch (Throwable $e) { $list = []; $err = $e->getMessage(); }
$apply = array_values(array_filter($list, fn($t) => $t['apply']));
$readers = array_column(array_filter($list, fn($t) => $t['read']), 'sid');
$auApply = in_array('S-1-5-11', array_column($apply, 'sid'), true);
$computersCanRead = in_array('S-1-5-11', $readers, true) || array_filter($list, fn($t) => $t['read'] && $t['name'] === 'Domain Computers');
$groups = $ad->find('', 1000, 'group');

page_start($name . ' — Filtrage de sécurité', 'gpo');
gpo_header($guid, $name, 'gpo_security');
?>
<?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
<div class="cols">
<section class="panel">
  <h2>La GPO s'applique à <span class="count"><?= count($apply) ?></span></h2>
  <p class="small muted">Seuls les utilisateurs et ordinateurs listés ici (ou membres des groupes listés) reçoivent les paramètres de la GPO, à condition d'être dans une OU où elle est liée.</p>
  <?php if ($err): ?><p class="muted">Impossible de lire les droits de cette GPO.</p>
  <?php elseif (!$apply): ?><div class="flash warn">Personne : la GPO ne s'applique à aucun compte.</div><?php else: ?>
  <ul class="member-list">
    <?php foreach ($apply as $t): ?>
      <li><?= icon($t['type'] === 'wellknown' ? 'group' : ($t['type'] === 'unknown' ? 'other' : $t['type'])) ?><span><?= h($t['name']) ?></span>
        <span class="small muted where"><?= $t['inherited'] ? 'hérité' : '' ?></span>
        <?php if (!$t['inherited']): ?><?= post_button('remove', '×', ['sid' => $t['sid']], 'Retirer « ' . $t['name'] . ' » du filtrage ?', 'small') ?><?php endif; ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (!$err && !$computersCanRead): ?>
    <div class="flash warn mt8">Attention : ni « Utilisateurs authentifiés » ni « Domain Computers » n'ont le droit de lecture. Depuis la mise à jour MS16-072,
      les paramètres utilisateur de cette GPO ne s'appliqueront pas. Ajoutez « Utilisateurs authentifiés » ou « Domain Computers ».</div>
  <?php endif; ?>
</section>

<section class="panel">
  <h2>Modifier</h2>
  <form method="post" class="form">
    <?= csrf_field() ?>
    <label>Groupe, utilisateur ou ordinateur
      <input name="who" list="dl-sec" required placeholder="ex. Comptabilité" autocomplete="off"></label>
    <div class="buttons">
      <button class="btn primary" name="action" value="add">Ajouter</button>
      <?php if ($auApply): ?><button class="btn" name="action" value="only" data-confirm-click="Restreindre la GPO à ce seul groupe ?">Appliquer <em>uniquement</em> à celui-ci</button><?php endif; ?>
    </div>
    <datalist id="dl-sec"><option value="Utilisateurs authentifiés"><?php foreach ($groups as $gr) echo '<option value="' . h($gr['samaccountname'][0] ?? '') . '">'; ?></datalist>
  </form>
  <ul class="small muted mt8">
    <li>Par défaut, une GPO s'applique à <strong>Utilisateurs authentifiés</strong> (tout le monde).</li>
    <li>Pour la réserver à un service : « Appliquer uniquement à celui-ci » ajoute le groupe et retire le droit d'application
        aux Utilisateurs authentifiés, tout en leur laissant la lecture (nécessaire depuis MS16-072).</li>
    <li>Pour une GPO ordinateur, ce sont les <strong>comptes ordinateurs</strong> (ou un groupe d'ordinateurs) qui doivent figurer ici.</li>
    <li>Vérifiez le résultat avec <a href="<?= h(url('rsop')) ?>">« Qu'est-ce qui s'applique ? »</a>.</li>
  </ul>
</section>
</div>
<?php page_end();
