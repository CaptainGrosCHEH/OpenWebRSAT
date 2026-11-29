<?php
$ad = ad();
$dn = get('dn');
if ($dn === '' || !str_ends_with(strtolower($dn), strtolower($ad->baseDn))) redirect(url('aduc'));

$o = $ad->read($dn, ['*', 'memberOf', 'primaryGroupID', 'objectSid']);
if (!$o) { flash('err', 'Objet introuvable (supprimé ou déplacé ?).'); redirect(url('aduc')); }
$isDomain = strcasecmp($dn, $ad->baseDn) === 0;
$type = $isDomain ? 'domain' : AD::typeOf($o);

// Champs modifiables par type : attribut => libellé
$FIELDS = [
    'user' => [
        'Général' => ['givenName' => 'Prénom', 'initials' => 'Initiales', 'sn' => 'Nom', 'displayName' => 'Nom complet affiché',
                      'description' => 'Description', 'physicalDeliveryOfficeName' => 'Bureau', 'telephoneNumber' => 'Téléphone',
                      'mail' => 'E-mail', 'wWWHomePage' => 'Page web'],
        'Adresse' => ['streetAddress' => 'Rue', 'postOfficeBox' => 'Boîte postale', 'l' => 'Ville', 'st' => 'Département/Région', 'postalCode' => 'Code postal'],
        'Organisation' => ['title' => 'Fonction', 'department' => 'Service', 'company' => 'Société'],
        'Téléphones' => ['mobile' => 'Mobile', 'homePhone' => 'Domicile', 'facsimileTelephoneNumber' => 'Fax'],
        'Profil' => ['profilePath' => 'Chemin du profil', 'scriptPath' => 'Script d\'ouverture de session', 'homeDrive' => 'Lettre du dossier de base (ex: H:)', 'homeDirectory' => 'Dossier de base (\\\\serveur\\partage)'],
        'Compte' => ['userPrincipalName' => 'Nom d\'utilisateur principal (UPN)'],
        'Attributs Unix (RFC2307)' => ['uidNumber' => 'uidNumber', 'gidNumber' => 'gidNumber', 'loginShell' => 'Shell', 'unixHomeDirectory' => 'Répertoire personnel Unix'],
    ],
    'group' => [
        'Général' => ['description' => 'Description', 'mail' => 'E-mail', 'info' => 'Notes', 'sAMAccountName' => 'Nom (antérieur à Windows 2000)'],
        'Attributs Unix (RFC2307)' => ['gidNumber' => 'gidNumber'],
    ],
    'computer' => ['Général' => ['description' => 'Description', 'location' => 'Emplacement']],
    'ou'       => ['Général' => ['description' => 'Description', 'street' => 'Rue', 'l' => 'Ville', 'postalCode' => 'Code postal']],
    'contact'  => ['Général' => ['givenName' => 'Prénom', 'sn' => 'Nom', 'displayName' => 'Nom affiché', 'description' => 'Description', 'mail' => 'E-mail', 'telephoneNumber' => 'Téléphone']],
    'container'=> ['Général' => ['description' => 'Description']],
];
$fields = $FIELDS[$type] ?? [];
// Sans le droit de gérer les objets (rôle Support), seules les coordonnées sont modifiables :
// profil, script de connexion, dossier de base, UPN et attributs Unix restent réservés aux administrateurs.
if (!can('objects.manage')) $fields = array_intersect_key($fields, array_flip(['Général', 'Adresse', 'Organisation', 'Téléphones']));
$name = $isDomain ? cfg('realm') : ($o['name'][0] ?? AD::rdnValue($dn));
$here = url('object', ['dn' => $dn]);

