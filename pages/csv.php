<?php
$ad = ad();
$work = samba()->workDir();
$X = new UserCsv($ad, $work);
$tab = get('tab', 'import') === 'export' ? 'export' : 'import';

// Nettoyage des fichiers temporaires de plus d'une heure (ils peuvent contenir des mots de passe)
foreach (glob($work . '/import-*') ?: [] as $f) if (filemtime($f) < time() - 3600) @unlink($f);

$send = function (string $name, string $content): never {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    echo $content;
    exit;
};
$tokenFile = fn(string $kind) => ($t = $_SESSION['import_token'] ?? '') !== '' && preg_match('/^[a-f0-9]{24}$/', $t) ? "$work/import-$kind-$t.json" : '';

if (get('template') === '1') $send('modele-import-utilisateurs.csv', UserCsv::template());
if (get('export') === '1') {
    $base = get('base', $ad->baseDn);
    if (!str_ends_with(strtolower($base), strtolower($ad->baseDn))) $base = $ad->baseDn;
    $send('utilisateurs-' . cfg('realm') . '-' . date('Ymd-His') . '.csv', $X->export($base, get('sub') === '1', get('dis') === '1'));
}
if (get('download') === 'result') {
    $f = $tokenFile('result');
    if ($f === '' || !is_file($f)) { flash('err', 'Résultats expirés.'); redirect(url('csv')); }
    $res = json_decode((string)file_get_contents($f), true);
    $fh = fopen('php://temp', 'r+'); fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, ['ligne', 'identifiant', 'nom', 'action', 'resultat', 'mot_de_passe', 'details'], ';', '"', '');
    foreach ($res['results'] as $r) fputcsv($fh, csv_safe([$r['line'], $r['sam'], $r['cn'], $r['action'], $r['ok'] ? 'OK' : 'ECHEC', $r['password'], $r['detail']]), ';', '"', '');
    rewind($fh);
    $send('resultat-import-' . date('Ymd-His') . '.csv', stream_get_contents($fh));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)post('action');
    do_post(function () use ($action, $X, $ad, $work, $tokenFile) {
        switch ($action) {
            case 'preview':
                $f = $_FILES['csv'] ?? null;
                if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Choisissez un fichier CSV.');
                if ($f['size'] > 5 * 1024 * 1024) throw new RuntimeException('Fichier trop volumineux (5 Mo maximum).');
                $parsed = UserCsv::parse((string)file_get_contents($f['tmp_name']));
                $defaultOu = (string)post('ou', $ad->baseDn);
                if (!str_ends_with(strtolower($defaultOu), strtolower($ad->baseDn))) $defaultOu = $ad->baseDn;
                $opt = [
                    'defaultOu' => $defaultOu,
                    'pattern'   => in_array(post('pattern'), ['prenom.nom', 'p.nom', 'pnom', 'nom.prenom', 'prenom'], true) ? (string)post('pattern') : 'prenom.nom',
                    'pwdMode'   => in_array(post('pwdmode'), ['generate', 'column', 'fixed'], true) ? (string)post('pwdmode') : 'generate',
                    'fixedPwd'  => (string)($_POST['fixedpwd'] ?? ''),
                    'mustChange'=> isset($_POST['mustchange']),
                    'existing'  => post('existing') === 'update' ? 'update' : 'skip',
                    'createOus' => isset($_POST['createous']),
                    'updatePwd' => isset($_POST['updatepwd']),
                ];
                if ($opt['pwdMode'] === 'fixed' && $opt['fixedPwd'] === '') throw new RuntimeException('Indiquez le mot de passe commun.');
                $plan = $X->plan($parsed, $opt);
                $token = bin2hex(random_bytes(12));
                $_SESSION['import_token'] = $token;
                $file = "$work/import-plan-$token.json";
                file_put_contents($file, json_encode(['opt' => $opt, 'plan' => $plan, 'columns' => $parsed['columns'],
                    'unknown' => $parsed['unknown'], 'name' => $f['name']], JSON_UNESCAPED_UNICODE));
                chmod($file, 0600);
                return ['', url('csv', ['step' => 'preview'])];
            case 'run':
                $f = $tokenFile('plan');
                if ($f === '' || !is_file($f)) throw new RuntimeException('Aperçu expiré : recommencez l\'import.');
                $d = json_decode((string)file_get_contents($f), true);
                @set_time_limit(900);
                $results = $X->execute($d['plan'], $d['opt']);
                @unlink($f);
                $rf = $tokenFile('result');
                file_put_contents($rf, json_encode(['results' => $results, 'name' => $d['name']], JSON_UNESCAPED_UNICODE));
                chmod($rf, 0600);
                $ok = count(array_filter($results, fn($r) => $r['ok']));
                return ["Import terminé : $ok opération(s) réussie(s).", url('csv', ['step' => 'result'])];
            case 'cancel':
            case 'clear':
                foreach (['plan', 'result'] as $k) if (($f = $tokenFile($k)) !== '') @unlink($f);
                unset($_SESSION['import_token']);
                return [$action === 'clear' ? 'Résultats (et mots de passe) effacés du serveur.' : 'Import annulé.', url('csv')];
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$step = get('step');
$containers = $ad->containers(false);
$badge = fn(string $a) => '<span class="st ' . ['create' => 'st-on', 'update' => 'st-info', 'skip' => 'st-nc', 'error' => 'st-off'][$a] . '">'
    . ['create' => 'Création', 'update' => 'Mise à jour', 'skip' => 'Ignoré', 'error' => 'Erreur'][$a] . '</span>';

page_start('Import / export CSV', 'aduc');
?>
<div class="toolbar">
  <h1><?= icon('user') ?>Import / export d'utilisateurs</h1>
  <div class="tabs">
    <a class="<?= $tab === 'import' ? 'active' : '' ?>" href="<?= h(url('csv')) ?>">Importer</a>
    <a class="<?= $tab === 'export' ? 'active' : '' ?>" href="<?= h(url('csv', ['tab' => 'export'])) ?>">Exporter</a>
  </div>
</div>

<?php if ($tab === 'export'): ?>
<section class="panel">
  <h2>Exporter des utilisateurs</h2>
  <form method="get" action="index.php" class="form">
    <input type="hidden" name="p" value="csv"><input type="hidden" name="export" value="1">
    <label>Depuis<select name="base"><?= container_options($containers, $ad->baseDn, $ad->baseDn) ?></select></label>
    <label class="check"><input type="checkbox" name="sub" value="1" checked> Inclure les sous-conteneurs</label>
    <label class="check"><input type="checkbox" name="dis" value="1" checked> Inclure les comptes désactivés</label>
    <button class="btn primary">Télécharger le CSV</button>
    <p class="small muted">Format Excel (séparateur « ; », UTF-8). Colonnes : <?= h(implode(', ', UserCsv::EXPORT_COLS)) ?>.
       Le fichier exporté peut être modifié puis réimporté en mode « mise à jour ».</p>
  </form>
</section>

<?php elseif ($step === 'preview' && ($f = $tokenFile('plan')) !== '' && is_file($f)):
    $d = json_decode((string)file_get_contents($f), true);
    $plan = $d['plan'];
    $n = array_count_values(array_column($plan, 'action')) + ['create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0]; ?>
<section class="panel">
  <h2>Aperçu de « <?= h($d['name']) ?> »</h2>
  <div class="stats">
    <span class="st st-on"><?= $n['create'] ?> création(s)</span>
    <span class="st st-info"><?= $n['update'] ?> mise(s) à jour</span>
    <span class="st st-nc"><?= $n['skip'] ?> ignoré(s)</span>
    <span class="st st-off"><?= $n['error'] ?> erreur(s)</span>
  </div>
  <p class="small muted">Colonnes reconnues : <?= h(implode(', ', $d['columns'])) ?>
     <?= $d['unknown'] ? ' · ignorées : ' . h(implode(', ', $d['unknown'])) : '' ?>. Rien n'a encore été modifié dans l'annuaire.</p>
  <div class="table-scroll">
  <table class="grid small"><thead><tr><th>Ligne</th><th>Action</th><th>Identifiant</th><th>Nom complet</th><th>Emplacement</th><th>Groupes</th><th>Remarques</th></tr></thead><tbody>
  <?php foreach ($plan as $p): ?>
    <tr<?= $p['action'] === 'error' ? ' class="row-err"' : '' ?>>
      <td><?= (int)$p['line'] ?></td><td><?= $badge($p['action']) ?></td><td><code><?= h($p['sam']) ?></code></td><td><?= h($p['cn']) ?></td>
      <td><?= h($p['ouDn'] ? ($X->relPath($p['ouDn']) ?: cfg('realm')) : '—') ?></td>
      <td><?= h(implode(', ', array_map(fn($g) => AD::rdnValue($g), $p['groups']))) ?></td>
      <td><?= h(implode(' ; ', array_merge($p['msgs'], $p['warn']))) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
  <div class="buttons mt8">
    <?php if ($n['create'] + $n['update'] > 0): ?>
      <?= post_button('run', 'Lancer l\'import (' . ($n['create'] + $n['update']) . ' compte(s))', [], 'Créer / mettre à jour ' . ($n['create'] + $n['update']) . ' compte(s) dans l\'annuaire ?', 'primary') ?>
    <?php endif; ?>
    <?= post_button('cancel', 'Annuler') ?>
  </div>
</section>

<?php elseif ($step === 'result' && ($f = $tokenFile('result')) !== '' && is_file($f)):
    $d = json_decode((string)file_get_contents($f), true);
    $res = $d['results'];
    $ok = count(array_filter($res, fn($r) => $r['ok'])); ?>
<section class="panel">
  <h2>Résultat de l'import</h2>
  <div class="stats">
    <span class="st st-on"><?= $ok ?> réussi(s)</span>
    <span class="st st-off"><?= count(array_filter($res, fn($r) => !$r['ok'] && in_array($r['action'], ['create', 'update'], true))) ?> échec(s)</span>
  </div>
  <div class="flash warn">Téléchargez le fichier de résultats maintenant : il contient les mots de passe générés et sera effacé du serveur sous une heure.</div>
  <div class="buttons">
    <a class="btn primary" href="<?= h(url('csv', ['download' => 'result'])) ?>">Télécharger les résultats (avec mots de passe)</a>
    <?= post_button('clear', 'Effacer du serveur', [], 'Effacer définitivement les résultats et mots de passe ?') ?>
  </div>
  <div class="table-scroll mt8">
  <table class="grid small"><thead><tr><th>Ligne</th><th>Identifiant</th><th>Nom</th><th>Action</th><th>Résultat</th><th>Mot de passe</th><th>Détails</th></tr></thead><tbody>
  <?php foreach ($res as $r): ?>
    <tr<?= !$r['ok'] && in_array($r['action'], ['create', 'update'], true) ? ' class="row-err"' : '' ?>>
      <td><?= (int)$r['line'] ?></td><td><code><?= h($r['sam']) ?></code></td><td><?= h($r['cn']) ?></td><td><?= $badge($r['action']) ?></td>
      <td><?= $r['ok'] ? '<span class="good">OK</span>' : (in_array($r['action'], ['create', 'update'], true) ? '<span class="bad">Échec</span>' : '—') ?></td>
      <td><?= $r['password'] !== '' ? '<code class="reveal" tabindex="0" title="Cliquer pour afficher">' . h($r['password']) . '</code>' : '' ?></td>
      <td><?= h($r['detail']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
</section>

<?php else: ?>
<div class="cols">
  <section class="panel">
    <h2>1. Choisir le fichier</h2>
    <form method="post" class="form" enctype="multipart/form-data">
      <?= csrf_field() ?><input type="hidden" name="action" value="preview">
      <label>Fichier CSV<input type="file" name="csv" accept=".csv,text/csv,.txt" required></label>
      <label>Emplacement par défaut (si la colonne « ou » est vide)<select name="ou"><?= container_options($containers, $ad->baseDn, 'CN=Users,' . $ad->baseDn) ?></select></label>
      <label>Identifiant généré (si la colonne « identifiant » est vide)
        <select name="pattern">
          <option value="prenom.nom">prenom.nom (marie.curie)</option>
          <option value="p.nom">p.nom (m.curie)</option>
          <option value="pnom">pnom (mcurie)</option>
          <option value="nom.prenom">nom.prenom (curie.marie)</option>
          <option value="prenom">prenom (marie)</option>
        </select></label>
      <fieldset><legend>Mots de passe des nouveaux comptes</legend>
        <label class="check"><input type="radio" name="pwdmode" value="generate" checked> Générer un mot de passe différent pour chacun</label>
        <label class="check"><input type="radio" name="pwdmode" value="column"> Utiliser la colonne « motdepasse »</label>
        <label class="check"><input type="radio" name="pwdmode" value="fixed"> Le même pour tous :</label>
        <input type="text" name="fixedpwd" placeholder="Mot de passe commun" autocomplete="off">
      </fieldset>
      <label class="check"><input type="checkbox" name="mustchange" checked> Changement du mot de passe obligatoire à la première connexion</label>
      <fieldset><legend>Comptes déjà existants</legend>
        <label class="check"><input type="radio" name="existing" value="skip" checked> Les ignorer</label>
        <label class="check"><input type="radio" name="existing" value="update"> Les mettre à jour (attributs non vides, ajout aux groupes)</label>
        <label class="check"><input type="checkbox" name="updatepwd"> … et réinitialiser leur mot de passe si la colonne « motdepasse » est remplie</label>
      </fieldset>
      <label class="check"><input type="checkbox" name="createous" checked> Créer les OU manquantes</label>
      <button class="btn primary">Analyser le fichier</button>
      <p class="small muted">Rien n'est modifié à cette étape : un aperçu ligne par ligne s'affiche avant l'import.</p>
    </form>
  </section>
  <section class="panel">
    <h2>Format attendu</h2>
    <p>Un fichier CSV (séparateur <code>;</code> ou <code>,</code>) avec une ligne d'en-tête. Seules les colonnes <strong>prenom</strong> et <strong>nom</strong>
       (ou <strong>identifiant</strong>) sont obligatoires.</p>
    <table class="grid small"><thead><tr><th>Colonne</th><th>Contenu</th></tr></thead><tbody>
      <tr><td><code>identifiant</code></td><td>Nom d'ouverture de session (généré si vide)</td></tr>
      <tr><td><code>prenom</code> · <code>nom</code></td><td>Prénom et nom</td></tr>
      <tr><td><code>nom_complet</code></td><td>Nom affiché (sinon « prénom nom »)</td></tr>
      <tr><td><code>email</code></td><td>Adresse e-mail</td></tr>
      <tr><td><code>ou</code></td><td>Emplacement : <code>Paris/Compta</code> ou un DN complet</td></tr>
      <tr><td><code>groupes</code></td><td>Groupes séparés par <code>|</code> : <code>Compta|VPN</code></td></tr>
      <tr><td><code>motdepasse</code></td><td>Mot de passe (selon l'option choisie)</td></tr>
      <tr><td><code>actif</code></td><td><code>non</code> pour créer le compte désactivé</td></tr>
      <tr><td><code>service</code> · <code>fonction</code> · <code>telephone</code> · <code>mobile</code> · <code>societe</code> · <code>description</code></td><td>Attributs facultatifs</td></tr>
    </tbody></table>
    <p class="mt8"><a class="btn" href="<?= h(url('csv', ['template' => '1'])) ?>">Télécharger un modèle</a></p>
    <p class="small muted">Les accents sont retirés des identifiants générés ; en cas de doublon, un numéro est ajouté (marie.curie2).</p>
  </section>
</div>
<?php endif; ?>
<?php page_end();
