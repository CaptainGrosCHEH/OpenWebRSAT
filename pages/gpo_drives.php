<?php
// Préférences > Mappages de lecteurs d'une GPO (Configuration utilisateur)
$g = gpo();
$ad = ad();
$guid = Gpo::checkGuid(get('guid'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($g, $ad, $guid) {
        $items = $g->readDrives($guid);
        $uid = (string)post('uid');
        $find = function () use ($items, $uid): int {
            foreach ($items as $i => $it) if (strcasecmp($it['uid'], $uid) === 0) return $i;
            throw new RuntimeException('Lecteur introuvable (modifié entre-temps ?).');
        };
        switch ((string)post('action')) {
            case 'save':
                $letter = strtoupper((string)post('letter'));
                $act = (string)post('drvaction');
                $path = trim((string)post('path'));
                if (!preg_match('/^[D-Z]$/', $letter)) throw new RuntimeException('Lettre de lecteur invalide.');
                if (!isset(Drives::ACTIONS[$act])) throw new RuntimeException('Action invalide.');
                if ($act !== 'D' && !preg_match('/^\\\\\\\\[^\\\\\/]+\\\\[^\\\\\/]+/', $path)) {
                    throw new RuntimeException('Chemin UNC attendu : \\\\serveur\\partage (éventuellement \\\\serveur\\partage\\dossier).');
                }
                $filters = [];
                $grp = trim((string)post('group'));
                if ($grp !== '') {
                    $o = $ad->findBySam($grp, '(objectClass=group)');
                    if (!$o) throw new RuntimeException("Groupe « $grp » introuvable.");
                    $full = $ad->read($o['dn'], ['objectSid', 'sAMAccountName']);
                    $filters[] = ['name' => cfg('netbios') . '\\' . ($full['samaccountname'][0] ?? $grp), 'sid' => AD::sidToString($full['objectsid'][0] ?? ''),
                                  'not' => post('negate') === '1', 'bool' => 'AND'];
                }
                foreach ($items as $i => $it) {
                    if ($it['letter'] === $letter && strcasecmp($it['uid'], $uid) !== 0 && !$it['filters'] && !$filters) {
                        throw new RuntimeException("La lettre $letter: est déjà utilisée par un autre mappage sans ciblage.");
                    }
                }
                $item = ['uid' => $uid !== '' ? $uid : Drives::newUid(), 'letter' => $letter, 'action' => $act, 'path' => $path,
                         'label' => trim((string)post('label')), 'persistent' => isset($_POST['persistent']), 'filters' => $filters,
                         'disabled' => false, 'dirty' => true];
                if ($uid !== '') $items[$find()] = $item; else $items[] = $item;
                usort($items, fn($a, $b) => strcmp($a['letter'], $b['letter']));
                $g->writeDrives($guid, $items, "$letter: → $path" . ($filters ? ' (ciblé)' : ''));
                return ["Lecteur $letter: enregistré.", url('gpo_drives', ['guid' => $guid])];
            case 'delete':
                $i = $find();
                $l = $items[$i]['letter'];
                array_splice($items, $i, 1);
                $g->writeDrives($guid, $items, "$l: supprimé");
                return ["Lecteur $l: supprimé de la GPO.", url('gpo_drives', ['guid' => $guid])];
            case 'toggle':
                $i = $find();
                $items[$i]['disabled'] = !$items[$i]['disabled'];
                $items[$i]['dirty'] = true;
                $g->writeDrives($guid, $items);
                return $items[$i]['disabled'] ? 'Mappage désactivé.' : 'Mappage réactivé.';
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$o = $g->get($guid);
$name = $o['displayname'][0] ?? $guid;
$items = $g->readDrives($guid);
$edit = null;
if (get('edit') !== '') foreach ($items as $it) if (strcasecmp($it['uid'], get('edit')) === 0) $edit = $it;
$used = array_column($items, 'letter');
$groups = $ad->find('', 1000, 'group');
usort($groups, fn($a, $b) => strcasecmp($a['samaccountname'][0] ?? '', $b['samaccountname'][0] ?? ''));
$editGroup = $edit && $edit['filters'] ? preg_replace('/^.*\\\\/', '', $edit['filters'][0]['name']) : '';

page_start($name . ' — Lecteurs réseau', 'gpo');
?>
<?php gpo_header($guid, $name, 'gpo_drives'); ?>

<div class="cols">
<section class="panel">
  <h2>Lecteurs mappés <span class="count"><?= count($items) ?></span></h2>
  <?php if (!$items): ?><p class="muted">Aucun lecteur. Ajoutez-en un avec le formulaire.</p><?php else: ?>
  <table class="grid"><thead><tr><th>Lecteur</th><th>Chemin</th><th>Action</th><th>Appliqué à</th><th></th></tr></thead><tbody>
  <?php foreach ($items as $it): ?>
    <tr<?= $it['disabled'] ? ' class="disabled"' : '' ?>>
      <td><strong class="drive-letter"><?= h($it['letter']) ?>:</strong> <?= h($it['label']) ?></td>
      <td><code><?= h($it['path']) ?></code><?= $it['persistent'] ? ' <span class="small muted">· reconnecter</span>' : '' ?></td>
      <td><?= h(Drives::ACTIONS[$it['action']] ?? $it['action']) ?></td>
      <td class="small"><?php
        if ($it['advanced']) echo '<span class="warn">Ciblage avancé (GPMC)</span>';
        elseif (!$it['filters']) echo 'Tous les utilisateurs';
        else echo h(implode(', ', array_map(fn($f) => ($f['not'] ? 'sauf ' : '') . preg_replace('/^.*\\\\/', '', $f['name']), $it['filters'])));
        if ($it['disabled']) echo ' <span class="bad">· désactivé</span>'; ?></td>
      <td class="right nowrap">
        <?php if (!$it['advanced']): ?><a class="btn small" href="<?= h(url('gpo_drives', ['guid' => $guid, 'edit' => $it['uid']])) ?>">Modifier</a><?php endif; ?>
        <?= post_button('toggle', $it['disabled'] ? 'Activer' : 'Désactiver', ['uid' => $it['uid']], '', 'small') ?>
        <?= post_button('delete', 'Supprimer', ['uid' => $it['uid']], 'Supprimer le mappage ' . $it['letter'] . ': ?', 'small') ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <details class="mt8">
    <summary class="small"><strong>Comment ça s'applique ?</strong></summary>
    <ul class="small">
      <li>Les lecteurs sont créés à l'<strong>ouverture de session</strong> des utilisateurs situés dans une OU où la GPO est liée.</li>
      <li><strong>Mettre à jour</strong> (recommandé) crée le lecteur s'il n'existe pas et corrige son chemin sinon ; <strong>Supprimer</strong> retire la lettre.</li>
      <li>Pour tester sur un poste : <code>gpupdate /force</code> puis fermer et rouvrir la session.</li>
      <li>Les utilisateurs doivent avoir les droits NTFS et de partage sur le dossier cible.</li>
    </ul>
  </details>
</section>

<section class="panel">
  <h2><?= $edit ? 'Modifier le lecteur ' . h($edit['letter']) . ':' : 'Ajouter un lecteur' ?></h2>
  <form method="post" class="form">
    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="uid" value="<?= h($edit['uid'] ?? '') ?>">
    <div class="row">
      <label>Lettre<select name="letter">
        <?php
        $free = array_values(array_diff(range('H', 'Z'), $used));
        $default = $edit['letter'] ?? ($free[0] ?? 'Z');
        foreach (range('D', 'Z') as $l) echo '<option' . ($l === $default ? ' selected' : '') . '>' . $l . (in_array($l, $used, true) && $l !== ($edit['letter'] ?? '') ? ' (utilisée)' : '') . '</option>'; ?>
      </select></label>
      <label>Action<select name="drvaction">
        <?php foreach (Drives::ACTIONS as $k => $l) echo '<option value="' . $k . '"' . (($edit['action'] ?? 'U') === $k ? ' selected' : '') . '>' . h($l) . '</option>'; ?>
      </select></label>
    </div>
    <label>Chemin réseau<input name="path" value="<?= h($edit['path'] ?? '') ?>" placeholder="\\<?= h(explode('.', (string)cfg('dc_host'))[0]) ?>\partage" required></label>
    <label>Libellé (nom affiché dans l'Explorateur)<input name="label" value="<?= h($edit['label'] ?? '') ?>" placeholder="Documents communs"></label>
    <label class="check"><input type="checkbox" name="persistent" <?= ($edit['persistent'] ?? true) ? 'checked' : '' ?>> Reconnecter à chaque ouverture de session</label>
    <fieldset><legend>Ciblage</legend>
      <label>Seulement pour les membres du groupe (vide = tous les utilisateurs)
        <input name="group" list="dl-groups" value="<?= h($editGroup) ?>" placeholder="ex. Comptabilité" autocomplete="off">
        <datalist id="dl-groups"><?php foreach ($groups as $gr) echo '<option value="' . h($gr['samaccountname'][0] ?? '') . '">'; ?></datalist>
      </label>
      <label class="check"><input type="checkbox" name="negate" value="1" <?= ($edit['filters'][0]['not'] ?? false) ? 'checked' : '' ?>> Inverser : tous <em>sauf</em> les membres de ce groupe</label>
    </fieldset>
    <div class="buttons">
      <button class="btn primary"><?= $edit ? 'Enregistrer' : 'Ajouter' ?></button>
      <?php if ($edit): ?><a class="btn" href="<?= h(url('gpo_drives', ['guid' => $guid])) ?>">Annuler</a><?php endif; ?>
    </div>
  </form>
</section>
</div>
<?php page_end();
