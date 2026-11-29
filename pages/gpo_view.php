<?php
$g = gpo();
$guid = Gpo::checkGuid(get('guid'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)post('action');
    if ($action === 'backup') {
        csrf_check();
        try {
            need('gpo.manage');
            $tar = $g->backup($guid);
            while (ob_get_level() > 0) ob_end_clean();
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="gpo-' . trim($guid, '{}') . '-' . date('Ymd-His') . '.tar.gz"');
            header('Content-Length: ' . filesize($tar));
            readfile($tar);
            @unlink($tar);
            exit;
        } catch (Throwable $e) {
            flash('err', $e->getMessage());
            redirect(url('gpo_view', ['guid' => $guid]));
        }
    }
    do_post(function () use ($g, $guid, $action) {
        switch ($action) {
            case 'rename': $g->rename($guid, (string)post('name')); return 'GPO renommée.';
            case 'target':
                $t = (string)post('target');
                GpoTarget::set($guid, isset(GpoTarget::LABELS[$t]) ? $t : throw new RuntimeException('Cible invalide.'));
                return 'Cette GPO vise maintenant : ' . GpoTarget::LABELS[$t] . '.';
            case 'copy':
                $new = $g->copy($guid, (string)post('newname'));
                if (GpoTarget::get($guid)) GpoTarget::set($new, GpoTarget::get($guid));
                return ['GPO copiée (non liée : liez-la depuis la liste des GPO ou l\'arborescence).', url('gpo_view', ['guid' => $new])];
            case 'status': $g->setStatus($guid, (int)post('flags')); return 'État de la GPO modifié.';
            case 'unlink': $g->unlink((string)post('som'), $guid); return 'Lien supprimé.';
            case 'delete':
                $g->delete($guid);
                return ['GPO supprimée.', url('gpo')];
            case 'reg_add':
                $scope = post('scope') === 'user' ? 'user' : 'machine';
                $key = trim(str_replace('/', '\\', (string)post('key')), '\\ ');
                $key = preg_replace('/^(HKLM|HKCU|HKEY_LOCAL_MACHINE|HKEY_CURRENT_USER)\\\\/i', '', $key);
                if ($key === '') throw new RuntimeException('Clé de registre requise (ex: Software\\Policies\\Microsoft\\Windows\\WindowsUpdate\\AU).');
                $type = (int)post('type');
                if (!isset(RegPol::TYPES[$type])) throw new RuntimeException('Type invalide.');
                $name = (string)post('vname');
                $entries = $g->readPol($guid, $scope);
                $entries = RegPol::upsert($entries, $key, $name, $type, RegPol::encode($type, (string)post('value')));
                $g->writePol($guid, $scope, $entries);
                return "Valeur « $key\\$name » enregistrée (" . ($scope === 'user' ? 'Utilisateur' : 'Ordinateur') . ').';
            case 'reg_del':
                $scope = post('scope') === 'user' ? 'user' : 'machine';
                $idx = (int)post('idx');
                $entries = $g->readPol($guid, $scope);
                $e = $entries[$idx] ?? null;
                if (!$e || strcasecmp($e['key'], (string)post('key')) !== 0 || strcasecmp($e['name'], (string)post('vname')) !== 0) {
                    throw new RuntimeException('La stratégie a changé entre-temps, rechargez la page.');
                }
                array_splice($entries, $idx, 1);
                $g->writePol($guid, $scope, $entries);
                return 'Valeur supprimée.';
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$o = $g->get($guid);
$flags = (int)($o['flags'][0] ?? 0);
$ver = Gpo::versions((int)($o['versionnumber'][0] ?? 0));
$where = $g->whereLinked($guid);
$name = $o['displayname'][0] ?? $guid;
$pol = [];
$polErr = [];
foreach (['machine', 'user'] as $sc) {
    try { $pol[$sc] = $g->readPol($guid, $sc); }
    catch (Throwable $e) { $pol[$sc] = []; $polErr[$sc] = $e->getMessage(); }
}
[$share, $path] = $g->sysvolPath($o);
$idx = admx()->index();
try { $drives = $g->readDrives($guid); $drivesErr = ''; } catch (Throwable $e) { $drives = []; $drivesErr = $e->getMessage(); }
// Postes visés : classement automatique d'après le contenu si la GPO n'est pas encore classée
$hasVgp = false;
try { $hasVgp = (bool)preg_match('/^\s+VGP\s+D/mi', samba()->smb($share, $path . '/MACHINE', 'ls')); } catch (Throwable) {}
$content = GpoTarget::content(array_merge($pol['machine'], $pol['user']),
    [$o['gpcmachineextensionnames'][0] ?? '', $o['gpcuserextensionnames'][0] ?? ''], $hasVgp);
$target = GpoTarget::get($guid);
$autoNote = '';
if ($target === null && ($d = GpoTarget::detect($content)) !== null && can('gpo.manage')) {
    GpoTarget::set($guid, $d);
    $target = $d;
    $autoNote = 'Classée automatiquement d\'après son contenu. Corrigez si besoin.';
}
$mismatch = [];
if ($target === 'windows' && $content['lin']) $mismatch[] = 'contient des réglages Linux, qui ne seront pas affichés dans les onglets';
if ($target === 'linux' && $content['win']) $mismatch[] = 'contient des réglages Windows, ignorés par les postes Linux';
$conf = [];
if ($idx) foreach (['machine', 'user'] as $sc) $conf[$sc] = Admx::configured($idx, $pol[$sc], $sc);

page_start($name, 'gpo');
?>
<div class="crumbs"><a href="<?= h(url('gpo')) ?>">Objets de stratégie de groupe</a> › <?= h($name) ?></div>
<div class="toolbar">
  <h1><?= icon('gpo') ?><?= h($name) ?> <?= GpoTarget::badge($target) ?></h1>
  <div class="actions">
    <form method="post" class="inline-form copy-form"><?= csrf_field() ?><input type="hidden" name="action" value="copy">
      <input name="newname" value="<?= h('Copie de ' . $name) ?>" required aria-label="Nom de la copie"><button class="btn">Copier</button></form>
    <?= post_button('backup', 'Sauvegarder (.tar.gz)') ?>
    <?= post_button('delete', 'Supprimer la GPO', [], "Supprimer définitivement la GPO « $name » et tous ses liens ?", 'danger') ?>
  </div>
</div>
<?php gpo_subnav($guid, 'gpo_view'); ?>

<section class="panel os-panel">
  <h2>Postes visés</h2>
  <?php if ($autoNote): ?><p class="small muted"><?= h($autoNote) ?></p><?php endif; ?>
  <?php if ($target === null): ?><div class="flash warn">Cette GPO n'est pas encore classée : indiquez si elle s'adresse aux postes Windows, Linux ou aux deux. Tous les onglets restent affichés en attendant.</div><?php endif; ?>
  <?php foreach ($mismatch as $m): ?><div class="flash warn">Cette GPO <?= h($m) ?>. Choisissez « Windows + Linux » si c'est voulu.</div><?php endforeach; ?>
  <form method="post" class="os-pick">
    <?= csrf_field() ?><input type="hidden" name="action" value="target">
    <?php foreach (GpoTarget::LABELS as $k => $l): ?>
      <label class="os-opt os-opt-<?= $k ?><?= $target === $k ? ' sel' : '' ?>">
        <input type="radio" name="target" value="<?= $k ?>"<?= $target === $k ? ' checked' : '' ?> data-autosubmit data-cap="gpo.manage">
        <strong><?= h($l) ?></strong><span class="small muted"><?= h(GpoTarget::HELP[$k]) ?></span>
      </label>
    <?php endforeach; ?>
  </form>
  <p class="small muted">Contenu actuel :
    <?= $content['win'] ? '<span class="os-badge os-win">réglages Windows</span>' : '' ?>
    <?= $content['lin'] ? '<span class="os-badge os-lin">réglages Linux</span>' : '' ?>
    <?= $content['both'] ? '<span class="os-badge">navigateurs (les deux)</span>' : '' ?>
    <?= !$content['win'] && !$content['lin'] && !$content['both'] ? 'aucun réglage.' : '' ?>
    Ce classement est propre à l'outil : il sert à n'afficher que ce qui a un effet sur les postes concernés.</p>
</section>

<div class="cols">
  <section class="panel">
    <h2>Détails</h2>
    <dl class="kv">
      <dt>GUID</dt><dd><code><?= h($guid) ?></code></dd>
      <dt>Créée</dt><dd><?= h(AD::genTime($o['whencreated'][0] ?? '')) ?></dd>
      <dt>Modifiée</dt><dd><?= h(AD::genTime($o['whenchanged'][0] ?? '')) ?></dd>
      <dt>Version utilisateur</dt><dd><?= $ver['user'] ?></dd>
      <dt>Version ordinateur</dt><dd><?= $ver['machine'] ?></dd>
      <dt>SYSVOL</dt><dd><code class="small">\\<?= h(cfg('dc_host')) ?>\<?= h($share) ?>\<?= h(str_replace('/', '\\', $path)) ?></code></dd>
    </dl>
    <form method="post" class="form inline-form">
      <?= csrf_field() ?><input type="hidden" name="action" value="rename">
      <input name="name" value="<?= h($name) ?>" required><button class="btn">Renommer</button>
    </form>
    <form method="post" class="form inline-form">
      <?= csrf_field() ?><input type="hidden" name="action" value="status">
      <select name="flags">
        <?php foreach ([0, 1, 2, 3] as $f) echo '<option value="' . $f . '"' . ($f === ($flags & 3) ? ' selected' : '') . '>' . h(Gpo::statusLabel($f)) . '</option>'; ?>
      </select><button class="btn">Appliquer l'état</button>
    </form>
  </section>
  <section class="panel">
    <h2>Liens</h2>
    <?php if (!$where): ?><p class="muted">Cette GPO n'est liée à aucun conteneur.</p><?php else: ?>
    <table class="grid"><thead><tr><th>Emplacement</th><th>Appliqué</th><th>Activé</th><th></th></tr></thead><tbody>
    <?php foreach ($where as $w): ?>
      <tr><td><a href="<?= h(url('gpo', ['som' => $w['som']])) ?>"><?= h(strcasecmp($w['som'], ad()->baseDn) === 0 ? cfg('realm') : AD::rdnValue($w['som'])) ?></a>
            <div class="small muted"><?= h($w['som']) ?></div></td>
          <td><?= ($w['flags'] & Gpo::LINK_ENFORCED) ? 'Oui' : 'Non' ?></td>
          <td><?= ($w['flags'] & Gpo::LINK_DISABLED) ? 'Non' : 'Oui' ?></td>
          <td class="right"><?= post_button('unlink', 'Supprimer le lien', ['som' => $w['som']], 'Supprimer ce lien ?', 'small') ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <p class="small"><a href="<?= h(url('gpo')) ?>">Lier à un autre conteneur →</a> (sélectionnez l'OU dans l'arborescence)</p>
  </section>
</div>

<section class="panel">
  <h2>Paramètres — Modèles d'administration</h2>
  <div class="scope-cards">
  <?php foreach (['machine' => ['computer', 'Configuration ordinateur'], 'user' => ['user', 'Configuration utilisateur']] as $sc => [$ico, $label]): ?>
    <div class="scope-card">
      <h3><?= icon($ico) ?> <?= h($label) ?></h3>
      <?php if (isset($polErr[$sc])): ?><div class="flash err"><?= h($polErr[$sc]) ?></div><?php endif; ?>
      <?php if ($idx): ?>
        <?php if ($conf[$sc]): ?>
          <ul class="small">
          <?php foreach (array_slice($conf[$sc], 0, 8, true) as $id => $st): ?>
            <li><a href="<?= h(url('admx', ['guid' => $guid, 'scope' => $sc, 'pol' => $id])) ?>"><?= h($idx['pols'][$id]['name']) ?></a>
                — <?= $st === 'enabled' ? '<span class="good">Activé</span>' : '<span class="bad">Désactivé</span>' ?></li>
          <?php endforeach; ?>
          </ul>
          <?php if (count($conf[$sc]) > 8): ?><p class="small"><a href="<?= h(url('admx', ['guid' => $guid, 'scope' => $sc, 'view' => 'configured'])) ?>">… et <?= count($conf[$sc]) - 8 ?> autre(s)</a></p><?php endif; ?>
        <?php else: ?><p class="small muted">Aucun paramètre configuré.</p><?php endif; ?>
      <?php else: ?><p class="small muted"><?= count($pol[$sc]) ?> valeur(s) de registre.</p><?php endif; ?>
      <a class="btn primary" href="<?= h(url('admx', ['guid' => $guid, 'scope' => $sc])) ?>">Modifier</a>
    </div>
  <?php endforeach; ?>
  </div>
  <div class="scope-card mt8">
    <h3><?= svg_icon('folder') ?> Préférences — Lecteurs réseau (utilisateur)</h3>
    <?php if ($drivesErr): ?><div class="flash err"><?= h($drivesErr) ?></div>
    <?php elseif ($drives): ?>
      <ul class="small"><?php foreach ($drives as $d) echo '<li><strong>' . h($d['letter']) . ':</strong> ' . h($d['path']) . ($d['filters'] ? ' <span class="muted">(ciblé)</span>' : '') . '</li>'; ?></ul>
    <?php else: ?><p class="small muted">Aucun lecteur mappé.</p><?php endif; ?>
    <a class="btn primary" href="<?= h(url('gpo_drives', ['guid' => $guid])) ?>">Gérer les lecteurs</a>
  </div>
  <?php if (!$idx): ?><p class="small muted">Les modèles ADMX ne sont pas encore chargés : cliquez sur « Modifier » pour les charger depuis le magasin central.</p><?php endif; ?>

  <details>
  <summary><strong>Éditeur de registre brut (avancé)</strong></summary>
  <p class="small muted">Accès direct au fichier Registry.pol. Les clés sont relatives à
     HKLM (Configuration ordinateur) ou HKCU (Configuration utilisateur).</p>
  <form method="post" class="form">
    <?= csrf_field() ?><input type="hidden" name="action" value="reg_add">
    <div class="row">
      <label>Portée<select name="scope"><option value="machine">Configuration ordinateur (HKLM)</option><option value="user">Configuration utilisateur (HKCU)</option></select></label>
      <label class="grow">Clé<input name="key" required placeholder="Software\Policies\Microsoft\Windows\WindowsUpdate\AU"></label>
    </div>
    <div class="row">
      <label>Nom de la valeur<input name="vname" placeholder="NoAutoUpdate"></label>
      <label>Type<select name="type"><?php foreach (RegPol::TYPES as $k => $t) echo '<option value="' . $k . '"' . ($k === 4 ? ' selected' : '') . '>' . $t . '</option>'; ?></select></label>
      <label class="grow">Données<input name="value" placeholder="1  (MULTI_SZ : séparer par |)"></label>
    </div>
    <button class="btn primary">Ajouter / remplacer</button>
  </form>

  <?php foreach (['machine' => 'Configuration ordinateur', 'user' => 'Configuration utilisateur'] as $sc => $label): ?>
    <h3><?= h($label) ?> <span class="muted small">(<?= count($pol[$sc]) ?>)</span></h3>
    <?php if (isset($polErr[$sc])): ?><div class="flash err"><?= h($polErr[$sc]) ?></div><?php endif; ?>
    <?php if ($pol[$sc]): ?>
    <table class="grid"><thead><tr><th>Clé</th><th>Valeur</th><th>Type</th><th>Données</th><th></th></tr></thead><tbody>
    <?php foreach ($pol[$sc] as $i => $e): ?>
      <tr><td class="small"><code><?= h($e['key']) ?></code></td><td><code><?= h($e['name']) ?></code></td>
          <td class="small"><?= h(RegPol::TYPES[$e['type']] ?? $e['type']) ?></td><td><code><?= h(RegPol::display($e)) ?></code></td>
          <td class="right"><?= post_button('reg_del', 'Supprimer', ['scope' => $sc, 'idx' => (string)$i, 'key' => $e['key'], 'vname' => $e['name']], 'Supprimer ce paramètre ?', 'small') ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php else: ?><p class="muted small">Aucun paramètre.</p><?php endif; ?>
  <?php endforeach; ?>

  <details>
    <summary>Exemples de paramètres courants</summary>
    <table class="grid small"><thead><tr><th>Portée</th><th>Clé</th><th>Valeur</th><th>Type</th><th>Données</th><th>Effet</th></tr></thead><tbody>
      <tr><td>Ordinateur</td><td><code>Software\Policies\Microsoft\Windows\WindowsUpdate\AU</code></td><td>NoAutoUpdate</td><td>DWORD</td><td>1</td><td>Désactive les mises à jour automatiques</td></tr>
      <tr><td>Ordinateur</td><td><code>Software\Policies\Microsoft\Windows NT\Terminal Services</code></td><td>fDenyTSConnections</td><td>DWORD</td><td>0</td><td>Autorise le Bureau à distance</td></tr>
      <tr><td>Ordinateur</td><td><code>Software\Policies\Microsoft\Windows\System</code></td><td>DisableLockScreenAppNotifications</td><td>DWORD</td><td>1</td><td>Pas de notifications sur l'écran de verrouillage</td></tr>
      <tr><td>Utilisateur</td><td><code>Software\Policies\Microsoft\Windows\Control Panel\Desktop</code></td><td>ScreenSaveTimeOut</td><td>SZ</td><td>600</td><td>Écran de veille après 10 min</td></tr>
      <tr><td>Utilisateur</td><td><code>Software\Policies\Microsoft\Windows\Control Panel\Desktop</code></td><td>ScreenSaverIsSecure</td><td>SZ</td><td>1</td><td>Mot de passe à la sortie de veille</td></tr>
      <tr><td>Utilisateur</td><td><code>Software\Microsoft\Windows\CurrentVersion\Policies\Explorer</code></td><td>NoControlPanel</td><td>DWORD</td><td>1</td><td>Interdit le Panneau de configuration</td></tr>
      <tr><td>Utilisateur</td><td><code>Software\Microsoft\Windows\CurrentVersion\Policies\System</code></td><td>DisableTaskMgr</td><td>DWORD</td><td>1</td><td>Désactive le Gestionnaire des tâches</td></tr>
    </tbody></table>
  </details>
  </details>
</section>
<?php page_end();