// ---------------------------------------------------------------------------
// Actions
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)post('action');
    do_post(function () use ($ad, $dn, $o, $type, $fields, $name, $isDomain) {
        $resolve = function (string $sam, string $extra = '') use ($ad): array {
            $sam = trim($sam);
            if ($sam === '') throw new RuntimeException('Indiquez un nom.');
            $x = $ad->findBySam($sam, $extra) ?? $ad->findBySam($sam . '$', $extra);
            if (!$x) throw new RuntimeException("« $sam » introuvable.");
            return $x;
        };
        $isAccount = in_array($type, ['user', 'computer'], true);
        $caps = ['save' => $isAccount ? 'user.edit' : 'objects.manage', 'reset_pwd' => 'user.password', 'unlock' => 'user.password',
                 'flags' => 'objects.manage', 'enable' => 'user.enable', 'disable' => 'user.enable'];   // « n'expire jamais » : administrateurs
        need($caps[(string)post('action')] ?? 'objects.manage');
        switch ((string)post('action')) {
            case 'save':
                $changes = [];
                foreach ($fields as $group) foreach ($group as $attr => $label) {
                    if (array_key_exists($attr, $_POST)) $changes[$attr] = trim((string)$_POST[$attr]);
                }
                if (isset($changes['sAMAccountName']) && $changes['sAMAccountName'] === '') unset($changes['sAMAccountName']);
                $n = $ad->update($dn, $changes, $o);
                return $n ? 'Modifications enregistrées.' : 'Aucune modification.';

            case 'reset_pwd':
                $p1 = (string)($_POST['password'] ?? ''); $p2 = (string)($_POST['password2'] ?? '');
                if ($p1 === '' || $p1 !== $p2) throw new RuntimeException('Les mots de passe sont vides ou ne correspondent pas.');
                $ad->setPassword($dn, $p1, isset($_POST['mustChange']));
                if (isset($_POST['unlock'])) $ad->unlock($dn);
                return 'Mot de passe réinitialisé.';
            case 'enable':  $ad->setUacFlag($dn, AD::UAC_DISABLED, false); return 'Compte activé.';
            case 'disable': $ad->setUacFlag($dn, AD::UAC_DISABLED, true);  return 'Compte désactivé.';
            case 'unlock':  $ad->unlock($dn); return 'Compte déverrouillé.';
            case 'flags':
                $ad->setUacFlag($dn, AD::UAC_DONT_EXPIRE_PWD, isset($_POST['neverExpires']));
                $pl = $ad->read($dn, ['pwdLastSet']);
                $cur = (int)($pl['pwdlastset'][0] ?? 1);
                $must = isset($_POST['mustChange']);
                if ($must && $cur !== 0) $ad->replace($dn, ['pwdLastSet' => ['0']]);
                if (!$must && $cur === 0) $ad->replace($dn, ['pwdLastSet' => ['-1']]);
                return 'Options du compte enregistrées.';

            case 'add_group':
                $g = $resolve((string)post('sam'), '(objectClass=group)');
                $ad->addValue($g['dn'], 'member', $dn);
                return 'Ajouté au groupe « ' . ($g['cn'][0] ?? '') . ' ».';
            case 'remove_group':
                $ad->removeValue((string)post('group'), 'member', $dn);
                return 'Retiré du groupe.';
            case 'add_member':
                $m = $resolve((string)post('sam'));
                $ad->addValue($dn, 'member', $m['dn']);
                return '« ' . ($m['cn'][0] ?? '') . ' » ajouté.';
            case 'remove_member':
                $ad->removeValue($dn, 'member', (string)post('member'));
                return 'Membre retiré.';
            case 'set_type':
                $gt = AD::groupTypeValue((string)post('scope'), post('kind') === 'security');
                $ad->replace($dn, ['groupType' => [(string)$gt]]);
                return 'Type de groupe modifié.';

            case 'rename':
                if ($isDomain) throw new RuntimeException('Impossible.');
                $new = trim((string)post('name'));
                if ($new === '') throw new RuntimeException('Nom vide.');
                $ndn = $ad->rename($dn, $new);
                if ($type === 'user' && isset($_POST['displayName'])) $ad->update($ndn, ['displayName' => $new]);
                return ['Renommé en « ' . $new . ' ».', url('object', ['dn' => $ndn])];
            case 'move':
                if ($isDomain) throw new RuntimeException('Impossible.');
                $ndn = $ad->move($dn, (string)post('target'));
                return ['Objet déplacé.', url('object', ['dn' => $ndn])];
            case 'delete':
                if ($isDomain) throw new RuntimeException('Impossible de supprimer le domaine.');
                $ad->delete($dn, isset($_POST['recursive']));
                return ["« $name » supprimé.", url('aduc', ['dn' => AD::parentDn($dn)])];
        }
        throw new RuntimeException('Action inconnue.');
    });
}

// ---------------------------------------------------------------------------
// Affichage
// ---------------------------------------------------------------------------
$v = fn(string $a) => $o[strtolower($a)][0] ?? '';
$uac = (int)$v('userAccountControl');
$containers = $ad->containers(false);

