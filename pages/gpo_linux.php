<?php
// GPO > Linux : réglages appliqués par les postes Linux (samba-gpupdate)
$g = gpo(); $ad = ad();
$guid = Gpo::checkGuid(get('guid'));
$SECS = [
    'sudo'    => ['Administrateurs (sudo)', 'Qui peut devenir root sur les postes.'],
    'access'  => ['Ouverture de session', 'Qui a le droit de se connecter aux postes.'],
    'ssh'     => ['SSH', 'Configuration du serveur SSH des postes.'],
    'msg'     => ['Messages', 'Texte affiché avant et après la connexion.'],
    'files'   => ['Fichiers', 'Fichiers déposés et liens symboliques.'],
    'scripts' => ['Scripts de démarrage', 'Scripts exécutés au démarrage du poste.'],
];
$sec = isset($SECS[get('sec')]) ? get('sec') : 'sudo';
$L = new LinuxGpo(samba(), $g, $guid);
$here = url('gpo_linux', ['guid' => $guid, 'sec' => $sec]);
$realmLc = strtolower((string)cfg('realm'));

if (get('download') === 'join') {
    $f = dirname(__DIR__) . '/tools/join-linux-client.sh';
    if (!can('gpo.manage') || !is_file($f)) { flash('err', 'Script indisponible.'); redirect($here); }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/x-shellscript; charset=utf-8');
    header('Content-Disposition: attachment; filename="join-linux-client.sh"');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($L, $ad, $here, $realmLc) {
        switch ((string)post('action')) {
            // ---- sudo
            case 'sudo_add':
                $rules = $L->sudoRules();
                if (post('mode') === 'raw') {
                    $line = LinuxGpo::checkSudoLine((string)post('raw'));
                } else {
                    [, $full, , $type] = $ad->principal((string)post('who'));
                    $who = LinuxGpo::sudoPrincipal($full, $type === 'group');
                    $cmd = post('scope') === 'cmd' ? trim((string)post('cmd')) : 'ALL';
                    if ($cmd === '' || ($cmd !== 'ALL' && !str_starts_with($cmd, '/'))) throw new RuntimeException('Commande : chemin absolu attendu, ex. /usr/bin/apt');
                    $line = $who . ' ALL=(ALL:ALL) ' . (isset($_POST['nopasswd']) ? 'NOPASSWD: ' : '') . $cmd;
                }
                if (in_array($line, $rules, true)) return ['Cette règle existe déjà.', $here];
                $rules[] = $line;
                $L->sudoSave($rules, "ajout de « $line »");
                return ["Règle sudo ajoutée : $line", $here];
            case 'sudo_del':
                $rules = $L->sudoRules();
                $line = (string)post('line');
                $new = array_values(array_filter($rules, fn($r) => $r !== $line));
                if (count($new) === count($rules)) throw new RuntimeException('Règle introuvable, rechargez la page.');
                $L->sudoSave($new, "retrait de « $line »");
                return ['Règle sudo retirée.', $here];
            case 'sudo_del_vgp':
                $L->sudoRemoveVgp((string)post('line'));
                return ['Règle sudo retirée.', $here];
            // ---- accès
            case 'access_add':
                [, $full, , $type] = $ad->principal((string)post('who'));
                if ($type !== 'user') throw new RuntimeException('Indiquez un compte utilisateur (les groupes ne sont pas pris en charge par cette stratégie).');
                $L->accessAdd(post('type') === 'deny' ? 'deny' : 'allow', AD::samOf($full), $realmLc);
                return [(post('type') === 'deny' ? 'Connexion refusée à ' : 'Connexion autorisée pour ') . AD::samOf($full) . '.', $here];
            case 'access_del':
                $L->accessRemove((string)post('type'), (string)post('name'), (string)post('domain'));
                return ['Règle d\'accès retirée.', $here];
            // ---- SSH
            case 'ssh_set':
                $opt = trim((string)post('opt')) === '_other' ? trim((string)post('opt_other')) : trim((string)post('opt'));
                $L->sshSet($opt, trim((string)post('value')));
                return ["Option SSH « $opt » enregistrée.", $here];
            case 'ssh_del':
                $L->sshSet((string)post('opt'), null);
                return ['Option SSH retirée.', $here];
            // ---- messages
            case 'msg_set':
                $L->messageSet('motd', (string)post('motd'));
                $L->messageSet('issue', (string)post('issue'));
                return ['Messages enregistrés.', $here];
            // ---- fichiers
            case 'file_add':
                [$file, $dir] = LinuxGpo::stageUpload($_FILES['file'] ?? [], samba()->workDir());
                try { $L->fileAdd($file, (string)post('target'), trim((string)post('user')) ?: 'root', trim((string)post('group')) ?: 'root', trim((string)post('mode')) ?: '644'); }
                finally { LinuxGpo::unstage($dir); }
                return ['Fichier ajouté : ' . post('target'), $here];
            case 'file_del':
                $L->fileRemove((string)post('target'));
                return ['Fichier retiré de la GPO.', $here];
            case 'link_add':
                $L->linkAdd((string)post('source'), (string)post('target'));
                return ['Lien symbolique ajouté.', $here];
            case 'link_del':
                $L->linkRemove((string)post('source'), (string)post('target'));
                return ['Lien symbolique retiré.', $here];
            // ---- scripts
            case 'script_add':
                [$file, $dir] = LinuxGpo::stageUpload($_FILES['script'] ?? [], samba()->workDir());
                try { $L->startupAdd($file, (string)post('args'), trim((string)post('run_as')), isset($_POST['once'])); }
                finally { LinuxGpo::unstage($dir); }
                return ['Script de démarrage ajouté.', $here];
            case 'script_del':
                $L->startupRemove((string)post('script'));
                return ['Script de démarrage retiré.', $here];
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$o = $g->get($guid);
$name = $o['displayname'][0] ?? $guid;
$err = '';
$data = [];
try {
    switch ($sec) {
        case 'sudo':    $data = ['reg' => $L->sudoRules(), 'vgp' => $L->sudoVgp()]; break;
        case 'access':  $data = $L->access(); break;
        case 'ssh':     $data = $L->ssh(); break;
        case 'msg':     $data = ['motd' => $L->message('motd'), 'issue' => $L->message('issue')]; break;
        case 'files':   $data = ['files' => $L->files(), 'links' => $L->links()]; break;
        case 'scripts': $data = $L->startup(); break;
    }
} catch (Throwable $e) { $err = $e->getMessage(); }
$groups = $ad->find('', 1000, 'member');

page_start($name . ' — Linux', 'gpo');
gpo_header($guid, $name, 'gpo_linux');
?>
<datalist id="dl-linux-principals"><?php foreach ($groups as $x) echo '<option value="' . h($x['samaccountname'][0] ?? $x['name'][0] ?? '') . '">'; ?></datalist>
<div class="linux-intro small">
  <?= GpoTarget::badge('linux') ?> Ces réglages ne concernent <b>que les postes Linux</b> joints avec winbind et <code>apply group policies = yes</code>
  (ils sont ignorés par Windows). Ce sont des réglages <b>ordinateur</b> : liez la GPO à l'OU qui contient les comptes des postes Linux.
  Les postes les appliquent sous 2 minutes, ou immédiatement avec <code>sudo samba-gpupdate --force</code>.
  D'autres réglages Linux (tâches planifiées, pare-feu, GNOME, Firefox…) sont dans <a href="<?= h(url('admx', ['guid' => $guid])) ?>">Modèles d'administration</a>.
</div>
<nav class="subnav subnav-2">
  <?php foreach ($SECS as $k => [$l]) echo '<a href="' . h(url('gpo_linux', ['guid' => $guid, 'sec' => $k])) . '"' . ($k === $sec ? ' class="active"' : '') . '>' . h($l) . '</a>'; ?>
</nav>
<?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>

<?php if ($sec === 'sudo'): $rules = $data['reg'] ?? []; $vgp = $data['vgp'] ?? []; ?>
<div class="cols">
  <section class="panel">
    <h2>Règles sudo <span class="count"><?= count($rules) + count($vgp) ?></span></h2>
    <?php if (!$rules && !$vgp): ?><p class="muted">Aucune règle : seuls les comptes locaux prévus par le poste peuvent utiliser sudo.</p><?php endif; ?>
    <ul class="member-list">
      <?php foreach ($rules as $r): ?>
        <li><?= icon('setting') ?><code><?= h($r) ?></code><?= post_button('sudo_del', '×', ['line' => $r], 'Retirer cette règle sudo ?', 'small') ?></li>
      <?php endforeach; ?>
      <?php foreach ($vgp as $r): ?>
        <li><?= icon('setting') ?><code><?= h($r) ?></code><span class="small muted where">samba-tool</span><?= post_button('sudo_del_vgp', '×', ['line' => $r], 'Retirer cette règle sudo ?', 'small') ?></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <section class="panel">
    <h2>Ajouter</h2>
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="action" value="sudo_add"><input type="hidden" name="mode" value="simple">
      <label>Groupe ou utilisateur du domaine<input name="who" list="dl-linux-principals" required placeholder="ex. Informatique" autocomplete="off"></label>
      <label>Peut exécuter<select name="scope"><option value="all">Toutes les commandes (administrateur complet)</option><option value="cmd">Une commande précise…</option></select></label>
      <label>Commande (si précise)<input name="cmd" placeholder="/usr/bin/apt"></label>
      <label class="check"><input type="checkbox" name="nopasswd" value="1"> Sans redemander le mot de passe</label>
      <button class="btn primary">Ajouter</button>
    </form>
    <details class="mt8"><summary class="small">Règle sudoers libre…</summary>
      <form method="post" class="form mt8"><?= csrf_field() ?><input type="hidden" name="action" value="sudo_add"><input type="hidden" name="mode" value="raw">
        <input name="raw" placeholder="%Informatique ALL=(ALL:ALL) ALL" required><button class="btn">Ajouter</button></form>
    </details>
    <p class="small muted">Chaque règle devient un fichier dans <code>/etc/sudoers.d</code> du poste, vérifié avant installation.
      Les noms sont ceux du domaine sans préfixe (le script de jonction active <code>winbind use default domain</code>).</p>
  </section>
</div>

<?php elseif ($sec === 'access'): $allow = array_filter($data, fn($r) => $r['type'] === 'allow'); ?>
<div class="cols">
  <section class="panel">
    <h2>Règles d'ouverture de session <span class="count"><?= count($data) ?></span></h2>
    <?php if (!$data): ?><p class="muted">Aucune règle : tout compte du domaine peut se connecter aux postes.</p><?php endif; ?>
    <?php if ($allow): ?><div class="flash warn">Dès qu'une autorisation existe, <b>tous les autres comptes sont refusés</b> (y compris les administrateurs non listés).</div><?php endif; ?>
    <ul class="member-list">
      <?php foreach ($data as $r): ?>
        <li><?= icon('user') ?><span><?= h($r['name']) ?></span>
          <span class="tag <?= $r['type'] === 'allow' ? 'tag-ok' : 'tag-err' ?>"><?= $r['type'] === 'allow' ? 'autorisé' : 'refusé' ?></span>
          <?= post_button('access_del', '×', $r, 'Retirer cette règle ?', 'small') ?></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <section class="panel">
    <h2>Ajouter</h2>
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="action" value="access_add">
      <label>Compte utilisateur<input name="who" list="dl-linux-principals" required autocomplete="off" placeholder="ex. jdupont"></label>
      <label>Règle<select name="type"><option value="allow">Autoriser la connexion</option><option value="deny">Refuser la connexion</option></select></label>
      <button class="btn primary">Ajouter</button>
    </form>
    <p class="small muted">Écrit dans <code>/etc/security/access.d</code> (pam_access). Pour réserver les postes à un <b>groupe</b>, utilisez plutôt
      l'option <code>-g</code> du script de jonction (contrôle par winbind).</p>
  </section>
</div>

<?php elseif ($sec === 'ssh'):
  $COMMON = ['PermitRootLogin' => ['no', 'prohibit-password', 'yes'], 'PasswordAuthentication' => ['no', 'yes'], 'GSSAPIAuthentication' => ['yes', 'no'],
             'KerberosAuthentication' => ['yes', 'no'], 'X11Forwarding' => ['no', 'yes'], 'AllowGroups' => [], 'AllowUsers' => [],
             'MaxAuthTries' => ['3', '6'], 'ClientAliveInterval' => ['300'], 'Banner' => ['/etc/issue.net']]; ?>
<div class="cols">
  <section class="panel">
    <h2>Options de sshd <span class="count"><?= count($data) ?></span></h2>
    <?php if (!$data): ?><p class="muted">Aucune option imposée.</p><?php else: ?>
    <table class="grid small"><thead><tr><th>Option</th><th>Valeur</th><th></th></tr></thead><tbody>
      <?php foreach ($data as $k => $v): ?><tr><td><code><?= h($k) ?></code></td><td><code><?= h($v) ?></code></td>
        <td class="right"><?= post_button('ssh_del', '×', ['opt' => $k], "Retirer « $k » ?", 'small') ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
  </section>
  <section class="panel">
    <h2>Définir une option</h2>
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="action" value="ssh_set">
      <label>Option<select name="opt"><?php foreach ($COMMON as $k => $_) echo '<option>' . h($k) . '</option>'; ?><option value="_other">Autre…</option></select></label>
      <label>Autre option<input name="opt_other" placeholder="ex. LoginGraceTime"></label>
      <label>Valeur<input name="value" required placeholder="ex. no"></label>
      <button class="btn primary">Enregistrer</button>
    </form>
    <p class="small muted">Écrit dans <code>/etc/ssh/sshd_config.d</code>. Exemples : <code>PermitRootLogin no</code>, <code>AllowGroups informatique</code>.
      Une valeur déjà définie est remplacée.</p>
  </section>
</div>

<?php elseif ($sec === 'msg'): ?>
<section class="panel">
  <form method="post" class="form wide">
    <?= csrf_field() ?><input type="hidden" name="action" value="msg_set">
    <label>Message avant la connexion (<code>/etc/issue</code>, console)<textarea name="issue" rows="4"><?= h($data['issue'] ?? '') ?></textarea></label>
    <label>Message après la connexion (<code>/etc/motd</code>, terminal et SSH)<textarea name="motd" rows="6"><?= h($data['motd'] ?? '') ?></textarea></label>
    <button class="btn primary">Enregistrer</button>
    <p class="small muted">Laissez vide pour ne plus imposer de message.</p>
  </form>
</section>

<?php elseif ($sec === 'files'): ?>
<section class="panel">
  <h2>Fichiers déposés sur les postes <span class="count"><?= count($data['files'] ?? []) ?></span></h2>
  <?php if (empty($data['files'])): ?><p class="muted">Aucun fichier.</p><?php else: ?>
  <table class="grid small"><thead><tr><th>Destination</th><th>Droits</th><th>Propriétaire</th><th>Fichier dans SYSVOL</th><th></th></tr></thead><tbody>
    <?php foreach ($data['files'] as $f): ?><tr><td><code><?= h($f['target']) ?></code></td><td><code><?= h($f['mode']) ?></code></td><td><?= h($f['owner']) ?></td><td class="muted"><?= h($f['source']) ?></td>
      <td class="right"><?= post_button('file_del', '×', ['target' => $f['target']], 'Retirer ce fichier de la GPO ?', 'small') ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?>
  <form method="post" class="lin-grid mt8" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="action" value="file_add">
    <label>Fichier<input type="file" name="file" required></label>
    <label>Destination sur le poste<input name="target" required placeholder="/etc/exemple.conf"></label>
    <label>Propriétaire<input name="user" value="root"></label>
    <label>Groupe<input name="group" value="root"></label>
    <label>Droits<input name="mode" value="644" pattern="[0-7]{3}" maxlength="3"></label>
    <button class="btn primary">Ajouter</button>
  </form>
</section>
<section class="panel">
  <h2>Liens symboliques <span class="count"><?= count($data['links'] ?? []) ?></span></h2>
  <?php if (!empty($data['links'])): ?>
  <table class="grid small"><thead><tr><th>Lien</th><th>Pointe vers</th><th></th></tr></thead><tbody>
    <?php foreach ($data['links'] as $l): ?><tr><td><code><?= h($l['target']) ?></code></td><td><code><?= h($l['source']) ?></code></td>
      <td class="right"><?= post_button('link_del', '×', $l, 'Retirer ce lien ?', 'small') ?></td></tr><?php endforeach; ?>
  </tbody></table><?php else: ?><p class="muted">Aucun lien.</p><?php endif; ?>
  <form method="post" class="lin-grid mt8">
    <?= csrf_field() ?><input type="hidden" name="action" value="link_add">
    <label>Lien à créer<input name="target" required placeholder="/usr/local/bin/outil"></label>
    <label>Pointe vers<input name="source" required placeholder="/opt/outil/bin/outil"></label>
    <button class="btn primary">Ajouter</button>
  </form>
</section>

<?php elseif ($sec === 'scripts'): ?>
<div class="cols">
  <section class="panel">
    <h2>Scripts de démarrage <span class="count"><?= count($data) ?></span></h2>
    <?php if (!$data): ?><p class="muted">Aucun script.</p><?php else: ?>
    <table class="grid small"><thead><tr><th>Script</th><th>Arguments</th><th>Exécuté par</th><th></th></tr></thead><tbody>
      <?php foreach ($data as $s): ?><tr><td><code><?= h($s['script']) ?></code></td><td><code><?= h($s['args']) ?></code></td><td><?= h($s['run_as']) ?></td>
        <td class="right"><?= post_button('script_del', '×', ['script' => $s['script']], 'Retirer ce script ?', 'small') ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
  </section>
  <section class="panel">
    <h2>Ajouter</h2>
    <form method="post" class="form" enctype="multipart/form-data">
      <?= csrf_field() ?><input type="hidden" name="action" value="script_add">
      <label>Script (.sh)<input type="file" name="script" required></label>
      <label>Arguments<input name="args" placeholder="ex. -v --quiet"></label>
      <label>Exécuter en tant que<input name="run_as" placeholder="root (par défaut)"></label>
      <label class="check"><input type="checkbox" name="once" value="1"> Une seule fois (au prochain démarrage)</label>
      <button class="btn primary">Ajouter</button>
    </form>
    <p class="small muted">Le script est copié dans SYSVOL et lancé à chaque démarrage. Pour des tâches périodiques (horaires, quotidiennes…),
      utilisez <a href="<?= h(url('admx', ['guid' => $guid, 'q' => 'Scripts'])) ?>">Modèles d'administration › Samba › Unix Settings › Scripts</a>.</p>
  </section>
</div>
<?php endif; ?>

<section class="panel mt8">
  <h2>Joindre un poste Linux</h2>
  <p class="small">Sur un poste Debian ou Ubuntu, le script <code>join-linux-client.sh</code> configure le DNS, l'heure, winbind, les comptes du domaine,
    la création des dossiers personnels et active les GPO Linux :</p>
  <div class="cmd-box"><pre id="joinlinux">sudo bash join-linux-client.sh -r <?= h($realmLc) ?> -s <?= h(dc_ip() ?: '<IP du DC>') ?> -a "Domain Admins"</pre>
    <button type="button" class="btn small" data-copy="#joinlinux">Copier</button></div>
  <p class="small muted">Options : <code>-g groupe</code> réserve la connexion à un groupe, <code>-a groupe</code> donne sudo à un groupe, <code>-o Linux</code> (ou <code>-o Paris/Linux</code>) crée le compte du poste dans cette OU, à laquelle vous lierez vos GPO Linux.
    <?php if (can('gpo.manage')): ?><a href="<?= h(url('gpo_linux', ['guid' => $guid, 'download' => 'join'])) ?>">Télécharger join-linux-client.sh</a><?php endif; ?></p>
</section>
<?php
page_end();
