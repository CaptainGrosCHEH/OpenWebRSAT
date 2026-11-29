<?php
// Administration > Rôles de l'outil et délégation AD
$ad = ad();
$ou = get('ou', '');
if ($ou !== '' && !str_ends_with(strtolower($ou), strtolower($ad->baseDn))) $ou = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($ad) {
        switch ((string)post('action')) {
            case 'add_rule':
                $g = trim((string)post('group')); $r = (string)post('role');
                if (!$ad->findBySam($g, '(objectClass=group)')) throw new RuntimeException("Groupe « $g » introuvable.");
                $rules = Roles::rules();
                foreach ($rules as $x) if (strcasecmp($x['group'], $g) === 0 && $x['role'] === $r) throw new RuntimeException('Cette règle existe déjà.');
                $rules[] = ['group' => $g, 'role' => $r];
                Roles::save($rules);
                Audit::log('roles.save', $g, 'rôle ' . (Roles::ROLES[$r] ?? $r) . ' ajouté');
                return "Le groupe « $g » a maintenant le rôle « " . Roles::ROLES[$r] . ' ».';
            case 'del_rule':
                $i = (int)post('i');
                $rules = Roles::rules();
                $removed = $rules[$i] ?? null;
                if (!$removed) throw new RuntimeException('Règle introuvable.');
                array_splice($rules, $i, 1);
                // garde-fou : l'utilisateur courant doit rester administrateur
                $still = false;
                foreach ($rules as $r) if ($r['role'] === 'admin' && $ad->userInGroup((string)$_SESSION['auth']['user'], $r['group'])) $still = true;
                if (!$still) throw new RuntimeException('Impossible : vous perdriez vous-même l\'accès administrateur.');
                Roles::save($rules);
                Audit::log('roles.save', $removed['group'], 'rôle ' . (Roles::ROLES[$removed['role']] ?? '') . ' retiré');
                return 'Règle supprimée. Elle s\'appliquera à la prochaine connexion des utilisateurs concernés.';
            case 'delegate':
            case 'undelegate':
                $target = (string)post('ou');
                if (!str_ends_with(strtolower($target), strtolower($ad->baseDn))) throw new RuntimeException('OU invalide.');
                $g = $ad->findBySam(trim((string)post('group')), '(objectClass=group)');
                if (!$g) throw new RuntimeException('Groupe introuvable.');
                $full = $ad->read($g['dn'], ['objectSid']);
                $sid = AD::sidToString($full['objectsid'][0] ?? '');
                $tpl = array_values(array_intersect((array)($_POST['tpl'] ?? []), array_keys(Roles::delegationTemplates())));
                if (!$tpl) throw new RuntimeException('Choisissez au moins une permission.');
                $remove = post('action') === 'undelegate';
                $n = Roles::delegate($ad, $target, $sid, $tpl, $remove);
                $msg = $remove ? "Délégation retirée ($n entrée(s))." : ($n ? "Délégation accordée à « {$g['cn'][0]} » ($n entrée(s) ajoutée(s))." : 'Ces permissions étaient déjà accordées.');
                return [$msg, url('roles', ['ou' => $target])];
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$rules = Roles::rules();
$groups = $ad->find('', 1000, 'group');
usort($groups, fn($a, $b) => strcasecmp($a['samaccountname'][0] ?? '', $b['samaccountname'][0] ?? ''));
$ous = $ad->containers(false, true);
$tpls = Roles::delegationTemplates();
$deleg = [];
$delegErr = '';
if ($ou !== '') { try { $deleg = Roles::delegations($ad, $ou); } catch (Throwable $e) { $delegErr = $e->getMessage(); } }

page_start('Rôles et délégation', 'admin');
?>
<div class="toolbar">
  <h1><?= icon('group') ?>Administration</h1>
  <div class="tabs">
    <a href="<?= h(url('audit')) ?>">Journal d'audit</a>
    <a class="active" href="<?= h(url('roles')) ?>">Rôles et délégation</a>
  </div>
</div>

<div class="cols">
<section class="panel">
  <h2>Rôles dans l'outil</h2>
  <p class="small muted">Qui peut se connecter à OpenWebRSAT, et pour faire quoi. Un utilisateur membre de plusieurs groupes cumule les droits.</p>
  <table class="grid"><thead><tr><th>Groupe AD</th><th>Rôle</th><th></th></tr></thead><tbody>
  <?php foreach ($rules as $i => $r): ?>
    <tr><td><?= icon('group') ?><?= h($r['group']) ?></td><td><span class="st st-info"><?= h(Roles::ROLES[$r['role']] ?? $r['role']) ?></span></td>
        <td class="right"><?= post_button('del_rule', 'Retirer', ['i' => (string)$i], "Retirer le rôle à « {$r['group']} » ?", 'small') ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <form method="post" class="form inline-form mt8">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_rule">
    <input name="group" list="dl-roles-groups" placeholder="Groupe AD (ex. Support)" required autocomplete="off">
    <select name="role"><?php foreach (Roles::ROLES as $k => $l) echo '<option value="' . $k . '">' . h($l) . '</option>'; ?></select>
    <button class="btn primary">Ajouter</button>
  </form>
  <dl class="kv small mt8">
    <?php foreach (Roles::ROLES as $k => $l): ?><dt><?= h($l) ?></dt><dd><?= h(Roles::DESCRIPTIONS[$k]) ?></dd><?php endforeach; ?>
  </dl>
</section>

<section class="panel">
  <h2>Délégation dans l'annuaire</h2>
  <p class="small muted">OpenWebRSAT agit avec le compte de la personne connectée : pour qu'un membre du rôle « Support » puisse réellement
    réinitialiser un mot de passe, son groupe doit en avoir le droit dans l'annuaire, sur les OU concernées (et leurs sous-OU).</p>
  <form method="post" class="form">
    <?= csrf_field() ?>
    <label>Unité d'organisation<select name="ou" id="deleg-ou">
      <?php foreach ($ous as $o) echo '<option value="' . h($o['dn']) . '"' . (strcasecmp($o['dn'], $ou) === 0 ? ' selected' : '') . '>' . h(cfg('realm') . '/' . implode('/', array_reverse(array_map(fn($p) => AD::rdnValue($p), preg_split('/(?<!\\\\),/', substr($o['dn'], 0, -strlen($ad->baseDn) - 1)))))) . '</option>'; ?>
    </select></label>
    <label>Groupe bénéficiaire<input name="group" list="dl-roles-groups" required placeholder="ex. Support" autocomplete="off"></label>
    <fieldset><legend>Permissions</legend>
      <?php foreach ($tpls as $k => $t): ?><label class="check"><input type="checkbox" name="tpl[]" value="<?= h($k) ?>" <?= $k === 'password' ? 'checked' : '' ?>> <?= h($t['label']) ?></label><?php endforeach; ?>
    </fieldset>
    <div class="buttons">
      <button class="btn primary" name="action" value="delegate">Accorder</button>
      <button class="btn" name="action" value="undelegate">Retirer</button>
      <a class="btn" href="#" id="deleg-show">Voir les délégations de cette OU</a>
    </div>
  </form>
  <?php if ($ou !== ''): ?>
    <h3>Délégations sur « <?= h(AD::rdnValue($ou)) ?> »</h3>
    <?php if ($delegErr): ?><div class="flash err"><?= h($delegErr) ?></div>
    <?php elseif (!$deleg): ?><p class="muted small">Aucune délégation reconnue.</p>
    <?php else: ?>
      <table class="grid small"><tbody>
      <?php foreach ($deleg as $sid => $ks): [$nm] = $ad->sidName($sid); ?>
        <tr><td><?= icon('group') ?><?= h($nm) ?></td><td><?= h(implode(' · ', array_map(fn($k) => $tpls[$k]['label'], $ks))) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
  <?php endif; ?>
</section>
</div>
<datalist id="dl-roles-groups"><?php foreach ($groups as $gr) echo '<option value="' . h($gr['samaccountname'][0] ?? '') . '">'; ?></datalist>
<?php page_end();