page_start($name, 'aduc');
echo breadcrumb($dn, $ad->baseDn);
?>
<div class="toolbar">
  <h1><?= icon(($uac & AD::UAC_DISABLED) && in_array($type, ['user', 'computer']) ? 'disabled' : $type) ?><?= h($name) ?></h1>
  <div class="actions">
    <?php if ($type === 'user'): ?><a class="btn" data-cap="objects.manage" href="<?= h(url('create', ['type' => 'user', 'copy' => $dn])) ?>">Copier…</a><?php endif; ?>
    <?php if (in_array($type, ['user', 'computer'], true)): ?><a class="btn" href="<?= h(url('rsop', [$type === 'user' ? 'user' : 'computer' => rtrim($v('sAMAccountName'), '$')])) ?>">Stratégies appliquées</a><?php endif; ?>
    <span class="tag"><?= h(AD::typeLabel($type)) ?></span>
  </div>
</div>

<?php if (in_array($type, ['user', 'computer'], true)):
    $locked = (int)$v('lockoutTime') > 0;
    $pwdLast = $v('pwdLastSet'); ?>
<section class="panel">
  <h2>Compte</h2>
  <dl class="kv">
    <dt>Identifiant</dt><dd><code><?= h($v('sAMAccountName')) ?></code></dd>
    <?php if ($type === 'user'): ?><dt>UPN</dt><dd><?= h($v('userPrincipalName')) ?></dd><?php endif; ?>
    <dt>État</dt><dd><?= ($uac & AD::UAC_DISABLED) ? '<span class="bad">Désactivé</span>' : '<span class="good">Activé</span>' ?>
      <?= $locked ? ' · <span class="bad">Verrouillé (ou l\'a été) depuis ' . h(AD::fileTime($v('lockoutTime'))) . '</span>' : '' ?></dd>
    <dt>Dernière connexion</dt><dd><?= h(AD::fileTime($v('lastLogonTimestamp'))) ?> <span class="small muted">(répliqué, précision ~14 j)</span></dd>
    <dt>Mot de passe défini le</dt><dd><?= $pwdLast === '0' ? '<span class="warn">doit être changé</span>' : h(AD::fileTime($pwdLast)) ?></dd>
    <dt>Expiration du compte</dt><dd><?= h(AD::fileTime($v('accountExpires'))) ?></dd>
    <dt>Échecs de mot de passe</dt><dd><?= (int)$v('badPwdCount') ?></dd>
    <?php if ($type === 'computer'): ?>
      <dt>Nom DNS</dt><dd><?= h($v('dNSHostName')) ?></dd>
      <dt>Système</dt><dd><?= h(trim($v('operatingSystem') . ' ' . $v('operatingSystemVersion'))) ?></dd>
    <?php endif; ?>
    <dt>SID</dt><dd><code class="small"><?= h(AD::sidToString($v('objectSid'))) ?></code></dd>
  </dl>
  <div class="buttons">
    <?= ($uac & AD::UAC_DISABLED) ? post_button('enable', 'Activer le compte', [], '', 'primary', '', 'user.enable') : post_button('disable', 'Désactiver le compte', [], 'Désactiver ce compte ?', '', '', 'user.enable') ?>
    <?= $locked ? post_button('unlock', 'Déverrouiller', [], '', '', '', 'user.password') : '' ?>
  </div>
</section>
<?php endif; ?>

<?php if ($type === 'user'): ?>
<div class="cols" data-cap="user.password">
  <section class="panel">
    <h2>Réinitialiser le mot de passe</h2>
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="action" value="reset_pwd">
      <label>Nouveau mot de passe<input type="password" name="password" required autocomplete="new-password"></label>
      <label>Confirmation<input type="password" name="password2" required autocomplete="new-password"></label>
      <div class="genpwd"><button type="button" class="btn small" data-genpwd>Générer un mot de passe</button><code class="genpwd-out" hidden></code><button type="button" class="btn small" data-copy hidden>Copier</button></div>
      <label class="check"><input type="checkbox" name="mustChange" checked> Doit changer le mot de passe à la prochaine ouverture de session</label>
      <label class="check"><input type="checkbox" name="unlock" checked> Déverrouiller le compte</label>
      <button class="btn primary">Réinitialiser</button>
    </form>
  </section>
  <section class="panel">
    <h2>Options du compte</h2>
    <form method="post" class="form" data-cap="objects.manage">
      <?= csrf_field() ?><input type="hidden" name="action" value="flags">
      <label class="check"><input type="checkbox" name="mustChange" <?= $pwdLast === '0' ? 'checked' : '' ?>> L'utilisateur doit changer le mot de passe</label>
      <label class="check"><input type="checkbox" name="neverExpires" <?= ($uac & AD::UAC_DONT_EXPIRE_PWD) ? 'checked' : '' ?>> Le mot de passe n'expire jamais</label>
      <button class="btn">Enregistrer</button>
    </form>
  </section>
</div>
<?php endif; ?>

