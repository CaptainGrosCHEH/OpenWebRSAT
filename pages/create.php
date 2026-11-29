<?php
$ad = ad();
$type = get('type', 'user');
if (!in_array($type, ['user', 'group', 'ou', 'computer'], true)) $type = 'user';
$parent = get('parent', $ad->baseDn);
if (!str_ends_with(strtolower($parent), strtolower($ad->baseDn))) $parent = $ad->baseDn;

// Copie d'un utilisateur existant (comme « Copier… » dans ADUC)
const COPY_ATTRS = ['l', 'st', 'postalCode', 'co', 'c', 'countryCode', 'postOfficeBox', 'department', 'company', 'manager',
                    'scriptPath', 'profilePath', 'homeDrive', 'homeDirectory', 'loginShell', 'gidNumber'];
$src = null;
$copyDn = $type === 'user' ? (string)(post('copy') ?: get('copy')) : '';
if ($copyDn !== '' && str_ends_with(strtolower($copyDn), strtolower($ad->baseDn))) {
    $src = $ad->read($copyDn, array_merge(['cn', 'sAMAccountName', 'memberOf', 'userAccountControl', 'pwdLastSet'], COPY_ATTRS));
    if ($src && $_SERVER['REQUEST_METHOD'] !== 'POST' && get('parent') === '') $parent = AD::parentDn($copyDn);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $parent = (string)post('parent', $parent);
    do_post(function () use ($ad, $type, $parent, $src) {
        switch ($type) {
            case 'user':
                $sam = (string)post('sam');
                if (!preg_match('/^[^"\/\\\\\[\]:;|=,+*?<>@ ]{1,20}$/', $sam)) throw new RuntimeException('Identifiant (sAMAccountName) invalide : 20 caractères max, sans espace ni " / \\ [ ] : ; | = , + * ? < > @');
                $pwd = (string)($_POST['password'] ?? '');
                if ($pwd !== (string)($_POST['password2'] ?? '')) throw new RuntimeException('Les mots de passe ne correspondent pas.');
                if ($ad->findBySam($sam)) throw new RuntimeException("L'identifiant « $sam » existe déjà.");
                $cn = (string)post('cn') ?: trim(post('givenName') . ' ' . post('sn')) ?: $sam;
                $dn = $ad->createUser($parent, [
                    'cn' => $cn, 'sam' => $sam, 'givenName' => (string)post('givenName'), 'sn' => (string)post('sn'),
                    'description' => (string)post('description'), 'mail' => (string)post('mail'), 'password' => $pwd,
                    'mustChange' => isset($_POST['mustChange']), 'disabled' => isset($_POST['disabled']),
                    'neverExpires' => isset($_POST['neverExpires']),
                ]);
                $msg = "Utilisateur « $cn » créé.";
                if ($src) {
                    $oldSam = $src['samaccountname'][0] ?? '';
                    $attrs = [];
                    foreach (COPY_ATTRS as $a) {
                        $v = $src[strtolower($a)][0] ?? '';
                        if ($v === '') continue;
                        if (in_array($a, ['homeDirectory', 'profilePath'], true) && $oldSam !== '') $v = str_ireplace($oldSam, $sam, $v);
                        $attrs[$a] = $v;
                    }
                    if ($attrs) { try { $ad->update($dn, $attrs, []); } catch (Throwable $e) { flash('warn', 'Attributs copiés partiellement : ' . $e->getMessage()); } }
                    $fails = [];
                    foreach ((array)($_POST['groups'] ?? []) as $g) {
                        if (!in_array($g, $src['memberof'] ?? [], true)) continue;
                        try { $ad->addValue((string)$g, 'member', $dn); } catch (Throwable $e) { $fails[] = AD::rdnValue((string)$g); }
                    }
                    $n = count((array)($_POST['groups'] ?? [])) - count($fails);
                    $msg .= ' Copié depuis « ' . ($src['cn'][0] ?? '') . " » : $n groupe(s)" . ($attrs ? ', ' . count($attrs) . ' attribut(s)' : '') . '.';
                    if ($fails) flash('warn', 'Groupes non ajoutés : ' . implode(', ', $fails));
                }
                return [$msg, url('object', ['dn' => $dn])];
            case 'group':
                $name = (string)post('name');
                if ($name === '') throw new RuntimeException('Nom requis.');
                $sam = (string)post('sam') ?: $name;
                $gt = AD::groupTypeValue((string)post('scope', 'global'), post('kind', 'security') === 'security');
                $dn = $ad->createGroup($parent, $name, $sam, $gt, (string)post('description'));
                return ["Groupe « $name » créé.", url('object', ['dn' => $dn])];
            case 'computer':
                $name = (string)post('name');
                if (!preg_match('/^[A-Za-z0-9-]{1,15}$/', $name)) throw new RuntimeException('Nom d\'ordinateur invalide (15 caractères max, lettres/chiffres/tiret).');
                $dn = $ad->createComputer($parent, $name, (string)post('description'));
                return ["Compte ordinateur « $name » créé.", url('object', ['dn' => $dn])];
            case 'ou':
                $name = (string)post('name');
                if ($name === '') throw new RuntimeException('Nom requis.');
                $ad->createOU($parent, $name, (string)post('description'));
                return ["Unité d'organisation « $name » créée.", url('aduc', ['dn' => 'OU=' . AD::escDn($name) . ',' . $parent])];
        }
        return '';
    }, url('create', ['type' => $type, 'parent' => $parent]));
}

