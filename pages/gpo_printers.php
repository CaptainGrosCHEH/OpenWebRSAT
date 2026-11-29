<?php
// GPO > Imprimantes partagées (Préférences, configuration utilisateur)
$g = gpo(); $ad = ad();
$guid = Gpo::checkGuid(get('guid'));
const PR_REL = 'User/Preferences/Printers';

$load = fn() => Printers::parse($g->readFile($guid, PR_REL, 'Printers.xml'));
$save = function (array $items, string $summary) use ($g, $guid) {
    $g->writeFile($guid, 'user', PR_REL, 'Printers.xml', Printers::build($items),
        [[Drives::CORE, Printers::TOOL], [Printers::CSE, Printers::TOOL]], 'gpo.prefs', 'Imprimantes : ' . $summary);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($ad, $load, $save, $guid) {
        $items = $load();
        $uid = (string)post('uid');
        $find = function () use ($items, &$uid): int {          // par référence : $uid peut être fixé plus bas (doublon)
            foreach ($items as $i => $it) if (strcasecmp($it['uid'], $uid) === 0) return $i;
            throw new RuntimeException('Imprimante introuvable.');
        };
        switch ((string)post('action')) {
            case 'save':
                $path = trim((string)post('path'));
                $act = (string)post('pact');
                if (!isset(Drives::ACTIONS[$act])) throw new RuntimeException('Action invalide.');
                if (!preg_match('/^\\\\\\\[^\\\\\/]+\\\\[^\\\\\/]+$/', $path)) throw new RuntimeException('Chemin attendu : \\\\serveur\\imprimante');
                $filters = [];
                if (trim((string)post('group')) !== '') {
                    [$sid, $nm] = $ad->principal((string)post('group'));
                    $filters[] = ['name' => $nm, 'sid' => $sid, 'not' => post('negate') === '1', 'bool' => 'AND'];
                }
                $item = ['uid' => $uid !== '' ? $uid : Drives::newUid(), 'action' => $act, 'path' => $path, 'location' => trim((string)post('location')),
                         'default' => isset($_POST['default']), 'filters' => $filters, 'disabled' => false, 'dirty' => true];
                if ($uid === '') {                     // même imprimante, même ciblage : on met à jour au lieu de dupliquer
                    $key = fn($f) => implode(',', array_map(fn($x) => ($x['not'] ? '!' : '') . $x['sid'], $f));
                    foreach ($items as $i => $it) if (strcasecmp($it['path'] ?? '', $path) === 0 && $key($it['filters']) === $key($filters)) { $uid = $it['uid']; $item['uid'] = $uid; break; }
                }
                if ($uid !== '') $items[$find()] = $item; else $items[] = $item;
                $save($items, $path . ($filters ? ' (ciblée)' : ''));
                return ["Imprimante $path enregistrée.", url('gpo_printers', ['guid' => $guid])];
            case 'delete':
                $i = $find(); $p = $items[$i]['path'] ?? $items[$i]['name'];
                array_splice($items, $i, 1);
                $save($items, "$p supprimée");
                return ["Imprimante retirée de la GPO.", url('gpo_printers', ['guid' => $guid])];
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$o = $g->get($guid);
$name = $o['displayname'][0] ?? $guid;
$err = '';
try { $items = $load(); } catch (Throwable $e) { $items = []; $err = $e->getMessage(); }
$edit = null;
if (get('edit') !== '') foreach ($items as $it) if (strcasecmp($it['uid'], get('edit')) === 0 && empty($it['other'])) $edit = $it;
$groups = $ad->find('', 1000, 'group');
$editGroup = $edit && $edit['filters'] ? preg_replace('/^.*\\\\/', '', $edit['filters'][0]['name']) : '';

page_start($name . ' — Imprimantes', 'gpo');
gpo_header($guid, $name, 'gpo_printers');
?>
<?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
<div class="cols">
<section class="panel">
  <h2>Imprimantes déployées <span class="count"><?= count($items) ?></span></h2>
  <?php if (!$items): ?><p class="muted">Aucune imprimante.</p><?php else: ?>
  <table class="grid"><thead><tr><th>Imprimante</th><th>Action</th><th>Appliquée à</th><th></th></tr></thead><tbody>
  <?php foreach ($items as $it): ?>
    <tr>
      <?php if (!empty($it['other'])): ?>
        <td colspan="3"><?= h($it['name']) ?> <span class="small muted">(<?= h($it['other']) ?> — modifiable dans GPMC)</span></td><td></td>
      <?php else: ?>
      <td><code><?= h($it['path']) ?></code><?= $it['default'] ? ' <span class="st st-on">par défaut</span>' : '' ?><?= $it['location'] ? '<div class="small muted">' . h($it['location']) . '</div>' : '' ?></td>
      <td><?= h(Drives::ACTIONS[$it['action']] ?? $it['action']) ?></td>
      <td class="small"><?= $it['advanced'] ? '<span class="warn">Ciblage avancé</span>' : ($it['filters'] ? h(implode(', ', array_map(fn($f) => ($f['not'] ? 'sauf ' : '') . preg_replace('/^.*\\\\/', '', $f['name']), $it['filters']))) : 'Tous les utilisateurs') ?></td>
      <td class="right nowrap">
        <?php if (!$it['advanced']): ?><a class="btn small" href="<?= h(url('gpo_printers', ['guid' => $guid, 'edit' => $it['uid']])) ?>">Modifier</a><?php endif; ?>
        <?= post_button('delete', 'Supprimer', ['uid' => $it['uid']], 'Retirer cette imprimante de la GPO ?', 'small') ?>
      </td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <details class="mt8"><summary class="small"><strong>À savoir</strong></summary>
    <ul class="small">
      <li>Les imprimantes sont connectées à l'<strong>ouverture de session</strong> (configuration utilisateur).</li>
      <li>Depuis les correctifs « PrintNightmare », Windows n'installe plus de pilote sans droits administrateur :
          installez le pilote au préalable sur les postes, ou autorisez votre serveur d'impression via la stratégie « Restrictions Pointer et imprimer ».</li>
    </ul>
  </details>
</section>

<section class="panel">
  <h2><?= $edit ? 'Modifier l\'imprimante' : 'Ajouter une imprimante' ?></h2>
  <form method="post" class="form">
    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="uid" value="<?= h($edit['uid'] ?? '') ?>">
    <label>Chemin de l'imprimante partagée<input name="path" required value="<?= h($edit['path'] ?? '') ?>" placeholder="\\serveur-impression\HP-Compta"></label>
    <label>Emplacement (facultatif)<input name="location" value="<?= h($edit['location'] ?? '') ?>" placeholder="Bureau 2, 1er étage"></label>
    <label>Action<select name="pact"><?php foreach (Drives::ACTIONS as $k => $l) echo '<option value="' . $k . '"' . (($edit['action'] ?? 'U') === $k ? ' selected' : '') . '>' . h($l) . '</option>'; ?></select></label>
    <label class="check"><input type="checkbox" name="default" <?= ($edit['default'] ?? false) ? 'checked' : '' ?>> Définir comme imprimante par défaut</label>
    <fieldset><legend>Ciblage</legend>
      <label>Seulement pour les membres du groupe (vide = tous)<input name="group" list="dl-pr" value="<?= h($editGroup) ?>" autocomplete="off"></label>
      <label class="check"><input type="checkbox" name="negate" value="1" <?= ($edit['filters'][0]['not'] ?? false) ? 'checked' : '' ?>> Inverser : tous <em>sauf</em> ce groupe</label>
    </fieldset>
    <div class="buttons"><button class="btn primary"><?= $edit ? 'Enregistrer' : 'Ajouter' ?></button>
      <?php if ($edit): ?><a class="btn" href="<?= h(url('gpo_printers', ['guid' => $guid])) ?>">Annuler</a><?php endif; ?></div>
  </form>
</section>
</div>
<datalist id="dl-pr"><?php foreach ($groups as $gr) echo '<option value="' . h($gr['samaccountname'][0] ?? '') . '">'; ?></datalist>
<?php page_end();