<?php if ($fields): ?>
<section class="panel">
  <h2>Propriétés</h2>
  <form method="post" class="form" data-cap="<?= in_array($type, ['user', 'computer'], true) ? 'user.edit' : 'objects.manage' ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <?php foreach ($fields as $group => $list): ?>
      <fieldset><legend><?= h($group) ?></legend><div class="grid2">
      <?php foreach ($list as $attr => $label): ?>
        <label><?= h($label) ?><input name="<?= h($attr) ?>" value="<?= h($v($attr)) ?>"></label>
      <?php endforeach; ?>
      </div></fieldset>
    <?php endforeach; ?>
    <button class="btn primary">Enregistrer</button>
  </form>
</section>
<?php endif; ?>

<?php if ($type === 'group'):
    $gt = (int)$v('groupType') & 0xFFFFFFFF;
    $members = $o['member'] ?? [];
    usort($members, fn($a, $b) => strcasecmp(AD::rdnValue($a), AD::rdnValue($b))); ?>
<div class="cols">
  <section class="panel">
    <div class="section-head">
      <h2>Membres <span class="count"><?= count($members) ?></span></h2>
      <button type="button" class="btn primary" data-cap="objects.manage" data-picker="member" data-target="<?= h($dn) ?>" data-target-name="<?= h($name) ?>"
              data-existing="<?= h(json_encode(array_values($members))) ?>">＋ Ajouter des membres</button>
    </div>
    <?php if ($members):
        $info = $ad->readMany($members); ?>
      <?php if (count($members) > 8): ?><input type="search" class="list-filter" data-filter="#members-list" placeholder="Filtrer les <?= count($members) ?> membres…"><?php endif; ?>
      <ul class="member-list" id="members-list">
      <?php foreach ($members as $m):
          $mi = $info[strtolower($m)] ?? null;
          $mt = $mi ? AD::typeOf($mi) : 'other';
          $mdis = in_array($mt, ['user', 'computer'], true) && ((int)($mi['useraccountcontrol'][0] ?? 0) & AD::UAC_DISABLED); ?>
        <li>
          <a href="<?= h(url('object', ['dn' => $m])) ?>"><?= icon($mdis ? 'disabled' : $mt) ?><span><?= h($mi['name'][0] ?? AD::rdnValue($m)) ?></span></a>
          <span class="small muted where"><?= h(AD::typeLabel($mt)) ?> · <?= h(AD::rdnValue(AD::parentDn($m))) ?></span>
          <button type="button" class="icon-x" data-cap="objects.manage" title="Retirer du groupe" aria-label="Retirer <?= h(AD::rdnValue($m)) ?>"
                  data-run='<?= h(json_encode(['op' => 'remove_members', 'group' => $dn, 'items' => [$m]])) ?>'>×</button>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php else: ?><p class="muted">Ce groupe n'a aucun membre.</p><?php endif; ?>
    <p class="small muted">Les comptes dont c'est le groupe principal (ex. « Domain Users ») n'apparaissent pas ici.</p>
  </section>
  <section class="panel">
    <h2>Type de groupe</h2>
    <p><?= h(AD::groupTypeLabel($gt)) ?></p>
    <form method="post" class="form" data-cap="objects.manage">
      <?= csrf_field() ?><input type="hidden" name="action" value="set_type">
      <div class="row">
        <fieldset><legend>Étendue</legend>
          <?php foreach (['domainlocal' => ['Domaine local', AD::GT_DOMAINLOCAL], 'global' => ['Globale', AD::GT_GLOBAL], 'universal' => ['Universelle', AD::GT_UNIVERSAL]] as $k => [$l, $bit]): ?>
            <label class="check"><input type="radio" name="scope" value="<?= $k ?>" <?= ($gt & $bit) ? 'checked' : '' ?>> <?= h($l) ?></label>
          <?php endforeach; ?>
        </fieldset>
        <fieldset><legend>Type</legend>
          <label class="check"><input type="radio" name="kind" value="security" <?= ($gt & AD::GT_SECURITY) ? 'checked' : '' ?>> Sécurité</label>
          <label class="check"><input type="radio" name="kind" value="distribution" <?= !($gt & AD::GT_SECURITY) ? 'checked' : '' ?>> Distribution</label>
        </fieldset>
      </div>
      <button class="btn">Modifier</button>
      <p class="small muted">Comme dans ADUC, certaines conversions passent obligatoirement par « Universelle ».</p>
    </form>
  </section>
</div>
<?php endif; ?>

<?php if (in_array($type, ['user', 'group', 'computer'], true)):
    $mof = $o['memberof'] ?? [];
    usort($mof, fn($x, $y) => strcasecmp(AD::rdnValue($x), AD::rdnValue($y)));
    $primary = $type !== 'group' ? $ad->primaryGroup($o) : null; ?>
