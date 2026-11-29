<?php
// Tableau de bord « ménage » : comptes à surveiller, avec actions groupées
$ad = ad();
$days = (int)get('days', '90');
if (!in_array($days, [30, 60, 90, 180, 365], true)) $days = 90;
$ft = (string)((time() - $days * 86400 + 11644473600) * 10000000);          // FILETIME du seuil
$created = gmdate('YmdHis', time() - 14 * 86400) . '.0Z';
$users = '(&(objectCategory=person)(objectClass=user)(!(objectClass=computer)))';
$enabled = '(!(userAccountControl:1.2.840.113556.1.4.803:=2))';
$disabledF = '(userAccountControl:1.2.840.113556.1.4.803:=2)';
$notSystem = '(!(isCriticalSystemObject=TRUE))';

// Groupes sensibles (appartenance récursive)
$privFilter = '';
foreach (['Domain Admins', 'Enterprise Admins', 'Schema Admins', 'Administrators'] as $g) {
    if ($o = $ad->findBySam($g, '(objectClass=group)')) $privFilter .= '(memberOf:1.2.840.113556.1.4.1941:=' . ldap_escape($o['dn'], '', LDAP_ESCAPE_FILTER) . ')';
}

$CATS = [
    'inactive' => ['Comptes inactifs', "Utilisateurs actifs sans connexion depuis plus de $days jours.", 'warn',
                   "(&$users$enabled$notSystem(lastLogonTimestamp<=$ft))", ['disable', 'move', 'delete']],
    'never'    => ['Jamais connectés', 'Comptes actifs créés il y a plus de 14 jours et jamais utilisés.', 'warn',
                   "(&$users$enabled$notSystem(!(lastLogonTimestamp=*))(whenCreated<=$created))", ['disable', 'move', 'delete']],
    'oldpwd'   => ['Mots de passe anciens', "Mot de passe inchangé depuis plus de $days jours.", 'warn',
                   "(&$users$enabled(pwdLastSet<=$ft)(!(pwdLastSet=0)))", ['mustchange', 'disable']],
    'noexpire' => ['Mot de passe sans expiration', 'Option « Le mot de passe n\'expire jamais » activée.', 'info',
                   "(&$users$enabled(userAccountControl:1.2.840.113556.1.4.803:=65536))", ['clearnoexpire', 'mustchange']],
    'locked'   => ['Comptes verrouillés', 'Verrouillés après trop d\'échecs de mot de passe.', 'err',
                   "(&$users(lockoutTime>=1))", ['unlock']],
    'disabled' => ['Comptes désactivés', 'Candidats à la suppression ou à l\'archivage.', 'info',
                   "(&$users$disabledF$notSystem)", ['enable', 'move', 'delete']],
    'computers'=> ['Ordinateurs obsolètes', "Postes sans contact avec le domaine depuis plus de $days jours.", 'warn',
                   "(&(objectClass=computer)$enabled(!(userAccountControl:1.2.840.113556.1.4.803:=8192))(lastLogonTimestamp<=$ft))", ['disable', 'move', 'delete']],
    'privileged' => ['Comptes à privilèges', 'Membres (directs ou indirects) de Domain Admins, Enterprise Admins, Schema Admins, Administrators.', 'info',
                   $privFilter ? "(&(objectClass=user)(|$privFilter))" : '(objectClass=nonexistent)', ['disable']],
    'emptygroups' => ['Groupes vides', 'Groupes sans aucun membre (hors groupes système).', 'info',
                   "(&(objectClass=group)(!(member=*))$notSystem)", ['move', 'delete']],
];
$attrs = ['dn', 'name', 'cn', 'sAMAccountName', 'objectClass', 'userAccountControl', 'lastLogonTimestamp', 'pwdLastSet', 'whenCreated', 'description', 'lockoutTime', 'groupType'];
$counts = [];
foreach ($CATS as $k => $c) $counts[$k] = count($ad->search($ad->baseDn, $c[3], ['dn']));
$cat = array_key_exists(get('cat'), $CATS) ? get('cat') : '';
$list = $cat ? $ad->search($ad->baseDn, $CATS[$cat][3], $attrs) : [];
usort($list, fn($a, $b) => strcasecmp($a['name'][0] ?? '', $b['name'][0] ?? ''));
$containers = $ad->containers(false);

$ACTIONS = [
    'disable'       => ['Désactiver', 'set_enabled', ['on' => '0'], 'user.enable', ''],
    'enable'        => ['Activer', 'set_enabled', ['on' => '1'], 'user.enable', ''],
    'unlock'        => ['Déverrouiller', 'unlock', [], 'user.password', ''],
    'mustchange'    => ['Exiger un nouveau mot de passe', 'must_change', [], 'user.password', ''],
    'clearnoexpire' => ['Retirer « n\'expire jamais »', 'clear_noexpire', [], 'user.enable', ''],
    'delete'        => ['Supprimer', 'delete', [], 'objects.manage', 'Supprimer définitivement les objets sélectionnés ?'],
];

