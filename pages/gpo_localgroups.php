<?php
// GPO > Groupes locaux des postes (Préférences > Utilisateurs et groupes locaux)
$g = gpo(); $ad = ad();
$guid = Gpo::checkGuid(get('guid'));
const LG_REL = 'Machine/Preferences/Groups';

$load = fn() => LocalGroups::parse($g->readFile($guid, LG_REL, 'Groups.xml'));
$save = function (array $groups, string $summary) use ($g, $guid) {
    $g->writeFile($guid, 'machine', LG_REL, 'Groups.xml', LocalGroups::build($groups),
        [[Drives::CORE, LocalGroups::TOOL], [LocalGroups::CSE, LocalGroups::TOOL]], 'gpo.prefs', 'Groupes locaux : ' . $summary);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($ad, $load, $save) {
        $groups = $load();
        $lsid = (string)post('local');
        if (!isset(LocalGroups::BUILTIN[$lsid])) throw new RuntimeException('Groupe local inconnu.');
        $groups[$lsid] ??= ['uid' => Drives::newUid(), 'sid' => $lsid, 'members' => [], 'deleteAll' => false, 'raw' => null];
        $lname = LocalGroups::BUILTIN[$lsid][1];
        switch ((string)post('action')) {
            case 'add':
                [$sid, $name] = $ad->principal((string)post('who'));
                $act = post('mode') === 'REMOVE' ? 'REMOVE' : 'ADD';
                foreach ($groups[$lsid]['members'] as $m) if (strcasecmp($m['sid'], $sid) === 0) throw new RuntimeException("« $name » figure déjà dans la liste.");
                $groups[$lsid]['members'][] = ['name' => $name, 'sid' => $sid, 'action' => $act];
                $save($groups, "$lname " . ($act === 'ADD' ? '+ ' : '− ') . $name);
                return "« $name » sera " . ($act === 'ADD' ? 'ajouté au' : 'retiré du') . " groupe local « $lname » des postes.";
            case 'remove':
                $sid = (string)post('sid');
                $groups[$lsid]['members'] = array_values(array_filter($groups[$lsid]['members'], fn($m) => strcasecmp($m['sid'], $sid) !== 0));
                $save($groups, "$lname : entrée retirée ($sid)");
                return 'Entrée retirée.';
            case 'deleteall':
                $groups[$lsid]['deleteAll'] = post('on') === '1';
                $save($groups, "$lname : « retirer les autres membres » " . ($groups[$lsid]['deleteAll'] ? 'activé' : 'désactivé'));
                return $groups[$lsid]['deleteAll'] ? 'Les membres non listés seront retirés du groupe local.' : 'Les autres membres seront conservés.';
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$o = $g->get($guid);
$name = $o['displayname'][0] ?? $guid;
$err = '';
try { $groups = $load(); } catch (Throwable $e) { $groups = []; $err = $e->getMessage(); }
$dgroups = $ad->find('', 1000, 'group');

page_start($name . ' — Groupes locaux', 'gpo');
gpo_header($guid, $name, 'gpo_localgroups');
?>
<?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
<p class="muted small">Gère les membres des groupes locaux intégrés <strong>sur chaque poste</strong> où cette GPO s'applique (configuration ordinateur).
  Exemple typique : ajouter le groupe « Informatique » aux Administrateurs locaux de tous les PC.</p>
<div class="lg-grid">
<?php foreach (LocalGroups::BUILTIN as $lsid => [$en, $fr]):
    $grp = $groups[$lsid] ?? null; ?>
  <section class="panel">
    <div class="section-head"><h2><?= icon('group') ?><?= h($fr) ?></h2><span class="small muted"><?= h($lsid) ?></span></div>
    <?php if ($grp && $grp['members']): ?>
      <ul class="member-list">
      <?php foreach ($grp['members'] as $m): ?>
        <li><span class="st <?= $m['action'] === 'ADD' ? 'st-on' : 'st-off' ?>"><?= $m['action'] === 'ADD' ? 'Ajouter' : 'Retirer' ?></span>
          <span><?= h($m['name']) ?></span>
          <?= post_button('remove', '×', ['local' => $lsid, 'sid' => $m['sid']], 'Retirer cette entrée ?', 'small') ?></li>
      <?php endforeach; ?>
      </ul>
    <?php else: ?><p class="muted small">Aucune modification de ce groupe.</p><?php endif; ?>
    <form method="post" class="form inline-form mt8">
      <?= csrf_field() ?><input type="hidden" name="action" value="add"><input type="hidden" name="local" value="<?= h($lsid) ?>">
      <input name="who" list="dl-lg" placeholder="Groupe ou utilisateur du domaine" required autocomplete="off">
      <select name="mode"><option value="ADD">Ajouter</option><option value="REMOVE">Retirer</option></select>
      <button class="btn primary">OK</button>
    </form>
    <?php if ($grp): ?>
      <?= post_button('deleteall', $grp['deleteAll'] ? '✓ Les autres membres sont retirés (cliquer pour conserver)' : 'Retirer les membres non listés…',
          ['local' => $lsid, 'on' => $grp['deleteAll'] ? '0' : '1'],
          $grp['deleteAll'] ? '' : 'Tous les membres de ce groupe local qui ne sont pas listés ici seront RETIRÉS des postes (y compris des comptes locaux). Continuer ?',
          'small' . ($grp['deleteAll'] ? ' warnbtn' : '')) ?>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
</div>
<datalist id="dl-lg"><?php foreach ($dgroups as $gr) echo '<option value="' . h($gr['samaccountname'][0] ?? '') . '">'; ?></datalist>
<?php page_end();