<section class="panel">
  <div class="section-head">
    <h2>Membre de <span class="count"><?= count($mof) + ($primary ? 1 : 0) ?></span></h2>
    <button type="button" class="btn primary" data-cap="objects.manage" data-picker="group" data-target="<?= h($dn) ?>" data-target-name="<?= h($name) ?>"
            data-existing="<?= h(json_encode(array_values(array_merge($mof, $primary ? [$primary['dn']] : [])))) ?>">＋ Ajouter à des groupes</button>
  </div>
  <div class="chips">
    <?php if ($primary): ?>
      <span class="chip primary-chip" title="Groupe principal : il ne peut pas être retiré ici">
        <a href="<?= h(url('object', ['dn' => $primary['dn']])) ?>"><?= icon('group') ?><?= h($primary['name'][0] ?? AD::rdnValue($primary['dn'])) ?></a>
        <span class="chip-tag">principal</span>
      </span>
    <?php endif; ?>
    <?php foreach ($mof as $g): ?>
      <span class="chip">
        <a href="<?= h(url('object', ['dn' => $g])) ?>"><?= icon('group') ?><?= h(AD::rdnValue($g)) ?></a>
        <button type="button" class="icon-x" data-cap="objects.manage" title="Retirer de ce groupe" aria-label="Retirer de <?= h(AD::rdnValue($g)) ?>"
                data-run='<?= h(json_encode(['op' => 'remove_from_groups', 'member' => $dn, 'items' => [$g]])) ?>'>×</button>
      </span>
    <?php endforeach; ?>
    <?php if (!$mof && !$primary): ?><span class="muted">Aucun groupe.</span><?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($type === 'ou' || $isDomain): ?>
<section class="panel">
  <h2>Stratégies de groupe</h2>
  <p><a class="btn" href="<?= h(url('gpo', ['som' => $dn])) ?>">Gérer les GPO liées à ce conteneur</a></p>
</section>
<?php endif; ?>

<?php if (!$isDomain): ?>
<section class="panel danger-zone" data-cap="objects.manage">
  <h2>Gestion de l'objet</h2>
  <div class="cols">
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="action" value="rename">
      <label>Renommer<input name="name" value="<?= h($name) ?>" required></label>
      <?php if ($type === 'user'): ?><label class="check"><input type="checkbox" name="displayName" checked> Mettre aussi à jour le nom affiché</label><?php endif; ?>
      <button class="btn">Renommer</button>
    </form>
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="action" value="move">
      <label>Déplacer vers<select name="target"><?= container_options($containers, $ad->baseDn, AD::parentDn($dn)) ?></select></label>
      <button class="btn">Déplacer</button>
    </form>
    <form method="post" class="form" data-confirm="Supprimer définitivement « <?= h($name) ?> » ?">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete">
      <label>Suppression</label>
      <?php if (AD::isContainerType($type)): ?><label class="check"><input type="checkbox" name="recursive"> Supprimer aussi tout son contenu</label><?php endif; ?>
      <button class="btn danger">Supprimer</button>
    </form>
  </div>
</section>
<?php endif; ?>

<details class="panel">
  <summary><strong>Éditeur d'attributs (lecture)</strong></summary>
  <table class="grid attrs"><tbody>
  <?php
  $keys = array_keys($o); sort($keys);
  foreach ($keys as $k) {
      if ($k === 'dn') continue;
      $vals = $o[$k];
      if ($k === 'objectsid') $vals = [AD::sidToString($vals[0])];
      elseif ($k === 'objectguid') $vals = [AD::guidToString($vals[0])];
      elseif (in_array($k, ['lastlogon', 'lastlogontimestamp', 'pwdlastset', 'accountexpires', 'badpasswordtime', 'lockouttime'], true)) $vals = [$vals[0] . '  (' . AD::fileTime($vals[0]) . ')'];
      elseif (in_array($k, ['whencreated', 'whenchanged'], true)) $vals = [AD::genTime($vals[0])];
      else $vals = array_map(fn($x) => mb_check_encoding($x, 'UTF-8') ? $x : '0x' . bin2hex(substr($x, 0, 64)) . (strlen($x) > 64 ? '…' : ''), $vals);
      echo '<tr><th>' . h($k) . '</th><td>' . implode('<br>', array_map('h', $vals)) . '</td></tr>';
  }
  ?>
  <tr><th>distinguishedName</th><td><?= h($dn) ?></td></tr>
  </tbody></table>
</details>
<?php page_end();