page_start('Ménage', 'cleanup');
?>
<div class="toolbar">
  <h1><?= icon('check') ?>Ménage de l'annuaire</h1>
  <form method="get" action="index.php" class="inline-form">
    <input type="hidden" name="p" value="cleanup"><input type="hidden" name="cat" value="<?= h($cat) ?>">
    <label class="small muted">Seuil d'inactivité
      <select name="days" data-autosubmit><?php foreach ([30, 60, 90, 180, 365] as $d) echo '<option value="' . $d . '"' . ($d === $days ? ' selected' : '') . ">$d jours</option>"; ?></select></label>
  </form>
</div>

<div class="cleanup-cards">
<?php foreach ($CATS as $k => [$label, $desc, $lvl]): ?>
  <a class="ccard<?= $k === $cat ? ' on' : '' ?><?= $counts[$k] ? ' lvl-' . $lvl : '' ?>" href="<?= h(url('cleanup', ['cat' => $k, 'days' => $days])) ?>">
    <span class="ccount"><?= $counts[$k] ?></span><span class="clabel"><?= h($label) ?></span>
  </a>
<?php endforeach; ?>
</div>

<?php if ($cat === ''): ?>
  <div class="empty-state">Choisissez une catégorie ci-dessus.<br><span class="small muted">Les chiffres en couleur signalent des comptes à examiner. La date de dernière connexion est répliquée par AD avec une précision d'environ 14 jours.</span></div>
<?php else: [$label, $desc, , , $acts] = $CATS[$cat]; ?>
<section class="panel">
  <div class="section-head"><h2><?= h($label) ?> <span class="count"><?= count($list) ?></span></h2><span class="small muted"><?= h($desc) ?></span></div>
  <?php if (!$list): ?><p class="muted">Rien à signaler 👍</p><?php else: ?>
  <div class="listbar">
    <span class="muted small">Sélectionnez des lignes (clic, Ctrl+clic, Maj+clic) puis choisissez une action — ou clic droit.</span>
    <div class="selbar" id="selbar" hidden>
      <strong><span id="selcount">0</span> sélectionné(s)</strong>
      <?php foreach ($acts as $a): if ($a === 'move') continue; [$l, $op, $extra, $cap, $confirm] = $ACTIONS[$a]; ?>
        <button type="button" class="btn small<?= $a === 'delete' ? ' danger' : '' ?>" data-bulk="<?= h($op) ?>" data-extra="<?= h(json_encode($extra)) ?>" data-cap="<?= h($cap) ?>"<?= $confirm ? ' data-confirm-bulk="' . h($confirm) . '"' : '' ?>><?= h($l) ?></button>
      <?php endforeach; ?>
      <?php if (in_array('move', $acts, true)): ?>
        <span data-cap="objects.manage"><select id="seltarget" aria-label="Déplacer vers"><?= container_options($containers, $ad->baseDn, '') ?></select>
        <button class="btn small" id="selmove" type="button">Déplacer</button></span>
      <?php endif; ?>
    </div>
  </div>
  <div class="table-scroll">
  <table class="grid dnd small"><thead><tr><th class="cb"><input type="checkbox" class="sel-all" title="Tout sélectionner"></th>
    <th>Nom</th><th>Identifiant</th><th>Emplacement</th><th>Dernière connexion</th><th>Mot de passe changé</th><th>Créé le</th></tr></thead><tbody>
  <?php foreach ($list as $o):
      $t = AD::typeOf($o); $name = $o['name'][0] ?? $o['cn'][0] ?? '';
      $dis = in_array($t, ['user', 'computer'], true) && ((int)($o['useraccountcontrol'][0] ?? 0) & AD::UAC_DISABLED);
      $pl = $o['pwdlastset'][0] ?? ''; ?>
    <tr data-dn="<?= h($o['dn']) ?>" data-name="<?= h($name) ?>" data-type="<?= h($t) ?>" data-sam="<?= h($o['samaccountname'][0] ?? '') ?>"<?= $dis ? ' data-disabled="1"' : '' ?><?= (int)($o['lockouttime'][0] ?? 0) > 0 ? ' data-locked="1"' : '' ?><?= $dis ? ' class="disabled"' : '' ?>>
      <td class="cb"><input type="checkbox" class="sel-cb" aria-label="Sélectionner <?= h($name) ?>"></td>
      <td><a draggable="false" href="<?= h(url('object', ['dn' => $o['dn']])) ?>"><?= icon($dis ? 'disabled' : $t) ?><?= h($name) ?></a></td>
      <td><code><?= h($o['samaccountname'][0] ?? '') ?></code></td>
      <td class="muted"><?= h(AD::rdnValue(AD::parentDn($o['dn']))) ?></td>
      <td><?= h(AD::fileTime($o['lastlogontimestamp'][0] ?? '0')) ?></td>
      <td><?= $pl === '0' ? '<span class="warn">doit le changer</span>' : h(AD::fileTime($pl ?: '0')) ?></td>
      <td><?= h(isset($o['whencreated'][0]) ? AD::genTime($o['whencreated'][0]) : '') ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php page_end();