$titles = ['user' => 'Nouvel utilisateur', 'group' => 'Nouveau groupe', 'ou' => 'Nouvelle unité d\'organisation', 'computer' => 'Nouvel ordinateur'];
$containers = $ad->containers(false);
page_start($titles[$type], 'aduc');
?>
<h1><?= icon($type) ?><?= h($src ? 'Copier « ' . ($src['cn'][0] ?? '') . ' »' : $titles[$type]) ?></h1>
<form method="post" class="form">
  <?= csrf_field() ?>
  <?php if ($src):
      $srcUac = (int)($src['useraccountcontrol'][0] ?? 512);
      $copied = array_filter(COPY_ATTRS, fn($a) => ($src[strtolower($a)][0] ?? '') !== ''); ?>
    <input type="hidden" name="copy" value="<?= h($copyDn) ?>">
    <div class="copy-box">
      <strong>Repris de « <?= h($src['cn'][0] ?? '') ?> »</strong>
      <?php if ($copied): ?><div class="small muted">Attributs : <?= h(implode(', ', $copied)) ?> (les chemins de profil et de dossier de base sont adaptés au nouvel identifiant).</div><?php endif; ?>
      <?php if (!empty($src['memberof'])): ?>
        <div class="small mt8">Groupes à reprendre :</div>
        <div class="chips">
          <?php foreach ($src['memberof'] as $g): ?>
            <label class="chip chip-check"><input type="checkbox" name="groups[]" value="<?= h($g) ?>" checked><?= icon('group') ?><?= h(AD::rdnValue($g)) ?></label>
          <?php endforeach; ?>
        </div>
      <?php else: ?><div class="small muted">L'utilisateur source n'appartient à aucun groupe (hors groupe principal).</div><?php endif; ?>
    </div>
  <?php endif; ?>
  <label>Créer dans<select name="parent"><?= container_options($containers, $ad->baseDn, $parent) ?></select></label>

<?php if ($type === 'user'): ?>
  <div class="row">
    <label>Prénom<input name="givenName" data-fullname></label>
    <label>Nom<input name="sn" data-fullname></label>
  </div>
  <label>Nom complet (CN)<input name="cn" id="fullname"></label>
  <label>Identifiant d'ouverture de session<span class="inputgroup"><input name="sam" required maxlength="20"><span>@<?= h(cfg('realm')) ?></span></span></label>
  <label>E-mail<input name="mail" type="email"></label>
  <label>Description<input name="description"></label>
  <div class="row">
    <label>Mot de passe<input name="password" type="password" required autocomplete="new-password"></label>
    <label>Confirmation<input name="password2" type="password" required autocomplete="new-password"></label>
  </div>
  <div class="genpwd"><button type="button" class="btn small" data-genpwd>Générer un mot de passe</button><code class="genpwd-out" hidden></code><button type="button" class="btn small" data-copy hidden>Copier</button></div>
  <label class="check"><input type="checkbox" name="mustChange" checked> L'utilisateur doit changer le mot de passe à la prochaine ouverture de session</label>
  <label class="check"><input type="checkbox" name="neverExpires" <?= $src && ((int)($src['useraccountcontrol'][0] ?? 0) & AD::UAC_DONT_EXPIRE_PWD) ? 'checked' : '' ?>> Le mot de passe n'expire jamais</label>
  <label class="check"><input type="checkbox" name="disabled" <?= $src && ((int)($src['useraccountcontrol'][0] ?? 0) & AD::UAC_DISABLED) ? 'checked' : '' ?>> Le compte est désactivé</label>

<?php elseif ($type === 'group'): ?>
  <label>Nom du groupe<input name="name" required></label>
  <label>Nom (antérieur à Windows 2000)<input name="sam" placeholder="identique au nom"></label>
  <label>Description<input name="description"></label>
  <div class="row">
    <fieldset><legend>Étendue</legend>
      <label class="check"><input type="radio" name="scope" value="domainlocal"> Domaine local</label>
      <label class="check"><input type="radio" name="scope" value="global" checked> Globale</label>
      <label class="check"><input type="radio" name="scope" value="universal"> Universelle</label>
    </fieldset>
    <fieldset><legend>Type</legend>
      <label class="check"><input type="radio" name="kind" value="security" checked> Sécurité</label>
      <label class="check"><input type="radio" name="kind" value="distribution"> Distribution</label>
    </fieldset>
  </div>

<?php elseif ($type === 'computer'): ?>
  <label>Nom de l'ordinateur<input name="name" required maxlength="15" pattern="[A-Za-z0-9-]{1,15}"></label>
  <label>Description<input name="description"></label>
  <p class="small muted">Pré-crée le compte ; la jonction au domaine se fait ensuite depuis le poste.</p>

<?php else: ?>
  <label>Nom<input name="name" required></label>
  <label>Description<input name="description"></label>
<?php endif; ?>

  <div class="buttons">
    <button class="btn primary">Créer</button>
    <a class="btn" href="<?= h(url('aduc', ['dn' => $parent])) ?>">Annuler</a>
  </div>
</form>
<?php page_end();
